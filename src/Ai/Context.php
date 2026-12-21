<?php

declare(strict_types=1);

namespace LogTide\Ai;

use LogTide\LogtideSdk;
use LogTide\State\Scope;

/**
 * The conversation id of the code that is running, and where a new call belongs in a trace.
 *
 * Fibers and Swoole coroutines share the process, so each keeps its own conversation id.
 *
 * @internal
 */
final class Context
{
    private const KEY = 'logtide.ai.conversation';

    private static ?string $main = null;

    /** @var \WeakMap<object, string>|null */
    private static ?\WeakMap $fibers = null;

    private function __construct()
    {
    }

    public static function withConversation(string $id, callable $callback): mixed
    {
        $coroutine = self::coroutine();
        if ($coroutine !== null) {
            $store = self::coroutineStore($coroutine);
            $previous = $store[self::KEY] ?? null;
            $store[self::KEY] = $id;
            try {
                return $callback();
            } finally {
                $store[self::KEY] = $previous;
            }
        }

        $fiber = \Fiber::getCurrent();
        if ($fiber !== null) {
            $fibers = self::fibers();
            $previous = $fibers[$fiber] ?? null;
            $fibers[$fiber] = $id;
            try {
                return $callback();
            } finally {
                if ($previous === null) {
                    unset($fibers[$fiber]);
                } else {
                    $fibers[$fiber] = $previous;
                }
            }
        }

        $previous = self::$main;
        self::$main = $id;
        try {
            return $callback();
        } finally {
            self::$main = $previous;
        }
    }

    public static function conversationId(): ?string
    {
        $coroutine = self::coroutine();
        if ($coroutine !== null) {
            // a child coroutine works for the same request as its parent
            while ($coroutine > 0) {
                $id = self::coroutineStore($coroutine)[self::KEY] ?? null;
                if (is_string($id)) {
                    return $id;
                }
                $coroutine = (int) call_user_func(['Swoole\\Coroutine', 'getPcid'], $coroutine);
            }

            return self::$main;
        }

        $fiber = \Fiber::getCurrent();

        return ($fiber !== null ? (self::$fibers[$fiber] ?? null) : null) ?? self::$main;
    }

    /**
     * Span options for a child of: the given scope's span, the active OpenTelemetry span, the
     * current scope's span. Empty means a new trace.
     *
     * @return array{trace_id?: string, parent_span_id?: string, sampled?: bool, trace_state?: string|null}
     */
    public static function parent(?Scope $scope = null): array
    {
        if ($scope !== null && ($parent = self::fromScope($scope)) !== []) {
            return $parent;
        }

        $external = self::external();
        if ($external !== []) {
            return $external;
        }

        return self::fromScope(LogtideSdk::getCurrentHub()->getScope());
    }

    /**
     * The active OpenTelemetry span. anthropic-ai/sdk makes its own call span current while the
     * request leaves; that one is passed over, its backend may not be LogTide.
     *
     * @return array{trace_id?: string, parent_span_id?: string, sampled?: bool}
     */
    private static function external(): array
    {
        if (!class_exists(\OpenTelemetry\API\Trace\Span::class)) {
            return [];
        }
        try {
            // silenced: OpenTelemetry warns when asked from a fiber it was not attached to
            $span = @\OpenTelemetry\API\Trace\Span::getCurrent();
            $context = $span instanceof \OpenTelemetry\SDK\Trace\ReadableSpanInterface
                && str_starts_with($span->getInstrumentationScope()->getName(), 'com.anthropic.')
                    ? $span->getParentContext()
                    : $span->getContext();
        } catch (\Throwable) {
            return [];
        }

        return $context->isValid()
            ? [
                'trace_id' => $context->getTraceId(),
                'parent_span_id' => $context->getSpanId(),
                'sampled' => $context->isSampled(),
            ]
            : [];
    }

    /** @return array{trace_id?: string, parent_span_id?: string, sampled?: bool, trace_state?: string|null} */
    private static function fromScope(Scope $scope): array
    {
        $span = $scope->getSpan();
        if ($span !== null && !$span->isFinished()) {
            return [
                'trace_id' => $span->getTraceId(),
                'parent_span_id' => $span->getSpanId(),
                'sampled' => $span->isSampled(),
                'trace_state' => $span->getTraceState(),
            ];
        }

        // only an inbound traceparent: the scope's own ids are never exported, nor reused between calls
        $context = $scope->getPropagationContext();
        if ($context->isRemote()) {
            return [
                'trace_id' => $context->getTraceId(),
                'parent_span_id' => (string) $context->getParentSpanId(),
                'sampled' => $context->isSampled(),
                'trace_state' => $context->getTraceState(),
            ];
        }

        return [];
    }

    /** @return \WeakMap<object, string> */
    private static function fibers(): \WeakMap
    {
        /** @var \WeakMap<object, string> $map */
        $map = self::$fibers ?? new \WeakMap();

        return self::$fibers = $map;
    }

    private static function coroutine(): ?int
    {
        if (!class_exists('Swoole\\Coroutine', false)) {
            return null;
        }
        $id = (int) call_user_func(['Swoole\\Coroutine', 'getCid']);

        return $id > 0 ? $id : null;
    }

    /** @return \ArrayAccess<string, mixed> */
    private static function coroutineStore(int $coroutine): \ArrayAccess
    {
        return call_user_func(['Swoole\\Coroutine', 'getContext'], $coroutine);
    }
}
