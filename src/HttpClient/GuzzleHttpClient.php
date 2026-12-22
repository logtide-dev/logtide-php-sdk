<?php

declare(strict_types=1);

namespace LogTide\HttpClient;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

final class GuzzleHttpClient implements HttpClientInterface, TimeLimitInterface
{
    private ?float $limit = null;

    private readonly Client $client;

    public function __construct(private readonly float $timeout = 30.0, private readonly float $connectTimeout = 10.0)
    {
        $this->client = new Client([
            'timeout' => $timeout,
            'connect_timeout' => $connectTimeout,
            // the transport decides what a status means
            'http_errors' => false,
        ]);
    }

    public function limitTo(?float $seconds): void
    {
        $this->limit = $seconds;
    }

    public function post(string $url, array $headers, string $body): HttpResponse
    {
        try {
            $response = $this->client->post($url, [
                'headers' => $headers,
                'body' => $body,
            ] + ($this->limit === null ? [] : [
                'timeout' => max(0.001, min($this->timeout, $this->limit)),
                'connect_timeout' => max(0.001, min($this->connectTimeout, $this->limit)),
            ]));

            return new HttpResponse(
                $response->getStatusCode(),
                $response->getBody()->getContents(),
                $response->getHeaders(),
            );
        } catch (GuzzleException $e) {
            throw new \RuntimeException("HTTP request failed: {$e->getMessage()}", 0, $e);
        }
    }
}
