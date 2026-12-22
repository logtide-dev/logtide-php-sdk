<?php

declare(strict_types=1);

namespace LogTide\State;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\ClientInterface;
use LogTide\Enum\LogLevel;
use LogTide\Event;
use LogTide\EventHint;
use LogTide\OpenTelemetry\Bridge;
use LogTide\Tracing\Span;

final class Hub implements HubInterface
{
    /** @var array<array{client: ?ClientInterface, scope: Scope}> */
    private array $stack = [];

    private ?string $lastEventId = null;

    /** @var \WeakMap<Span, ?Span> the span that was active when each span started */
    private \WeakMap $previousSpans;

    public function __construct(?ClientInterface $client = null, ?Scope $scope = null)
    {
        $this->previousSpans = new \WeakMap();
        $this->stack[] = [
            'client' => $client,
            'scope' => $scope ?? new Scope(),
        ];
    }

    public function bindClient(ClientInterface $client): void
    {
        $this->stack[array_key_last($this->stack)]['client'] = $client;
    }

    public function getClient(): ?ClientInterface
    {
        return $this->stack[array_key_last($this->stack)]['client'] ?? null;
    }

    public function getScope(): Scope
    {
        return $this->stack[array_key_last($this->stack)]['scope'];
    }

    public function pushScope(): Scope
    {
        $currentScope = $this->getScope();
        $newScope = $currentScope->clone();

        $this->stack[] = [
            'client' => $this->getClient(),
            'scope' => $newScope,
        ];

        return $newScope;
    }

    public function popScope(): void
    {
        if (count($this->stack) <= 1) {
            return;
        }
        array_pop($this->stack);
    }

    public function withScope(callable $callback): mixed
    {
        $scope = $this->pushScope();
        try {
            return $callback($scope);
        } finally {
            $this->popScope();
        }
    }

    public function configureScope(callable $callback): void
    {
        $callback($this->getScope());
    }

    public function captureEvent(Event $event, ?EventHint $hint = null): ?string
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }

        $eventId = $client->captureEvent($event, $this->getScope(), $hint);
        $this->lastEventId = $eventId;
        return $eventId;
    }

    public function captureException(\Throwable $exception): ?string
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }

        $eventId = $client->captureException($exception, $this->getScope());
        $this->lastEventId = $eventId;
        return $eventId;
    }

    public function captureLog(
        LogLevel $level,
        string $message,
        array $metadata = [],
        ?string $service = null,
    ): ?string {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }

        $eventId = $client->captureLog($level, $message, $metadata, $this->getScope(), $service);
        $this->lastEventId = $eventId;
        return $eventId;
    }

    public function addBreadcrumb(Breadcrumb $breadcrumb): void
    {
        $client = $this->getClient();
        if ($client === null) {
            return;
        }

        $beforeBreadcrumb = $client->getOptions()->getBeforeBreadcrumb();
        if ($beforeBreadcrumb !== null) {
            $breadcrumb = $beforeBreadcrumb($breadcrumb);
            if ($breadcrumb === null) {
                return;
            }
        }

        $this->getScope()->addBreadcrumb($breadcrumb);
    }

    /**
     * Starts a span and makes it the active one. Parent, trace and sampling
     * decision come from the active span, else from an inbound traceparent on
     * the scope's propagation context, else the span is a new root.
     */
    public function startSpan(string $operation, array $options = []): ?Span
    {
        $client = $this->getClient();
        if ($client === null) {
            return null;
        }

        try {
            $scope = $this->getScope();
            $previous = $scope->getSpan();
            $options = $this->inheritSpanOptions($options, $scope, $previous);

            $span = Bridge::isEnabled() ? Bridge::startSpan($client, $operation, $options, $scope) : null;
            $span ??= $client->startSpan($operation, $options);

            $this->previousSpans[$span] = $previous;
            $scope->setSpan($span);

            return $span;
        } catch (\Throwable $e) {
            // tracing must never break the host application
            return null;
        }
    }

    /** Finishes the span, exports it when sampled and makes the previously active span current again. */
    public function finishSpan(Span $span): void
    {
        $client = $this->getClient();
        if ($client === null) {
            return;
        }

        try {
            $client->finishSpan($span);
        } catch (\Throwable $e) {
            // tracing must never break the host application
        }

        $scope = $this->getScope();
        if ($scope->getSpan() !== $span) {
            return;
        }

        $previous = $this->previousSpans[$span] ?? null;
        while ($previous !== null && $previous->isFinished()) {
            $previous = $this->previousSpans[$previous] ?? null;
        }
        $scope->setSpan($previous);
    }

    /**
     * Ends the spans that were started but never finished (a request cut short, a fatal error) so
     * they are exported instead of lost. Meant for the end of the process.
     */
    public function finishOpenSpans(): void
    {
        $client = $this->getClient();
        if ($client === null) {
            return;
        }

        foreach ($this->previousSpans as $span => $_) {
            if (!$span->isFinished()) {
                try {
                    $client->finishSpan($span);
                } catch (\Throwable $e) {
                    // tracing must never break the host application
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function inheritSpanOptions(array $options, Scope $scope, ?Span $parent): array
    {
        if ($parent !== null && !$parent->isFinished()) {
            $sameTrace = !isset($options['trace_id']) || $options['trace_id'] === $parent->getTraceId();
            $options['trace_id'] = $parent->getTraceId();
            if ($sameTrace) {
                $options['parent_span_id'] = $options['parent_span_id'] ?? $parent->getSpanId();
                if (!isset($options['sampled'])) {
                    $options['sampled'] = $parent->isSampled();
                    $options['trace_state'] = $options['trace_state'] ?? $parent->getTraceState();
                }
            }

            return $options;
        }

        $context = $scope->getPropagationContext();
        $options['trace_id'] = $options['trace_id'] ?? $context->getTraceId();

        if ($context->isRemote() && $options['trace_id'] === $context->getTraceId()) {
            $options['parent_span_id'] = $options['parent_span_id'] ?? $context->getParentSpanId();
            if (!isset($options['sampled'])) {
                $options['sampled'] = $context->isSampled();
                $options['trace_state'] = $options['trace_state'] ?? $context->getTraceState();
            }
        }

        return $options;
    }
    /** Flushes what is due by `flush_interval`; for long running workers. Not part of HubInterface. */
    public function flushIfDue(): void
    {
        try {
            $client = $this->getClient();
            if ($client instanceof \LogTide\Client) {
                $client->flushIfDue();
            }
        } catch (\Throwable) {
            // telemetry must never break the host application
        }
    }

    /** @internal the process is ending; not part of HubInterface */
    public function beginShutdown(): void
    {
        try {
            $client = $this->getClient();
            if ($client instanceof \LogTide\Client) {
                $client->beginShutdown();
            }
        } catch (\Throwable) {
            // telemetry must never break the host application
        }
    }

    public function flush(): void
    {
        $client = $this->getClient();
        $client?->flush();
    }

    public function getLastEventId(): ?string
    {
        return $this->lastEventId;
    }
}
