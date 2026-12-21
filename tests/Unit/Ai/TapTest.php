<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use GuzzleHttp\Psr7\Utils;
use LogTide\Ai\AiCall;
use LogTide\Ai\Stream\Recorder;
use LogTide\Ai\Stream\Tap;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

final class TapTest extends TestCase
{
    private static function tap(StreamInterface $inner): Tap
    {
        return new Tap($inner, new class (AiCall::start([])) extends Recorder {
            protected function consume(string $bytes): void
            {
            }
        });
    }

    public function testMetadataIsThatOfTheBody(): void
    {
        $inner = Utils::streamFor('x');

        $this->assertSame($inner->getMetadata('mode'), self::tap($inner)->getMetadata('mode'));
    }

    /**
     * anthropic-ai/sdk reads a `http` stream a byte at a time unless it is Guzzle's own chunked
     * body, which it tells by class. Behind the tap the class cannot be seen.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testGuzzlesChunkedBodyIsNotReadByteByByte(): void
    {
        require __DIR__ . '/Fixtures/chunked.php';

        $this->assertNull(self::tap(new \GuzzleHttp\Handler\ChunkedBodyStream())->getMetadata('wrapper_type'));
    }
}
