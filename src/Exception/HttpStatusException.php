<?php

declare(strict_types=1);

namespace LogTide\Exception;

use LogTide\HttpClient\HttpResponse;

/** The server answered, and not with success. */
class HttpStatusException extends LogtideException
{
    public function __construct(
        public readonly int $statusCode,
        public readonly ?float $retryAfter = null,
    ) {
        parent::__construct("HTTP {$statusCode}");
    }

    public static function fromResponse(HttpResponse $response): self
    {
        return new self($response->statusCode, self::retryAfterOf($response->headers));
    }

    /**
     * For a client that throws on a refusal: the status the exception carries, in a response, a
     * getStatusCode() method or its code. Null when it carries none.
     */
    public static function fromThrowable(\Throwable $error): ?self
    {
        try {
            $status = null;
            $headers = [];
            $response = method_exists($error, 'getResponse') ? $error->getResponse() : null;
            if (is_object($response) && method_exists($response, 'getStatusCode')) {
                $status = $response->getStatusCode();
                if (method_exists($response, 'getHeaders')) {
                    // false: Symfony's responses would otherwise throw here
                    $headers = (array) $response->getHeaders(false);
                }
            } elseif (method_exists($error, 'getStatusCode')) {
                $status = $error->getStatusCode();
            }
            $status ??= $error->getCode();

            return is_int($status) && $status >= 400 && $status <= 599
                ? new self($status, self::retryAfterOf($headers))
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param array<array-key, mixed> $headers */
    private static function retryAfterOf(array $headers): ?float
    {
        $retryAfter = null;
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) !== 'retry-after') {
                continue;
            }
            $value = trim((string) (is_array($value) ? ($value[0] ?? '') : $value));
            if (ctype_digit($value)) {
                $retryAfter = (float) $value;
            } elseif (($date = strtotime($value)) !== false) {
                $retryAfter = (float) max(0, $date - time());
            }
        }

        return $retryAfter;
    }
}
