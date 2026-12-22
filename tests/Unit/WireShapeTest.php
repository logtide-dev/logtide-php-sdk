<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit;

use LogTide\Client;
use LogTide\Enum\LogLevel;
use LogTide\Event;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\HttpResponse;
use LogTide\Options;
use LogTide\Serializer\ErrorSerializer;
use LogTide\State\Scope;
use LogTide\Tracing\Span;
use LogTide\Transport\BatchTransport;
use LogTide\Transport\HttpTransport;
use LogTide\Transport\OtlpHttpTransport;
use PHPUnit\Framework\TestCase;

/** What a value looks like by the time it is on the wire. */
final class WireShapeTest extends TestCase
{
    private object $wire;

    protected function setUp(): void
    {
        $this->wire = new class implements HttpClientInterface {
            /** @var array<string, list<string>> */
            public array $bodies = [];

            public function post(string $url, array $headers, string $body): HttpResponse
            {
                $this->bodies[basename($url)][] = $body;

                return new HttpResponse(200, '{}');
            }
        };
    }

    private function client(array $config = []): Client
    {
        $options = Options::fromArray($config + ['service' => 's']);

        return new Client($options, new BatchTransport(
            new HttpTransport('http://logs.test', 'k', $this->wire),
            new OtlpHttpTransport('http://logs.test', 'k', $this->wire, $options),
            $options,
        ));
    }

    /** @return array<string, mixed> the one log entry sent */
    private function entry(array $metadata, array $config = []): array
    {
        $client = $this->client($config);
        $client->captureLog(LogLevel::INFO, 'm', $metadata, new Scope());
        $client->flush();
        $body = $this->wire->bodies['ingest'];

        return json_decode((string) end($body), true)['logs'][0];
    }

    private static function boom(): never
    {
        throw new \RuntimeException('boom', 1, new \LogicException('root'));
    }

    public function testFramesGoFromTheOutermostAndSayTheLanguage(): void
    {
        try {
            self::boom();
        } catch (\RuntimeException $e) {
        }

        $serialized = ErrorSerializer::serialize($e);

        $functions = array_column($serialized['stacktrace'], 'function');
        $this->assertSame('boom', end($functions));
        $this->assertSame('php', $serialized['language']);
        $this->assertSame('php', $serialized['cause']['language']);
        $this->assertSame('php', ErrorSerializer::serializePhpError(E_WARNING, 'w', 'f', 1)['language']);
    }

    public function testAnExceptionInMetadataIsWrittenOut(): void
    {
        $metadata = $this->entry(['exception' => new \DomainException('bad thing')])['metadata'];

        $this->assertSame('DomainException', $metadata['exception']['type']);
        $this->assertSame('bad thing', $metadata['exception']['message']);
        $this->assertSame('php', $metadata['exception']['language']);
    }

    public function testValuesJsonHasNoShapeFor(): void
    {
        $circular = ['name' => 'loop'];
        $circular['self'] = &$circular;
        $metadata = $this->entry([
            'circ' => $circular,
            'bytes' => "\x00\x01\xff",
            'text' => 'héllo 日本語 🚀',
            'date' => new \DateTimeImmutable('2026-01-02T03:04:05.678901+02:00'),
            'mutable' => new \DateTime('2026-01-02T03:04:05Z'),
            'big' => 9007199254740993,
            'negative' => PHP_INT_MIN,
            'safe' => 9007199254740991,
            'fn' => static fn () => 1,
            'callable' => \Closure::fromCallable('strlen'),
        ])['metadata'];

        $this->assertSame(['name' => 'loop', 'self' => '[circular]'], $metadata['circ']);
        $this->assertSame('[binary, 3 bytes]', $metadata['bytes']);
        $this->assertSame('héllo 日本語 🚀', $metadata['text']);
        $this->assertSame('2026-01-02T03:04:05.678901+02:00', $metadata['date']);
        $this->assertSame('2026-01-02T03:04:05.000000+00:00', $metadata['mutable']);
        $this->assertSame('9007199254740993', $metadata['big']);
        $this->assertSame((string) PHP_INT_MIN, $metadata['negative']);
        $this->assertSame(9007199254740991, $metadata['safe']);
        $this->assertStringStartsWith('[function ', $metadata['fn']);
        $this->assertStringContainsString('WireShapeTest.php:', $metadata['fn']);
        $this->assertSame('[function strlen]', $metadata['callable']);
    }

    public function testTheSameValuesAsSpanAttributes(): void
    {
        $client = $this->client();
        $span = new Span('s');
        $span->setAttribute('when', new \DateTimeImmutable('2026-01-02T03:04:05Z'));
        $span->setAttribute('bytes', "\x00\xff");
        $span->setAttribute('fn', static fn () => 1);
        $span->setAttribute('list', [new \DateTimeImmutable('2026-01-02T03:04:05Z'), "\xff"]);
        $client->finishSpan($span);
        $client->flush();

        $body = $this->wire->bodies['traces'][0];
        $this->assertStringContainsString('2026-01-02T03:04:05.000000+00:00', str_replace('\/', '/', $body));
        $this->assertStringContainsString('[binary, 2 bytes]', $body);
        $this->assertStringContainsString('[binary, 1 bytes]', $body);
        $this->assertStringContainsString('[function ', $body);
    }

    public function testTheHostNameIsAFieldOfTheLogAndOfTheResource(): void
    {
        $client = $this->client(['hostname' => 'web-01', 'default_integrations' => false]);
        $client->captureLog(LogLevel::INFO, 'm', [], new Scope());
        $client->finishSpan(new Span('s'));
        $client->flush();

        $entry = json_decode($this->wire->bodies['ingest'][0], true)['logs'][0];
        $this->assertSame('web-01', $entry['hostname']);
        $this->assertSame('web-01', $entry['metadata']['server_name']);
        $resource = json_decode($this->wire->bodies['traces'][0], true)['resourceSpans'][0]['resource']['attributes'];
        $this->assertContains(['key' => 'host.name', 'value' => ['stringValue' => 'web-01']], $resource);
    }

    public function testTheHostNameDefaultsToTheMachineAndCanBeTurnedOff(): void
    {
        $this->assertSame(gethostname(), $this->entry([])['hostname']);
        $this->assertSame('old', $this->entry([], ['server_name' => 'old'])['hostname']);
        $this->assertSame('new', $this->entry([], ['server_name' => 'old', 'hostname' => 'new'])['hostname']);
        $off = $this->entry([], ['hostname' => '']);
        $this->assertArrayNotHasKey('hostname', $off);
        $this->assertArrayNotHasKey('server_name', $off['metadata']);
    }

    public function testTheClientTellsWhatWasDelivered(): void
    {
        $client = $this->client();
        $client->captureLog(LogLevel::INFO, 'm', [], new Scope());
        $client->flush();

        $this->assertSame(1, $client->getMetrics()['logs_sent']);
    }
}
