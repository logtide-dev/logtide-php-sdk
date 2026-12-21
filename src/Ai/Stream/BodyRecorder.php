<?php

declare(strict_types=1);

namespace LogTide\Ai\Stream;

use LogTide\Ai\AiCall;
use LogTide\Ai\Format\Format;

/** @internal a whole JSON answer */
final class BodyRecorder extends Recorder
{
    private string $body = '';

    public function __construct(AiCall $call, private readonly Format $format)
    {
        parent::__construct($call);
    }

    protected function consume(string $bytes): void
    {
        if (!$this->isDone()) {
            $this->body .= $bytes;
        }
    }

    protected function collect(): void
    {
        $data = json_decode($this->body, true);
        $this->body = '';
        if (is_array($data)) {
            $this->format->record($this->call, $data);
        }
    }
}
