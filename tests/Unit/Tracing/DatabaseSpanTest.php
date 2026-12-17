<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Tracing;

use LogTide\Client;
use LogTide\Enum\SpanKind;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Tracing\DatabaseSpan;
use LogTide\Tracing\Span;
use LogTide\Transport\TransportInterface;
use PHPUnit\Framework\TestCase;

final class DatabaseSpanTest extends TestCase
{
    private object $transport;

    private function hub(array $config = []): Hub
    {
        $this->transport = new class implements TransportInterface {
            /** @var Span[] */
            public array $spans = [];

            public function sendLogs(array $events): void
            {
            }

            public function sendSpans(array $spans): void
            {
                $this->spans = array_merge($this->spans, $spans);
            }

            public function flush(): void
            {
            }

            public function close(): void
            {
            }
        };

        return new Hub(new Client(
            Options::fromArray(array_merge(['default_integrations' => false], $config)),
            $this->transport,
        ));
    }

    public function testNoActiveSpanNoQuerySpan(): void
    {
        $hub = $this->hub();

        $this->assertNull(DatabaseSpan::record($hub, 'mysql', 'SELECT 1', microtime(true) - 0.01, microtime(true)));
        $this->assertCount(0, $this->transport->spans);
    }

    public function testQuerySpanIsAClientChildWithKnownDuration(): void
    {
        $hub = $this->hub();
        $server = $hub->startSpan('GET', ['kind' => SpanKind::SERVER]);
        $end = microtime(true);

        $span = DatabaseSpan::record($hub, 'mysql', "select * from users where id = ?", $end - 0.05, $end, 'app');

        $this->assertNotNull($span);
        $this->assertSame(SpanKind::CLIENT, $span->getKind());
        $this->assertSame($server->getSpanId(), $span->getParentSpanId());
        $this->assertSame($server->getTraceId(), $span->getTraceId());
        $this->assertEqualsWithDelta(50.0, $span->getDurationMs(), 0.5);
        $this->assertSame('mysql', $span->getAttributes()['db.system']);
        $this->assertSame('select * from users where id = ?', $span->getAttributes()['db.query.text']);
        $this->assertSame('SELECT', $span->getAttributes()['db.operation.name']);
        $this->assertSame($server, $hub->getScope()->getSpan(), 'the server span stays the active one');
        $this->assertCount(1, $this->transport->spans);
    }

    public function testUnsampledTraceCreatesNothing(): void
    {
        $hub = $this->hub(['traces_sample_rate' => 0.0]);
        $hub->startSpan('GET', ['kind' => SpanKind::SERVER]);

        $this->assertNull(DatabaseSpan::record($hub, 'mysql', 'SELECT 1', microtime(true) - 0.01, microtime(true)));
    }

    public function testLiteralsAreStrippedWhenAsked(): void
    {
        $this->assertSame(
            "SELECT * FROM `wp_users` WHERE user_email = ? AND id IN (?, ?) LIMIT ?",
            DatabaseSpan::stripLiterals("SELECT * FROM `wp_users` WHERE user_email = 'a@b.c' AND id IN (4, 5) LIMIT 1"),
        );
        $this->assertSame('x = ?', DatabaseSpan::stripLiterals("x = 'it''s'"));
    }

    public function testSystemFromDriver(): void
    {
        $this->assertSame('postgresql', DatabaseSpan::systemFromDriver('pgsql'));
        $this->assertSame('mysql', DatabaseSpan::systemFromDriver('mysql'));
        $this->assertSame('sqlite', DatabaseSpan::systemFromDriver('sqlite'));
    }
}
