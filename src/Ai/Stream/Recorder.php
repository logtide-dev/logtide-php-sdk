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

    private ?float $lastReadAt = null;

    public function __construct(protected readonly AiCall $call)
    {
        // the answer has just arrived: a body nobody reads ends here
        $this->lastReadAt = microtime(true);
        $call->watch($this);
    }

    /** The client read these bytes of the body. */
    public function read(string $bytes): void
    {
        $this->lastReadAt = microtime(true);
        $this->consume($bytes);
    }

    abstract protected function consume(string $bytes): void;

    /** Ends the call with what has been read so far. */
    public function finalise(): void
    {
        $this->done();
    }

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
        // the failure happened now, not when the last data came
        $this->lastReadAt = null;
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
            if ($this->lastReadAt !== null) {
                $this->call->lastDataAt($this->lastReadAt);
            }
            $this->call->end();
        }
    }

    protected function isDone(): bool
    {
        return $this->done;
    }
}
