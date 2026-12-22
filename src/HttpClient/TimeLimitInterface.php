<?php

declare(strict_types=1);

namespace LogTide\HttpClient;

/**
 * Something whose next requests can be given less time than it is configured with, so that a flush
 * can end when it has to.
 *
 * @internal
 */
interface TimeLimitInterface
{
    /** @param float|null $seconds null restores the configured timeouts */
    public function limitTo(?float $seconds): void;
}
