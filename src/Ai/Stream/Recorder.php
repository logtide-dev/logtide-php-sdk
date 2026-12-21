<?php

declare(strict_types=1);

namespace LogTide\Ai\Stream;

use LogTide\Ai\AiCall;

/**
 * What a response body tells a call while the client reads it. It is only ever given the bytes the
 * client itself read.
 *
 * @internal
 */
abstract class Recorder
{
    private bool $done = false;

    public function __construct(protected readonly AiCall $call)
    {
    }

    abstract public function read(string $bytes): void;

    /** The client reached the end of the body. */
    public function end(): void
    {
        $this->done();
    }

    /** The client closed or dropped the body. */
    public function close(): void
    {
        $this->done();
    }

    public function failed(string $type, \Throwable $error): void
    {
        $this->call->fail($type, null, $error->getMessage());
        $this->done();
    }

    protected function collect(): void
    {
    }

    protected function done(): void
    {
        if ($this->done) {
            return;
        }
        $this->done = true;
        try {
            $this->collect();
        } finally {
            $this->call->end();
        }
    }

    protected function isDone(): bool
    {
        return $this->done;
    }
}
