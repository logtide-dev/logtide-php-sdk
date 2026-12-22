<?php

declare(strict_types=1);

namespace LogTide;

use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\BreadcrumbType;
use LogTide\Enum\LogLevel;
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;
use LogTide\Integration\IntegrationRegistry;
use LogTide\Serializer\ErrorSerializer;
use LogTide\State\Scope;
use LogTide\Tracing\Sampler;
use LogTide\Tracing\Span;
use LogTide\Tracing\TraceId;
use LogTide\Transport\BatchTransport;
use LogTide\Transport\TransportInterface;

final class Client implements ClientInterface
{
    private readonly TransportInterface $transport;
    private readonly IntegrationRegistry $integrationRegistry;
    private bool $closed = false;

    public function __construct(
        private readonly Options $options,
        TransportInterface $transport,
    ) {
        $this->transport = $transport;
        $this->integrationRegistry = IntegrationRegistry::getInstance();
        $this->integrationRegistry->setupIntegrations($options);
    }

    public function captureEvent(Event $event, ?Scope $scope = null, ?EventHint $hint = null): ?string
    {
        if ($this->closed) {
            return null;
        }

        $event = $this->prepareEvent($event, $scope, $hint);
        if ($event === null) {
            return null;
        }

        $this->transport->sendLogs([$event]);
        return $event->getId();
    }

    public function captureException(\Throwable $exception, ?Scope $scope = null): ?string
    {
        foreach ($this->options->getIgnoreExceptions() as $pattern) {
            if ($exception instanceof $pattern) {
                return null;
            }
            if (str_starts_with($pattern, '/') && @preg_match($pattern, get_class($exception))) {
                return null;
            }
        }

        $event = Event::createError($exception);
        $event->setException(ErrorSerializer::serialize($exception));

        $scope?->addBreadcrumb(new Breadcrumb(
            BreadcrumbType::ERROR,
            $exception->getMessage(),
            category: get_class($exception),
            level: LogLevel::ERROR,
        ));

        return $this->captureEvent($event, $scope, EventHint::fromException($exception));
    }

    public function captureLog(
        LogLevel $level,
        string $message,
        array $metadata = [],
        ?Scope $scope = null,
        ?string $service = null,
    ): ?string {
        $event = Event::createLog($level, $message, $service);
        $event->setMetadata($metadata);
        return $this->captureEvent($event, $scope);
    }

    /**
     * Options: kind, trace_id, parent_span_id, service, links, attributes,
     * start_time (unix seconds), sampled and trace_state. When `sampled` is
     * absent the span is treated as the root of a trace and `traces_sample_rate`
     * is applied to its trace id; children pass the decision of their parent.
     */
    public function startSpan(string $operation, array $options = []): Span
    {
        $traceId = $options['trace_id'] ?? (string) TraceId::generate();

        if (isset($options['sampled'])) {
            $sampled = (bool) $options['sampled'];
            $traceState = $options['trace_state'] ?? null;
        } else {
            $rate = $this->options->getTracesSampleRate();
            $sampled = Sampler::shouldSample($traceId, $rate);
            $traceState = $sampled ? Sampler::traceState($rate) : null;
        }

        $links = [];
        foreach ($options['links'] ?? [] as $link) {
            if (is_array($link) && isset($link['traceId'], $link['spanId'])) {
                $links[] = $link;
            }
        }

        return new Span(
            operation: $operation,
            kind: $options['kind'] ?? SpanKind::INTERNAL,
            parentSpanId: $options['parent_span_id'] ?? null,
            traceId: $traceId,
            serviceName: $options['service'] ?? null,
            links: $links,
            sampled: $sampled,
            traceState: $traceState,
            startTime: $options['start_time'] ?? null,
            attributes: $options['attributes'] ?? [],
        );
    }

    public function finishSpan(Span $span): void
    {
        if (!$span->isFinished()) {
            $span->finish();
        }

        // the sampling decision was made once, when the trace started
        if ($span->isBridged() || !$span->isSampled() || !$span->claimExport()) {
            return;
        }

        try {
            $this->transport->sendSpans([$span]);
        } catch (\Throwable $e) {
            if ($this->options->isDebug()) {
                error_log('[LogTide] could not hand span to transport: ' . $e->getMessage());
            }
        }
    }
    public function flush(): void
    {
        $this->transport->flush();
    }

    /**
     * Sends buffered data when `flush_interval` has passed since the last attempt. Cheap: it
     * returns at once when nothing is due. For workers to call between units of work.
     */
    public function flushIfDue(): void
    {
        if ($this->transport instanceof BatchTransport) {
            $this->transport->flushIfDue();
        }
    }

    /**
     * What was delivered and what was lost, when the SDK's own transport is in use: see
     * BatchTransport::getMetrics(). Empty with another transport.
     *
     * @return array<string, int|float|string>
     */
    public function getMetrics(): array
    {
        return $this->transport instanceof BatchTransport ? $this->transport->getMetrics() : [];
    }

    /** @internal the process is ending */
    public function beginShutdown(): void
    {
        if ($this->transport instanceof BatchTransport) {
            $this->transport->beginShutdown();
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        // AI calls still being answered are exported with what they have received
        if (class_exists(Ai\AiCall::class, false)) {
            Ai\AiCall::endOpen($this);
        }
        $this->closed = true;
        $this->transport->close();
    }

    public function getOptions(): Options
    {
        return $this->options;
    }

    private function prepareEvent(Event $event, ?Scope $scope, ?EventHint $hint): ?Event
    {
        $service = $event->getService();
        if ($service === '' || $service === 'unknown') {
            $event->setService($this->options->getService());
        }

        if ($this->options->getEnvironment() !== null) {
            $event->setEnvironment($this->options->getEnvironment());
        }
        if ($this->options->getRelease() !== null) {
            $event->setRelease($this->options->getRelease());
        }

        $globalMeta = $this->options->getGlobalMetadata();
        if (!empty($globalMeta)) {
            $event->setMetadata(array_merge($globalMeta, $event->getMetadata()));
        }

        $globalTags = $this->options->getTags();
        if (!empty($globalTags)) {
            $event->setTags(array_merge($globalTags, $event->getTags()));
        }

        if ($this->options->shouldAttachStacktrace() && $event->getException() === null && $event->getStacktrace() === null) {
            $event->setStacktrace(ErrorSerializer::parseStacktrace(new \Exception()));
        }

        if ($scope !== null) {
            $event = $scope->applyToEvent($event);
            if ($event === null) {
                return null;
            }
        }

        $this->nameTheHost($event);

        $beforeSend = $this->options->getBeforeSend();
        if ($beforeSend !== null) {
            $event = $beforeSend($event, $hint);
            if ($event === null) {
                return null;
            }
        }

        // Per-entry sampling, applied after before_send (spec 005 §5)
        if (!$this->shouldSampleLog()) {
            return null;
        }

        return $event;
    }

    private function nameTheHost(Event $event): void
    {
        $hostname = $this->options->getHostname();
        $event->setHostname($hostname);
        // the older spelling in the metadata says the same
        if ($this->options->hasHostnameOption()) {
            $metadata = $event->getMetadata();
            unset($metadata['server_name']);
            $event->setMetadata($metadata + ($hostname === null ? [] : ['server_name' => $hostname]));
        }
    }

    private function shouldSampleLog(): bool
    {
        $rate = $this->options->getSampleRate();
        if ($rate >= 1.0) {
            return true;
        }
        if ($rate <= 0.0) {
            return false;
        }
        return (mt_rand() / mt_getrandmax()) < $rate;
    }
}
