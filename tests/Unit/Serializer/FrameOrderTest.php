<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Serializer;

use LogTide\Enum\LogLevel;
use LogTide\Event;
use LogTide\Serializer\ErrorSerializer;
use PHPUnit\Framework\TestCase;

/**
 * Frames run from the innermost call outwards. The server groups errors by the `file:function` of
 * the first application frames, so that sequence must stay what the published SDK sent.
 */
final class FrameOrderTest extends TestCase
{
    private static function deep(int $depth): never
    {
        if ($depth > 0) {
            self::deep($depth - 1);
        }
        throw new \RuntimeException('deep');
    }

    private static function thrownDeep(): \Throwable
    {
        try {
            self::deep(150);
        } catch (\RuntimeException $e) {
            return $e;
        }
    }

    /** What 0.9.1 sent, reduced to what grouping reads. */
    private static function published(\Throwable $e): array
    {
        return array_map(
            static fn (array $f): string => ($f['file'] ?? '') . ':' . ($f['function'] ?? ''),
            array_slice($e->getTrace(), 0, 100),
        );
    }

    private static function grouping(array $frames): array
    {
        return array_map(static fn (array $f): string => ($f['file'] ?? '') . ':' . ($f['function'] ?? ''), $frames);
    }

    public function testTheThrowingLineComesFirstAlsoWhenTheTraceIsCut(): void
    {
        $e = self::thrownDeep();

        $frames = ErrorSerializer::serialize($e)['stacktrace'];

        $this->assertCount(100, $frames);
        $this->assertSame([$e->getFile(), $e->getLine()], [$frames[0]['file'], $frames[0]['line']]);
        $this->assertSame('deep', $frames[0]['function']);
        $this->assertSame(self::published($e), self::grouping($frames));
    }

    public function testAThrowInAnotherFileKeepsThePublishedFrames(): void
    {
        require_once __DIR__ . '/Fixtures/thrower.php';
        try {
            logtideTestThrowElsewhere();
        } catch (\RuntimeException $e) {
        }

        $frames = ErrorSerializer::serialize($e)['stacktrace'];

        $this->assertSame(self::published($e), self::grouping($frames));
        $this->assertSame($e->getTrace()[0]['line'], $frames[0]['line']);
    }

    public function testTrimmingAnEntryForSizeDropsTheOutermostFramesFirst(): void
    {
        $exception = ErrorSerializer::serialize(self::thrownDeep());
        foreach ($exception['stacktrace'] as $i => $frame) {
            $exception['stacktrace'][$i]['function'] = "frame{$i}";
            $exception['stacktrace'][$i]['file'] = '/app/' . str_repeat('a', 2000) . '.php';
        }
        $event = Event::createLog(LogLevel::ERROR, 'deep');
        $event->setException($exception);

        $json = (string) $event->freeze();

        $this->assertLessThanOrEqual(102400, strlen($json));
        $sent = json_decode($json, true)['metadata'];
        $this->assertTrue($sent['_truncated']);
        $this->assertSame('frame0', $sent['exception']['stacktrace'][0]['function']);
        $this->assertSame('RuntimeException', $sent['exception']['type']);
        $this->assertLessThan(100, count($sent['exception']['stacktrace']), 'whole frames go');
        $this->assertSame($exception['stacktrace'][0]['file'], $sent['exception']['stacktrace'][0]['file'], 'not cut paths');
        $last = count($sent['exception']['stacktrace']) - 1;
        $this->assertSame("frame{$last}", $sent['exception']['stacktrace'][$last]['function']);
    }
}
