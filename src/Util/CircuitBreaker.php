<?php

declare(strict_types=1);

namespace LogTide\Util;

use LogTide\Enum\CircuitState;

final class CircuitBreaker
{
    private CircuitState $state = CircuitState::CLOSED;
    private int $failureCount = 0;
    private float $lastFailureTime = 0;
    private int $trips = 0;
    private readonly \Closure $clock;

    public function __construct(
        private readonly int $threshold = 5,
        private readonly int $resetMs = 10000,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    /** Times the breaker opened. */
    public function getTrips(): int
    {
        return $this->trips;
    }

    public function canAttempt(): bool
    {
        if ($this->state === CircuitState::CLOSED) {
            return true;
        }

        if ($this->state === CircuitState::OPEN) {
            $elapsed = (($this->clock)() - $this->lastFailureTime) * 1000;
            if ($elapsed >= $this->resetMs) {
                $this->state = CircuitState::HALF_OPEN;
                return true;
            }
            return false;
        }

        return true; // HALF_OPEN
    }

    public function recordSuccess(): void
    {
        $this->failureCount = 0;
        $this->state = CircuitState::CLOSED;
    }

    public function recordFailure(): void
    {
        $this->failureCount++;
        $this->lastFailureTime = ($this->clock)();

        // a threshold of 0 turns the breaker off
        if ($this->threshold > 0 && $this->failureCount >= $this->threshold) {
            if ($this->state !== CircuitState::OPEN) {
                $this->trips++;
            }
            $this->state = CircuitState::OPEN;
        }
    }

    public function getState(): CircuitState
    {
        return $this->state;
    }

    public function getFailureCount(): int
    {
        return $this->failureCount;
    }
}
