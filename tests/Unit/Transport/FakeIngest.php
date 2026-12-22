<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Transport;

use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\HttpResponse;

/** A server in memory that can be taken away, refuse, and come back. It runs on a virtual clock. */
final class FakeIngest implements HttpClientInterface
{
    /** Virtual seconds. */
    public float $now = 1000.0;

    /** @var 'up'|'down'|'silent'|int the status every request gets, or how the server fails */
    public string|int $mode = 'up';

    /** @var array<string, list<string>> */
    public array $headers = [];

    /** @var list<array{at: float, url: string, body: string, entries: list<string>}> every request made */
    public array $requests = [];

    /** @var list<string> messages (or span names) accepted, in order */
    public array $received = [];

    /** A message the server refuses, with the status it answers. */
    public ?string $poison = null;

    public int $poisonStatus = 400;

    public float $timeout = 5.0;

    public ?\Closure $during = null;

    private int $inFlight = 0;

    public int $overlaps = 0;

    public function post(string $url, array $headers, string $body): HttpResponse
    {
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $entries = isset($decoded['logs'])
            ? array_column($decoded['logs'], 'message')
            : array_merge([], ...array_map(
                static fn (array $r): array => array_column($r['scopeSpans'][0]['spans'], 'name'),
                $decoded['resourceSpans'],
            ));
        $this->requests[] = ['at' => $this->now, 'url' => $url, 'body' => $body, 'entries' => $entries];
        $this->overlaps += $this->inFlight > 0 ? 1 : 0;
        $this->inFlight++;
        try {
            if ($this->during !== null) {
                ($this->during)();
            }
            if ($this->mode === 'down') {
                throw new \RuntimeException('connection refused');
            }
            if ($this->mode === 'silent') {
                $this->now += $this->timeout;
                throw new \RuntimeException('timed out');
            }
            if (is_int($this->mode)) {
                return new HttpResponse($this->mode, '{}', $this->headers);
            }
            if (count($entries) > 1000) {
                return new HttpResponse(400, '{}');
            }
            if ($this->poison !== null && in_array($this->poison, $entries, true)) {
                return new HttpResponse($this->poisonStatus, '{}');
            }
            array_push($this->received, ...$entries);

            return new HttpResponse(200, '{}');
        } finally {
            $this->inFlight--;
        }
    }
}
