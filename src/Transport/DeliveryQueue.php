<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Util\CircuitBreaker;

/**
 * What waits to be sent, for logs or for spans: the batches to send again, then what was captured
 * later, oldest first. The limits count both, and the oldest is dropped first.
 *
 * @internal
 */
final class DeliveryQueue
{
    /** Room left in a request for what surrounds the entries. */
    private const ENVELOPE = 1024;

    /** A refused batch smaller than this says too little about the server. */
    private const EVIDENCE = 10;

    /** @var array<int, array{0: object, 1: int}> entry and its bytes */
    private array $items = [];

    private int $head = 0;

    private int $tail = 0;

    /** @var list<array{entries: list<array{0: object, 1: int}>, attempts: int, splits: \stdClass}> */
    private array $batches = [];

    private int $count = 0;

    private int $bytes = 0;

    public bool $sending = false;

    /** Whether to send everything that waits, not only full batches. */
    public bool $draining = false;

    public float $nextAttemptAt = 0.0;

    public int $failures = 0;

    public int $sent = 0;

    public int $dropped = 0;

    /** Batches in a row of which the server refused every entry. */
    public int $refusedInRow = 0;

    public function __construct(
        public CircuitBreaker $breaker,
        private readonly int $maxSize,
        private readonly int $maxBytes,
    ) {
    }

    public function push(object $entry, int $bytes): void
    {
        $this->items[$this->tail++] = [$entry, $bytes];
        $this->count++;
        $this->bytes += $bytes;
        $this->trim();
    }

    public function count(): int
    {
        return $this->count;
    }

    public function hasBatch(): bool
    {
        return $this->batches !== [];
    }

    /**
     * The next batch to send, which is outside the limits until it comes back.
     *
     * @return array{entries: list<array{0: object, 1: int}>, attempts: int, splits: \stdClass}
     */
    public function take(int $maxEntries, int $maxBytes): array
    {
        $batch = array_shift($this->batches);
        if ($batch === null) {
            $entries = [];
            $size = self::ENVELOPE;
            while ($this->head < $this->tail && count($entries) < $maxEntries) {
                $item = $this->items[$this->head];
                if ($entries !== [] && $size + $item[1] + 1 > $maxBytes) {
                    break;
                }
                $size += $item[1] + 1;
                $entries[] = $item;
                unset($this->items[$this->head++]);
            }
            // shared by the pieces the batch may be cut into
            $splits = (object) ['count' => 0, 'open' => 1, 'size' => count($entries), 'spared' => false];
            $batch = ['entries' => $entries, 'attempts' => 0, 'splits' => $splits];
        }
        foreach ($batch['entries'] as $item) {
            $this->count--;
            $this->bytes -= $item[1];
        }

        return $batch;
    }

    /**
     * Puts batches back at the front, in the order given.
     *
     * @param array{entries: list<array{0: object, 1: int}>, attempts: int, splits: \stdClass} ...$batches
     */
    public function putBack(array ...$batches): void
    {
        foreach ($batches as $batch) {
            foreach ($batch['entries'] as $item) {
                $this->count++;
                $this->bytes += $item[1];
            }
        }
        array_unshift($this->batches, ...array_values($batches));
        $this->trim();
    }

    /**
     * A piece of a batch is done with. When the whole batch is, and the server refused every entry,
     * it counts towards the point where splitting stops. Small batches do not: two bad entries that
     * happened to be alone must not get a whole batch dropped.
     */
    public function settle(\stdClass $splits): void
    {
        if (--$splits->open === 0 && !$splits->spared && $splits->size >= self::EVIDENCE) {
            $this->refusedInRow++;
        }
    }

    /** The server took entries: what it refused before was not everything. */
    public function accepted(\stdClass $splits): void
    {
        $splits->spared = true;
        $this->refusedInRow = 0;
        $this->settle($splits);
    }

    /** Drops everything, without counting it. */
    public function clear(): void
    {
        $this->items = $this->batches = [];
        $this->head = $this->tail = $this->count = $this->bytes = 0;
        $this->draining = false;
    }

    private function trim(): void
    {
        while ($this->count > $this->maxSize || $this->bytes > $this->maxBytes) {
            if ($this->batches !== []) {
                $item = array_shift($this->batches[0]['entries']);
                if ($this->batches[0]['entries'] === []) {
                    array_shift($this->batches);
                }
            } else {
                $item = $this->items[$this->head];
                unset($this->items[$this->head++]);
            }
            $this->count--;
            $this->bytes -= $item[1] ?? 0;
            $this->dropped++;
        }
    }
}
