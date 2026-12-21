<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\AiCall;
use LogTide\Ai\Content;

/** @internal Anthropic messages, plain and beta */
final class MessagesFormat extends Format
{
    private const USAGE = ['input_tokens', 'output_tokens', 'cache_read_input_tokens', 'cache_creation_input_tokens'];

    /** @var array<int, array<array-key, mixed>> content blocks of a stream */
    private array $blocks = [];

    /** @var array<int, string> tool input of a stream, as partial JSON */
    private array $json = [];

    public function operation(): string
    {
        return 'chat';
    }

    public function input(array $body): array
    {
        $messages = [];
        foreach (self::items($body['messages'] ?? null) as $message) {
            $messages[] = [
                'role' => is_string($message['role'] ?? null) ? $message['role'] : 'unknown',
                'parts' => self::parts($message['content'] ?? null),
            ];
        }

        return ['system_instructions' => self::parts($body['system'] ?? null), 'input_messages' => $messages];
    }

    public function record(AiCall $call, array $data): void
    {
        if (is_array($data['usage'] ?? null)) {
            $usage = self::total($data['usage']);
            $read = self::int($usage['cache_read_input_tokens'] ?? null);
            $write = self::int($usage['cache_creation_input_tokens'] ?? null);
            $input = self::int($usage['input_tokens'] ?? null);
            $call->recordUsage(
                // Anthropic counts cached tokens apart from `input_tokens`
                $input === null ? null : $input + (int) $read + (int) $write,
                self::int($usage['output_tokens'] ?? null),
                $read,
                $write,
            );
        }
        $reason = self::string($data['stop_reason'] ?? null);
        $output = [];
        if ($call->capturesContent() && ($parts = self::parts($data['content'] ?? null)) !== []) {
            $output[] = ['role' => 'assistant', 'parts' => $parts] + ($reason !== null ? ['finish_reason' => $reason] : []);
        }
        $call->recordResponse(
            self::string($data['model'] ?? null),
            self::string($data['id'] ?? null),
            [$reason],
            $output,
        );
    }

    public function add(array $event, bool $capture): void
    {
        $type = $event['type'] ?? null;
        $index = self::int($event['index'] ?? null) ?? 0;
        if ($type === 'message_start') {
            $message = is_array($event['message'] ?? null) ? $event['message'] : [];
            $this->data['id'] = $message['id'] ?? null;
            $this->data['model'] = $message['model'] ?? null;
            $usage = is_array($message['usage'] ?? null) ? $message['usage'] : [];
            // its `output_tokens` is a placeholder until a later event says otherwise
            unset($usage['output_tokens'], $usage['iterations']);
            $this->merge($usage);
        } elseif ($type === 'message_delta') {
            if (!empty($event['delta']['stop_reason'])) {
                $this->data['stop_reason'] = $event['delta']['stop_reason'];
            }
            $this->merge(is_array($event['usage'] ?? null) ? $event['usage'] : []);
        } elseif (!$capture) {
            return;
        } elseif ($type === 'content_block_start' && is_array($event['content_block'] ?? null)) {
            $this->blocks[$index] = (array) self::bounded($event['content_block']);
        } elseif ($type === 'content_block_delta' && isset($this->blocks[$index])) {
            $delta = is_array($event['delta'] ?? null) ? $event['delta'] : [];
            self::append($this->blocks[$index]['text'], $delta['text'] ?? null);
            self::append($this->blocks[$index]['thinking'], $delta['thinking'] ?? null);
            self::append($this->json[$index], $delta['partial_json'] ?? null);
        }
    }

    public function isLast(array $event): bool
    {
        return ($event['type'] ?? null) === 'message_stop';
    }

    public function finish(AiCall $call): void
    {
        ksort($this->blocks);
        $content = [];
        foreach ($this->blocks as $index => $block) {
            if (!empty($this->json[$index])) {
                $block['input'] = self::arguments($this->json[$index]);
            }
            $content[] = $block;
        }
        $this->record($call, $this->data + ['content' => $content]);
    }

    /** @param array<array-key, mixed> $usage */
    private function merge(array $usage): void
    {
        foreach ($usage as $key => $value) {
            if ($value !== null) {
                $this->data['usage'][$key] = $value;
            }
        }
    }

    /**
     * With `usage.iterations` (compaction, fallback, advisor) the top level counts cover only part
     * of the request: the total is the sum of all entries.
     *
     * @param array<array-key, mixed> $usage
     * @return array<array-key, mixed>
     */
    private static function total(array $usage): array
    {
        $entries = self::items($usage['iterations'] ?? null);
        foreach ($entries as $entry) {
            if (!is_int($entry['input_tokens'] ?? null) || !is_int($entry['output_tokens'] ?? null)) {
                return $usage;
            }
        }
        if ($entries === []) {
            return $usage;
        }
        $total = [];
        foreach ($entries as $entry) {
            foreach (self::USAGE as $field) {
                if (is_int($entry[$field] ?? null)) {
                    $total[$field] = ($total[$field] ?? 0) + $entry[$field];
                }
            }
        }

        return $total;
    }

    /** @return list<mixed> */
    private static function parts(mixed $content): array
    {
        if (is_string($content)) {
            return Content::text($content);
        }
        $parts = [];
        foreach (self::items($content) as $block) {
            array_push($parts, ...self::part($block));
        }

        return $parts;
    }

    /**
     * @param array<array-key, mixed> $block
     * @return list<mixed>
     */
    private static function part(array $block): array
    {
        $type = is_string($block['type'] ?? null) ? $block['type'] : 'unknown';
        switch ($type) {
            case 'text':
                return Content::text($block['text'] ?? null);
            case 'thinking':
                return empty($block['thinking']) ? [] : [['type' => 'reasoning', 'content' => $block['thinking']]];
            case 'tool_use':
            case 'server_tool_use':
            case 'mcp_tool_use':
                $input = $block['input'] ?? null;

                return [[
                    'type' => 'tool_call',
                    'id' => $block['id'] ?? null,
                    'name' => $block['name'] ?? null,
                    // tool input is an object; PHP turns an empty one into a list
                    'arguments' => $input === [] ? new \stdClass() : Content::decode($input),
                ]];
            case 'tool_result':
            case 'mcp_tool_result':
                $result = $block['content'] ?? null;

                return [[
                    'type' => 'tool_call_response',
                    'id' => $block['tool_use_id'] ?? null,
                    'response' => is_array($result) ? self::parts($result) : Content::decode($result),
                ]];
            case 'image':
            case 'document':
                return [self::file($type, is_array($block['source'] ?? null) ? $block['source'] : [])];
            default:
                // redacted thinking, server tool results, ...: only their kind
                return [['type' => $type]];
        }
    }

    /**
     * @param array<array-key, mixed> $source
     * @return array<string, mixed>
     */
    private static function file(string $modality, array $source): array
    {
        return match ($source['type'] ?? null) {
            'base64' => Content::blob($modality, $source['media_type'] ?? null, $source['data'] ?? null),
            'text' => [
                'type' => 'blob',
                'modality' => $modality,
                'mime_type' => $source['media_type'] ?? 'text/plain',
                'size' => is_string($source['data'] ?? null) ? strlen($source['data']) : 0,
            ],
            'url' => ['type' => 'uri', 'modality' => $modality],
            'file' => ['type' => 'file', 'modality' => $modality],
            default => ['type' => 'blob', 'modality' => $modality],
        };
    }
}
