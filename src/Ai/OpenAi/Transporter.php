<?php

declare(strict_types=1);

namespace LogTide\Ai\OpenAi;

use LogTide\Ai\AiCall;
use LogTide\Ai\Format\ChatFormat;
use LogTide\Ai\Format\EmbeddingsFormat;
use LogTide\Ai\Format\Format;
use LogTide\Ai\Format\ResponsesFormat;
use LogTide\Ai\Recording;
use LogTide\Ai\Stream\EventRecorder;
use LogTide\Ai\Stream\Tap;
use OpenAI\Contracts\TransporterContract;
use OpenAI\ValueObjects\Transporter\AdaptableResponse;
use OpenAI\ValueObjects\Transporter\Payload;
use OpenAI\ValueObjects\Transporter\Response;
use Psr\Http\Message\ResponseInterface;

/**
 * openai-php/client sends every request through its transporter and has no helpers that send
 * later, so this one place sees all calls.
 *
 * @internal
 */
final class Transporter implements TransporterContract
{
    /** @param array<string, mixed> $options */
    public function __construct(
        public readonly TransporterContract $inner,
        private readonly array $options,
    ) {
    }

    public function addHeader(string $name, string $value): self
    {
        $this->inner->addHeader($name, $value);

        return $this;
    }

    public function requestObject(Payload $payload): Response
    {
        [$call, $format] = $this->begin($payload);
        try {
            $response = $this->inner->requestObject($payload);
        } catch (\Throwable $e) {
            $call?->recordError($e);
            $call?->end();
            throw $e;
        }
        if ($call !== null && $format !== null) {
            try {
                $data = $response->data();
                if (is_array($data)) {
                    $format->record($call, $data);
                }
            } catch (\Throwable) {
                // the answer reaches the caller whatever it looks like
            }
            $call->end();
        }

        return $response;
    }

    public function requestStringOrObject(Payload $payload): AdaptableResponse
    {
        return $this->inner->requestStringOrObject($payload);
    }

    public function requestContent(Payload $payload): string
    {
        return $this->inner->requestContent($payload);
    }

    public function requestStream(Payload $payload): ResponseInterface
    {
        [$call, $format] = $this->begin($payload);
        try {
            $response = $this->inner->requestStream($payload);
        } catch (\Throwable $e) {
            $call?->recordError($e);
            $call?->end();
            throw $e;
        }
        if ($call === null || $format === null) {
            return $response;
        }
        try {
            return $response->withBody(new Tap($response->getBody(), new EventRecorder($call, $format, 'ErrorException')));
        } catch (\Throwable) {
            $call->end();

            return $response;
        }
    }

    /** @return array{?AiCall, ?Format} */
    private function begin(Payload $payload): array
    {
        try {
            /** @var array{string, string, array<array-key, mixed>} $request */
            $request = \Closure::bind(
                fn (): array => [$this->method->value, $this->uri->toString(), $this->parameters],
                $payload,
                Payload::class,
            )();
            [$method, $uri, $body] = $request;
            $format = $method !== 'POST' ? null : match ($uri) {
                'chat/completions' => new ChatFormat(),
                'responses' => new ResponsesFormat(),
                'embeddings' => new EmbeddingsFormat(),
                default => null,
            };
            if ($format === null) {
                return [null, null];
            }
            $conversation = $body['conversation'] ?? null;
            $conversation = is_array($conversation) ? ($conversation['id'] ?? null) : $conversation;

            return [
                Recording::begin($format, 'openai', $this->options, $body, is_string($conversation) ? $conversation : null),
                $format,
            ];
        } catch (\Throwable) {
            return [null, null];
        }
    }
}
