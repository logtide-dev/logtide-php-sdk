<?php

declare(strict_types=1);

namespace LogTide\Ai\Anthropic;

use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\APITimeoutException;
use Anthropic\Core\Exceptions\RetryableException;
use Anthropic\RequestOptions;
use LogTide\Ai\AiCall;
use LogTide\Ai\Format\MessagesFormat;
use LogTide\Ai\Recording;
use LogTide\Ai\Stream\BodyRecorder;
use LogTide\Ai\Stream\ErrorRecorder;
use LogTide\Ai\Stream\EventRecorder;
use LogTide\Ai\Stream\Tap;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The outermost middleware of a wrapped client: every message request passes here, from plain
 * calls, streams, tool runners and threads. It runs once per attempt, and the attempts of one call
 * share their options object, which is how retries end up in one span.
 *
 * @internal
 */
final class Middleware implements \Anthropic\Middleware
{
    /** @var \WeakMap<object, array{AiCall, MessagesFormat}> calls that may still be retried */
    private \WeakMap $pending;

    /**
     * @param array<string, mixed> $options the wrapper's
     * @param array{conversation_id: ?string, parent: array<string, mixed>}|null $captured context of the helper
     *     call that this copy of the client serves
     */
    public function __construct(
        private readonly array $options,
        private readonly ?array $captured = null,
    ) {
        $this->pending = new \WeakMap();
    }

    public function handle(RequestInterface $request, \Closure $callNext, ?RequestOptions $options = null): ResponseInterface
    {
        [$call, $format] = $this->begin($request, $options);
        if ($call === null || $format === null) {
            return $callNext($request);
        }
        $key = $options ?? $request;

        try {
            $response = $callNext($request);
        } catch (\Throwable $e) {
            $this->threw($call, $key, $e, $request, $options);
            throw $e;
        }

        try {
            return $this->observe($call, $format, $key, $request, $response);
        } catch (\Throwable) {
            unset($this->pending[$key]);
            $call->end();

            return $response;
        }
    }

    /** @return array{?AiCall, ?MessagesFormat} */
    private function begin(RequestInterface $request, ?RequestOptions $options): array
    {
        try {
            if ($request->getMethod() !== 'POST' || !str_ends_with($request->getUri()->getPath(), '/messages')) {
                return [null, null];
            }
            if ($options !== null && isset($this->pending[$options])) {
                [$call, $format] = $this->pending[$options];
                $call->retrying();

                return [$call, $format];
            }

            $body = [];
            $stream = $request->getBody();
            if ($stream->isSeekable()) {
                $body = json_decode((string) $stream, true);
                $body = is_array($body) ? $body : [];
                $stream->rewind();
            }
            $conversation = $options->openTelemetry['conversationId'] ?? null;
            $format = new MessagesFormat();
            $call = Recording::begin(
                $format,
                'anthropic',
                $this->options,
                $body,
                is_string($conversation) ? $conversation : null,
                $this->captured,
            );
            if ($call !== null && $options !== null) {
                $this->pending[$options] = [$call, $format];
            }

            return [$call, $format];
        } catch (\Throwable) {
            return [null, null];
        }
    }

    private function observe(
        AiCall $call,
        MessagesFormat $format,
        object $key,
        RequestInterface $request,
        ResponseInterface $response,
    ): ResponseInterface {
        $status = $response->getStatusCode();
        if ($status >= 300 && $status < 400) {
            return $response;
        }
        if ($status >= 400) {
            $type = static fn (mixed $body): string => AiCall::shortName(
                APIStatusException::from($request, $response, body: $body)::class,
            );

            return $response->withBody(new Tap($response->getBody(), new ErrorRecorder($call, $status, $type)));
        }

        unset($this->pending[$key]);
        if (str_contains($response->getHeaderLine('Content-Type'), 'text/event-stream')) {
            $length = $response->getHeaderLine('Content-Length');
            $declared = ctype_digit($length) && !$response->hasHeader('Content-Encoding') ? (int) $length : null;
            $recorder = new EventRecorder($call, $format, 'APIStatusException', $declared);
        } else {
            $recorder = new BodyRecorder($call, $format);
        }

        return $response->withBody(new Tap($response->getBody(), $recorder, 'APIConnectionException'));
    }

    private function threw(AiCall $call, object $key, \Throwable $e, RequestInterface $request, ?RequestOptions $options): void
    {
        try {
            $connection = $e instanceof ClientExceptionInterface;
            // an error answer whose body failed to arrive still has its status
            $response = $connection && method_exists($e, 'getResponse') ? $e->getResponse() : null;
            $response = $response instanceof ResponseInterface ? $response : null;
            $status = $response !== null
                && !is_a($e, 'GuzzleHttp\\Exception\\BadResponseException')
                && $response->getStatusCode() >= 400 ? $response->getStatusCode() : null;
            if (($connection || $e instanceof RetryableException) && $this->retries($request, $options, $response, $status)) {
                return;
            }
            unset($this->pending[$key]);
            if ($response !== null && $status !== null) {
                $type = APIStatusException::from($request, $response, body: [])::class;
                $call->fail(AiCall::shortName($type), $status);
            } elseif ($connection) {
                $type = $e instanceof APITimeoutException ? 'APITimeoutException' : 'APIConnectionException';
                $call->fail($type, null, $e->getMessage());
            } else {
                $call->recordError($e);
            }
            $call->end();
        } catch (\Throwable) {
        }
    }

    /** The client's own rule for trying again after an exception (BaseClient::shouldRetry). */
    private function retries(
        RequestInterface $request,
        ?RequestOptions $options,
        ?ResponseInterface $response,
        ?int $status,
    ): bool {
        $told = $response?->getHeaderLine('x-should-retry');
        $count = (int) $request->getHeaderLine('X-Stainless-Retry-Count');
        if ($options === null || $told === 'false' || $count >= ($options->maxRetries ?? RequestOptions::DEFAULT_MAX_RETRIES)) {
            return false;
        }

        return $status === null || $told === 'true' || in_array($status, [408, 409, 429], true) || $status >= 500;
    }
}
