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
 * anthropic-ai/sdk has spans of its own when an OpenTelemetry tracer provider is registered. The
 * wrapped copy turns them off, so a call is counted once, unless keep_client_telemetry is set.
 */
final class OwnTracingTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    /** @return array<string, array{0: array<string, mixed>, 1: int}> */
    public static function settings(): array
    {
        return ['default' => [[], 0], 'kept' => [['keep_client_telemetry' => true], 1]];
    }

    /**
     * @dataProvider settings
     * @param array<string, mixed> $options
     */
    public function testTheClientsOwnSpans(array $options, int $theirs): void
    {
        if (!class_exists(TracerProvider::class) || !class_exists(\Anthropic\Client::class)) {
            $this->markTestSkipped('needs anthropic-ai/sdk and the OpenTelemetry SDK');
        }
        $exporter = new InMemoryExporter();
        $tracerProvider = new TracerProvider(new SimpleSpanProcessor($exporter));
        $scope = Configurator::create()->withTracerProvider($tracerProvider)->activate();
        $parent = $this->hub->startSpan('request');
        try {
            $original = new \Anthropic\Client(apiKey: 'k', baseUrl: $this->provider->url);
            $client = wrapAnthropic($original, $options);
            $this->provider->json(self::messageBody());

            $client->messages->create(...self::ask());
            $client->beta->messages->create(...self::ask());
            $fromWrapped = count($exporter->getSpans());
            $original->messages->create(...self::ask());
            $fromOriginal = count($exporter->getSpans()) - $fromWrapped;
        } finally {
            $scope->detach();
            Globals::reset();
        }

        $spans = $this->spans();
        $this->assertCount(2, $spans);
        // a span of theirs that is current while the request leaves is not our parent
        $this->assertSame($parent->getSpanId(), $spans[0]['parentSpanId']);
        $this->assertSame(2 * $theirs, $fromWrapped);
        $this->assertSame(1, $fromOriginal, 'the original client is not changed');
    }
}
