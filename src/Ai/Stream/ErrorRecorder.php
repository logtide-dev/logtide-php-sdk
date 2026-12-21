<?php

declare(strict_types=1);

namespace LogTide\Ai\Stream;

use LogTide\Ai\AiCall;

/**
 * The body of an Anthropic error response. The client reads it when the error is final, and closes
 * it unread when it is going to retry: then the call stays open for the next attempt.
 *
 * @internal
 */
final class ErrorRecorder extends Recorder
{
    private string $body = '';

    private bool $retried = false;

    /** @param \Closure(mixed): string $errorType the class the client throws for a decoded body */
    public function __construct(AiCall $call, private readonly int $status, private readonly \Closure $errorType)
    {
        parent::__construct($call);
    }

    protected function consume(string $bytes): void
    {
        if (!$this->isDone() && strlen($this->body) < 65536) {
            $this->body .= $bytes;
        }
    }

    public function close(): void
    {
        if ($this->body === '') {
            $this->retried = true;

            return;
        }
        $this->done();
    }

    public function end(): void
    {
        $this->done();
    }

    protected function collect(): void
    {
        $body = json_decode($this->body, true) ?? $this->body;
        $message = is_array($body) ? ($body['error']['message'] ?? null) : null;
        $this->call->fail(($this->errorType)($body), $this->status, is_string($message) ? $message : null);
    }

    /** The body was dropped: unless the client retried, the call ends here. */
    public function dropped(): void
    {
        if (!$this->retried) {
            $this->done();
        }
    }
}
