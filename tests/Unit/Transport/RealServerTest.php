<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Transport;

use LogTide\Enum\LogLevel;
use LogTide\Event;
use LogTide\HttpClient\CurlHttpClient;
use LogTide\HttpClient\GuzzleHttpClient;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\Options;
use LogTide\Tests\Unit\Ai\FakeProvider;
use LogTide\Transport\BatchTransport;
use LogTide\Transport\HttpTransport;
use LogTide\Transport\NullTransport;
use PHPUnit\Framework\TestCase;

/** The same rules through the two real HTTP clients and real sockets. */
final class RealServerTest extends TestCase
{
    /** @return array<string, array{0: class-string<HttpClientInterface>}> */
    public static function clients(): array
    {
        return ['curl' => [CurlHttpClient::class], 'guzzle' => [GuzzleHttpClient::class]];
    }

    private function skipWithout(string $client): void
    {
        if ($client === CurlHttpClient::class && !function_exists('curl_init')) {
            $this->markTestSkipped('needs ext-curl');
        }
    }

    /**
     * @dataProvider clients
     * @param class-string<HttpClientInterface> $client
     */
    public function testARequestCanBeGivenLessTime(string $client): void
    {
        $this->skipWithout($client);
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $http = new $client(30.0, 30.0);
        $this->assertInstanceOf(\LogTide\HttpClient\TimeLimitInterface::class, $http);
        $http->limitTo(0.5);
        $start = microtime(true);
        try {
            $http->post('http://' . stream_socket_get_name($silent, false), [], '{}');
            $this->fail('expected a timeout');
        } catch (\RuntimeException) {
        }

        $this->assertLessThan(3.0, microtime(true) - $start);
        fclose($silent);
    }

    private function transport(string $client, string $url, array $config = []): BatchTransport
    {
        return new BatchTransport(
            new HttpTransport($url, 'key', new $client(1.0, 1.0)),
            new NullTransport(),
            Options::fromArray($config + ['batch_size' => 2, 'retry_delay_ms' => 0]),
        );
    }

    private static function two(BatchTransport $transport): void
    {
        $transport->sendLogs([Event::createLog(LogLevel::INFO, 'a'), Event::createLog(LogLevel::INFO, 'b')]);
    }

    /**
     * @dataProvider clients
     * @param class-string<HttpClientInterface> $client
     */
    public function testStatusesAreTold(string $client): void
    {
        $this->skipWithout($client);
        $server = FakeProvider::start();
        foreach ([503 => [0, 2], 429 => [0, 2], 401 => [2, 0], 400 => [2, 0], 413 => [2, 0]] as $status => [$dropped, $kept]) {
            $server->reset();
            $server->push('{}', $status, $status === 429 ? ['Retry-After' => '40'] : []);
            $transport = $this->transport($client, $server->url);
            self::two($transport);
            $metrics = $transport->getMetrics();
            $this->assertSame([$dropped, $kept, 0], [$metrics['logs_dropped'], $metrics['buffer_size'], $metrics['logs_sent']], "status {$status}");
        }
        // and back
        $server->reset();
        $server->push('{}', 503);
        $server->push('{}', 200);
        $transport = $this->transport($client, $server->url);
        self::two($transport);
        $transport->flush();
        $this->assertSame(2, $transport->getMetrics()['logs_sent']);
    }

    /**
     * @dataProvider clients
     * @param class-string<HttpClientInterface> $client
     */
    public function testRefusedAndSilentServersKeepTheBatch(string $client): void
    {
        $this->skipWithout($client);
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        foreach (['http://127.0.0.1:1', 'http://' . stream_socket_get_name($silent, false)] as $url) {
            $transport = $this->transport($client, $url);
            $start = microtime(true);
            self::two($transport);

            $this->assertLessThan(4.0, microtime(true) - $start);
            $this->assertSame(2, $transport->getMetrics()['buffer_size']);
            $this->assertSame(1, $transport->getMetrics()['errors']);
        }
        fclose($silent);
    }
}
