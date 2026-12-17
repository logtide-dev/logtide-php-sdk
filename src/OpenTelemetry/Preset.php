<?php

declare(strict_types=1);

namespace LogTide\OpenTelemetry;

use LogTide\Dsn;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Time\ClockFactory;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

/**
 * Sets up the official OpenTelemetry SDK to export traces to LogTide. Needs
 * open-telemetry/api, open-telemetry/sdk and open-telemetry/exporter-otlp
 * (plus a PSR-18 client such as guzzlehttp/guzzle).
 */
final class Preset
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed> $config dsn or api_url + api_key, service, environment, release,
     *     traces_sample_rate (0.0 to 1.0), set_global (default true), timeout (seconds)
     */
    public static function configureTracing(array $config): TracerProvider
    {
        if (!class_exists(TracerProvider::class) || !class_exists(SpanExporter::class)) {
            throw new \RuntimeException(
                'OpenTelemetry is required for the tracing preset. '
                . 'Install it with: composer require open-telemetry/sdk open-telemetry/exporter-otlp open-telemetry/api',
            );
        }

        $apiUrl = $config['api_url'] ?? null;
        $apiKey = $config['api_key'] ?? null;
        if (!empty($config['dsn'])) {
            $dsn = Dsn::parse($config['dsn']);
            $apiUrl = $apiUrl ?: $dsn->apiUrl;
            $apiKey = $apiKey ?: $dsn->apiKey;
        }
        if (empty($apiUrl) || empty($apiKey)) {
            throw new \InvalidArgumentException('Either dsn or api_url + api_key must be provided');
        }

        $service = (string) ($config['service'] ?? '');
        if ($service === '') {
            throw new \InvalidArgumentException('service is required');
        }

        $rate = (float) ($config['traces_sample_rate'] ?? 1.0);
        if ($rate < 0.0 || $rate > 1.0) {
            throw new \InvalidArgumentException('traces_sample_rate must be between 0.0 and 1.0');
        }

        $attributes = ['service.name' => $service];
        if (!empty($config['environment'])) {
            $attributes['deployment.environment'] = $config['environment'];
        }
        if (!empty($config['release'])) {
            $attributes['service.version'] = $config['release'];
        }

        $transport = (new OtlpHttpTransportFactory())->create(
            rtrim($apiUrl, '/') . '/v1/otlp/traces',
            'application/x-protobuf',
            ['X-API-Key' => $apiKey],
            null,
            (float) ($config['timeout'] ?? 10.0),
        );

        $provider = new TracerProvider(
            [new BatchSpanProcessor(new SpanExporter(new ResponseIgnoringTransport($transport)), ClockFactory::getDefault())],
            new ParentBased(new LogtideSampler($rate)),
            ResourceInfoFactory::defaultResource()->merge(ResourceInfo::create(Attributes::create($attributes))),
        );

        if ($config['set_global'] ?? true) {
            Sdk::builder()
                ->setTracerProvider($provider)
                ->setPropagator(TraceContextPropagator::getInstance())
                ->setAutoShutdown(true)
                ->buildAndRegisterGlobal();
        }

        Bridge::enable();

        return $provider;
    }

    /** True once configureTracing() ran: the SDK's middleware then adopts the active OpenTelemetry span. */
    public static function isEnabled(): bool
    {
        return Bridge::isEnabled();
    }

    /** Stops routing the SDK's spans to OpenTelemetry (mainly for tests). */
    public static function disable(): void
    {
        Bridge::disable();
    }
}
