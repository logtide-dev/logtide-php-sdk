<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use function LogTide\startAiCall;
use function LogTide\wrapAnthropic;
use function LogTide\wrapOpenAI;

/** A08, A09 */
final class ContentTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    public function testContentOffExportsNothingOfTheConversation(): void
    {
        $m = self::MARKER;
        $openai = wrapOpenAI($this->openai());
        $anthropic = wrapAnthropic($this->anthropic());
        $toolCall = ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'f', 'arguments' => "{\"q\":\"{$m}\"}"]];
        $history = [
            ['role' => 'system', 'content' => $m],
            ['role' => 'user', 'content' => $m],
            ['role' => 'assistant', 'content' => null, 'tool_calls' => [$toolCall]],
            ['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => $m],
        ];

        $this->provider->json(self::chatBody(['content' => $m, 'tool_calls' => [$toolCall]]));
        $openai->chat()->create(['model' => 'gpt-4o', 'messages' => $history]);

        $this->provider->reset();
        $this->provider->sse(self::chatEvents($m));
        foreach ($openai->chat()->createStreamed(self::chat($m)) as $chunk) {
        }

        $this->provider->reset();
        $this->provider->json(self::errorBody($m), 400);
        try {
            $openai->chat()->create(self::chat($m));
        } catch (\Throwable) {
        }
        try {
            $anthropic->messages->create(...self::ask($m));
        } catch (\Throwable) {
        }

        $this->provider->reset();
        $this->provider->json(self::messageBody([
            ['type' => 'text', 'text' => $m],
            ['type' => 'tool_use', 'id' => 't', 'name' => 'f', 'input' => ['q' => $m]],
        ]));
        $anthropic->messages->create(...self::ask($m), system: $m);

        $this->provider->reset();
        $this->provider->sse(self::messageEvents($m));
        foreach ($anthropic->messages->createStream(...self::ask($m)) as $event) {
        }

        $call = startAiCall(['model' => 'm', 'input_messages' => [['role' => 'user', 'parts' => [['type' => 'text', 'content' => $m]]]]]);
        $call->recordResponse(outputMessages: [['role' => 'assistant', 'parts' => [['type' => 'text', 'content' => $m]]]]);
        $call->recordError(new \RuntimeException($m));
        $call->end();

        $this->assertCount(7, $this->spans());
        $this->assertStringNotContainsString($m, $this->exported());
    }

    public function testContentOn(): void
    {
        $client = wrapAnthropic($this->anthropic(), ['capture_content' => true]);
        $this->provider->json(self::messageBody());

        $client->messages->create(...self::ask('What is up?'), system: 'Be brief');

        $attrs = $this->span()['attrs'];
        $this->assertSame('[{"role":"user","parts":[{"type":"text","content":"What is up?"}]}]', $attrs['gen_ai.input.messages']);
        $this->assertSame('[{"type":"text","content":"Be brief"}]', $attrs['gen_ai.system_instructions']);
        $this->assertStringContainsString('Hello there', $attrs['gen_ai.output.messages']);
    }

    public function testContentOnRecordsTheErrorMessage(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::errorBody('the reason'), 400);

        try {
            $client->chat()->create(self::chat());
        } catch (\Throwable) {
        }

        $this->assertSame('the reason', $this->span()['status']['message']);
    }

    public function testFilesAndLinksAreNeverExported(): void
    {
        $bytes = base64_encode(str_repeat('secretbytes', 20));
        $openai = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::chatBody());
        $openai->chat()->create(['model' => 'gpt-4o', 'messages' => [
            ['role' => 'user', 'content' => [
                ['type' => 'image_url', 'image_url' => ['url' => 'https://private.example/a.png']],
                ['type' => 'image_url', 'image_url' => ['url' => "data:image/png;base64,{$bytes}"]],
                ['type' => 'input_audio', 'input_audio' => ['data' => $bytes, 'format' => 'wav']],
                ['type' => 'file', 'file' => ['file_data' => "data:application/pdf;base64,{$bytes}", 'filename' => 'x.pdf']],
            ]],
            ['role' => 'tool', 'tool_call_id' => 'c', 'content' => json_encode([
                'deep' => ['list' => [['type' => 'resource_link', 'uri' => 'https://private.example/b'], ['type' => 'image_url', 'image_url' => ['url' => 'https://private.example/c']], "data:image/png;base64,{$bytes}"]],
            ])],
        ]]);

        $anthropic = wrapAnthropic($this->anthropic(), ['capture_content' => true]);
        $this->provider->reset();
        $this->provider->json(self::messageBody());
        $source = ['type' => 'base64', 'media_type' => 'image/png', 'data' => $bytes];
        $anthropic->messages->create(maxTokens: 10, model: 'claude', messages: [['role' => 'user', 'content' => [
            ['type' => 'image', 'source' => $source],
            ['type' => 'document', 'source' => ['type' => 'url', 'url' => 'https://private.example/d.pdf']],
            ['type' => 'tool_result', 'tool_use_id' => 't', 'content' => [
                ['type' => 'image', 'source' => $source],
                ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://private.example/e.png']],
                ['type' => 'document', 'source' => ['type' => 'content', 'content' => [['type' => 'image', 'source' => $source]]]],
                ['type' => 'search_result', 'source' => 'https://private.example/f', 'title' => 't', 'content' => []],
            ]],
        ]]]);

        $call = startAiCall(['operation' => 'execute_tool', 'tool_name' => 'f', 'capture_content' => true,
            'tool_arguments' => ['source' => $source, 'file_url' => 'https://private.example/g']]);
        $call->recordResponse(toolResult: (object) ['a' => [['type' => 'image', 'source' => $source]], 'b' => ['b64_json' => $bytes]]);
        $call->end();

        $exported = $this->exported();
        $this->assertStringNotContainsString(substr($bytes, 0, 24), $exported);
        $this->assertStringNotContainsString('private.example', $exported);
        $input = $this->spans()[0]['attrs']['gen_ai.input.messages'];
        $this->assertStringContainsString('{"type":"blob","modality":"image","mime_type":"image/png","size":220}', $input);
    }

    public function testLinksNestedInsideAFileArePartOfIt(): void
    {
        $bytes = base64_encode(str_repeat('secretbytes', 20));
        $results = [
            ['type' => 'resource', 'resource' => ['uri' => 'https://private.example/a.pdf', 'text' => 'body text']],
            ['type' => 'resource', 'resource' => ['uri' => 'https://private.example/b', 'blob' => $bytes]],
            ['type' => 'file', 'file' => ['url' => 'https://private.example/c.pdf']],
            ['type' => 'file', 'file' => ['meta' => ['href' => 'https://private.example/d']]],
        ];
        $call = startAiCall(['operation' => 'execute_tool', 'tool_name' => 'f', 'capture_content' => true]);
        $call->recordResponse(toolResult: $results);
        $call->end();

        $this->assertStringNotContainsString('private.example', $this->exported());
        $this->assertStringNotContainsString(substr($bytes, 0, 24), $this->exported());
        // an embedded resource is a file: its text goes too
        $this->assertStringNotContainsString('body text', $this->exported());
        $this->assertStringContainsString('"type":"blob","modality":"file","size":9', $this->span()['attrs']['gen_ai.tool.call.result']);
        // an object with nothing left in it is still an object
        $this->assertStringContainsString('"file":{}', $this->span()['attrs']['gen_ai.tool.call.result']);
    }

    public function testEmbeddingInputNeverComesBackThroughAnError(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::errorBody('cannot embed ' . self::MARKER), 400);
        try {
            $client->embeddings()->create(['model' => 'text-embedding-3-small', 'input' => self::MARKER]);
            $this->fail('expected an error');
        } catch (\OpenAI\Exceptions\ErrorException) {
        }
        $call = startAiCall(['operation' => 'embeddings', 'capture_content' => true]);
        $call->recordError(new \RuntimeException(self::MARKER));
        $call->end();

        $this->assertCount(2, $this->spans());
        $this->assertStringNotContainsString(self::MARKER, $this->exported());
    }

    public function testAnUnusualValueDropsNothingElse(): void
    {
        $list = ['not', 'a string'];
        $openai = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::chatBody(['content' => 'good answer']));
        $openai->chat()->create(['model' => 'gpt-4o', 'messages' => [
            ['role' => $list, 'content' => 'kept one'],
            ['role' => 'user', 'content' => [
                ['type' => $list, 'text' => 'x'],
                ['type' => 'text', 'text' => $list],
                ['type' => 'refusal', 'refusal' => $list],
                ['type' => 'image_url', 'image_url' => $list],
                ['type' => 'input_audio', 'input_audio' => ['format' => $list, 'data' => $list]],
                ['type' => 'file', 'file' => $list],
                ['type' => 'text', 'text' => 'kept two'],
            ]],
            ['role' => 'assistant', 'content' => 'kept three', 'audio' => 'x', 'function_call' => 'x',
                'tool_calls' => [['function' => 'x'], ['id' => $list, 'function' => ['name' => $list, 'arguments' => $list]]]],
        ]]);

        $anthropic = wrapAnthropic($this->anthropic(), ['capture_content' => true]);
        $this->provider->reset();
        $this->provider->json(self::messageBody([['type' => 'text', 'text' => 'good answer']]));
        $anthropic->messages->create(maxTokens: 10, model: 'claude', messages: [['role' => 'user', 'content' => [
            ['type' => 'text', 'text' => $list],
            ['type' => $list],
            ['type' => 'thinking', 'thinking' => $list],
            ['type' => 'image', 'source' => ['type' => $list, 'media_type' => $list, 'data' => $list]],
            ['type' => 'document', 'source' => ['type' => 'text', 'media_type' => $list, 'data' => $list]],
            ['type' => 'tool_result', 'tool_use_id' => $list, 'content' => [['type' => 'text', 'text' => $list]]],
            ['type' => 'text', 'text' => 'kept four'],
        ]]]);

        $call = startAiCall(['model' => $list, 'tool_name' => $list, 'conversation_id' => $list, 'capture_content' => true,
            'input_messages' => [['role' => 'user', 'parts' => [
                ['type' => 'text', 'content' => 'kept five'],
                ['type' => $list, 'modality' => $list, 'mime_type' => $list, 'data' => $list],
                ['type' => 'blob', 'modality' => $list, 'content' => $list],
                new class implements \JsonSerializable {
                    public function jsonSerialize(): mixed
                    {
                        throw new \RuntimeException('cannot serialise');
                    }
                },
            ]]]]);
        $call->end();

        [$first, $second, $third] = $this->spans();
        foreach (['kept one', 'kept two', 'kept three'] as $text) {
            $this->assertStringContainsString($text, $first['attrs']['gen_ai.input.messages']);
        }
        $this->assertStringContainsString('good answer', $first['attrs']['gen_ai.output.messages']);
        $this->assertStringContainsString('kept four', $second['attrs']['gen_ai.input.messages']);
        $this->assertStringContainsString('good answer', $second['attrs']['gen_ai.output.messages']);
        $this->assertStringContainsString('kept five', $third['attrs']['gen_ai.input.messages']);
    }

    public function testAStreamKeepsABoundedAmountOfContent(): void
    {
        $format = new \LogTide\Ai\Format\MessagesFormat();
        $delta = static fn (array $delta, int $index): array => ['type' => 'content_block_delta', 'index' => $index, 'delta' => $delta];
        $format->add(['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']], true);
        $format->add(['type' => 'content_block_start', 'index' => 1, 'content_block' => ['type' => 'tool_use', 'name' => 'f']], true);
        $format->add($delta(['partial_json' => '{"file_url":"https://private.example/x","pad":"'], 1), true);
        for ($i = 0; $i < 200; $i++) {
            $format->add($delta(['text' => str_repeat('é', 500)], 0), true);
            $format->add($delta(['partial_json' => str_repeat('a', 1000)], 1), true);
        }

        $kept = serialize($format);
        $this->assertLessThan(3 * 32768, strlen($kept));

        $call = startAiCall(['capture_content' => true]);
        $format->finish($call);
        $call->end();
        // half a JSON document cannot be scrubbed, so it is not exported
        $this->assertStringNotContainsString('private.example', $this->exported());
        $this->assertIsArray(json_decode($this->span()['attrs']['gen_ai.output.messages'], true));
    }

    public function testLinksWrittenInTextStay(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::chatBody());

        $client->chat()->create(self::chat('see https://docs.example/page'));

        $this->assertStringContainsString('see https://docs.example/page', $this->span()['attrs']['gen_ai.input.messages']);
    }

    public function testLongContentStaysValidJsonUnderTheLimit(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->json(self::chatBody());
        $messages = [];
        for ($i = 0; $i < 40; $i++) {
            $messages[] = ['role' => 'user', 'content' => "message {$i} " . str_repeat('é', 500)];
        }
        $client->chat()->create(['model' => 'gpt-4o', 'messages' => $messages]);
        $client->chat()->create(self::chat(str_repeat("\"é\n", 20000)));

        foreach ($this->spans() as $span) {
            $json = $span['attrs']['gen_ai.input.messages'];
            $this->assertLessThanOrEqual(10240, strlen($json));
            $this->assertIsArray(json_decode($json, true));
        }
        $first = $this->spans()[0]['attrs']['gen_ai.input.messages'];
        $this->assertStringContainsString('earlier messages omitted', $first);
        $this->assertStringContainsString('message 39', $first);
        $this->assertStringNotContainsString('message 0 ', $first);
    }
}
