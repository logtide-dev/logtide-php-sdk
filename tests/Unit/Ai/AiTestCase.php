<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use LogTide\Client;
use LogTide\HttpClient\HttpClientInterface;
use LogTide\HttpClient\HttpResponse;
use LogTide\LogtideSdk;
use LogTide\Options;
use LogTide\State\Hub;
use LogTide\Transport\OtlpHttpTransport;
use PHPUnit\Framework\TestCase;

abstract class AiTestCase extends TestCase
{
    protected const MARKER = 'ZZMARKER9731';

    /** Every byte the SDK would have sent. */
    protected object $wire;

    protected Hub $hub;

    protected FakeProvider $provider;

    protected function setUp(): void
    {
        $this->wire = new class implements HttpClientInterface {
            /** @var list<string> */
            public array $bodies = [];

            public function post(string $url, array $headers, string $body): HttpResponse
            {
                $this->bodies[] = $body;

                return new HttpResponse(200, '{}');
            }
        };
        $options = Options::fromArray(['default_integrations' => false, 'service' => 'test']);
        $this->hub = new Hub(new Client($options, new OtlpHttpTransport('http://logtide.test', 'key', $this->wire, $options)));
        LogtideSdk::setCurrentHub($this->hub);
    }

    protected function tearDown(): void
    {
        LogtideSdk::reset();
    }

    protected function exported(): string
    {
        return implode("\n", $this->wire->bodies);
    }

    /**
     * Exported spans with their attributes flattened.
     *
     * @return list<array<string, mixed>>
     */
    protected function spans(): array
    {
        gc_collect_cycles();
        $spans = [];
        foreach ($this->wire->bodies as $body) {
            foreach (json_decode($body, true)['resourceSpans'] as $resource) {
                foreach ($resource['scopeSpans'] as $scope) {
                    foreach ($scope['spans'] as $span) {
                        $span['attrs'] = [];
                        foreach ($span['attributes'] ?? [] as $attribute) {
                            $span['attrs'][$attribute['key']] = self::value($attribute['value']);
                        }
                        $spans[] = $span;
                    }
                }
            }
        }

        return $spans;
    }

    /** @return array<string, mixed> the only exported span */
    protected function span(): array
    {
        $spans = $this->spans();
        $this->assertCount(1, $spans);

        return $spans[0];
    }

    private static function value(array $value): mixed
    {
        return match (array_key_first($value)) {
            'intValue' => (int) $value['intValue'],
            'arrayValue' => array_map(self::value(...), $value['arrayValue']['values']),
            default => reset($value),
        };
    }

    /** @return array<string, mixed> */
    protected static function usageOf(array $span): array
    {
        $usage = [];
        foreach ($span['attrs'] as $key => $value) {
            if (str_starts_with($key, 'gen_ai.usage.')) {
                $usage[substr($key, 13)] = $value;
            }
        }

        return $usage;
    }
}
