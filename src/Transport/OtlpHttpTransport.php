<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Event;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\Options;
use LogTide\Tracing\Span;
use LogTide\Version;

final class OtlpHttpTransport implements TransportInterface
{
    public function __construct(
        private readonly string $apiUrl,
        private readonly string $apiKey,
        private readonly HttpClientInterface $httpClient,
        private readonly Options $options,
    ) {
    }

    public function sendLogs(array $events): void
    {
        // OTLP transport does not handle logs
    }

    public function sendSpans(array $spans): void
    {
        if (empty($spans)) {
            return;
        }

        $payload = $this->buildOtlpPayload($spans);

        $this->httpClient->post(
            "{$this->apiUrl}/v1/otlp/traces",
            [
                'Content-Type' => 'application/json',
                'X-API-Key' => $this->apiKey,
            ],
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    public function flush(): void
    {
    }

    public function close(): void
    {
    }

    private function buildOtlpPayload(array $spans): array
    {
        $groupedByService = [];
        foreach ($spans as $span) {
            $service = $span->getServiceName() ?? $this->options->getService();
            $groupedByService[$service][] = $span;
        }

        $resourceSpans = [];
        foreach ($groupedByService as $service => $serviceSpans) {
            $otlpSpans = [];
            foreach ($serviceSpans as $span) {
                $otlpSpans[] = $this->spanToOtlp($span);
            }

            $resourceSpans[] = [
                'resource' => [
                    'attributes' => $this->buildResourceAttributes($service),
                ],
                'scopeSpans' => [
                    [
                        'scope' => [
                            'name' => Version::SDK_NAME,
                            'version' => Version::SDK_VERSION,
                        ],
                        'spans' => $otlpSpans,
                    ],
                ],
            ];
        }

        return ['resourceSpans' => $resourceSpans];
    }

    private function spanToOtlp(Span $span): array
    {
        // OTLP requires `*UnixNano` fields to be stringified uint64 values.
        // Casting `(string)($float * 1e9)` would emit scientific notation
        // (e.g. "1.7755623882398E+18"), which the backend rejects.
        $otlp = [
            'traceId' => $span->getTraceId(),
            'spanId' => $span->getSpanId(),
            'name' => $span->getOperation(),
            'kind' => $this->mapSpanKind($span->getKind()->value),
            'startTimeUnixNano' => $span->getStartTimeUnixNano(),
            'endTimeUnixNano' => $span->getEndTimeUnixNano() ?? $span->getStartTimeUnixNano(),
            'status' => [
                'code' => $this->mapStatusCode($span->getStatus()->value),
            ],
        ];

        if ($span->getParentSpanId() !== null) {
            $otlp['parentSpanId'] = $span->getParentSpanId();
        }

        if ($span->getTraceState() !== null) {
            $otlp['traceState'] = $span->getTraceState();
        }

        if ($span->getStatusMessage() !== null) {
            $otlp['status']['message'] = $span->getStatusMessage();
        }

        $attributes = $span->getAttributes();
        if (!empty($attributes)) {
            $otlp['attributes'] = $this->toOtlpAttributes($attributes);
        }

        $events = [];
        foreach ($span->getEvents() as $event) {
            $otlpEvent = [
                'timeUnixNano' => (string) $event['timeUnixNano'],
                'name' => $event['name'],
            ];
            $eventAttributes = $this->toOtlpAttributes($event['attributes'] ?? []);
            if ($eventAttributes !== []) {
                $otlpEvent['attributes'] = $eventAttributes;
            }
            $events[] = $otlpEvent;
        }
        if ($events !== []) {
            $otlp['events'] = $events;
        }

        $links = [];
        foreach ($span->getLinks() as $link) {
            $otlpLink = ['traceId' => $link['traceId'], 'spanId' => $link['spanId']];
            $linkAttributes = $this->toOtlpAttributes($link['attributes'] ?? []);
            if ($linkAttributes !== []) {
                $otlpLink['attributes'] = $linkAttributes;
            }
            $links[] = $otlpLink;
        }
        if ($links !== []) {
            $otlp['links'] = $links;
        }

        return $otlp;
    }

    private function buildResourceAttributes(string $service): array
    {
        $attrs = [
            ['key' => 'service.name', 'value' => ['stringValue' => $service]],
        ];

        if ($env = $this->options->getEnvironment()) {
            $attrs[] = ['key' => 'deployment.environment', 'value' => ['stringValue' => $env]];
        }

        if ($release = $this->options->getRelease()) {
            $attrs[] = ['key' => 'service.version', 'value' => ['stringValue' => $release]];
        }

        return $attrs;
    }

    /**
     * @param array<array-key, mixed> $attributes
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private function toOtlpAttributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $value) {
            $converted = $this->toOtlpValue($value);
            if ($converted === null) {
                continue;
            }
            $result[] = [
                'key' => (string) $key,
                'value' => $converted,
            ];
        }
        return $result;
    }

    /** @return array<string, mixed>|null null when the value cannot be represented and is dropped */
    private function toOtlpValue(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return ['stringValue' => $value];
        }
        if (is_bool($value)) {
            return ['boolValue' => $value];
        }
        if (is_int($value)) {
            return ['intValue' => (string) $value];
        }
        if (is_float($value)) {
            // JSON cannot carry NaN or Infinity
            if (is_finite($value)) {
                return ['doubleValue' => $value];
            }
            return ['stringValue' => is_nan($value) ? 'NaN' : ($value > 0 ? 'Infinity' : '-Infinity')];
        }
        if ($value instanceof \BackedEnum) {
            return $this->toOtlpValue($value->value);
        }
        if ($value instanceof \Stringable) {
            return ['stringValue' => (string) $value];
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $values = [];
                foreach ($value as $item) {
                    $converted = $this->toOtlpValue($item);
                    if ($converted !== null) {
                        $values[] = $converted;
                    }
                }
                return ['arrayValue' => ['values' => $values]];
            }
            $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            return ['stringValue' => $json === false ? '' : $json];
        }
        if (is_object($value)) {
            $json = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            return ['stringValue' => $json === false ? get_class($value) : $json];
        }

        return null;
    }
    private function mapSpanKind(string $kind): int
    {
        return match ($kind) {
            'INTERNAL' => 1,
            'SERVER' => 2,
            'CLIENT' => 3,
            'PRODUCER' => 4,
            'CONSUMER' => 5,
            default => 0,
        };
    }

    private function mapStatusCode(string $status): int
    {
        return match ($status) {
            'OK' => 1,
            'ERROR' => 2,
            default => 0,
        };
    }
}
