<?php

declare(strict_types=1);

namespace LogTide\Ai\Stream;

use LogTide\Ai\AiCall;
use LogTide\Ai\Format\Format;

/** @internal a server sent event stream; only the line being read is kept */
final class EventRecorder extends Recorder
{
    private string $line = '';

    private int $length = 0;

    /**
     * @param string $errorType what the client throws for an error event
     * @param int|null $declared the length the response announced
     */
    public function __construct(
        AiCall $call,
        private readonly Format $format,
        private readonly string $errorType,
        private readonly ?int $declared = null,
    ) {
        parent::__construct($call);
    }

    protected function consume(string $bytes): void
    {
        $this->length += strlen($bytes);
        $from = 0;
        while (!$this->isDone() && ($end = strpos($bytes, "\n", $from)) !== false) {
            $line = $this->line . substr($bytes, $from, $end - $from);
            $this->line = '';
            $from = $end + 1;
            $this->line($line);
        }
        if (!$this->isDone()) {
            $this->line .= substr($bytes, $from);
        }
    }

    public function end(): void
    {
        $this->line($this->line);
        $this->line = '';
        if (!$this->isDone() && $this->declared !== null && $this->length < $this->declared) {
            $this->call->fail('APIConnectionException');
        }
        parent::end();
    }

    protected function collect(): void
    {
        $this->format->finish($this->call);
    }

    private function line(string $line): void
    {
        if ($this->isDone() || !str_starts_with($line, 'data:')) {
            return;
        }
        $data = trim(substr($line, 5));
        if ($data === '[DONE]') {
            $this->done();

            return;
        }
        $event = json_decode($data, true);
        if (!is_array($event)) {
            return;
        }
        $this->format->add($event, $this->call->capturesContent());
        if (isset($event['error'])) {
            $message = is_array($event['error']) ? ($event['error']['message'] ?? null) : $event['error'];
            $this->call->fail($this->errorType, null, is_string($message) ? $message : null);
            $this->done();
        } elseif ($this->format->isLast($event)) {
            $this->done();
        }
    }
}
