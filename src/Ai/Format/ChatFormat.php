<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\AiCall;
use LogTide\Ai\Content;

/** @internal OpenAI chat completions */
final class ChatFormat extends Format
{
    /** @var array<int, array{message: array<string, mixed>, finish_reason?: string}> */
    private array $choices = [];

    public function operation(): string
    {
        return 'chat';
    }

    public function input(array $body): array
    {
        return ['input_messages' => array_map(self::message(...), self::items($body['messages'] ?? null))];
    }

    public function record(AiCall $call, array $data): void
    {
        $usage = $data['usage'] ?? null;
        if (is_array($usage)) {
            $call->recordUsage(
                self::int($usage['prompt_tokens'] ?? null),
                self::int($usage['completion_tokens'] ?? null),
                self::int($usage['prompt_tokens_details']['cached_tokens'] ?? null),
                self::int($usage['prompt_tokens_details']['cache_write_tokens'] ?? null),
            );
        }
        $choices = self::items($data['choices'] ?? null);
        $output = [];
        if ($call->capturesContent()) {
            foreach ($choices as $choice) {
                if (!is_array($choice['message'] ?? null)) {
                    continue;
                }
                $message = self::message($choice['message'] + ['role' => 'assistant']);
                if ($message['parts'] === []) {
                    continue;
                }
                if (is_string($choice['finish_reason'] ?? null)) {
                    $message['finish_reason'] = $choice['finish_reason'];
                }
                $output[] = $message;
            }
        }
        $call->recordResponse(
            self::string($data['model'] ?? null),
            self::string($data['id'] ?? null),
            array_column($choices, 'finish_reason'),
            $output,
        );
    }

    public function add(array $event, bool $capture): void
    {
        foreach (['id', 'model', 'usage'] as $key) {
            if (!empty($event[$key])) {
                $this->data[$key] = $event[$key];
            }
        }
        foreach (self::items($event['choices'] ?? null) as $choice) {
            $index = self::int($choice['index'] ?? null) ?? 0;
            $this->choices[$index] ??= ['message' => ['role' => 'assistant']];
            if (is_string($choice['finish_reason'] ?? null)) {
                $this->choices[$index]['finish_reason'] = $choice['finish_reason'];
            }
            $delta = $choice['delta'] ?? null;
            if (!$capture || !is_array($delta)) {
                continue;
            }
            $message = &$this->choices[$index]['message'];
            self::append($message['content'], $delta['content'] ?? null);
            self::append($message['refusal'], $delta['refusal'] ?? null);
            foreach (self::items($delta['tool_calls'] ?? null) as $tool) {
                $i = self::int($tool['index'] ?? null) ?? 0;
                $message['tool_calls'][$i] ??= ['function' => ['arguments' => '']];
                if (isset($tool['id'])) {
                    $message['tool_calls'][$i]['id'] = $tool['id'];
                }
                if (!empty($tool['function']['name'])) {
                    $message['tool_calls'][$i]['function']['name'] = $tool['function']['name'];
                }
                self::append($message['tool_calls'][$i]['function']['arguments'], $tool['function']['arguments'] ?? null);
            }
            unset($message);
        }
    }

    public function finish(AiCall $call): void
    {
        $choices = array_values($this->choices);
        foreach ($choices as &$choice) {
            foreach ($choice['message']['tool_calls'] ?? [] as $i => $tool) {
                $choice['message']['tool_calls'][$i]['function']['arguments'] = self::arguments($tool['function']['arguments']);
            }
        }
        unset($choice);
        $this->record($call, $this->data + ['choices' => $choices]);
    }

    /**
     * @param array<array-key, mixed> $message
     * @return array{role: string, parts: list<mixed>, finish_reason?: string}
     */
    private static function message(array $message): array
    {
        $role = is_string($message['role'] ?? null) ? $message['role'] : 'unknown';
        if ($role === 'tool' || $role === 'function') {
            $id = $message['tool_call_id'] ?? $message['name'] ?? null;

            return ['role' => $role, 'parts' => [OpenAiParts::toolResponse($id, $message['content'] ?? null)]];
        }
        $parts = [...OpenAiParts::of($message['content'] ?? null), ...Content::text($message['refusal'] ?? null)];
        if (is_array($message['audio'] ?? null)) {
            if (isset($message['audio']['data'])) {
                $parts[] = Content::blob('audio', null, $message['audio']['data']);
                array_push($parts, ...Content::text($message['audio']['transcript'] ?? null));
            } else {
                $parts[] = ['type' => 'file', 'modality' => 'audio'];
            }
        }
        foreach (self::items($message['tool_calls'] ?? null) as $call) {
            $function = $call['function'] ?? $call['custom'] ?? [];
            $parts[] = OpenAiParts::toolCall(
                $call['id'] ?? null,
                $function['name'] ?? null,
                $function['arguments'] ?? $function['input'] ?? null,
            );
        }
        if (is_array($message['function_call'] ?? null)) {
            $parts[] = OpenAiParts::toolCall(
                null,
                $message['function_call']['name'] ?? null,
                $message['function_call']['arguments'] ?? null,
            );
        }

        return ['role' => $role, 'parts' => $parts];
    }
}
