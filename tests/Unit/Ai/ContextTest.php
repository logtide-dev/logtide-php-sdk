<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use LogTide\ClientInterface;
use LogTide\LogtideSdk;
use LogTide\State\Hub;
use LogTide\State\Scope;
use LogTide\Tracing\PropagationContext;

use function LogTide\startAiCall;
use function LogTide\withConversation;
use function LogTide\wrapAnthropic;
use function LogTide\wrapOpenAI;

/** A10, A11, A12, parents and limits */
final class ContextTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    private static function call(array $info = []): void
    {
        startAiCall($info + ['model' => 'm'])->end();
    }

    private function conversations(): array
    {
        return array_map(static fn (array $s) => $s['attrs']['gen_ai.conversation.id'] ?? null, $this->spans());
    }

    public function testConversationPrecedenceAndCleanup(): void
    {
        $client = wrapOpenAI($this->openai(), ['conversation_id' => 'wrapper']);
        $request = ['model' => 'gpt-4o', 'input' => 'Hi', 'conversation' => ['id' => 'provider']];
        $this->provider->json(self::responsesBody());

        $this->assertSame(5, withConversation('outer', function () use ($client, $request) {
            $client->responses()->create($request);
            withConversation('inner', static fn () => self::call());
            self::call(['conversation_id' => 'manual']);

            return 5;
        }));
        $client->responses()->create($request);
        try {
            withConversation('thrown', static fn () => throw new \LogicException());
        } catch (\LogicException) {
        }
        self::call();

        $this->assertSame(['outer', 'inner', 'manual', 'wrapper', null], $this->conversations());
    }

    public function testInterleavedStreamsKeepTheirConversation(): void
    {
        $client = wrapOpenAI($this->openai());
        $this->provider->sse(self::chatEvents());

        $a = withConversation('a', fn () => $client->chat()->createStreamed(self::chat()));
        $b = withConversation('b', fn () => $client->chat()->createStreamed(self::chat()));
        foreach ($b as $chunk) {
        }
        foreach ($a as $chunk) {
        }

        $this->assertSame(['b', 'a'], $this->conversations());
    }

    public function testFibersDoNotShareConversations(): void
    {
        $fiber = static fn (string $id) => new \Fiber(static fn () => withConversation($id, static function (): void {
            \Fiber::suspend();
            self::call();
        }));
        $a = $fiber('a');
        $b = $fiber('b');
        $a->start();
        $b->start();
        self::call();
        $a->resume();
        $b->resume();

        $this->assertSame([null, 'a', 'b'], $this->conversations());
    }

    /** @runInSeparateProcess */
    public function testSwooleCoroutinesDoNotShareConversations(): void
    {
        require __DIR__ . '/Fixtures/swoole.php';
        \Swoole\Coroutine::$current = 1;
        withConversation('a', static function (): void {
            \Swoole\Coroutine::$current = 2;
            self::call();
            // a child coroutine belongs to the request of its parent
            \Swoole\Coroutine::$current = 3;
            self::call();
            \Swoole\Coroutine::$current = 1;
            self::call();
        });

        $this->assertSame([null, 'a', 'a'], $this->conversations());
    }

    public function testParentSpan(): void
    {
        self::call();
        self::call();
        $active = $this->hub->startSpan('request');
        self::call();
        $scope = new Scope();
        $scope->setPropagationContext(PropagationContext::fromTraceparent('00-' . str_repeat('a', 32) . '-' . str_repeat('b', 16) . '-01'));
        self::call(['scope' => $scope]);
        $this->hub->finishSpan($active);

        [$first, $second, $child, $remote] = $this->spans();
        $this->assertArrayNotHasKey('parentSpanId', $first);
        $this->assertNotSame($first['traceId'], $second['traceId'], 'no process wide trace id');
        $this->assertSame($active->getSpanId(), $child['parentSpanId']);
        $this->assertSame($active->getTraceId(), $child['traceId']);
        $this->assertSame(str_repeat('a', 32), $remote['traceId']);
        $this->assertSame(str_repeat('b', 16), $remote['parentSpanId']);
    }

    public function testWithoutAnSdkTheClientsWorkAsBefore(): void
    {
        LogtideSdk::reset();
        $openai = wrapOpenAI($this->openai());
        $anthropic = wrapAnthropic($this->anthropic());

        $this->provider->json(self::chatBody());
        $this->assertSame('Hello there', $openai->chat()->create(self::chat())->choices[0]->message->content);
        $this->provider->reset();
        $this->provider->sse(self::messageEvents());
        foreach ($anthropic->messages->createStream(...self::ask()) as $event) {
        }
        $call = startAiCall(['model' => 'm']);
        $call->recordUsage(inputTokens: 1);
        $call->recordError(new \RuntimeException());
        $call->end();
        $this->assertSame(3, withConversation('a', static fn () => 3));

        $this->assertCount(0, $this->wire->bodies);
    }

    public function testWrappedBeforeAnSdkKeepsTheServiceClasses(): void
    {
        LogtideSdk::reset();
        $client = wrapAnthropic($this->anthropic());

        $this->assertInstanceOf(\Anthropic\Services\BetaService::class, $client->beta);
        $this->assertInstanceOf(\Anthropic\Services\Beta\MessagesService::class, $client->beta->messages);
    }

    public function testAFailureOfTheHelperDoesNotReachTheCaller(): void
    {
        foreach (['startSpan', 'finishSpan'] as $broken) {
            $inner = $this->hub->getClient();
            $client = $this->createMock(ClientInterface::class);
            $client->method('startSpan')->willReturnCallback($inner->startSpan(...));
            $client->method($broken)->willThrowException(new \RuntimeException('broken'));
            LogtideSdk::setCurrentHub(new Hub($client));

            $openai = wrapOpenAI($this->openai());
            $anthropic = wrapAnthropic($this->anthropic());
            $this->provider->reset();
            $this->provider->json(self::chatBody());
            $this->assertSame('chatcmpl-123', $openai->chat()->create(self::chat())->id);
            $this->provider->reset();
            $this->provider->sse(self::messageEvents());
            $count = 0;
            foreach ($anthropic->messages->createStream(...self::ask()) as $event) {
                $count++;
            }
            $this->assertGreaterThan(3, $count);
            self::call();
        }
    }

    public function testContentThatCannotBeMappedDoesNotReachTheCaller(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::chatBody());

        $result = $client->chat()->create(['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => [1, 'x', null, []]], 'odd']]);

        $this->assertSame('chatcmpl-123', $result->id);
        $this->assertCount(1, $this->spans());
    }

    public function testWrappingTwiceRecordsOnce(): void
    {
        $openai = wrapOpenAI(wrapOpenAI($this->openai()));
        $this->provider->json(self::chatBody());
        $openai->chat()->create(self::chat());

        $anthropic = wrapAnthropic(wrapAnthropic($this->anthropic()));
        $this->provider->reset();
        $this->provider->json(self::messageBody());
        $anthropic->messages->create(...self::ask());
        $anthropic->beta->messages->create(...self::ask());

        $this->assertCount(3, $this->spans());
    }

    public function testCallsThatAreNotModelCallsAreNotRecorded(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(['input_tokens' => 3]);

        $client->messages->countTokens(messages: self::ask()['messages'], model: 'claude');

        $this->assertCount(0, $this->spans());
    }

    public function testOpenCallsAreCapped(): void
    {
        $calls = [];
        for ($i = 0; $i < 1001; $i++) {
            $calls[] = startAiCall(['model' => "m{$i}"]);
        }
        foreach ($calls as $call) {
            $call->end();
        }

        $spans = $this->spans();
        $this->assertCount(1000, $spans);
        $this->assertNotContains('chat m0', array_column($spans, 'name'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheSdkNeverLoadsAProviderClient(): void
    {
        $declared = static fn (): array => array_values(preg_grep(
            '/^(OpenAI|Anthropic)(\\\\|$)/',
            array_merge(get_declared_classes(), get_declared_interfaces()),
        ));
        // whatever Composer's own autoload files declare
        $before = $declared();
        self::call();
        withConversation('a', static fn () => 1);
        $other = new \stdClass();
        $this->assertSame($other, wrapOpenAI($other));
        $this->assertSame($other, wrapAnthropic($other));

        $this->assertSame($before, $declared());
    }
}
