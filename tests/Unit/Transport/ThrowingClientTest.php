<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Transport;

use GuzzleHttp\Psr7\Response;
use LogTide\Enum\LogLevel;
use LogTide\Event;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\HttpResponse;
use LogTide\Options;
use LogTide\Transport\BatchTransport;
use LogTide\Transport\HttpTransport;
use LogTide\Transport\NullTransport;
use PHPUnit\Framework\TestCase;

/** A client of the application's own may throw on a refusal instead of returning it. */
final class ThrowingClientTest extends TestCase
{
    /** @return array<string, array{0: \Throwable, 1: int, 2: int}> what it throws, then dropped and kept */
    public static function errors(): array
    {
        $withResponse = static fn (int $status): \Throwable => new \GuzzleHttp\Exception\BadResponseException(
            'refused',
            new \GuzzleHttp\Psr7\Request('POST', 'http://logs.test'),
            new Response($status),
        );
        $withMethod = new class extends \RuntimeException {
            public function getStatusCode(): int
            {
                return 401;
            }
        };

        return [
            'a response, 401' => [$withResponse(401), 2, 0],
            'a response, 503' => [$withResponse(503), 0, 2],
            'a status method' => [$withMethod, 2, 0],
            'the code' => [new \RuntimeException('Bad request', 400), 2, 0],
            'a code that is no status' => [new \RuntimeException('curl error', 7), 0, 2],
        ];
    }

    /** @dataProvider errors */
    public function testTheStatusItCarriesCounts(\Throwable $error, int $dropped, int $kept): void
    {
        $client = new class ($error) implements HttpClientInterface {
            public function __construct(private readonly \Throwable $error)
            {
            }

            public function post(string $url, array $headers, string $body): HttpResponse
            {
                throw $this->error;
            }
        };
        $transport = new BatchTransport(
            new HttpTransport('http://logs.test', 'key', $client),
            new NullTransport(),
            Options::fromArray(['batch_size' => 2]),
        );

        $transport->sendLogs([Event::createLog(LogLevel::INFO, 'a'), Event::createLog(LogLevel::INFO, 'b')]);

        $metrics = $transport->getMetrics();
        $this->assertSame([$dropped, $kept], [$metrics['logs_dropped'], $metrics['buffer_size']]);
    }
}
