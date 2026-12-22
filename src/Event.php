<?php

declare(strict_types=1);

namespace LogTide;

use LogTide\Enum\LogLevel;
use LogTide\Util\Json;

final class Event
{
    private string $id;
    private string $time;
    private string $service;
    private LogLevel $level;
    private string $message;
    private array $metadata = [];
    private ?string $traceId = null;
    private ?string $spanId = null;
    private array $tags = [];
    private array $extras = [];
    private array $breadcrumbs = [];
    private ?array $exception = null;
    private ?array $stacktrace = null;
    private ?string $environment = null;
    private ?string $release = null;

    private ?string $frozen = null;

    private ?string $hostname = null;

    /** An entry over this size has its metadata trimmed. */
    private const MAX_BYTES = 102400;

    public function __construct(
        LogLevel $level,
        string $message,
        ?string $service = null,
    ) {
        $this->id = bin2hex(random_bytes(16));
        // Logtide's backend uses Zod's strict `z.string().datetime()`, which only
        // accepts ISO 8601 strings ending in `Z` (UTC). Numeric offsets such as
        // `+00:00` produced by `format('c')` are rejected with HTTP 400.
        $this->time = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
            ->format('Y-m-d\TH:i:s.v\Z');
        $this->level = $level;
        $this->message = $message;
        $this->service = $service ?? 'unknown';
    }

    public static function createLog(LogLevel $level, string $message, ?string $service = null): self
    {
        return new self($level, $message, $service);
    }

    public static function createError(\Throwable $exception, ?string $service = null): self
    {
        return new self(LogLevel::ERROR, $exception->getMessage(), $service);
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTime(): string
    {
        return $this->time;
    }

    public function setTime(string $time): void
    {
        $this->time = $time;
    }

    public function getService(): string
    {
        return $this->service;
    }

    public function setService(string $service): void
    {
        $this->service = $service;
    }

    public function getLevel(): LogLevel
    {
        return $this->level;
    }

    public function setLevel(LogLevel $level): void
    {
        $this->level = $level;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function setMessage(string $message): void
    {
        $this->message = $message;
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function setMetadata(array $metadata): void
    {
        $this->metadata = $metadata;
    }

    public function addMetadata(string $key, mixed $value): void
    {
        $this->metadata[$key] = $value;
    }

    public function getTraceId(): ?string
    {
        return $this->traceId;
    }

    public function setTraceId(?string $traceId): void
    {
        $this->traceId = $traceId;
    }

    public function getSpanId(): ?string
    {
        return $this->spanId;
    }

    public function setSpanId(?string $spanId): void
    {
        $this->spanId = $spanId;
    }

    public function getTags(): array
    {
        return $this->tags;
    }

    public function setTags(array $tags): void
    {
        $this->tags = $tags;
    }

    public function getExtras(): array
    {
        return $this->extras;
    }

    public function setExtras(array $extras): void
    {
        $this->extras = $extras;
    }

    public function getBreadcrumbs(): array
    {
        return $this->breadcrumbs;
    }

    public function setBreadcrumbs(array $breadcrumbs): void
    {
        $this->breadcrumbs = $breadcrumbs;
    }

    public function getException(): ?array
    {
        return $this->exception;
    }

    public function setException(?array $exception): void
    {
        $this->exception = $exception;
    }

    public function getStacktrace(): ?array
    {
        return $this->stacktrace;
    }

    public function setStacktrace(?array $stacktrace): void
    {
        $this->stacktrace = $stacktrace;
    }

    public function getEnvironment(): ?string
    {
        return $this->environment;
    }

    public function setEnvironment(?string $environment): void
    {
        $this->environment = $environment;
    }

    public function getHostname(): ?string
    {
        return $this->hostname;
    }

    public function setHostname(?string $hostname): void
    {
        $this->hostname = $hostname;
    }

    public function getRelease(): ?string
    {
        return $this->release;
    }

    public function setRelease(?string $release): void
    {
        $this->release = $release;
    }

    /**
     * Writes the entry down as it is now, so that it can be sent however late. Null when it cannot
     * be written at all.
     *
     * @internal
     */
    public function freeze(): ?string
    {
        $json = $this->encode();
        if ($json !== null && strlen($json) > self::MAX_BYTES) {
            $json = $this->trimmed() ?? $json;
        }

        return $this->frozen = $json;
    }

    /** @internal the entry as JSON: what freeze() wrote, else the entry as it is */
    public function toJson(): ?string
    {
        return $this->frozen ?? $this->encode();
    }

    private function encode(): ?string
    {
        $data = $this->toArray();
        $data['metadata'] = Json::clean($data['metadata']);

        return Json::encode($data);
    }

    /** The entry with long values of its metadata cut, shorter and shorter until it fits. */
    private function trimmed(): ?string
    {
        $data = $this->toArray();
        $metadata = (array) Json::clean($data['metadata']);
        $metadata['_truncated'] = true;
        // long values are cut first, then the outermost frames of the traces go. Traces are never
        // cut inside: a shortened file path would put the error in another group.
        foreach ([[8192, 100], [1024, 100], [128, 100], [128, 50], [128, 25], [128, 10]] as [$max, $frames]) {
            $data['metadata'] = self::cut($metadata, $max, $frames);
            $json = Json::encode($data);
            if ($json !== null && strlen($json) <= self::MAX_BYTES) {
                return $json;
            }
        }
        $kept = array_intersect_key($metadata, ['exception' => true, 'stacktrace' => true, 'sdk' => true]);
        $data['metadata'] = ['_truncated' => true] + self::cut($kept, 128, 5);

        return Json::encode($data);
    }

    private static function cut(mixed $value, int $max, int $frames): mixed
    {
        if (is_string($value)) {
            return strlen($value) > $max ? substr($value, 0, $max) : $value;
        }
        if ($value instanceof \stdClass) {
            return (object) self::cut((array) $value, $max, $frames);
        }
        if (!is_array($value)) {
            return $value;
        }
        $result = [];
        foreach ($value as $key => $item) {
            $result[$key] = $key === 'stacktrace' && is_array($item) && array_is_list($item)
                ? array_slice($item, 0, $frames)
                : self::cut($item, $max, $frames);
        }

        return $result;
    }

    public function toArray(): array
    {
        $meta = $this->buildMetadata();

        $data = [
            'time' => $this->time,
            'service' => $this->service,
            'level' => $this->level->value,
            'message' => $this->message,
            // Logtide's `metadata` field is `z.record(z.unknown())` — it must be
            // a JSON object. PHP serializes an empty array to `[]`, which Zod
            // rejects as "Expected object, received array". An empty stdClass
            // forces `{}` so default `captureLog(...)` calls validate cleanly.
            'metadata' => $meta === [] ? new \stdClass() : $meta,
        ];

        if ($this->hostname !== null && $this->hostname !== '') {
            $data['hostname'] = $this->hostname;
        }

        if ($this->traceId !== null) {
            $data['trace_id'] = $this->traceId;
        }

        if ($this->spanId !== null) {
            $data['span_id'] = $this->spanId;
        }

        return $data;
    }

    private function buildMetadata(): array
    {
        $meta = $this->metadata;

        if (!empty($this->tags)) {
            $meta['tags'] = $this->tags;
        }

        if (!empty($this->extras)) {
            $meta['extra'] = $this->extras;
        }

        if ($this->exception !== null) {
            $meta['exception'] = $this->exception;
        }

        if ($this->stacktrace !== null) {
            $meta['stacktrace'] = $this->stacktrace;
        }

        if (!empty($this->breadcrumbs)) {
            $meta['breadcrumbs'] = $this->breadcrumbs;
        }

        if ($this->environment !== null) {
            $meta['environment'] = $this->environment;
        }

        if ($this->release !== null) {
            $meta['release'] = $this->release;
        }

        // SDK identity stamp (spec 003 §3); caller-provided value wins
        if (!isset($meta['sdk'])) {
            $meta['sdk'] = ['name' => Version::SDK_NAME, 'version' => Version::SDK_VERSION];
        }

        return $meta;
    }
}
