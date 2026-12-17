<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Tracing;

use LogTide\Tracing\Sampler;
use PHPUnit\Framework\TestCase;

final class SamplerTest extends TestCase
{
    public function testThresholdForHalf(): void
    {
        $this->assertSame(1 << 55, Sampler::threshold(0.5));
    }

    public function testRateOneKeepsEverythingAndRateZeroNothing(): void
    {
        $this->assertTrue(Sampler::shouldSample(str_repeat('0', 32), 1.0));
        $this->assertFalse(Sampler::shouldSample(str_repeat('f', 32), 0.0));
    }

    public function testDecisionUsesLastFourteenHexDigits(): void
    {
        // R = 0x80000000000000 equals T for rate 0.5, so it is kept (R >= T)
        $keep = 'aaaaaaaaaaaaaaaaaa' . '80000000000000';
        $drop = 'aaaaaaaaaaaaaaaaaa' . '7fffffffffffff';

        $this->assertTrue(Sampler::shouldSample($keep, 0.5));
        $this->assertFalse(Sampler::shouldSample($drop, 0.5));
    }

    public function testTraceStateCarriesThresholdWithoutTrailingZeros(): void
    {
        $this->assertSame('ot=th:8', Sampler::traceState(0.5));
        $this->assertSame('ot=th:c', Sampler::traceState(0.25));
        $this->assertNull(Sampler::traceState(1.0));
        $this->assertNull(Sampler::traceState(0.0));
    }

    public function testDecisionIsDeterministicPerTraceId(): void
    {
        $traceId = bin2hex(random_bytes(16));
        $first = Sampler::shouldSample($traceId, 0.3);

        for ($i = 0; $i < 5; $i++) {
            $this->assertSame($first, Sampler::shouldSample($traceId, 0.3));
        }
    }

    public function testRatioIsRoughlyRespected(): void
    {
        $kept = 0;
        for ($i = 0; $i < 4000; $i++) {
            if (Sampler::shouldSample(bin2hex(random_bytes(16)), 0.25)) {
                $kept++;
            }
        }

        $this->assertGreaterThan(800, $kept);
        $this->assertLessThan(1200, $kept);
    }
}
