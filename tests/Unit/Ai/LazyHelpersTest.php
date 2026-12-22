<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use Anthropic\Lib\Tools\BetaRunnableTool;

use function LogTide\withConversation;
use function LogTide\wrapAnthropic;

/**
 * A15. openai-php/client has no stream, parse or tool runner helpers; its only lazy object is
 * the StreamResponse covered by StreamsTest. The Anthropic lazy helpers are the tool runner and
 * the message thread, both under beta.messages.
 */
final class LazyHelpersTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    private function toolTurn(): array
    {
        return self::messageBody([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ping', 'input' => ['n' => 1]]], stop: 'tool_use');
    }

    private static function tool(): BetaRunnableTool
    {
        return new BetaRunnableTool(
            ['name' => 'ping', 'description' => 'ping', 'input_schema' => ['type' => 'object', 'properties' => new \stdClass()]],
            static fn (array $input): string => 'pong',
        );
    }

    private function assertConversation(string $id, int $count, ?string $parent = null): void
    {
        $spans = $this->spans();
        $calls = array_values(array_filter($spans, static fn (array $s): bool => str_starts_with($s['name'], 'chat ')));
        $this->assertCount($count, $calls);
        $this->assertCount($count, $this->provider->requests());
        foreach ($calls as $span) {
            $this->assertSame($id, $span['attrs']['gen_ai.conversation.id'] ?? null);
            if ($parent !== null) {
                $this->assertSame($parent, $span['parentSpanId'] ?? null);
            }
        }
    }

    public static function threadModes(): array
    {
        return ['thread' => [null], 'unthreaded' => [false]];
    }

    /** @dataProvider threadModes */
    public function testToolRunnerKeepsTheContextOfTheCall(?bool $thread): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json($this->toolTurn());
        $this->provider->json(self::messageBody());

        $parent = $this->hub->startSpan('request');
        $runner = withConversation('a', fn () => $client->beta->messages->toolRunner(...self::ask(), tools: [self::tool()], thread: $thread));
        $this->assertInstanceOf(\Anthropic\Lib\Tools\BetaToolRunner::class, $runner);
        $this->hub->finishSpan($parent);

        $last = withConversation('other', fn () => $runner->runUntilDone());

        $this->assertSame('Hello there', $last->content[0]->text);
        $this->assertConversation('a', 2, $parent->getSpanId());
    }

    /** @dataProvider threadModes */
    public function testToolRunnerProviderError(?bool $thread): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json($this->toolTurn());
        $this->provider->json(self::errorBody(), 400);

        $runner = withConversation('a', fn () => $client->beta->messages->toolRunner(...self::ask(), tools: [self::tool()], thread: $thread));
        try {
            $runner->runUntilDone();
            $this->fail('expected an error');
        } catch (\Anthropic\Core\Exceptions\APIStatusException) {
        }

        $this->assertConversation('a', 2);
        $this->assertSame('BadRequestException', $this->spans()[1]['attrs']['error.type']);
    }

    public function testServiceKeptAcrossRequestsDoesNotKeepTheirConversation(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());

        // what a long running worker with a lazily built singleton does
        $messages = withConversation('first', fn () => $client->beta->messages);
        $runner = withConversation('second', fn () => $messages->toolRunner(...self::ask(), tools: [self::tool()]));
        $runner->runUntilDone();
        $messages->create(...self::ask());

        [$a, $b] = $this->spans();
        $this->assertSame('second', $a['attrs']['gen_ai.conversation.id']);
        $this->assertArrayNotHasKey('gen_ai.conversation.id', $b['attrs']);
    }

    public function testMessageThread(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());
        $thread = withConversation('a', fn () => $client->beta->messages->thread(...self::ask()));
        $this->assertInstanceOf(\Anthropic\Lib\Threads\BetaMessageThread::class, $thread);

        withConversation('a', fn () => $thread->send());
        $this->provider->reset();
        $this->provider->sse(self::messageEvents());
        foreach (withConversation('a', fn () => $thread->sendStream(['role' => 'user', 'content' => 'more'])) as $event) {
            $this->assertNotNull($event);
        }

        $spans = $this->spans();
        $this->assertCount(2, $spans);
        foreach ($spans as $span) {
            $this->assertSame('a', $span['attrs']['gen_ai.conversation.id']);
            $this->assertSame(1, $span['status']['code']);
            $this->assertArrayHasKey('gen_ai.usage.output_tokens', $span['attrs']);
        }
    }

    public function testMessageThreadErrors(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::errorBody(), 400);
        $thread = withConversation('a', fn () => $client->beta->messages->thread(...self::ask()));

        foreach (['send', 'sendStream'] as $method) {
            try {
                withConversation('a', fn () => $thread->{$method}());
                $this->fail('expected an error');
            } catch (\Anthropic\Core\Exceptions\APIStatusException) {
            }
        }

        $this->assertConversation('a', 2);
        foreach ($this->spans() as $span) {
            $this->assertSame(2, $span['status']['code']);
        }
    }

    public function testToolRunnerOfAThread(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());

        $thread = $client->beta->messages->thread(...self::ask());
        withConversation('a', fn () => $thread->toolRunner()->runUntilDone());

        $this->assertConversation('a', 1);
    }

    public function testCreateStreamCapturesAtTheCall(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->sse(self::messageEvents());

        $stream = withConversation('a', fn () => $client->messages->createStream(...self::ask()));
        foreach ($stream as $event) {
        }

        $this->assertConversation('a', 1);
    }

    public function testThreadMadeOutsideAnyContextTakesTheOneItIsSentFrom(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());
        $thread = $client->beta->messages->thread(...self::ask());

        $parent = $this->hub->startSpan('request');
        withConversation('a', fn () => $thread->send());

        $this->assertConversation('a', 1, $parent->getSpanId());
    }

    public function testAKeptThreadCarriesNothingIntoALaterRequest(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());

        $first = $this->hub->startSpan('request');
        $thread = withConversation('first', function () use ($client) {
            $thread = $client->beta->messages->thread(...self::ask());
            $thread->send();

            return $thread;
        });
        $this->hub->finishSpan($first);

        $second = $this->hub->startSpan('request');
        withConversation('second', fn () => $thread->send(['role' => 'user', 'content' => 'again']));
        $this->hub->finishSpan($second);
        $thread->send(['role' => 'user', 'content' => 'and again']);

        $calls = array_values(array_filter($this->spans(), static fn (array $s): bool => str_starts_with($s['name'], 'chat ')));
        $this->assertSame(
            ['first', 'second', null],
            array_map(static fn (array $s) => $s['attrs']['gen_ai.conversation.id'] ?? null, $calls),
        );
        $this->assertSame($second->getSpanId(), $calls[1]['parentSpanId']);
        $this->assertArrayNotHasKey('parentSpanId', $calls[2]);
    }

    public function testARunnerKeepsAnEmptyContextToo(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());
        $runner = $client->beta->messages->toolRunner(...self::ask(), tools: [self::tool()]);

        $request = $this->hub->startSpan('another request');
        withConversation('another', fn () => $runner->runUntilDone());

        $span = $this->span();
        $this->assertArrayNotHasKey('gen_ai.conversation.id', $span['attrs']);
        $this->assertArrayNotHasKey('parentSpanId', $span);
        $this->assertNotSame($request->getTraceId(), $span['traceId']);
    }


    public function testRawStreamParsedByTheCaller(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->sse(self::messageEvents());

        $response = withConversation('a', fn () => $client->beta->messages->raw->createStream(self::ask()));
        $this->assertCount(0, $this->spans());
        foreach ($response->parse() as $event) {
        }

        $this->assertConversation('a', 1);
        $this->assertSame(7, $this->span()['attrs']['gen_ai.usage.output_tokens']);
    }

    public function testOtherOfficialClientsKeepTheirClass(): void
    {
        $this->anthropic();
        $client = wrapAnthropic(\Anthropic\Foundry\Client::withCredentials(
            apiKey: 'k',
            baseUrl: $this->provider->url,
            openTelemetry: false,
        ));
        $this->provider->json(self::messageBody());

        $this->assertInstanceOf(\Anthropic\Foundry\Client::class, $client);
        $client->messages->create(...self::ask());
        $client->beta->messages->create(...self::ask());
        $client->beta->messages->toolRunner(...self::ask(), tools: [self::tool()])->runUntilDone();

        $this->assertCount(3, $this->spans());
    }

    public function testBetaKeepsTheOtherServices(): void
    {
        $original = $this->anthropic();
        $client = wrapAnthropic($original);

        $this->assertInstanceOf(\Anthropic\ServiceContracts\BetaContract::class, $client->beta);
        $this->assertInstanceOf(\Anthropic\ServiceContracts\Beta\MessagesContract::class, $client->beta->messages);
        $this->assertInstanceOf(\Anthropic\Services\Beta\FilesService::class, $client->beta->files);
        $this->assertInstanceOf(\Anthropic\Services\Beta\Messages\BatchesService::class, $client->beta->messages->batches);
        // the original client is left as it was
        $this->assertInstanceOf(\Anthropic\Services\BetaService::class, $original->beta);
    }
}
