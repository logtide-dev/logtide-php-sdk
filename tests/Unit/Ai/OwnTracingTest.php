<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

use function LogTide\wrapAnthropic;

/**
 * anthropic-ai/sdk has spans of its own when an OpenTelemetry tracer provider is registered.
 * `openTelemetry: false` on the client turns them off, so the call is counted once.
 */
final class OwnTracingTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    /** @return array<string, array{0: bool, 1: int}> */
    public static function settings(): array
    {
        return ['their spans off' => [false, 0], 'their spans on' => [true, 1]];
    }

    /** @dataProvider settings */
    public function testTheClientsOwnSpans(bool $on, int $theirs): void
    {
        if (!class_exists(TracerProvider::class) || !class_exists(\Anthropic\Client::class)) {
            $this->markTestSkipped('needs anthropic-ai/sdk and the OpenTelemetry SDK');
        }
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor($exporter));
        $scope = Configurator::create()->withTracerProvider($tracerProvider)->activate();
        $parent = $this->hub->startSpan('request');
        try {
            $client = wrapAnthropic(new \Anthropic\Client(
                apiKey: 'k',
                baseUrl: $this->provider->url,
                openTelemetry: $on ? null : false,
            ));
            $this->provider->json(self::messageBody());

            $client->messages->create(...self::ask());
        } finally {
            $scope->detach();
            Globals::reset();
        }

        // their span is current while the request leaves: ours must not hang from it
        $this->assertSame($parent->getSpanId(), $this->span()['parentSpanId']);
        $this->assertCount($theirs, $exporter->getSpans());
    }
}
