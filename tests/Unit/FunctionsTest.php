<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit;

use LogTide\Client;
use LogTide\LogtideSdk;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Transport\NullTransport;
use PHPUnit\Framework\TestCase;

use function LogTide\getTraceparent;
use function LogTide\getTracestate;
use function LogTide\startSpan;

final class FunctionsTest extends TestCase
{
    protected function tearDown(): void
    {
        LogtideSdk::setCurrentHub(new Hub());
    }

    private function useHub(array $config = []): Hub
    {
        $hub = new Hub(new Client(
            Options::fromArray(array_merge(['default_integrations' => false], $config)),
            new NullTransport(),
        ));
        LogtideSdk::setCurrentHub($hub);

        return $hub;
    }

    public function testTraceparentUsesActiveSpanIdAndRealSampledFlag(): void
    {
        $this->useHub(['traces_sample_rate' => 0.0]);
        $span = startSpan('op');

        $this->assertSame("00-{$span->getTraceId()}-{$span->getSpanId()}-00", getTraceparent());
    }

    public function testTraceparentSampledFlagOn(): void
    {
        $this->useHub();
        $span = startSpan('op');

        $this->assertSame("00-{$span->getTraceId()}-{$span->getSpanId()}-01", getTraceparent());
    }

    public function testTracestateOfActiveSpan(): void
    {
        $this->useHub(['traces_sample_rate' => 0.999999]);
        // find a trace id that is kept: retry a few spans
        for ($i = 0; $i < 20; $i++) {
            $span = startSpan('op');
            if ($span->isSampled()) {
                break;
            }
        }

        $this->assertNotNull(getTracestate());
        $this->assertStringStartsWith('ot=th:', (string) getTracestate());
    }
}
