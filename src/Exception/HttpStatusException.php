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
        $retryAfter = null;
        foreach ($response->headers as $name => $value) {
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

        return new self($response->statusCode, $retryAfter);
    }
}
