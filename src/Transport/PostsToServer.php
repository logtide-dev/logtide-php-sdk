<?php

declare(strict_types=1);

namespace LogTide\Transport;

use LogTide\Exception\HttpStatusException;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\TimeLimitInterface;

/** @internal what the log and the span transport share */
trait PostsToServer
{
    public function limitTo(?float $seconds): void
    {
        if ($this->httpClient instanceof TimeLimitInterface) {
            $this->httpClient->limitTo($seconds);
        }
    }

    /**
     * @param array<string, string> $headers
     * @throws HttpStatusException when the server refused, however the client says so
     */
    private function post(string $url, array $headers, string $body): void
    {
        try {
            $response = $this->httpClient->post($url, $headers, $body);
        } catch (\Throwable $e) {
            throw HttpStatusException::fromThrowable($e) ?? $e;
        }
        if (!$response->isSuccessful()) {
            throw HttpStatusException::fromResponse($response);
        }
    }
}
