<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Event;
use LogTide\Options;
use LogTide\Tracing\Span;
use LogTide\Util\CircuitBreaker;

final class BatchTransport implements TransportInterface
{
    /** @var Event[] */
    private array $logBuffer = [];

    /** @var Span[] */
    private array $spanBuffer = [];

    private readonly CircuitBreaker $circuitBreaker;
    private readonly int $batchSize;
    private readonly int $maxBufferSize;
    private readonly int $maxRetries;
    private readonly int $retryDelayMs;
    private readonly bool $debug;
    private readonly int $flushIntervalNs;
    private int $lastFlushAttempt;

    private int $logsSent = 0;
    private int $logsDropped = 0;
    private int $errors = 0;
    private int $retries = 0;

    public function __construct(
        private readonly TransportInterface $logTransport,
        private readonly TransportInterface $spanTransport,
        Options $options,
    ) {
        $this->batchSize = $options->getBatchSize();
        $this->maxBufferSize = $options->getMaxBufferSize();
        $this->maxRetries = $options->getMaxRetries();
        $this->retryDelayMs = $options->getRetryDelayMs();
        $this->debug = $options->isDebug();
        $this->flushIntervalNs = max(0, $options->getFlushInterval()) * 1_000_000;
        $this->lastFlushAttempt = hrtime(true);

        $this->circuitBreaker = new CircuitBreaker(
            $options->getCircuitBreakerThreshold(),
            $options->getCircuitBreakerResetMs(),
        );
    }

    public function sendLogs(array $events): void
    {
        foreach ($events as $event) {
            if (count($this->logBuffer) >= $this->maxBufferSize) {
                $this->logsDropped++;
                $this->debugLog("Buffer full, dropping log");
                continue;
            }
            $this->logBuffer[] = $event;
        }

        if (count($this->logBuffer) >= $this->batchSize) {
            $this->flushLogs();
        } else {
            $this->flushIfDue();
        }
    }

    public function sendSpans(array $spans): void
    {
        foreach ($spans as $span) {
            if (count($this->spanBuffer) >= $this->maxBufferSize) {
                break;
            }
            $this->spanBuffer[] = $span;
        }

        if (count($this->spanBuffer) >= $this->batchSize) {
            $this->flushSpans();
        } else {
            $this->flushIfDue();
        }
    }

    public function flush(): void
    {
        $this->lastFlushAttempt = hrtime(true);
        $this->flushLogs();
        $this->flushSpans();
    }

    /**
     * Sends what is buffered when `flush_interval` has passed since the last attempt. There is no
     * background timer: this runs when something is added and wherever a long running process
     * calls it between units of work. It makes a single attempt, so a server that is down costs
     * one failed request per interval, not the retry backoff on every job. Does nothing when the
     * interval is 0 or less, the buffers are empty, or the interval has not passed.
     */
    public function flushIfDue(): void
    {
        if ($this->flushIntervalNs <= 0 || ($this->logBuffer === [] && $this->spanBuffer === [])) {
            return;
        }

        $now = hrtime(true);
        if ($now - $this->lastFlushAttempt < $this->flushIntervalNs) {
            return;
        }
        $this->lastFlushAttempt = $now;

        $this->flushLogs(false);
        $this->flushSpans(false);
    }

    public function close(): void
    {
        $this->flush();
    }

    public function getMetrics(): array
    {
        return [
            'logs_sent' => $this->logsSent,
            'logs_dropped' => $this->logsDropped,
            'errors' => $this->errors,
            'retries' => $this->retries,
            'buffer_size' => count($this->logBuffer),
            'circuit_breaker_state' => $this->circuitBreaker->getState()->value,
        ];
    }

    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->circuitBreaker;
    }

    private function flushLogs(bool $retry = true): void
    {
        if (empty($this->logBuffer)) {
            return;
        }

        if (!$this->circuitBreaker->canAttempt()) {
            $this->debugLog("Circuit breaker OPEN, skipping log flush");
            return;
        }

        $logs = $this->logBuffer;
        $this->logBuffer = [];

        if ($this->sendWithRetry(fn() => $this->logTransport->sendLogs($logs), $retry)) {
            $this->logsSent += count($logs);
        } else {
            $this->reBuffer($logs);
        }
    }

    private function flushSpans(bool $retry = true): void
    {
        if (empty($this->spanBuffer)) {
            return;
        }

        if (!$this->circuitBreaker->canAttempt()) {
            $this->debugLog("Circuit breaker OPEN, skipping span flush");
            return;
        }

        $spans = $this->spanBuffer;
        $this->spanBuffer = [];

        if (!$this->sendWithRetry(fn() => $this->spanTransport->sendSpans($spans), $retry) && !$retry) {
            // a timed attempt that failed keeps its spans for the next one
            $this->spanBuffer = array_slice(array_merge($spans, $this->spanBuffer), 0, $this->maxBufferSize);
        }
    }

    private function sendWithRetry(callable $send, bool $retry = true): bool
    {
        $maxRetries = $retry ? $this->maxRetries : 0;
        for ($attempt = 0; $attempt <= $maxRetries; $attempt++) {
            try {
                $send();
                $this->circuitBreaker->recordSuccess();
                return true;
            } catch (\Throwable $e) {
                $this->errors++;

                if ($attempt < $maxRetries) {
                    $this->retries++;
                    $delay = $this->retryDelayMs * (2 ** $attempt);
                    $this->debugLog("Retry " . ($attempt + 1) . "/{$this->maxRetries} after {$delay}ms: {$e->getMessage()}");
                    usleep($delay * 1000);
                }
            }
        }

        $this->circuitBreaker->recordFailure();
        return false;
    }

    /** @param Event[] $logs */
    private function reBuffer(array $logs): void
    {
        if (count($this->logBuffer) + count($logs) <= $this->maxBufferSize) {
            $this->logBuffer = array_merge($logs, $this->logBuffer);
        } else {
            $this->logsDropped += count($logs);
            $this->debugLog("Failed to re-buffer logs, buffer full");
        }
    }

    private function debugLog(string $message): void
    {
        if ($this->debug) {
            error_log("[LogTide] {$message}");
        }
    }
}
