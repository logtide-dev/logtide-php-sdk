<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\AiCall;
use LogTide\Ai\Content;

/** @internal OpenAI responses */
final class ResponsesFormat extends Format
{
    /** @var array<int, array<array-key, mixed>> output items of a stream */
    private array $items = [];

    public function operation(): string
    {
        return 'chat';
    }

    public function input(array $body): array
    {
        $input = $body['input'] ?? null;

        return [
            'system_instructions' => Content::text($body['instructions'] ?? null),
            'input_messages' => is_string($input)
                ? [['role' => 'user', 'parts' => Content::text($input)]]
                : array_map(self::item(...), self::items($input)),
        ];
    }

    public function record(AiCall $call, array $data): void
    {
        $usage = $data['usage'] ?? null;
        if (is_array($usage)) {
            $call->recordUsage(
                self::int($usage['input_tokens'] ?? null),
                self::int($usage['output_tokens'] ?? null),
                self::int($usage['input_tokens_details']['cached_tokens'] ?? null),
                self::int($usage['input_tokens_details']['cache_write_tokens'] ?? null),
            );
        }
        // the API has no finish reason: an incomplete answer says why, a finished one that it is
        $status = $data['status'] ?? null;
        $reason = null;
        if ($status === 'incomplete') {
            $reason = self::string($data['incomplete_details']['reason'] ?? null) ?? $status;
        } elseif ($status === 'completed') {
            $reason = $status;
        }
        $output = [];
        if ($call->capturesContent()) {
            $parts = [];
            foreach (self::items($data['output'] ?? null) as $item) {
                array_push($parts, ...self::item($item)['parts']);
            }
            if ($parts !== []) {
                $output[] = ['role' => 'assistant', 'parts' => $parts] + ($reason !== null ? ['finish_reason' => $reason] : []);
            }
        }
        $call->recordResponse(
            self::string($data['model'] ?? null),
            self::string($data['id'] ?? null),
            [$reason],
            $output,
        );
        // a failure the API reports inside a successful answer
        if ($status === 'failed' || !empty($data['error'])) {
            $code = $data['error']['code'] ?? null;
            // a short code is safe to record; anything longer could be free text
            $type = is_string($code) && preg_match('/^[a-z0-9_]{1,64}$/', $code) === 1 ? $code : 'response_failed';
            $call->fail($type, null, self::string($data['error']['message'] ?? null));
        }
    }

    public function add(array $event, bool $capture): void
    {
        $type = $event['type'] ?? null;
        if (is_array($event['response'] ?? null)) {
            $response = $event['response'];
            // the answer itself is only kept to be exported
            if (!$capture) {
                unset($response['output']);
            }
            $this->data = (array) self::bounded($response);
        } elseif ($type === 'error') {
            $this->data = ['status' => 'failed', 'error' => $event] + $this->data;
        }
        $index = self::int($event['output_index'] ?? null);
        if (!$capture || $index === null) {
            return;
        }
        if ($type === 'response.output_item.added' || $type === 'response.output_item.done') {
            $this->items[$index] = is_array($event['item'] ?? null) ? (array) self::bounded($event['item']) : [];
        } elseif ($type === 'response.output_text.delta' || $type === 'response.refusal.delta') {
            $field = $type === 'response.output_text.delta' ? 'text' : 'refusal';
            $position = self::int($event['content_index'] ?? null) ?? 0;
            $this->items[$index] ??= ['type' => 'message', 'role' => 'assistant'];
            $this->items[$index]['content'][$position]['type'] = $field === 'text' ? 'output_text' : 'refusal';
            self::append($this->items[$index]['content'][$position][$field], $event['delta'] ?? null);
        } elseif ($type === 'response.function_call_arguments.delta' && isset($this->items[$index])) {
            self::append($this->items[$index]['arguments'], $event['delta'] ?? null);
        }
    }

    public function isLast(array $event): bool
    {
        return in_array($event['type'] ?? null, ['response.completed', 'response.incomplete', 'response.failed'], true);
    }

    public function finish(AiCall $call): void
    {
        $data = $this->data;
        if (empty($data['output'])) {
            ksort($this->items);
            $data['output'] = array_map(static function (array $item): array {
                if (is_string($item['arguments'] ?? null)) {
                    $item['arguments'] = self::arguments($item['arguments']);
                }

                return $item;
            }, array_values($this->items));
        }
        $this->record($call, $data);
    }

    /**
     * An item of the input or output.
     *
     * @param array<array-key, mixed> $item
     * @return array{role: string, parts: list<mixed>}
     */
    private static function item(array $item): array
    {
        $type = $item['type'] ?? null;
        switch ($type) {
            case null:
            case 'message':
                $role = is_string($item['role'] ?? null) ? $item['role'] : 'unknown';

                return ['role' => $role, 'parts' => OpenAiParts::of($item['content'] ?? null)];
            case 'function_call':
            case 'custom_tool_call':
                return ['role' => 'assistant', 'parts' => [OpenAiParts::toolCall(
                    $item['call_id'] ?? null,
                    $item['name'] ?? null,
                    $item['arguments'] ?? $item['input'] ?? null,
                )]];
            case 'function_call_output':
            case 'custom_tool_call_output':
                return ['role' => 'tool', 'parts' => [OpenAiParts::toolResponse(
                    $item['call_id'] ?? null,
                    $item['output'] ?? null,
                )]];
            case 'reasoning':
                $parts = [];
                foreach (self::items($item['summary'] ?? null) as $summary) {
                    if (!empty($summary['text'])) {
                        $parts[] = ['type' => 'reasoning', 'content' => $summary['text']];
                    }
                }

                return ['role' => 'assistant', 'parts' => $parts];
            default:
                // other tools and references: only their kind
                return ['role' => 'assistant', 'parts' => [['type' => is_string($type) ? $type : 'unknown']]];
        }
    }
}
