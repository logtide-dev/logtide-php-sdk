<?php

declare(strict_types=1);

namespace LogTide\Ai\Stream;

use Psr\Http\Message\StreamInterface;

/**
 * A response body that tells a recorder what is read from it. It reads nothing by itself and
 * delays nothing, and a failure of the recorder never reaches the reader.
 *
 * @internal
 */
final class Tap implements StreamInterface
{
    public function __construct(
        private readonly StreamInterface $inner,
        private readonly Recorder $recorder,
        private readonly ?string $readErrorType = null,
    ) {
    }

    public function read($length): string
    {
        try {
            $bytes = $this->inner->read($length);
        } catch (\Throwable $e) {
            $this->failed($e);
            throw $e;
        }
        $this->observe($bytes, $this->inner->eof());

        return $bytes;
    }

    public function getContents(): string
    {
        try {
            $bytes = $this->inner->getContents();
        } catch (\Throwable $e) {
            $this->failed($e);
            throw $e;
        }
        $this->observe($bytes, true);

        return $bytes;
    }

    public function __toString(): string
    {
        $bytes = (string) $this->inner;
        $this->observe($bytes, true);

        return $bytes;
    }

    public function eof(): bool
    {
        $eof = $this->inner->eof();
        if ($eof) {
            $this->observe('', true);
        }

        return $eof;
    }

    public function close(): void
    {
        $this->inner->close();
        $this->safely(fn () => $this->recorder->close());
    }

    public function detach()
    {
        $this->safely(fn () => $this->recorder->close());

        return $this->inner->detach();
    }

    public function __destruct()
    {
        $this->safely(function (): void {
            if ($this->recorder instanceof ErrorRecorder) {
                $this->recorder->dropped();
            } else {
                $this->recorder->close();
            }
        });
    }

    public function getSize(): ?int
    {
        return $this->inner->getSize();
    }

    public function tell(): int
    {
        return $this->inner->tell();
    }

    public function isSeekable(): bool
    {
        return $this->inner->isSeekable();
    }

    public function seek($offset, $whence = SEEK_SET): void
    {
        $this->inner->seek($offset, $whence);
    }

    public function rewind(): void
    {
        $this->inner->rewind();
    }

    public function isWritable(): bool
    {
        return $this->inner->isWritable();
    }

    public function write($string): int
    {
        return $this->inner->write($string);
    }

    public function isReadable(): bool
    {
        return $this->inner->isReadable();
    }

    public function getMetadata($key = null)
    {
        // anthropic-ai/sdk reads a `http` stream a byte at a time, except Guzzle's chunked body, which
        // it knows by class: behind the tap it must not look like any other `http` stream
        if ($key === 'wrapper_type' && is_a($this->inner, 'GuzzleHttp\\Handler\\ChunkedBodyStream')) {
            return null;
        }

        return $this->inner->getMetadata($key);
    }

    private function observe(string $bytes, bool $end): void
    {
        $this->safely(function () use ($bytes, $end): void {
            if ($bytes !== '') {
                $this->recorder->read($bytes);
            }
            if ($end) {
                $this->recorder->end();
            }
        });
    }

    private function failed(\Throwable $e): void
    {
        $this->safely(function () use ($e): void {
            $class = $e::class;
            $this->recorder->failed($this->readErrorType ?? substr($class, (int) strrpos('\\' . $class, '\\')), $e);
        });
    }

    private function safely(\Closure $callback): void
    {
        try {
            $callback();
        } catch (\Throwable) {
            // telemetry must never break the host application
        }
    }
}
