<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

use function LogTide\wrapAnthropic;
use function LogTide\wrapOpenAI;

/** A02, A03, A04 */
final class StreamsTest extends AiTestCase
{
    use Providers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->provider = FakeProvider::start();
    }

    private static function text(iterable $stream): string
    {
        $text = '';
        foreach ($stream as $event) {
            $text .= $event instanceof \OpenAI\Responses\Chat\CreateStreamedResponse
                ? ($event->choices[0]->delta->content ?? '')
                : ($event instanceof \Anthropic\Messages\RawContentBlockDeltaEvent ? $event->delta->text : '');
        }

        return $text;
    }

    public function testOpenAiStream(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $this->provider->sse(self::chatEvents());

        $stream = $client->chat()->createStreamed(self::chat());
        $this->assertInstanceOf(\OpenAI\Responses\StreamResponse::class, $stream);
        $this->assertCount(0, $this->spans());
        $this->assertSame('Hello there', self::text($stream));

        $span = $this->span();
        $this->assertSame(['input_tokens' => 9, 'output_tokens' => 3], self::usageOf($span));
        $this->assertSame(['stop'], $span['attrs']['gen_ai.response.finish_reasons']);
        $this->assertSame('chatcmpl-9', $span['attrs']['gen_ai.response.id']);
        $this->assertStringContainsString('Hello there', $span['attrs']['gen_ai.output.messages']);
        $this->assertArrayNotHasKey('stream_options', $this->provider->requests()[0]);
    }

    public function testOpenAiResponsesStream(): void
    {
        $client = wrapOpenAI($this->openai(), ['capture_content' => true]);
        $response = self::responsesBody(['status' => 'in_progress', 'output' => [], 'usage' => null]);
        $delta = static fn (string $text): array => [
            'type' => 'response.output_text.delta', 'item_id' => 'msg_1', 'output_index' => 0, 'content_index' => 0,
            'delta' => $text, 'sequence_number' => 2,
        ];
        $this->provider->sse([
            ['type' => 'response.created', 'response' => $response, 'sequence_number' => 1],
            $delta('Hi '),
            $delta('there!'),
            ['type' => 'response.completed', 'response' => self::responsesBody(), 'sequence_number' => 3],
        ]);

        foreach ($client->responses()->createStreamed(['model' => 'gpt-4o', 'input' => 'Hi']) as $event) {
            $this->assertNotNull($event);
        }

        $span = $this->span();
        $this->assertSame(['completed'], $span['attrs']['gen_ai.response.finish_reasons']);
        $this->assertArrayHasKey('gen_ai.usage.output_tokens', $span['attrs']);
        $this->assertStringContainsString('"finish_reason":"completed"', $span['attrs']['gen_ai.output.messages']);
    }

    public function testAnthropicStream(): void
    {
        $client = wrapAnthropic($this->anthropic(), ['capture_content' => true]);
        $this->provider->sse(self::messageEvents(usage: ['cache_read_input_tokens' => 3]));

        $stream = $client->messages->createStream(...self::ask());
        $this->assertCount(0, $this->spans());
        $this->assertSame('Hello there', self::text($stream));

        $span = $this->span();
        $this->assertSame(['input_tokens' => 13, 'output_tokens' => 7, 'cache_read.input_tokens' => 3], self::usageOf($span));
        $this->assertSame(['end_turn'], $span['attrs']['gen_ai.response.finish_reasons']);
        $this->assertSame(
            '[{"role":"assistant","parts":[{"type":"text","content":"Hello there"}],"finish_reason":"end_turn"}]',
            $span['attrs']['gen_ai.output.messages'],
        );
    }

    public function testAbandonedStreamsAreNotErrors(): void
    {
        $openai = wrapOpenAI($this->openai());
        $this->provider->sse(self::chatEvents());
        foreach ($openai->chat()->createStreamed(self::chat()) as $chunk) {
            break;
        }
        $this->assertCount(1, $this->spans());

        $anthropic = wrapAnthropic($this->anthropic());
        $this->provider->reset();
        // long enough that the client has not read the end when the caller stops
        $this->provider->sse(self::messageEvents(str_repeat('word', 5000)));
        foreach ($anthropic->messages->createStream(...self::ask()) as $event) {
            break;
        }
        $this->assertCount(2, $this->spans());

        $closed = $anthropic->messages->createStream(...self::ask());
        $closed->close();
        $this->assertCount(3, $this->spans());

        $untouched = $anthropic->messages->createStream(...self::ask());
        unset($untouched);

        $spans = $this->spans();
        $this->assertCount(4, $spans);
        foreach ($spans as $span) {
            $this->assertSame(1, $span['status']['code']);
            $this->assertArrayNotHasKey('error.type', $span['attrs']);
        }
        // message_start carries a provisional output count
        $this->assertSame(['input_tokens' => 10], self::usageOf($spans[1]));
    }

    /** @return array<string, array{0: string}> */
    public static function providers(): array
    {
        return ['anthropic' => ['anthropic'], 'openai' => ['openai']];
    }

    /**
     * A stream the caller left and that PHP has not freed yet, as when a script ends.
     *
     * @return array{0: object, 1: int} the stream and the number of events left to read
     */
    private function leftStream(string $provider): object
    {
        if ($provider === 'openai') {
            $client = wrapOpenAI($this->openai());
            $this->provider->sse(self::chatEvents(str_repeat('word', 5000)));
            $stream = $client->chat()->createStreamed(self::chat());
        } else {
            $client = wrapAnthropic($this->anthropic());
            $this->provider->sse(self::messageEvents(str_repeat('word', 5000)));
            $stream = $client->messages->createStream(...self::ask());
        }
        foreach ($stream as $event) {
            break;
        }

        return $stream;
    }

    /** @dataProvider providers */
    public function testWhatWasReceivedIsKeptWhenTheProcessEnds(string $provider): void
    {
        $stream = $this->leftStream($provider);
        $this->assertCount(0, $this->spans());
        usleep(400000);

        \LogTide\Ai\AiCall::endAll();

        $span = $this->span();
        $this->assertNotNull($stream);
        $this->assertStringEndsWith($provider === 'openai' ? '-9' : '_01', $span['attrs']['gen_ai.response.id']);
        $this->assertArrayHasKey('gen_ai.response.model', $span['attrs']);
        if ($provider === 'anthropic') {
            $this->assertSame(['input_tokens' => 10], self::usageOf($span));
        }
        // it ended when the last data was read, not now
        $this->assertLessThan(300e6, $span['endTimeUnixNano'] - $span['startTimeUnixNano']);
    }

    /** @dataProvider providers */
    public function testAFreedStreamEndsAtTheLastDataRead(string $provider): void
    {
        $stream = $this->leftStream($provider);
        usleep(400000);
        unset($stream);

        $span = $this->span();
        $this->assertArrayHasKey('gen_ai.response.id', $span['attrs']);
        $this->assertLessThan(300e6, $span['endTimeUnixNano'] - $span['startTimeUnixNano']);
    }

    /** @dataProvider providers */
    public function testClosingTheSdkEndsWhatIsStillOpen(string $provider): void
    {
        $stream = $this->leftStream($provider);
        usleep(400000);

        \LogTide\LogtideSdk::reset();

        $span = $this->span();
        $this->assertNotNull($stream);
        $this->assertArrayHasKey('gen_ai.response.id', $span['attrs']);
        $this->assertLessThan(300e6, $span['endTimeUnixNano'] - $span['startTimeUnixNano']);
    }

    public function testAStreamNeverReadEndsWhenTheAnswerCame(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->sse(self::messageEvents());

        $stream = $client->messages->createStream(...self::ask());
        usleep(400000);
        \LogTide\Ai\AiCall::endAll();

        $this->assertNotNull($stream);
        $this->assertLessThan(300e6, $this->span()['endTimeUnixNano'] - $this->span()['startTimeUnixNano']);
    }

    public function testStreamFailingMidway(): void
    {
        $anthropic = wrapAnthropic($this->anthropic());
        $events = array_slice(self::messageEvents(), 0, 3);
        $events[] = ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => self::MARKER]];
        $this->provider->sse($events);
        try {
            self::text($anthropic->messages->createStream(...self::ask()));
            $this->fail('expected an error');
        } catch (\Anthropic\Core\Exceptions\APIStatusException $e) {
            $this->assertStringContainsString(self::MARKER, $e->getMessage());
        }

        $openai = wrapOpenAI($this->openai());
        $events = array_slice(self::chatEvents(), 0, 2);
        $events[] = ['error' => ['message' => self::MARKER, 'type' => 'server_error', 'code' => null]];
        $this->provider->reset();
        $this->provider->sse($events);
        try {
            self::text($openai->chat()->createStreamed(self::chat()));
            $this->fail('expected an error');
        } catch (\OpenAI\Exceptions\ErrorException $e) {
            $this->assertSame(self::MARKER, $e->getMessage());
        }

        [$first, $second] = $this->spans();
        $this->assertSame('APIStatusException', $first['attrs']['error.type']);
        $this->assertSame('ErrorException', $second['attrs']['error.type']);
        $this->assertSame(2, $first['status']['code']);
        $this->assertSame(2, $second['status']['code']);
        $this->assertStringNotContainsString(self::MARKER, $this->exported());
    }

    public function testAnthropicStreamCutShort(): void
    {
        $client = wrapAnthropic($this->anthropic());
        $this->provider->push(
            "event: message_start\ndata: " . json_encode(self::messageEvents()[0]) . "\n\n",
            200,
            ['Content-Type' => 'text/event-stream', 'Content-Length' => '100000'],
        );

        try {
            self::text($client->messages->createStream(...self::ask()));
            $this->fail('expected an error');
        } catch (\Anthropic\Core\Exceptions\APIConnectionException) {
        }

        $this->assertSame('APIConnectionException', $this->span()['attrs']['error.type']);
    }

    public function testStreamRefusedByTheProvider(): void
    {
        $client = wrapOpenAI($this->openai());
        $this->provider->json(self::errorBody(), 400);

        try {
            $client->chat()->createStreamed(self::chat());
            $this->fail('expected an error');
        } catch (\OpenAI\Exceptions\ErrorException) {
        }

        $this->assertSame(400, $this->span()['attrs']['http.response.status_code']);
    }
}
