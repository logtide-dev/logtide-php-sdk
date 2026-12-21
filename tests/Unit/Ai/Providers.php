<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

/** Real clients pointed at the fake provider, and the provider's response bodies. */
trait Providers
{
    protected const MARKER = 'ZZMARKER9731';

    protected function openai(): \OpenAI\Client
    {
        if (!class_exists(\OpenAI::class)) {
            $this->markTestSkipped('openai-php/client is not installed');
        }

        return \OpenAI::factory()
            ->withApiKey('test-key')
            ->withBaseUri($this->provider->url . '/v1')
            ->withHttpClient(new \GuzzleHttp\Client())
            ->make();
    }

    protected function anthropic(int $maxRetries = 0, ?string $url = null): \Anthropic\Client
    {
        if (!class_exists(\Anthropic\Client::class)) {
            $this->markTestSkipped('anthropic-ai/sdk is not installed');
        }

        return new \Anthropic\Client(
            apiKey: 'test-key',
            baseUrl: $url ?? $this->provider->url,
            requestOptions: ['maxRetries' => $maxRetries, 'initialRetryDelay' => 0.001, 'maxRetryDelay' => 0.001],
            openTelemetry: false,
        );
    }

    protected static function chatBody(array $message = [], array $usage = [], string $finish = 'stop'): array
    {
        return [
            'id' => 'chatcmpl-123',
            'object' => 'chat.completion',
            'created' => 1677652288,
            'model' => 'gpt-4o-2024',
            'system_fingerprint' => null,
            'choices' => [[
                'index' => 0,
                'message' => $message + ['role' => 'assistant', 'content' => 'Hello there'],
                'logprobs' => null,
                'finish_reason' => $finish,
            ]],
            'usage' => $usage + ['prompt_tokens' => 9, 'completion_tokens' => 12, 'total_tokens' => 21],
        ];
    }

    /** @return list<mixed> */
    protected static function chatEvents(string $text = 'Hello there', bool $usage = true): array
    {
        $chunk = static fn (array $choices): array => [
            'id' => 'chatcmpl-9', 'object' => 'chat.completion.chunk', 'created' => 1679432086, 'model' => 'gpt-4o-2024', 'choices' => $choices,
        ];
        $events = [$chunk([['index' => 0, 'delta' => ['role' => 'assistant'], 'finish_reason' => null]])];
        foreach (str_split($text, 4) as $piece) {
            $events[] = $chunk([['index' => 0, 'delta' => ['content' => $piece], 'finish_reason' => null]]);
        }
        $events[] = $chunk([['index' => 0, 'delta' => [], 'finish_reason' => 'stop']]);
        if ($usage) {
            $events[] = $chunk([]) + ['usage' => ['prompt_tokens' => 9, 'completion_tokens' => 3, 'total_tokens' => 12]];
        }
        $events[] = '[DONE]';

        return $events;
    }

    protected static function responsesBody(array $over = []): array
    {
        $body = \OpenAI\Testing\Responses\Fixtures\Responses\CreateResponseFixture::ATTRIBUTES;

        return array_replace($body, $over);
    }

    protected static function embeddingsBody(): array
    {
        return [
            'object' => 'list',
            'data' => [['object' => 'embedding', 'index' => 0, 'embedding' => [0.1, 0.2]]],
            'model' => 'text-embedding-3-small',
            'usage' => ['prompt_tokens' => 8, 'total_tokens' => 8],
        ];
    }

    /** @param list<array<string, mixed>>|null $content */
    protected static function messageBody(?array $content = null, array $usage = [], string $stop = 'end_turn'): array
    {
        return [
            'id' => 'msg_01',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-4-5-20250929',
            'content' => $content ?? [['type' => 'text', 'text' => 'Hello there']],
            'stop_reason' => $stop,
            'stop_sequence' => null,
            'usage' => $usage + ['input_tokens' => 10, 'output_tokens' => 5],
        ];
    }

    /** @return list<array<string, mixed>> */
    protected static function messageEvents(string $text = 'Hello there', array $usage = []): array
    {
        $start = self::messageBody([], $usage + ['input_tokens' => 10, 'output_tokens' => 1]);
        $start['stop_reason'] = null;
        $events = [
            ['type' => 'message_start', 'message' => $start],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ];
        foreach (str_split($text, 4) as $piece) {
            $events[] = ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $piece]];
        }

        return array_merge($events, [
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 7]],
            ['type' => 'message_stop'],
        ]);
    }

    protected static function errorBody(string $message = 'boom'): array
    {
        return ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => $message, 'code' => 'bad']];
    }

    protected static function ask(string $text = 'Hi'): array
    {
        return ['maxTokens' => 100, 'model' => 'claude-sonnet-4-5', 'messages' => [['role' => 'user', 'content' => $text]]];
    }

    protected static function chat(string $text = 'Hi'): array
    {
        return ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => $text]]];
    }
}
