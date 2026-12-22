<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Event;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\TimeLimitInterface;
use LogTide\Tracing\Span;

final class HttpTransport implements TransportInterface, TimeLimitInterface
{
    use PostsToServer;

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $apiKey,
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    public function sendLogs(array $events): void
    {
        if (empty($events)) {
            return;
        }

        $entries = array_filter(array_map(fn(Event $e) => $e->toJson(), $events), 'is_string');
        $payload = '{"logs":[' . implode(',', $entries) . ']}';

        $this->post(
            "{$this->apiUrl}/api/v1/ingest",
            [
                'Content-Type' => 'application/json',
                'X-API-Key' => $this->apiKey,
            ],
            $payload,
        );
    }

    public function sendSpans(array $spans): void
    {
        // Log transport does not handle spans
    }

    public function flush(): void
    {
        // No internal buffer
    }

    public function close(): void
    {
        // No-op
    }
}
