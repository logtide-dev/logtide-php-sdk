<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Event;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\TimeLimitInterface;
use LogTide\Options;
use LogTide\Tracing\Span;
use LogTide\Util\Json;
use LogTide\Version;

final class OtlpHttpTransport implements TransportInterface, TimeLimitInterface
{
    use PostsToServer;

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

        $this->post(
            "{$this->apiUrl}/v1/otlp/traces",
            [
                'Content-Type' => 'application/json',
                'X-API-Key' => $this->apiKey,
            ],
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR),
        );
    }

    /**
     * Bytes the span takes in a request, null when it cannot be written.
     *
     * @internal
     */
    public static function sizeOf(Span $span): ?int
    {
        try {
            $json = Json::encode(self::spanToOtlp($span));
        } catch (\Throwable) {
            return null;
        }

        return $json === null ? null : strlen($json);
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
                $otlpSpans[] = self::spanToOtlp($span);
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

    private static function spanToOtlp(Span $span): array
    {
        // OTLP requires `*UnixNano` fields to be stringified uint64 values.
        // Casting `(string)($float * 1e9)` would emit scientific notation
        // (e.g. "1.7755623882398E+18"), which the backend rejects.
        $otlp = [
            'traceId' => $span->getTraceId(),
            'spanId' => $span->getSpanId(),
            'name' => $span->getOperation(),
            'kind' => self::mapSpanKind($span->getKind()->value),
            'startTimeUnixNano' => $span->getStartTimeUnixNano(),
            'endTimeUnixNano' => $span->getEndTimeUnixNano() ?? $span->getStartTimeUnixNano(),
            'status' => [
                'code' => self::mapStatusCode($span->getStatus()->value),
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
            $otlp['attributes'] = self::toOtlpAttributes($attributes);
        }

        $events = [];
        foreach ($span->getEvents() as $event) {
            $otlpEvent = [
                'timeUnixNano' => (string) $event['timeUnixNano'],
                'name' => $event['name'],
            ];
            $eventAttributes = self::toOtlpAttributes($event['attributes'] ?? []);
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
            $linkAttributes = self::toOtlpAttributes($link['attributes'] ?? []);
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

        if (($hostname = $this->options->getHostname()) !== null) {
            $attrs[] = ['key' => 'host.name', 'value' => ['stringValue' => $hostname]];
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
    private static function toOtlpAttributes(array $attributes): array
    {
        $result = [];
        foreach ($attributes as $key => $value) {
            $converted = self::toOtlpValue($value);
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
    private static function toOtlpValue(mixed $value, int $depth = 0): ?array
    {
        // a list that holds itself has no end
        if ($depth > 16) {
            return ['stringValue' => '[circular]'];
        }
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return ['stringValue' => Json::text($value)];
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
        if ($value instanceof \DateTimeInterface) {
            return ['stringValue' => $value->format('Y-m-d\TH:i:s.uP')];
        }
        if ($value instanceof \Closure) {
            return ['stringValue' => Json::function($value)];
        }
        if ($value instanceof \BackedEnum) {
            return self::toOtlpValue($value->value, $depth + 1);
        }
        if ($value instanceof \Stringable) {
            try {
                return ['stringValue' => (string) $value];
                // jsonSerialize() and __toString() are the application's and may throw
                // @phpstan-ignore-next-line
            } catch (\Throwable) {
                return ['stringValue' => '[unreadable]'];
            }
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $values = [];
                foreach ($value as $item) {
                    $converted = self::toOtlpValue($item, $depth + 1);
                    if ($converted !== null) {
                        $values[] = $converted;
                    }
                }
                return ['arrayValue' => ['values' => $values]];
            }
            return ['stringValue' => self::json($value) ?? ''];
        }
        if (is_object($value)) {
            return ['stringValue' => self::json($value) ?? get_class($value)];
        }

        return null;
    }
    private static function json(mixed $value): ?string
    {
        try {
            $json = json_encode(Json::clean($value), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            // jsonSerialize() and __toString() are the application's and may throw
            // @phpstan-ignore-next-line
        } catch (\Throwable) {
            return '[unreadable]';
        }

        return $json === false ? null : $json;
    }

    private static function mapSpanKind(string $kind): int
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

    private static function mapStatusCode(string $status): int
    {
        return match ($status) {
            'OK' => 1,
            'ERROR' => 2,
            default => 0,
        };
    }
}
