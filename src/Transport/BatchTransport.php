<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Event;
use LogTide\Exception\HttpStatusException;
use LogTide\HttpClient\TimeLimitInterface;
use LogTide\Options;
use LogTide\Tracing\Span;
use LogTide\Util\CircuitBreaker;

/**
 * Buffers logs and spans and sends them in batches.
 *
 * PHP has no background thread: sending happens when something is captured, when flushIfDue() is
 * called, and on flush() or close(). A capture makes no pause between attempts, ever: after a
 * failure the batch waits for a later call. Only an explicit flush on the command line waits and
 * tries again, up to flush_timeout.
 */
final class BatchTransport implements TransportInterface
{
    private const MAX_ENTRIES = 1000;

    private const MAX_SPLITS = 64;

    /** After this many batches in a row refused in full, the next ones are no longer split. */
    private const REFUSED_BATCHES = 2;

    private const MAX_PAUSE = 10.0;

    private const MAX_RETRY_AFTER = 300.0;

    /** Seconds after which a capture starts no further request. */
    private const CAPTURE_BUDGET = 1.0;

    /** Seconds that logs and spans together may take at the end of a web request. */
    private const SHUTDOWN_BUDGET = 5.0;

    private readonly DeliveryQueue $logs;

    private readonly DeliveryQueue $spans;

    private readonly int $batchSize;
    private readonly int $maxBatchBytes;
    private readonly int $maxRetries;
    private readonly int $retryDelayMs;
    private readonly float $flushTimeout;
    private readonly float $flushInterval;
    private readonly bool $debug;
    private readonly \Closure $clock;
    private readonly \Closure $sleep;
    private readonly \Closure $processId;
    private readonly bool $web;
    private ?float $shutdownAt = null;

    private float $lastTimedFlush;
    private int $pid;
    private bool $closed = false;
    private bool $warnedOfAuth = false;
    private int $errors = 0;
    private int $retries = 0;

    /** @var list<float> the last request times, in milliseconds */
    private array $latencies = [];

    /**
     * @param \Closure(): float|null $clock seconds, for tests
     * @param \Closure(float): void|null $sleep for tests
     * @param \Closure(): int|null $processId for tests
     * @param bool|null $web whether this serves a web request, for tests
     */
    public function __construct(
        private readonly TransportInterface $logTransport,
        private readonly TransportInterface $spanTransport,
        Options $options,
        ?\Closure $clock = null,
        ?\Closure $sleep = null,
        ?\Closure $processId = null,
        ?bool $web = null,
    ) {
        $this->web = $web ?? (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg');
        $this->batchSize = max(1, min(self::MAX_ENTRIES, $options->getBatchSize()));
        $this->maxBatchBytes = $options->getMaxBatchBytes();
        $this->maxRetries = $options->getMaxRetries();
        $this->retryDelayMs = $options->getRetryDelayMs();
        $this->flushTimeout = $options->getFlushTimeout() / 1000;
        $this->flushInterval = max(0, $options->getFlushInterval()) / 1000;
        $this->debug = $options->isDebug();
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
        $this->processId = $processId ?? static fn (): int => (int) getmypid();
        $this->pid = ($this->processId)();
        $this->lastTimedFlush = ($this->clock)();

        $queue = fn (): DeliveryQueue => new DeliveryQueue(
            new CircuitBreaker(
                $options->getCircuitBreakerThreshold(),
                $options->getCircuitBreakerResetMs(),
                $this->clock,
            ),
            $options->getMaxBufferSize(),
            $options->getMaxBufferBytes(),
        );
        $this->logs = $queue();
        $this->spans = $queue();
    }

    public function sendLogs(array $events): void
    {
        $this->checkProcess();
        foreach ($events as $event) {
            $json = $this->closed ? null : $event->freeze();
            if ($json === null) {
                $this->logs->dropped++;
                continue;
            }
            $this->logs->push($event, strlen($json));
        }
        $this->sendWhatIsDue();
    }

    public function sendSpans(array $spans): void
    {
        $this->checkProcess();
        foreach ($spans as $span) {
            $size = $this->closed ? null : OtlpHttpTransport::sizeOf($span);
            if ($size === null) {
                $this->spans->dropped++;
                continue;
            }
            $this->spans->push($span, $size);
        }
        $this->sendWhatIsDue();
    }

    /**
     * Sends what is buffered, trying at least once even during a pause or with the breaker open.
     * On the command line it waits between attempts and tries again for up to `flush_timeout`; in
     * a web request it never waits.
     *
     * @param int|null $timeoutMs overrides `flush_timeout`
     */
    public function flush(?int $timeoutMs = null): void
    {
        $this->checkProcess();
        if ($this->closed) {
            return;
        }
        $this->lastTimedFlush = ($this->clock)();
        $deadline = ($this->clock)() + ($timeoutMs === null ? $this->flushTimeout : $timeoutMs / 1000);
        foreach ([$this->logs, $this->spans] as $queue) {
            $queue->draining = true;
            $this->drain($queue, $deadline, true, !$this->web, true);
        }
    }

    /**
     * Sends what is due: everything once `flush_interval` has passed, and what is left of a
     * backlog. There is no background timer: this runs when something is added and wherever a long
     * running process calls it between units of work. It never waits.
     */
    public function flushIfDue(): void
    {
        $this->checkProcess();
        if (!$this->closed) {
            $this->sendWhatIsDue();
        }
    }

    /**
     * The process is ending. In a web request, everything sent from now on shares one time limit,
     * so a server that does not answer holds the response once.
     *
     * @internal
     */
    public function beginShutdown(): void
    {
        if ($this->web) {
            $this->shutdownAt ??= ($this->clock)() + self::SHUTDOWN_BUDGET;
        }
    }

    public function close(): void
    {
        $this->checkProcess();
        if ($this->closed) {
            return;
        }
        $this->flush();
        $this->closed = true;
        foreach ([$this->logs, $this->spans] as $queue) {
            $queue->dropped += $queue->count();
            $queue->clear();
        }
    }

    public function getMetrics(): array
    {
        return [
            'logs_sent' => $this->logs->sent,
            'logs_dropped' => $this->logs->dropped,
            'spans_sent' => $this->spans->sent,
            'spans_dropped' => $this->spans->dropped,
            'errors' => $this->errors,
            'retries' => $this->retries,
            'buffer_size' => $this->logs->count(),
            'span_buffer_size' => $this->spans->count(),
            'circuit_breaker_state' => $this->logs->breaker->getState()->value,
            'circuit_breaker_trips' => $this->logs->breaker->getTrips() + $this->spans->breaker->getTrips(),
            'avg_latency_ms' => $this->latencies === [] ? 0.0 : array_sum($this->latencies) / count($this->latencies),
        ];
    }

    /** The breaker of the logs; spans have their own. */
    public function getCircuitBreaker(): CircuitBreaker
    {
        return $this->logs->breaker;
    }

    /** A forked child leaves what its parent buffered to the parent. */
    private function checkProcess(): void
    {
        $pid = ($this->processId)();
        if ($pid === $this->pid) {
            return;
        }
        $this->pid = $pid;
        foreach ([$this->logs, $this->spans] as $queue) {
            $queue->clear();
            $queue->sending = false;
        }
    }

    private function sendWhatIsDue(): void
    {
        $now = ($this->clock)();
        if ($this->flushInterval > 0 && $now - $this->lastTimedFlush >= $this->flushInterval) {
            $this->lastTimedFlush = $now;
            $this->logs->draining = $this->logs->count() > 0;
            $this->spans->draining = $this->spans->count() > 0;
        }
        foreach ([$this->logs, $this->spans] as $queue) {
            $this->drain($queue, $now + self::CAPTURE_BUDGET, false, false);
        }
    }

    /** @param bool $bounded whether a request may not outlast the deadline */
    private function drain(
        DeliveryQueue $queue,
        float $deadline,
        bool $force,
        bool $mayPause,
        bool $bounded = false,
    ): void {
        // one request at a time: a capture made while one is under way only buffers
        if ($queue->sending) {
            return;
        }
        if ($this->shutdownAt !== null) {
            $deadline = min($deadline, $this->shutdownAt);
            $bounded = true;
            if ($deadline - ($this->clock)() <= 0) {
                return;
            }
        }
        $queue->sending = true;
        try {
            while (
                $queue->count() > 0
                && ($queue->draining || $queue->hasBatch() || $queue->count() >= $this->batchSize)
            ) {
                if (!$force && (($this->clock)() < $queue->nextAttemptAt || !$queue->breaker->canAttempt())) {
                    break;
                }
                $delivered = $this->attempt($queue, $bounded ? max(0.001, $deadline - ($this->clock)()) : null);
                $force = false;
                if (!$delivered) {
                    if (!$mayPause || $queue->breaker->getState() === \LogTide\Enum\CircuitState::OPEN) {
                        break;
                    }
                    $wait = max(0.0, $queue->nextAttemptAt - ($this->clock)());
                    if (($this->clock)() + $wait >= $deadline) {
                        break;
                    }
                    ($this->sleep)($wait);
                    $force = true;
                    continue;
                }
                if (($this->clock)() >= $deadline) {
                    break;
                }
            }
        } finally {
            $queue->sending = false;
            if ($queue->count() === 0) {
                $queue->draining = false;
            }
        }
    }

    /** Sends one batch. False when it has to be tried again later. */
    private function attempt(DeliveryQueue $queue, ?float $timeLimit): bool
    {
        $transport = $queue === $this->logs ? $this->logTransport : $this->spanTransport;
        if ($transport instanceof TimeLimitInterface) {
            $transport->limitTo($timeLimit);
        }
        // an attempt forced while the breaker is open counts neither as a retry nor for the breaker
        $forced = !$queue->breaker->canAttempt();
        $batch = $queue->take(self::MAX_ENTRIES, $this->maxBatchBytes);
        $entries = array_column($batch['entries'], 0);
        $count = count($entries);
        $start = ($this->clock)();
        $status = null;
        $retryAfter = null;
        try {
            if ($queue === $this->logs) {
                /** @var Event[] $entries */
                $this->logTransport->sendLogs($entries);
            } else {
                /** @var Span[] $entries */
                $this->spanTransport->sendSpans($entries);
            }
            $this->measure($start);
            $queue->breaker->recordSuccess();
            $queue->failures = 0;
            $queue->nextAttemptAt = 0.0;
            $queue->sent += $count;
            $queue->accepted($batch['splits']);

            return true;
        } catch (HttpStatusException $e) {
            $status = $e->statusCode;
            $retryAfter = $e->retryAfter;
        } catch (\Throwable $e) {
            $this->debugLog("Send failed: {$e->getMessage()}");
        }
        $this->measure($start);
        $this->errors++;

        if ($status === 400 || $status === 413) {
            // the server answered: send smaller pieces, to lose only what it refuses
            $queue->breaker->recordSuccess();
            $queue->failures = 0;
            $refusesAll = $queue->refusedInRow >= self::REFUSED_BATCHES;
            if ($refusesAll || $count === 1 || $batch['splits']->count >= self::MAX_SPLITS) {
                $queue->dropped += $count;
                if (!$refusesAll) {
                    $this->debugLog("HTTP {$status}, dropping {$count} entries");
                    $queue->settle($batch['splits']);
                    if ($queue->refusedInRow === self::REFUSED_BATCHES) {
                        $this->debugLog('The server refuses everything: dropping whole batches until one is accepted');
                    }
                }
            } else {
                $batch['splits']->count++;
                $batch['splits']->open++;
                $half = intdiv($count + 1, 2);
                $queue->putBack(
                    ['entries' => array_slice($batch['entries'], 0, $half)] + $batch,
                    ['entries' => array_slice($batch['entries'], $half)] + $batch,
                );
            }

            return true;
        }

        if ($status !== null && $status >= 400 && $status < 500 && $status !== 408 && $status !== 429) {
            $queue->dropped += $count;
            $batch['splits']->spared = true;
            $queue->settle($batch['splits']);
            if (($status === 401 || $status === 403) && !$this->warnedOfAuth) {
                $this->warnedOfAuth = true;
                $this->debugLog("HTTP {$status}: check the API key, data is being dropped");
            }

            return true;
        }

        $queue->draining = true;
        if (!$forced) {
            $batch['attempts']++;
            $queue->breaker->recordFailure();
        }
        $queue->failures++;
        $pause = $retryAfter !== null
            ? min($retryAfter, self::MAX_RETRY_AFTER)
            : min($this->retryDelayMs / 1000 * 2 ** min(20, $queue->failures - 1), self::MAX_PAUSE)
                * (mt_rand(80, 100) / 100);
        $queue->nextAttemptAt = ($this->clock)() + $pause;

        if ($batch['attempts'] > $this->maxRetries) {
            $queue->dropped += $count;
            $batch['splits']->spared = true;
            $queue->settle($batch['splits']);
            $this->debugLog("Retries used up, dropping {$count} entries");
        } else {
            $this->retries++;
            $queue->putBack($batch);
        }

        return false;
    }

    private function measure(float $start): void
    {
        $this->latencies[] = (($this->clock)() - $start) * 1000;
        if (count($this->latencies) > 100) {
            array_shift($this->latencies);
        }
    }

    private function debugLog(string $message): void
    {
        if ($this->debug) {
            error_log("[LogTide] {$message}");
        }
    }
}
