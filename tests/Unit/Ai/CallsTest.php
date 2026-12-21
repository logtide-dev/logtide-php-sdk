<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use LogTide\Enum\SpanKind;

use function LogTide\startAiCall;
use function LogTide\wrapAnthropic;
use function LogTide\wrapOpenAI;

/** A01, A05, A06, A07, A13, A14 */
final class CallsTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    public function testOpenAiChat(): void
    {
        $original = $this->openai();
        $client = wrapOpenAI($original);
        $this->provider->json(self::chatBody());

        $plain = $original->chat()->create(self::chat());
        $this->assertCount(0, $this->spans());
        $result = $client->chat()->create(self::chat());

        $this->assertInstanceOf(\OpenAI\Client::class, $client);
        $this->assertNotSame($original, $client);
        $this->assertEquals($plain->toArray(), $result->toArray());
        $this->assertSame($this->provider->requests()[0], $this->provider->requests()[1]);
        $span = $this->span();
        $this->assertSame('chat gpt-4o', $span['name']);
        $this->assertSame(3, $span['kind']);
        $this->assertSame(1, $span['status']['code']);
        $this->assertEquals([
            'gen_ai.operation.name' => 'chat',
            'gen_ai.provider.name' => 'openai',
            'gen_ai.request.model' => 'gpt-4o',
            'gen_ai.response.model' => 'gpt-4o-2024',
            'gen_ai.response.id' => 'chatcmpl-123',
            'gen_ai.response.finish_reasons' => ['stop'],
            'gen_ai.usage.input_tokens' => 9,
            'gen_ai.usage.output_tokens' => 12,
        ], $span['attrs']);
    }

    public function testOpenAiResponses(): void
    {
        $client = wrapOpenAI($this->openai(), ['provider' => 'groq']);
        $this->provider->json(self::responsesBody());

        $client->responses()->create(['model' => 'gpt-4o', 'input' => 'Hi', 'conversation' => 'conv_1']);

        $attrs = $this->span()['attrs'];
        $this->assertSame('groq', $attrs['gen_ai.provider.name']);
        $this->assertSame('conv_1', $attrs['gen_ai.conversation.id']);
        $this->assertSame(['completed'], $attrs['gen_ai.response.finish_reasons']);
        $this->assertSame(self::responsesBody()['usage']['input_tokens'], $attrs['gen_ai.usage.input_tokens']);
    }

    public function testOpenAiResponseFailedInsideASuccessfulAnswer(): void
    {
        $client = wrapOpenAI($this->openai());
        $this->provider->json(self::responsesBody(['status' => 'failed', 'error' => ['code' => 'server_error', 'message' => self::MARKER]]));

        $client->responses()->create(['model' => 'gpt-4o', 'input' => 'Hi']);

        $span = $this->span();
        $this->assertSame('server_error', $span['attrs']['error.type']);
        $this->assertSame(2, $span['status']['code']);
        $this->assertStringNotContainsString(self::MARKER, $this->exported());
    }

    public function testEmbeddingsNeverRecordInput(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::embeddingsBody());

        $client->embeddings()->create(['model' => 'text-embedding-3-small', 'input' => self::MARKER]);

        $span = $this->span();
        $this->assertSame('embeddings text-embedding-3-small', $span['name']);
        $this->assertSame(['input_tokens' => 8], self::usageOf($span));
        $this->assertStringNotContainsString(self::MARKER, $this->exported());
    }

    public function testOtherOpenAiResourcesAreNotRecorded(): void
    {
        $client = wrapOpenAI($this->openai());
        $this->provider->json(['object' => 'list', 'data' => []]);

        $client->models()->list();

        $this->assertCount(0, $this->spans());
    }

    public function testAnthropicMessages(): void
    {
        $original = $this->anthropic();
        $client = wrapAnthropic($original);
        $this->provider->json(self::messageBody());

        $plain = $original->messages->create(...self::ask());
        $this->assertCount(0, $this->spans());
        $result = $client->messages->create(...self::ask());

        $this->assertInstanceOf(\Anthropic\Client::class, $client);
        $this->assertInstanceOf(\Anthropic\Services\MessagesService::class, $client->messages);
        $this->assertEquals($plain, $result);
        $this->assertSame($this->provider->requests()[0], $this->provider->requests()[1]);
        $span = $this->span();
        $this->assertSame('chat claude-sonnet-4-5', $span['name']);
        $this->assertEquals([
            'gen_ai.operation.name' => 'chat',
            'gen_ai.provider.name' => 'anthropic',
            'gen_ai.request.model' => 'claude-sonnet-4-5',
            'gen_ai.response.model' => 'claude-sonnet-4-5-20250929',
            'gen_ai.response.id' => 'msg_01',
            'gen_ai.response.finish_reasons' => ['end_turn'],
            'gen_ai.usage.input_tokens' => 10,
            'gen_ai.usage.output_tokens' => 5,
        ], $span['attrs']);
    }

    public function testAnthropicBetaAndRawAccess(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());

        $client->beta->messages->create(...self::ask());
        $response = $client->messages->raw->create(self::ask());
        $this->assertCount(1, $this->spans());
        $this->assertSame('msg_01', $response->parse()->id);
        unset($response);

        $spans = $this->spans();
        $this->assertCount(2, $spans);
        $this->assertSame('msg_01', $spans[1]['attrs']['gen_ai.response.id']);
    }

    public function testRawResponseThatIsNeverReadHasNoUsage(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody());

        $response = $client->messages->raw->create(self::ask());
        $this->assertSame(200, $response->getStatusCode());
        unset($response);

        $span = $this->span();
        $this->assertSame(1, $span['status']['code']);
        $this->assertSame([], self::usageOf($span));
    }

    public function testCachedTokens(): void
    {
        $openai = wrapOpenAI($this->openai());
        $this->provider->json(self::chatBody(usage: ['prompt_tokens' => 100, 'prompt_tokens_details' => ['cached_tokens' => 60]]));
        $openai->chat()->create(self::chat());

        $anthropic = wrapAnthropic($this->anthropic());
        $this->provider->reset();
        $this->provider->json(self::messageBody(usage: ['cache_read_input_tokens' => 60, 'cache_creation_input_tokens' => 30]));
        $anthropic->messages->create(...self::ask());

        [$first, $second] = $this->spans();
        $this->assertSame(['input_tokens' => 100, 'output_tokens' => 12, 'cache_read.input_tokens' => 60], self::usageOf($first));
        $this->assertSame([
            'input_tokens' => 100,
            'output_tokens' => 5,
            'cache_read.input_tokens' => 60,
            'cache_write.input_tokens' => 30,
        ], self::usageOf($second));
    }

    public function testAnthropicIterationsAreSummed(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->json(self::messageBody(usage: ['iterations' => [
            ['type' => 'compaction', 'input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 5],
            ['type' => 'message', 'input_tokens' => 10, 'output_tokens' => 5, 'cache_creation_input_tokens' => 7],
        ]]));

        $client->beta->messages->create(...self::ask());

        $this->assertSame([
            'input_tokens' => 122,
            'output_tokens' => 25,
            'cache_read.input_tokens' => 5,
            'cache_write.input_tokens' => 7,
        ], self::usageOf($this->span()));
    }

    public function testToolCalls(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $call = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'get_order', 'arguments' => '{"id":7}']];
        $this->provider->json(self::chatBody(['content' => null, 'tool_calls' => [$call]], finish: 'tool_calls'));
        $client->chat()->create(self::chat());

        $anthropic = wrapAnthropic($this->anthropic(), ['capture_content' => true]);
        $this->provider->reset();
        $this->provider->json(self::messageBody([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'ping', 'input' => new \stdClass()]], stop: 'tool_use'));
        $anthropic->messages->create(...self::ask());

        [$first, $second] = $this->spans();
        $this->assertSame(['tool_calls'], $first['attrs']['gen_ai.response.finish_reasons']);
        $this->assertSame(
            '[{"role":"assistant","parts":[{"type":"tool_call","id":"call_1","name":"get_order","arguments":{"id":7}}],"finish_reason":"tool_calls"}]',
            $first['attrs']['gen_ai.output.messages'],
        );
        $this->assertStringContainsString('"name":"ping","arguments":{}', $second['attrs']['gen_ai.output.messages']);
    }

    public function testProviderErrorReachesTheCallerUnchanged(): void
    {
        $openai = $this->openai();
        $anthropic = $this->anthropic();
        foreach ([400, 429, 500] as $status) {
            $pairs = [
                [fn (\OpenAI\Client $c) => $c->chat()->create(self::chat()), $openai, wrapOpenAI($openai)],
                [fn (\Anthropic\Client $c) => $c->messages->create(...self::ask()), $anthropic, wrapAnthropic($anthropic)],
            ];
            foreach ($pairs as [$run, $plain, $wrapped]) {
                $this->provider->reset();
                $this->provider->json(self::errorBody(), $status);
                $errors = [];
                foreach ([$plain, $wrapped] as $client) {
                    try {
                        $run($client);
                        $this->fail('expected an error');
                    } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                        throw $e;
                    } catch (\Throwable $e) {
                        $errors[] = $e;
                    }
                }
                $this->assertSame($errors[0]::class, $errors[1]::class);
                $this->assertSame($errors[0]->getMessage(), $errors[1]->getMessage());
                $this->assertCount(2, $this->provider->requests(), 'no retry may be added');

                $spans = $this->spans();
                $span = end($spans);
                $class = explode('\\', $errors[0]::class);
                $this->assertSame(end($class), $span['attrs']['error.type']);
                $this->assertSame($status, $span['attrs']['http.response.status_code']);
                $this->assertSame(2, $span['status']['code']);
                $this->assertSame('exception', $span['events'][0]['name']);
            }
        }
        $this->assertCount(6, $this->spans());
    }

    public function testRetriedAnthropicCallIsOneSpan(): void
    {
        $client = wrapAnthropic($this->anthropic(maxRetries: 2));
        $this->provider->json(self::errorBody(), 429);
        $this->provider->json(self::messageBody());

        $client->messages->create(...self::ask());

        $span = $this->span();
        $this->assertSame(1, $span['status']['code']);
        $this->assertArrayNotHasKey('error.type', $span['attrs']);
        $this->assertArrayNotHasKey('http.response.status_code', $span['attrs']);
    }

    public function testExhaustedRetriesAreOneSpan(): void
    {
        $client = wrapAnthropic($this->anthropic(maxRetries: 2));
        $this->provider->json(self::errorBody(), 500);

        try {
            $client->messages->create(...self::ask());
            $this->fail('expected an error');
        } catch (\Anthropic\Core\Exceptions\APIStatusException) {
        }

        $this->assertCount(3, $this->provider->requests());
        $this->assertSame('InternalServerException', $this->span()['attrs']['error.type']);
    }

    public function testConnectionFailure(): void
    {
        $client = wrapAnthropic($this->anthropic(maxRetries: 1, url: 'http://127.0.0.1:1'));

        try {
            $client->messages->create(...self::ask());
            $this->fail('expected an error');
        } catch (\Anthropic\Core\Exceptions\APIConnectionException) {
        }

        $span = $this->span();
        $this->assertSame(2, $span['status']['code']);
        $this->assertArrayNotHasKey('http.response.status_code', $span['attrs']);
    }

    public function testErrorWithACutBody(): void
    {
        $client = wrapAnthropic($this->anthropic(maxRetries: 2));
        $this->provider->push('{"type":"err', 400, ['Content-Type' => 'application/json', 'Content-Length' => '500']);

        try {
            $client->messages->create(...self::ask());
            $this->fail('expected an error');
        } catch (\Anthropic\Core\Exceptions\BadRequestException) {
        }

        $this->assertCount(1, $this->provider->requests());
        $span = $this->span();
        $this->assertSame('BadRequestException', $span['attrs']['error.type']);
        $this->assertSame(400, $span['attrs']['http.response.status_code']);
    }

    public function testOpenAiConnectionFailure(): void
    {
        $this->openai();
        $client = wrapOpenAI(\OpenAI::factory()->withApiKey('k')->withBaseUri('http://127.0.0.1:1/v1')
            ->withHttpClient(new \GuzzleHttp\Client())->make());

        try {
            $client->chat()->create(self::chat());
            $this->fail('expected an error');
        } catch (\OpenAI\Exceptions\TransporterException) {
        }

        $this->assertSame('TransporterException', $this->span()['attrs']['error.type']);
    }

    public function testManualCall(): void
    {
        $call = startAiCall(['provider' => 'mistral', 'model' => 'mistral-large', 'conversation_id' => 'c1']);
        $call->recordResponse(model: 'mistral-large-2', id: 'r1', finishReasons: ['stop', null]);
        $call->recordUsage(inputTokens: 4, outputTokens: 0);
        $call->end();
        $call->recordUsage(inputTokens: 99);
        $call->end();

        $span = $this->span();
        $this->assertSame('chat mistral-large', $span['name']);
        $this->assertSame('c1', $span['attrs']['gen_ai.conversation.id']);
        $this->assertSame(['stop'], $span['attrs']['gen_ai.response.finish_reasons']);
        $this->assertSame(['input_tokens' => 4, 'output_tokens' => 0], self::usageOf($span));
    }

    public function testManualError(): void
    {
        $call = startAiCall(['model' => 'm']);
        $call->recordError(new \DomainException(self::MARKER));
        $call->end();

        $span = $this->span();
        $this->assertSame('DomainException', $span['attrs']['error.type']);
        $this->assertSame(2, $span['status']['code']);
        $this->assertStringNotContainsString(self::MARKER, $this->exported());
    }

    public function testExecuteTool(): void
    {
        $arguments = ['operation' => 'execute_tool', 'tool_name' => 'get_order', 'tool_arguments' => ['id' => self::MARKER]];
        $call = startAiCall($arguments);
        $call->recordResponse(toolResult: self::MARKER);
        $call->end();
        $this->assertStringNotContainsString(self::MARKER, $this->exported());

        $call = startAiCall($arguments + ['capture_content' => true]);
        $call->recordResponse(toolResult: ['status' => 'sent']);
        $call->end();

        [$off, $on] = $this->spans();
        $this->assertSame('execute_tool get_order', $off['name']);
        $this->assertSame(1, $off['kind']);
        $this->assertSame('get_order', $off['attrs']['gen_ai.tool.name']);
        $this->assertSame('{"id":"' . self::MARKER . '"}', $on['attrs']['gen_ai.tool.call.arguments']);
        $this->assertSame('{"status":"sent"}', $on['attrs']['gen_ai.tool.call.result']);
    }
}
