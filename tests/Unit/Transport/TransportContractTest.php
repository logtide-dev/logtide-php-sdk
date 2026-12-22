<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Transport;

use LogTide\Enum\LogLevel;
use LogTide\Event;
use LogTide\Options;
use LogTide\Tracing\Span;
use LogTide\Transport\BatchTransport;
use LogTide\Transport\HttpTransport;
use LogTide\Transport\OtlpHttpTransport;
use PHPUnit\Framework\TestCase;

/** Delivery through outages and refusals, on a virtual clock. */
final class TransportContractTest extends TestCase
{
    private FakeIngest $server;

    protected function setUp(): void
    {
        $this->server = new FakeIngest();
    }

    private function transport(array $config = []): BatchTransport
    {
        $options = Options::fromArray($config);
        $server = $this->server;

        return new BatchTransport(
            new HttpTransport('http://logs.test', 'key', $server),
            new OtlpHttpTransport('http://logs.test', 'key', $server, $options),
            $options,
            static fn (): float => $server->now,
            static function (float $seconds) use ($server): void {
                $server->now += $seconds;
            },
        );
    }

    private static function log(int|string $message, array $metadata = []): Event
    {
        $event = Event::createLog(LogLevel::INFO, (string) $message);
        $event->setMetadata($metadata);

        return $event;
    }

    private static function span(int|string $name): Span
    {
        $span = new Span((string) $name);
        $span->finish();

        return $span;
    }

    private function add(BatchTransport $transport, int $from, int $count, array $metadata = []): void
    {
        for ($i = $from; $i < $from + $count; $i++) {
            $transport->sendLogs([self::log($i, $metadata)]);
        }
    }

    /** Time passes, and the application keeps asking for what is due, as a worker does. */
    private function wait(BatchTransport $transport, float $seconds): void
    {
        for ($t = 0.0; $t < $seconds; $t += 0.5) {
            $this->server->now += 0.5;
            $transport->flushIfDue();
        }
    }

    private static function numbers(int $from, int $to): array
    {
        return array_map(strval(...), range($from, $to));
    }

    public function testT01EverythingArrivesInOrderInRequestsOfAtMostAThousand(): void
    {
        $transport = $this->transport();
        $this->server->mode = 'down';
        $this->add($transport, 0, 3500);
        $this->server->mode = 'up';
        $this->wait($transport, 40);

        $this->assertSame(self::numbers(0, 3499), $this->server->received);
        $this->assertLessThanOrEqual(1000, max(array_map(static fn ($r) => count($r['entries']), $this->server->requests)));
        $this->assertSame(0, $this->server->overlaps);
        $this->assertSame(0, $transport->getMetrics()['logs_dropped']);
    }

    public function testCaptureWhileARequestIsUnderWayStartsNoSecondOne(): void
    {
        $transport = $this->transport(['batch_size' => 1]);
        $this->server->during = function () use ($transport): void {
            $this->server->during = null;
            $transport->sendLogs([self::log('nested')]);
            $transport->flush();
        };

        $transport->sendLogs([self::log('first')]);

        $this->assertSame(0, $this->server->overlaps);
        $this->assertSame(['first', 'nested'], $this->server->received);
    }

    public function testT02LargeEntriesKeepEveryBodyUnderTheLimit(): void
    {
        $transport = $this->transport(['max_batch_bytes' => 300_000, 'batch_size' => 1000]);
        for ($i = 0; $i < 20; $i++) {
            $transport->sendLogs([self::log($i, ['blob' => str_repeat('x', 50_000)])]);
        }
        $transport->flush();

        $this->assertSame(self::numbers(0, 19), $this->server->received);
        foreach ($this->server->requests as $request) {
            $this->assertLessThanOrEqual(300_000, strlen($request['body']));
        }
    }

    public function testSpanBodiesStayUnderTheLimitToo(): void
    {
        $transport = $this->transport(['max_batch_bytes' => 100_000, 'batch_size' => 1000]);
        for ($i = 0; $i < 50; $i++) {
            $span = self::span($i);
            $span->setAttribute('blob', str_repeat('x', 5000));
            $transport->sendSpans([$span]);
        }
        $transport->flush();

        $this->assertCount(50, $this->server->received);
        foreach ($this->server->requests as $request) {
            $this->assertLessThanOrEqual(100_000, strlen($request['body']));
        }
    }

    public function testAnOversizedEntryIsTrimmedNotDropped(): void
    {
        $transport = $this->transport();
        $transport->sendLogs([self::log('big', ['blob' => str_repeat('x', 400_000), 'keep' => 'this'])]);
        $transport->flush();

        $this->assertSame(['big'], $this->server->received);
        $body = $this->server->requests[0]['body'];
        $this->assertLessThan(110_000, strlen($body));
        $this->assertStringContainsString('"_truncated":true', $body);
        $this->assertStringContainsString('"keep":"this"', $body);
    }

    public function testT03TheOpenBreakerKeepsTheBuffer(): void
    {
        $transport = $this->transport();
        $this->server->mode = 'down';
        $this->add($transport, 0, 100);
        $this->wait($transport, 60);
        $this->assertGreaterThan(0, $transport->getMetrics()['circuit_breaker_trips']);
        $before = count($this->server->requests);
        $this->add($transport, 100, 500);
        $this->assertSame($before, count($this->server->requests), 'open: nothing is sent');

        $this->server->mode = 'up';
        $this->wait($transport, 12);

        $this->assertSame(self::numbers(0, 599), $this->server->received);
        $this->assertSame(0, $transport->getMetrics()['logs_dropped']);
    }

    public function testT04TheOldestGoFirstByCount(): void
    {
        $transport = $this->transport(['max_buffer_size' => 50, 'batch_size' => 10]);
        $this->server->mode = 'down';
        // ten of them sit in the batch waiting to be sent again: they are the oldest
        $this->add($transport, 0, 80);
        $this->assertSame(30, $transport->getMetrics()['logs_dropped']);
        $this->server->mode = 'up';
        $transport->flush();

        $this->assertSame(self::numbers(30, 79), $this->server->received);
    }

    public function testT04TheOldestGoFirstByBytes(): void
    {
        $size = strlen((string) json_encode(self::log(10, ['blob' => str_repeat('x', 1000)])->toArray()));
        $transport = $this->transport(['max_buffer_bytes' => $size * 5, 'batch_size' => 1000]);
        $this->add($transport, 10, 12, ['blob' => str_repeat('x', 1000)]);
        $transport->flush();

        $this->assertSame(self::numbers(17, 21), $this->server->received);
        $this->assertSame(7, $transport->getMetrics()['logs_dropped']);
    }

    /** @return array<string, array{0: int}> */
    public static function refusals(): array
    {
        return ['400' => [400], '413' => [413]];
    }

    /** @dataProvider refusals */
    public function testT05OnlyTheRefusedEntryIsDropped(int $status): void
    {
        $transport = $this->transport(['batch_size' => 1000]);
        $this->server->poison = '437';
        $this->server->poisonStatus = $status;
        $this->add($transport, 0, 1000);
        $transport->flush();

        $this->assertSame(array_values(array_diff(self::numbers(0, 999), ['437'])), $this->server->received);
        $this->assertSame(1, $transport->getMetrics()['logs_dropped']);
        $this->assertLessThan(30, count($this->server->requests));
        $this->assertSame('closed', $transport->getMetrics()['circuit_breaker_state']);
    }

    public function testT06AServerThatRefusesEverythingStopsBeingSplitFor(): void
    {
        $transport = $this->transport();
        $this->server->mode = 400;
        $this->add($transport, 0, 1000);
        $transport->flush();

        // two batches of 100 are taken apart (64 splits each), the other eight are sent once
        $this->assertCount(2 * 129 + 8, $this->server->requests);
        $this->assertLessThan(300, count($this->server->requests));
        $this->assertSame(1000, $transport->getMetrics()['logs_dropped']);
        $this->assertSame(0, $transport->getMetrics()['buffer_size']);
        $this->assertSame(0, $transport->getMetrics()['circuit_breaker_trips']);

        $this->server->requests = [];
        $this->add($transport, 1000, 1000);
        $transport->flush();
        $this->assertCount(10, $this->server->requests);
        $this->assertSame(2000, $transport->getMetrics()['logs_dropped']);

        // one batch gets through: splitting is allowed again
        $this->server->mode = 'up';
        $this->add($transport, 2000, 100);
        $this->server->poison = '2150';
        $this->add($transport, 2100, 100);
        $transport->flush();

        $this->assertSame(2001, $transport->getMetrics()['logs_dropped']);
        $this->assertSame(199, $transport->getMetrics()['logs_sent']);
    }

    public function testOneRefusedBatchBetweenAcceptedOnesStartsNothing(): void
    {
        $transport = $this->transport(['batch_size' => 4]);
        foreach ([400, 'up', 400] as $mode) {
            $this->server->mode = $mode;
            $this->add($transport, 0, 4);
        }
        $this->server->mode = 'up';
        $this->server->poison = '9';
        $this->add($transport, 8, 4);

        $this->assertSame(['0', '1', '2', '3', '8', '10', '11'], $this->server->received);
    }

    /** @return array<string, array{0: int, 1: int}> size of the refused batches, entries the next one delivers */
    public static function batchSizes(): array
    {
        return ['9 say nothing' => [9, 8], '10 are enough' => [10, 0]];
    }

    /** @dataProvider batchSizes */
    public function testOnlyBatchesOfTenOrMoreCountAsRefused(int $size, int $delivered): void
    {
        $transport = $this->transport(['batch_size' => $size]);
        $this->server->mode = 400;
        $this->add($transport, 0, 2 * $size);
        $this->server->mode = 'up';
        $this->server->poison = '100';
        $this->add($transport, 100, $size);

        $this->assertCount($delivered, $this->server->received);
    }

    public function testAnAcceptedBatchOfAnySizeStartsTheCountAgain(): void
    {
        $transport = $this->transport(['batch_size' => 10]);
        $this->server->mode = 400;
        $this->add($transport, 0, 10);
        $this->server->mode = 'up';
        $transport->sendLogs([self::log('one')]);
        $transport->flush();
        $this->server->mode = 400;
        $this->add($transport, 10, 10);
        $this->server->mode = 'up';
        $this->server->poison = '105';
        $this->add($transport, 100, 10);

        $this->assertCount(1 + 9, $this->server->received);
    }

    public function testRefusedSingleEntriesAloneDoNotStopTheSplitting(): void
    {
        $transport = $this->transport(['batch_size' => 4]);
        $this->server->mode = 400;
        foreach (['a', 'b', 'c'] as $alone) {
            $transport->sendLogs([self::log($alone)]);
            $transport->flush();
        }
        $this->server->mode = 'up';
        $this->server->poison = '2';
        $this->add($transport, 0, 4);

        $this->assertSame(['0', '1', '3'], $this->server->received);
    }

    public function testT07AuthFailureDropsTheBatchAfterOneRequest(): void
    {
        foreach ([401, 403, 404] as $status) {
            $transport = $this->transport();
            $this->server->requests = [];
            $this->server->mode = $status;
            $this->add($transport, 0, 100);
            $this->wait($transport, 30);

            $this->assertCount(1, $this->server->requests);
            $this->assertSame(100, $transport->getMetrics()['logs_dropped']);
        }
    }

    public function testT08RetryAfterIsRespected(): void
    {
        foreach ([['40'], [gmdate('D, d M Y H:i:s', time() + 40) . ' GMT']] as $header) {
            $this->server = new FakeIngest();
            $this->server->now = (float) time();
            $transport = $this->transport();
            $this->server->mode = 429;
            $this->server->headers = ['retry-after' => $header];
            $this->add($transport, 0, 100);
            $this->server->mode = 'up';
            $this->wait($transport, 37);
            $this->assertCount(1, $this->server->requests);
            $this->wait($transport, 5);
            $this->assertCount(100, $this->server->received);
        }
    }

    public function testAnExplicitFlushMayTryBeforeTheRetryAfter(): void
    {
        $transport = $this->transport();
        $this->server->mode = 429;
        $this->server->headers = ['Retry-After' => ['40']];
        $this->add($transport, 0, 100);
        $this->server->mode = 'up';

        $transport->flush();

        $this->assertCount(100, $this->server->received);
    }

    public function testT09A503IsSentAgainWithTheSameContents(): void
    {
        $transport = $this->transport(['batch_size' => 10]);
        $this->server->mode = 503;
        $this->add($transport, 0, 10);
        $this->add($transport, 10, 5);
        $this->server->mode = 'up';
        $this->wait($transport, 10);

        $this->assertSame($this->server->requests[0]['entries'], $this->server->requests[1]['entries']);
        $this->assertSame(self::numbers(0, 14), $this->server->received);
        $this->assertSame(1, $transport->getMetrics()['retries']);
        $this->assertSame(1, $transport->getMetrics()['errors']);
    }

    public function testABatchIsGivenUpAfterItsRetries(): void
    {
        $transport = $this->transport(['max_retries' => 2, 'batch_size' => 10]);
        $this->server->mode = 503;
        $this->add($transport, 0, 10);
        $this->wait($transport, 120);

        $this->assertCount(3, $this->server->requests);
        $this->assertSame(10, $transport->getMetrics()['logs_dropped']);
    }

    public function testT10ASilentServerIsANetworkErrorAndCaptureIsNotHeld(): void
    {
        $transport = $this->transport(['max_buffer_size' => 500]);
        $this->server->mode = 'silent';
        $start = $this->server->now;
        $this->add($transport, 0, 1000);
        // one request given up on, then nothing until the pause is over
        $this->assertLessThanOrEqual(5.0, $this->server->now - $start);
        $this->assertSame(500, $transport->getMetrics()['buffer_size']);
        $this->server->mode = 'up';
        $this->wait($transport, 15);

        $this->assertSame(self::numbers(500, 999), $this->server->received);
    }

    public function testCaptureNeverSleeps(): void
    {
        $transport = $this->transport();
        $this->server->mode = 'down';
        $start = $this->server->now;
        $this->add($transport, 0, 2000);

        $this->assertSame($start, $this->server->now);
        $this->assertCount(1, $this->server->requests);
    }

    public function testCatchingUpHoldsOneCaptureForAboutASecondAtMost(): void
    {
        $transport = $this->transport();
        $this->server->mode = 'down';
        $this->add($transport, 0, 15_000);
        $this->server->mode = 'up';
        $this->server->during = function (): void {
            $this->server->now += 0.4;
        };
        $this->server->now += 30;

        $before = $this->server->now;
        $transport->sendLogs([self::log('next')]);

        $this->assertLessThan(1.5, $this->server->now - $before);
        $this->assertNotEmpty($this->server->received);
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badValues(): array
    {
        $cycle = new \stdClass();
        $cycle->self = $cycle;
        $references = ['a' => 1];
        $references['x'] = &$references;
        $references['y'] = &$references;
        $throws = new class implements \JsonSerializable {
            public function jsonSerialize(): mixed
            {
                throw new \RuntimeException('no');
            }
        };

        return [
            'object cycle' => [['v' => $cycle]],
            'reference cycle' => [['v' => $references]],
            'not a number' => [['v' => NAN]],
            'invalid utf-8' => [['v' => "\xB1\x31"]],
            'resource' => [['v' => STDIN]],
            'throws' => [['v' => $throws]],
        ];
    }

    /**
     * @dataProvider badValues
     * @param array<string, mixed> $metadata
     */
    public function testT11OneBadEntryCostsNothingElse(array $metadata): void
    {
        $transport = $this->transport(['batch_size' => 3]);
        $transport->sendLogs([self::log('a', ['ok' => new \stdClass()])]);
        $transport->sendLogs([self::log('bad', $metadata)]);
        $transport->sendLogs([self::log('c')]);
        $span = self::span('s');
        foreach ($metadata as $key => $value) {
            $span->setAttribute($key, is_array($value) ? [$value] : $value);
        }
        $transport->sendSpans([$span, self::span('t')]);
        $transport->flush();

        $this->assertSame(['a', 'bad', 'c', 's', 't'], $this->server->received);
        $this->assertStringContainsString('"ok":{}', $this->server->requests[0]['body']);
    }

    public function testT12FlushAndCloseReturnInTimeWhileDown(): void
    {
        $transport = $this->transport(['batch_size' => 1000]);
        $this->add($transport, 0, 10);
        $this->server->mode = 'down';
        $start = $this->server->now;
        $transport->flush();
        $this->assertLessThanOrEqual(10.0, $this->server->now - $start);
        $this->assertSame(10, $transport->getMetrics()['buffer_size']);

        $this->server->mode = 'silent';
        $start = $this->server->now;
        $transport->close();
        $this->assertLessThanOrEqual(15.0, $this->server->now - $start);
        $this->assertSame(10, $transport->getMetrics()['logs_dropped']);
        $this->assertSame(0, $transport->getMetrics()['buffer_size']);
    }

    public function testT13CloseDeliversEverythingWhenTheServerIsBack(): void
    {
        $transport = $this->transport();
        $this->server->mode = 'down';
        $this->add($transport, 0, 2500);
        $this->wait($transport, 30);
        $this->assertSame('open', $transport->getMetrics()['circuit_breaker_state']);
        $this->server->mode = 'up';

        $transport->close();

        $this->assertSame(self::numbers(0, 2499), $this->server->received);
    }

    /** @return array<string, array{0: int}> */
    public static function outages(): array
    {
        return ['20 seconds' => [20], '60 seconds' => [60]];
    }

    /** @dataProvider outages */
    public function testT14NothingIsLostInAnOutageWithTheDefaults(int $seconds): void
    {
        $transport = $this->transport();
        $count = 0;
        foreach (['up' => 5, 'down' => $seconds, 'up ' => 25] as $mode => $duration) {
            $this->server->mode = trim($mode);
            for ($i = 0; $i < $duration * 100; $i++) {
                $this->server->now += 0.01;
                $transport->sendLogs([self::log($count++)]);
            }
        }
        $transport->flush();

        $this->assertSame(self::numbers(0, $count - 1), $this->server->received);
        $this->assertSame(0, $transport->getMetrics()['logs_dropped']);
    }

    public function testT15SpansFollowTheSameRules(): void
    {
        $transport = $this->transport();
        $this->server->mode = 'down';
        for ($i = 0; $i < 3500; $i++) {
            $transport->sendSpans([self::span($i)]);
        }
        $this->server->mode = 'up';
        $this->wait($transport, 40);
        $this->assertSame(self::numbers(0, 3499), $this->server->received);
        $this->assertLessThanOrEqual(1000, max(array_map(static fn ($r) => count($r['entries']), $this->server->requests)));

        $this->server = new FakeIngest();
        $transport = $this->transport(['batch_size' => 1000]);
        $this->server->poison = '7';
        for ($i = 0; $i < 1000; $i++) {
            $transport->sendSpans([self::span($i)]);
        }
        $transport->flush();
        $this->assertSame(1, $transport->getMetrics()['spans_dropped']);
        $this->assertLessThan(30, count($this->server->requests));

        $this->server = new FakeIngest();
        $this->server->mode = 401;
        $transport = $this->transport();
        for ($i = 0; $i < 100; $i++) {
            $transport->sendSpans([self::span($i)]);
        }
        $this->wait($transport, 30);
        $this->assertCount(1, $this->server->requests);
        $this->assertSame(100, $transport->getMetrics()['spans_dropped']);
    }

    public function testDroppedSpansAreCounted(): void
    {
        $transport = $this->transport(['max_buffer_size' => 2, 'batch_size' => 100]);
        for ($i = 0; $i < 5; $i++) {
            $transport->sendSpans([self::span($i)]);
        }
        $transport->flush();

        $this->assertSame(['3', '4'], $this->server->received);
        $this->assertSame(3, $transport->getMetrics()['spans_dropped']);
        $this->assertSame(2, $transport->getMetrics()['spans_sent']);
    }

    public function testT16CaptureAfterCloseIsCountedAndSendsNothing(): void
    {
        $transport = $this->transport(['batch_size' => 1]);
        $transport->close();
        $transport->close();
        $transport->sendLogs([self::log('late')]);
        $transport->sendSpans([self::span('late')]);
        $transport->flush();

        $this->assertCount(0, $this->server->requests);
        $this->assertSame(1, $transport->getMetrics()['logs_dropped']);
        $this->assertSame(1, $transport->getMetrics()['spans_dropped']);
    }

    public function testAForkedChildDoesNotSendWhatItsParentBuffered(): void
    {
        $pid = 1;
        $options = Options::fromArray(['batch_size' => 10]);
        $server = $this->server;
        $transport = new BatchTransport(
            new HttpTransport('http://logs.test', 'key', $server),
            new OtlpHttpTransport('http://logs.test', 'key', $server, $options),
            $options,
            processId: static function () use (&$pid): int {
                return $pid;
            },
        );
        $transport->sendLogs([self::log('parent')]);
        $pid = 2;
        $transport->sendLogs([self::log('child')]);
        $transport->flush();

        $this->assertSame(['child'], $this->server->received);
    }
}
