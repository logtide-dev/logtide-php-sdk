<?php

declare(strict_types=1);

namespace LogTide\Ai;

use LogTide\Ai\Stream\Recorder;
use LogTide\ClientInterface;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\LogtideSdk;
use LogTide\State\Scope;
use LogTide\Tracing\Span;

/**
 * One model call (or tool execution) being recorded as a span. Start it with
 * \LogTide\startAiCall(). Without an initialised SDK every method does nothing.
 * Nothing here throws.
 */
final class AiCall
{
    private const MAX_OPEN = 1000;

    /** @var array<int, \WeakReference<self>> oldest first */
    private static array $open = [];

    private static bool $shutdownRegistered = false;

    /** @var array<string, mixed> */
    private array $attributes = [];

    private ?string $errorType = null;

    private ?string $errorMessage = null;

    private ?string $errorStacktrace = null;

    private ?float $lastDataAt = null;

    /** @var \WeakReference<Recorder>|null what reads the response of this call */
    private ?\WeakReference $recorder = null;

    private function __construct(
        private readonly ?ClientInterface $client = null,
        private ?Span $span = null,
        private readonly bool $captureContent = false,
    ) {
    }

    /**
     * @param array<string, mixed> $info see \LogTide\startAiCall()
     * @param array<string, mixed>|null $parent span options of the parent, when the caller captured them earlier
     *
     * @internal
     */
    public static function start(array $info, ?array $parent = null): self
    {
        try {
            $client = LogtideSdk::getCurrentHub()->getClient();
            if ($client === null) {
                return new self();
            }

            $operation = self::text($info['operation'] ?? null) ?? 'chat';
            $isTool = $operation === 'execute_tool';
            $subject = self::text($info[$isTool ? 'tool_name' : 'model'] ?? null);
            // embedding input is never recorded, not even quoted back by an error message or a stack trace
            $capture = ($info['capture_content'] ?? false) === true && $operation !== 'embeddings';

            $attributes = array_filter([
                'gen_ai.operation.name' => $operation,
                'gen_ai.provider.name' => self::text($info['provider'] ?? null),
                'gen_ai.request.model' => self::text($info['model'] ?? null),
                'gen_ai.tool.name' => self::text($info['tool_name'] ?? null),
                'gen_ai.conversation.id' => self::text($info['conversation_id'] ?? null)
                    ?? ($parent === null ? Context::conversationId() : null),
            ], static fn (?string $value): bool => $value !== null);

            $scope = ($info['scope'] ?? null) instanceof Scope ? $info['scope'] : null;
            $span = $client->startSpan(
                $subject === null ? $operation : "{$operation} {$subject}",
                ['kind' => $isTool ? SpanKind::INTERNAL : SpanKind::CLIENT] + ($parent ?? Context::parent($scope)),
            );

            $call = new self($client, $span, $capture);
            $call->attributes = $attributes;
            if ($capture) {
                $call->captureInput($info);
            }
            $call->register();

            return $call;
        } catch (\Throwable) {
            // nothing is logged: the message of a failure here could quote content
            return new self();
        }
    }

    public function capturesContent(): bool
    {
        return $this->captureContent;
    }

    /** Whether the call is still being recorded. */
    public function isRecording(): bool
    {
        return $this->span !== null;
    }

    /** @param int|null $inputTokens all input tokens, cached ones included */
    public function recordUsage(
        ?int $inputTokens = null,
        ?int $outputTokens = null,
        ?int $cacheReadInputTokens = null,
        ?int $cacheWriteInputTokens = null,
    ): void {
        if ($this->span === null) {
            return;
        }
        $values = [
            'gen_ai.usage.input_tokens' => $inputTokens,
            'gen_ai.usage.output_tokens' => $outputTokens,
            'gen_ai.usage.cache_read.input_tokens' => $cacheReadInputTokens,
            'gen_ai.usage.cache_write.input_tokens' => $cacheWriteInputTokens,
        ];
        foreach ($values as $key => $value) {
            if ($value !== null && $value >= 0) {
                $this->attributes[$key] = $value;
            }
        }
    }

    /**
     * @param array<array-key, mixed> $finishReasons
     * @param array<array-key, mixed>|null $outputMessages recorded only with capture_content
     * @param mixed $toolResult recorded only with capture_content
     */
    public function recordResponse(
        ?string $model = null,
        ?string $id = null,
        array $finishReasons = [],
        ?array $outputMessages = null,
        mixed $toolResult = null,
    ): void {
        if ($this->span === null) {
            return;
        }
        try {
            if (self::text($model) !== null) {
                $this->attributes['gen_ai.response.model'] = $model;
            }
            if (self::text($id) !== null) {
                $this->attributes['gen_ai.response.id'] = $id;
            }
            $reasons = array_values(array_filter($finishReasons, static fn (mixed $r): bool => is_string($r) && $r !== ''));
            if ($reasons !== []) {
                $this->attributes['gen_ai.response.finish_reasons'] = $reasons;
            }
            if ($this->captureContent && $outputMessages !== null && $outputMessages !== []) {
                $this->attributes['gen_ai.output.messages'] = Content::messages($outputMessages);
            }
            if ($this->captureContent && $toolResult !== null) {
                $this->attributes['gen_ai.tool.call.result'] = Content::value($toolResult);
            }
        } catch (\Throwable) {
        }
    }

    public function recordError(\Throwable $error): void
    {
        if ($this->span === null) {
            return;
        }
        try {
            $status = null;
            foreach (['status', 'response'] as $property) {
                if (isset($error->{$property})) {
                    $value = $error->{$property};
                    $status = $value instanceof \Psr\Http\Message\ResponseInterface ? $value->getStatusCode() : $value;
                }
            }
            if (method_exists($error, 'getStatusCode')) {
                $status = $error->getStatusCode();
            }
            $this->fail(
                self::shortName($error::class),
                is_int($status) ? $status : null,
                $error->getMessage(),
                (string) $error,
            );
        } catch (\Throwable) {
        }
    }

    /**
     * Marks the call failed. The message and stack trace are kept only with capture_content, since
     * provider errors can quote the prompt.
     *
     * @internal
     */
    public function fail(string $type, ?int $status = null, ?string $message = null, ?string $stacktrace = null): void
    {
        if ($this->span === null || $this->errorType !== null) {
            return;
        }
        $this->errorType = $type;
        if ($status !== null) {
            $this->attributes['http.response.status_code'] = $status;
        }
        if ($this->captureContent) {
            $this->errorMessage = $message === null ? null : Content::clamp($message);
            $this->errorStacktrace = $stacktrace === null ? null : Content::clamp($stacktrace);
        }
    }

    /**
     * Forgets an error: the client is about to try the same call again.
     *
     * @internal
     */
    public function retrying(): void
    {
        $this->errorType = $this->errorMessage = $this->errorStacktrace = null;
        unset($this->attributes['http.response.status_code']);
    }

    /** @internal */
    public function watch(Recorder $recorder): void
    {
        $this->recorder = \WeakReference::create($recorder);
    }

    /**
     * The provider's answer was last heard from at this time: the span ends then, however late
     * somebody notices that the caller has left it.
     *
     * @internal
     */
    public function lastDataAt(float $time): void
    {
        $this->lastDataAt = $time;
    }

    /** Ends the span. Later calls on the handle do nothing. */
    public function end(): void
    {
        $span = $this->span;
        if ($span === null) {
            return;
        }
        $this->span = null;
        unset(self::$open[spl_object_id($this)]);

        try {
            $span->setAttributes($this->attributes);
            if ($this->errorType === null) {
                $span->setStatus(SpanStatus::OK);
            } else {
                $span->setAttribute('error.type', $this->errorType);
                $span->addEvent('exception', array_filter([
                    'exception.type' => $this->errorType,
                    'exception.message' => $this->errorMessage,
                    'exception.stacktrace' => $this->errorStacktrace,
                ], static fn (?string $value): bool => $value !== null));
                $span->setStatus(SpanStatus::ERROR, $this->errorMessage ?? $this->errorType);
            }
            if ($this->lastDataAt !== null) {
                $span->finish(endTime: $this->lastDataAt);
            }
            $this->client?->finishSpan($span);
        } catch (\Throwable) {
        }
    }

    /**
     * Ends what is still open, with what it has received: all of it, or one SDK client's.
     *
     * @internal
     */
    public static function endOpen(?ClientInterface $client = null): void
    {
        foreach (self::$open as $reference) {
            $call = $reference->get();
            if ($call === null || ($client !== null && $call->client !== $client)) {
                continue;
            }
            try {
                // a stream the caller left but PHP has not freed: keep what it received
                $call->recorder?->get()?->finalise();
                $call->end();
            } catch (\Throwable) {
            }
        }
    }

    /** @internal ends what is still open when the process ends, and sends it */
    public static function endAll(): void
    {
        try {
            $hub = LogtideSdk::getCurrentHub();
            if ($hub instanceof \LogTide\State\Hub) {
                $hub->beginShutdown();
            }
            self::endOpen();
            $hub->flush();
        } catch (\Throwable) {
        }
    }

    /** @internal */
    public static function shortName(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    /** @param array<string, mixed> $info */
    private function captureInput(array $info): void
    {
        try {
            if (is_array($info['system_instructions'] ?? null) && $info['system_instructions'] !== []) {
                $this->attributes['gen_ai.system_instructions'] = Content::parts($info['system_instructions']);
            }
            if (is_array($info['input_messages'] ?? null) && $info['input_messages'] !== []) {
                $this->attributes['gen_ai.input.messages'] = Content::messages($info['input_messages']);
            }
            if (isset($info['tool_arguments'])) {
                $this->attributes['gen_ai.tool.call.arguments'] = Content::value($info['tool_arguments']);
            }
        } catch (\Throwable) {
        }
    }

    /** A call nobody ends must not pile up: past the cap the oldest is dropped, unexported. */
    private function register(): void
    {
        if (count(self::$open) >= self::MAX_OPEN) {
            $oldest = array_key_first(self::$open);
            $call = self::$open[$oldest]->get();
            unset(self::$open[$oldest]);
            if ($call !== null) {
                $call->span = null;
            }
        }
        self::$open[spl_object_id($this)] = \WeakReference::create($this);

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function(self::endAll(...));
        }
    }

    public function __destruct()
    {
        // a handle dropped without end() is not exported, only forgotten
        unset(self::$open[spl_object_id($this)]);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
