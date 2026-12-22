<p align="center">
  <img src="https://raw.githubusercontent.com/logtide-dev/logtide/main/docs/images/logo.png" alt="LogTide Logo" width="400">
</p>

<h1 align="center">logtide/logtide</h1>

<p align="center">
  <a href="https://packagist.org/packages/logtide/logtide"><img src="https://img.shields.io/packagist/v/logtide/logtide?color=blue" alt="Packagist"></a>
  <a href="../../LICENSE"><img src="https://img.shields.io/badge/License-MIT-blue.svg" alt="License"></a>
  <a href="https://www.php.net/"><img src="https://img.shields.io/badge/PHP-8.1+-purple.svg" alt="PHP"></a>
</p>

<p align="center">
  Core client, hub, transports, and utilities for the <a href="https://logtide.dev">LogTide</a> PHP SDK ecosystem.
</p>

---

## Features

- **Client** - capture logs, errors, breadcrumbs, and spans
- **Hub** - global singleton for convenient access across your app
- **Scope** - per-request context isolation with tags, extras, and breadcrumbs
- **BatchTransport** - automatic batching with retry logic and circuit breaker
- **Distributed tracing** - W3C Trace Context (`traceparent`, `tracestate`) propagation, sampling once per trace
- **OpenTelemetry preset** - one call to export the OpenTelemetry SDK's traces to LogTide
- **AI calls** - calls to OpenAI, Claude and other models as spans, with tokens and conversations
- **Monolog integration** - `LogtideHandler` and `BreadcrumbHandler`
- **PSR-15 middleware** - generic HTTP request tracing
- **Built-in integrations** - error/exception listeners, request and environment capture

## Installation

```bash
composer require logtide/logtide
```

> **Note:** You typically don't need to install this package directly. Use a framework-specific package like `logtide/logtide-laravel`, `logtide/logtide-symfony`, etc. which include `logtide/logtide` as a dependency.

---

## Quick Start

### Using global helper functions (recommended)

```php
\LogTide\init([
    'dsn' => 'https://lp_your_key@your-instance.com',
    // Or use api_url + api_key instead of dsn:
    // 'api_url' => 'https://your-instance.com',
    // 'api_key' => 'lp_your_key',
    'service' => 'my-app',
]);

// Log messages
\LogTide\info('Server started', ['port' => 8080]);
\LogTide\error('Payment failed', ['order_id' => 456]);

// Capture exceptions
try {
    dangerousOperation();
} catch (\Throwable $e) {
    \LogTide\captureException($e);
}

// Add breadcrumbs
\LogTide\addBreadcrumb(new \LogTide\Breadcrumb\Breadcrumb(
    \LogTide\Enum\BreadcrumbType::HTTP,
    'GET /api/users',
    category: 'http.request',
));

// Graceful shutdown (automatic via register_shutdown_function)
\LogTide\flush();
```

### Using the Hub directly

```php
use LogTide\LogtideSdk;
use LogTide\Enum\LogLevel;

$hub = LogtideSdk::init([
    'dsn' => 'https://lp_your_key@your-instance.com',
    'service' => 'my-app',
]);

// Log messages
$hub->captureLog(LogLevel::INFO, 'Request handled', ['user_id' => 123]);

// Scoped context
$hub->configureScope(function ($scope) {
    $scope->setTag('request_id', 'abc-123');
    $scope->setUser(['id' => 42]);
});

// Isolated scope
$hub->withScope(function () use ($hub) {
    $hub->getScope()->setTag('temp', 'value');
    $hub->captureLog(LogLevel::DEBUG, 'Scoped log');
});
```

---

## Configuration

| Option | Type | Default | Description |
|--------|------|---------|-------------|
| `dsn` | `string` | - | DSN string: `https://lp_KEY@host` |
| `api_url` | `string` | - | API URL (alternative to DSN) |
| `api_key` | `string` | - | API key (alternative to DSN) |
| `service` | `string` | `'unknown'` | Service name for log attribution |
| `environment` | `string` | `null` | Environment (e.g. `production`, `staging`) |
| `release` | `string` | `null` | Release / version identifier |
| `hostname` | `string` | machine name | Host name sent with logs and spans (`server_name` is accepted too); `''` sends none |
| `batch_size` | `int` | `100` | Logs to batch before sending |
| `flush_interval` | `int` | `5000` | Flush buffered logs and spans when this many ms passed since the last attempt, checked when something is added and wherever a worker calls `Hub::flushIfDue()` (there is no background timer). `0` turns it off |
| `max_buffer_size` | `int` | `20000` | Most logs (and, apart, spans) held while they cannot be sent; past it the oldest is dropped |
| `max_buffer_bytes` | `int` | `16777216` | The same limit in bytes |
| `max_batch_bytes` | `int` | `5242880` | Most bytes in one request, which never holds more than 1000 entries |
| `max_retries` | `int` | `30` | Attempts after the first before a batch is given up |
| `flush_timeout` | `int` | `10000` | How long `flush()` may keep trying on the command line, in ms |
| `http_timeout` | `float` | `5.0` | Seconds one request may take |
| `http_connect_timeout` | `float` | `2.0` | Seconds to connect |
| `retry_delay_ms` | `int` | `1000` | Initial retry delay (exponential backoff) |
| `circuit_breaker_threshold` | `int` | `5` | Failures before opening circuit |
| `circuit_breaker_reset_ms` | `int` | `10000` | Time before retrying after circuit opens |
| `max_breadcrumbs` | `int` | `100` | Max breadcrumbs to keep |
| `traces_sample_rate` | `float` | `1.0` | Sample rate for traces (0.0 to 1.0) |
| `debug` | `bool` | `false` | Enable debug logging |
| `attach_stacktrace` | `bool` | `false` | Attach stack traces to log entries |
| `send_default_pii` | `bool` | `false` | Send personally identifiable information |
| `transport` | `TransportInterface` | `null` | Custom transport (overrides default) |
| `integrations` | `array\|Closure` | `null` | Integrations to install |
| `before_send` | `Closure` | `null` | Modify or drop events before sending |
| `before_breadcrumb` | `Closure` | `null` | Modify or drop breadcrumbs |
| `ignore_exceptions` | `string[]` | `[]` | Exception classes to ignore |
| `tags` | `array` | `[]` | Global tags for all events |
| `global_metadata` | `array` | `[]` | Global metadata for all events |

---

## Delivery and outages

PHP has no background thread, so logs and spans are sent from your own process: when a batch is full or `flush_interval` has passed, on `flush()`, and when the process ends.

**A web request that ends while the LogTide server cannot be reached loses the logs and spans it captured.** Nothing is written to disk and nothing carries over to the next request. Only a process that keeps running, such as a queue worker, holds them until the server is back.

- A capture never pauses between attempts. When a request fails the batch stays at the front and a later capture, `flushIfDue()` or `flush()` sends it again. One capture can still be held by the request it makes, at most `http_timeout`, and for about a second while it catches up after an outage.
- On the command line `flush()` waits between attempts, up to `flush_timeout`. In a web request it tries once.
- At the end of a web request logs and spans together get 5 seconds. A server that does not answer holds the request that long, once.
- A custom `HttpClientInterface` may return a refusal or throw it. A thrown one counts by its status when the exception carries it (a response, `getStatusCode()` or its code); it can only be held to the limits above if the request timeouts it uses are short.
- A batch the server refuses with 400 or 413 is halved until only the refused entry is dropped. When two batches of 10 entries or more in a row are refused in full, the following ones are sent once and dropped whole, until one is accepted. 401, 403 and other 4xx drop the batch.
- `getMetrics()` on the client (`\LogTide\LogtideSdk::getCurrentHub()->getClient()`) counts what was sent and dropped.

## Distributed Tracing

A log captured inside a span carries its trace and span id. Outside a span it carries neither, except the trace id of an inbound `traceparent`. Every root span starts a trace of its own.

In a process that serves many requests or jobs, each one gets its own scope (tags, user, breadcrumbs, trace): through the framework middleware, around queue jobs, Messenger messages and Octane requests, and by itself in every Swoole coroutine. In a loop of your own, wrap each unit in `\LogTide\withScope()`.

```php
use LogTide\Enum\SpanKind;
use LogTide\Enum\SpanStatus;

// Continue the trace of an incoming request (traceparent and, optionally, tracestate)
\LogTide\continueTrace($request->getHeaderLine('traceparent'), $request->getHeaderLine('tracestate'));

// Start a span. `kind` defaults to INTERNAL; `links` and `attributes` are optional.
$span = \LogTide\startSpan('db.query', [
    'kind' => SpanKind::CLIENT,
    'attributes' => ['db.system' => 'mysql'],
    'links' => [['traceId' => $otherTraceId, 'spanId' => $otherSpanId, 'attributes' => ['reason' => 'batch']]],
]);

$span->setAttribute('rows', 12);
$span->addEvent('cache.miss', ['key' => 'user:42']);

try {
    // ... do work ...
} catch (\Throwable $e) {
    $span->recordException($e);            // adds an `exception` event
    $span->setStatus(SpanStatus::ERROR, $e->getMessage());
    throw $e;
} finally {
    \LogTide\finishSpan($span);            // the previously active span becomes current again
}

// Headers for an outgoing request: traceparent of the active span with its real sampled flag, plus tracestate
$headers = \LogTide\getTraceHeaders();
```

How spans behave:

- A span started while another one is active is its child. Finishing a span makes the previous one current again.
- A request with a valid `traceparent` makes its span id the parent of the server span (all-zero ids are ignored). Without
  one the server span is a root.
- `traces_sample_rate` is applied once, to the root of a trace, using the trace id (`T = ceil((1 - rate) * 2^56)`, kept
  when the last 14 hex digits of the trace id are at or above `T`). Children, and requests that arrive with a
  `traceparent`, follow the decision of their parent: flag `00` means the spans are not exported (logs still are).
  Sampled roots carry `tracestate: ot=th:<T>` so LogTide can scale counts; an inbound `tracestate` is kept as it is.
- Spans left open when the process ends are finished and exported at shutdown.
- Logs captured while a span is active carry its `trace_id` and `span_id`.

Public API: `Span::setAttribute(string $key, mixed $value)`, `setAttributes(array)`, `addEvent(string $name, array $attributes = [])`,
`recordException(\Throwable $e, array $attributes = [])`, `addLink(string $traceId, string $spanId, array $attributes = [])`,
`updateName(string $name)`, `setStatus(SpanStatus $status, ?string $message = null)`,
`finish(?SpanStatus $status = null, ?string $message = null, ?float $endTime = null)`.

### Database queries

`LogTide\Tracing\DatabaseSpan::record($hub, $system, $sql, $startTime, $endTime, $database = null, $stripLiterals = false)` turns a
query whose duration is already known into a CLIENT span of the active span (`db.system`, `db.query.text`, never bindings).
It does nothing when there is no active sampled span. The Laravel and WordPress packages use it.

---

## OpenTelemetry

If you already use the OpenTelemetry SDK, one call points it at LogTide. The packages are optional:

```bash
composer require open-telemetry/api open-telemetry/sdk open-telemetry/exporter-otlp guzzlehttp/guzzle
```

```php
$provider = \LogTide\configureOpenTelemetry([
    'dsn' => 'https://lp_your_key@your-instance.com',   // or 'api_url' + 'api_key'
    'service' => 'checkout',
    'environment' => 'production',
    'release' => '1.4.0',
    'traces_sample_rate' => 0.25,
    'set_global' => true,                                // register the global provider and the W3C propagator
]);
```

`\LogTide\configureOpenTelemetry(array $config): \OpenTelemetry\SDK\Trace\TracerProvider` (same as
`\LogTide\OpenTelemetry\Preset::configureTracing()`) builds a provider with an OTLP/HTTP exporter to
`{api_url}/v1/otlp/traces` (header `X-API-Key`), a parent based sampler that applies the rule above to roots and stamps
`ot=th:<T>` on them, and the service, environment and release as resource attributes. With the preset on, the SDK's
middleware and integrations do not open a second server span: they add the route, status and exceptions to the active
OpenTelemetry span (or start one through OpenTelemetry when none is active), and logs carry the active OpenTelemetry
span's ids. Call `$provider->shutdown()` when your process ends if it does not exit normally.

`configureOpenTelemetry()` only sets up the OpenTelemetry side. It does not create the LogTide client, so call `\LogTide\init([...])`
as well (the framework packages do that from their config); without a client the SDK's middleware and spans are no-ops.

---

## AI calls

Record calls to language models as spans: model, tokens, errors and the conversation they belong to.

```php
\LogTide\init(['dsn' => getenv('LOGTIDE_DSN'), 'service' => 'support-bot']);

$anthropic = \LogTide\wrapAnthropic(new \Anthropic\Client());
$openai = \LogTide\wrapOpenAI(\OpenAI::client(getenv('OPENAI_API_KEY')));

\LogTide\withConversation($ticketId, function () use ($anthropic) {
    $message = $anthropic->messages->create(
        maxTokens: 1024,
        model: 'claude-sonnet-4-5',
        messages: [['role' => 'user', 'content' => 'Where is my order?']],
    );
});
```

The wrapped client is a copy that behaves like the original, which is left as it was: same results, errors and streams. Without `\LogTide\init()` it records nothing. Wrap after `init()`: a client wrapped before it keeps all its classes, but its tool runners then take the conversation and parent span of where they run. Install the client you use, the SDK requires neither:

| Client | Wrapper | Recorded |
|--------|---------|----------|
| [`anthropic-ai/sdk`](https://packagist.org/packages/anthropic-ai/sdk) `^1.23` (official) | `wrapAnthropic()` | `messages` and `beta->messages`: `create`, `createStream`, `raw`, `toolRunner`, `thread` |
| [`openai-php/client`](https://packagist.org/packages/openai-php/client) `^0.22` (community, PHP 8.2+) | `wrapOpenAI()` | `chat()`, `responses()` (both also streamed) and `embeddings()` |

`wrapOpenAI()` also covers the facade of `openai-php/laravel` if you bind the wrapped client in its place.

### Options

```php
\LogTide\wrapOpenAI($client, [
    'capture_content' => false,   // default: no prompts, answers, tool arguments or error messages
    'conversation_id' => 'abc',   // for every call of this client, withConversation() wins over it
    'provider' => 'groq',         // for compatible providers
    'scope' => $scope,            // parent span, when it is not the current one
    'keep_client_telemetry' => false, // Anthropic only, see below
]);
```

With `capture_content` the messages, system instructions and answers are recorded, at most 10240 characters each, oldest messages dropped first. Images and files are replaced by their type and size and their links are left out. Links written in ordinary text stay. Embedding input is never recorded, nor are the error messages of embedding calls. Files embedded in MCP tool results are treated like any other file.

`gen_ai.usage.input_tokens` is always all input tokens, cached ones included. To get token counts on OpenAI chat streams pass `'stream_options' => ['include_usage' => true]`, the SDK never adds it for you.

### Other providers and tools

```php
$call = \LogTide\startAiCall(['provider' => 'mistral', 'model' => 'mistral-large-latest']);
try {
    $answer = askMistral($question);
    $call->recordResponse(model: $answer->model, id: $answer->id, finishReasons: ['stop']);
    $call->recordUsage(inputTokens: $answer->promptTokens, outputTokens: $answer->completionTokens);
} catch (\Throwable $e) {
    $call->recordError($e);
    throw $e;
} finally {
    $call->end();
}

// a tool your code runs for the model
$tool = \LogTide\startAiCall(['operation' => 'execute_tool', 'tool_name' => 'get_order']);
getOrder($id);
$tool->end();
```

With `capture_content` in that array you can also pass `input_messages`, `system_instructions` and `tool_arguments`, and give `outputMessages` or `toolResult` to `recordResponse()`.

### The Anthropic client's own tracing

`anthropic-ai/sdk` creates OpenTelemetry spans of its own when a tracer provider is registered, for example by `\LogTide\configureOpenTelemetry()`. So that each call is counted once, the wrapped copy has them turned off; the client you passed in is not changed. To keep them as well:

```php
\LogTide\wrapAnthropic($client, ['keep_client_telemetry' => true]);
```

### Good to know

- A streamed call ends when the stream is read to the end, fails, is closed or is freed. After a `break` the span is exported when PHP frees the stream, which with the Anthropic client can take a garbage collection, and at the latest when the process ends. It carries what had been received, and ends at the time of the last data read.
- A stream is read by the client in blocks, so an abandoned one can already have received more than your loop saw.
- `toolRunner()` keeps the conversation and parent span of the moment it was called, also when there were none. A message thread is an object you keep, so each `send()` and `sendStream()` takes those of the moment it runs, and so does a runner made from a thread. Tools that the runner runs are your code: record them with `startAiCall()`, and iterate the runner inside `withConversation()` if a tool calls a model itself.
- On an `Anthropic\Client` wrapped after `init()`, `$client->beta` and `$client->beta->messages` are stand-ins that implement the SDK's contracts, not its final service classes. A type hint on `Anthropic\Services\Beta\MessagesService` will not accept them. On the Foundry client the services stay as they are and a runner takes the context it is run in.
- `withConversation()` covers the code that runs inside the callback. Fibers and Swoole coroutines do not see each other's ids. A fiber started inside another fiber's `withConversation()` does not inherit its id, a child coroutine does.
- At most 1000 calls can be open at once, past that the oldest is dropped without being exported.
- Not recorded: the legacy completions endpoint, Assistants, Realtime, batches, token counting and reading back a stored response.

---

## Monolog Integration

```php
use Monolog\Logger;
use LogTide\Monolog\LogtideHandler;
use LogTide\Monolog\BreadcrumbHandler;

$logger = new Logger('app');

// Send logs to LogTide
$logger->pushHandler(new LogtideHandler());

// Record logs as breadcrumbs
$logger->pushHandler(new BreadcrumbHandler());

$logger->info('Hello from Monolog!');
```

---

## License

MIT License - see [LICENSE](../../LICENSE) for details.

## Links

- [LogTide Website](https://logtide.dev)
- [Documentation](https://logtide.dev/docs)
- [GitHub](https://github.com/logtide-dev/logtide-php)
