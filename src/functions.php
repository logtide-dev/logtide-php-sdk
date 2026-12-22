<?php

declare(strict_types=1);

namespace LogTide;

use LogTide\Ai\AiCall;
use LogTide\Breadcrumb\Breadcrumb;
use LogTide\Enum\LogLevel;
use LogTide\State\HubInterface;
use LogTide\State\Scope;
use LogTide\Tracing\PropagationContext;
use LogTide\Tracing\Span;

function init(array $config): HubInterface
{
    return LogtideSdk::init($config);
}

function captureException(\Throwable $exception): ?string
{
    return LogtideSdk::getCurrentHub()->captureException($exception);
}

function captureEvent(Event $event, ?EventHint $hint = null): ?string
{
    return LogtideSdk::getCurrentHub()->captureEvent($event, $hint);
}

function captureLog(LogLevel $level, string $message, array $metadata = [], ?string $service = null): ?string
{
    return LogtideSdk::getCurrentHub()->captureLog($level, $message, $metadata, $service);
}

function debug(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::DEBUG, $message, $metadata, $service);
}

function info(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::INFO, $message, $metadata, $service);
}

function warn(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::WARN, $message, $metadata, $service);
}

function error(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::ERROR, $message, $metadata, $service);
}

function critical(string $message, array $metadata = [], ?string $service = null): ?string
{
    return captureLog(LogLevel::CRITICAL, $message, $metadata, $service);
}

function addBreadcrumb(Breadcrumb $breadcrumb): void
{
    LogtideSdk::getCurrentHub()->addBreadcrumb($breadcrumb);
}

function withScope(callable $callback): mixed
{
    return LogtideSdk::getCurrentHub()->withScope($callback);
}

function configureScope(callable $callback): void
{
    LogtideSdk::getCurrentHub()->configureScope($callback);
}

function startSpan(string $operation, array $options = []): ?Span
{
    return LogtideSdk::getCurrentHub()->startSpan($operation, $options);
}

function finishSpan(Span $span): void
{
    LogtideSdk::getCurrentHub()->finishSpan($span);
}

function flush(): void
{
    LogtideSdk::getCurrentHub()->flush();
}

function getTraceparent(): string
{
    $scope = LogtideSdk::getCurrentHub()->getScope();
    $span = $scope->getSpan();

    if ($span !== null) {
        $flags = $span->isSampled() ? '01' : '00';
        return "00-{$span->getTraceId()}-{$span->getSpanId()}-{$flags}";
    }

    $context = $scope->getPropagationContext();

    // with nothing traced and nothing inbound, each call is on its own: the scope's ids would put
    // every outgoing request of a worker into one trace
    return ($context->isRemote() ? $context : PropagationContext::create())->toTraceparent();
}

/** The `tracestate` to send along with getTraceparent(), when there is one. */
function getTracestate(): ?string
{
    $scope = LogtideSdk::getCurrentHub()->getScope();
    $span = $scope->getSpan();

    return $span !== null ? $span->getTraceState() : $scope->getPropagationContext()->getTraceState();
}

/**
 * Headers to put on an outgoing request so the next service continues the trace.
 *
 * @return array<string, string>
 */
function getTraceHeaders(): array
{
    $headers = ['traceparent' => getTraceparent()];
    $traceState = getTracestate();
    if ($traceState !== null) {
        $headers['tracestate'] = $traceState;
    }

    return $headers;
}

function continueTrace(string $traceparent, ?string $tracestate = null): void
{
    $context = PropagationContext::fromTraceparent($traceparent, $tracestate);
    if ($context !== null) {
        LogtideSdk::getCurrentHub()->getScope()->setPropagationContext($context);
    }
}

/**
 * Sets up the OpenTelemetry SDK to export traces to LogTide.
 *
 * @param array{dsn?: string|null, api_url?: string|null, api_key?: string|null, service: string, environment?: string|null,
 *     release?: string|null, traces_sample_rate?: float|int, set_global?: bool, timeout?: float} $config
 * @return \OpenTelemetry\SDK\Trace\TracerProvider
 */
function configureOpenTelemetry(array $config): object
{
    return OpenTelemetry\Preset::configureTracing($config);
}

/**
 * Returns a copy of an openai-php/client `OpenAI\Client` that records chat completions, responses
 * and embeddings as spans. Anything else is returned as it is. The original is not modified.
 *
 * Options: capture_content (default false), conversation_id, provider, scope.
 *
 * @template T of object
 * @param T $client
 * @param array<string, mixed> $options
 * @return T
 */
function wrapOpenAI(object $client, array $options = []): object
{
    if (!$client instanceof \OpenAI\Client) {
        return $client;
    }
    // a release with a transporter method we do not know could not even load our transporter
    $known = ['addHeader', 'requestObject', 'requestStringOrObject', 'requestContent', 'requestStream'];
    if (array_diff(get_class_methods(\OpenAI\Contracts\TransporterContract::class), $known) !== []) {
        return $client;
    }
    try {
        $transporter = (new \ReflectionProperty(\OpenAI\Client::class, 'transporter'))->getValue($client);
        $transporter = $transporter instanceof Ai\OpenAi\Transporter ? $transporter->inner : clone $transporter;

        /** @var T $copy OpenAI\Client is final */
        $copy = new \OpenAI\Client(new Ai\OpenAi\Transporter($transporter, $options));

        return $copy;
    } catch (\Throwable) {
        return $client;
    }
}

/**
 * Returns a copy of an anthropic-ai/sdk client (`Anthropic\Client` or a platform one) that records its message calls, plain
 * and beta, as spans. Anything else is returned as it is. The original is not modified.
 *
 * Options: capture_content (default false), conversation_id, provider, scope, and
 * keep_client_telemetry (default false): the client's own OpenTelemetry spans stay on in the copy.
 *
 * @template T of object
 * @param T $client
 * @param array<string, mixed> $options
 * @return T
 */
function wrapAnthropic(object $client, array $options = []): object
{
    // the base class, since not every official client (Foundry) extends Anthropic\Client
    if (!$client instanceof \Anthropic\Core\BaseClient) {
        return $client;
    }
    try {
        /** @var T $copy a clone keeps the class */
        $copy = Ai\Anthropic\Wrapper::wrap($client, $options);

        return $copy;
    } catch (\Throwable) {
        return $client;
    }
}

/**
 * Records a model call made without a wrapped client, or a tool your code runs for the model.
 *
 * Info: operation (default chat; execute_tool for a tool), provider, model, conversation_id,
 * tool_name, capture_content, and, recorded only with capture_content, tool_arguments,
 * input_messages and system_instructions. scope makes the call a child of that scope's span.
 *
 * @param array<string, mixed> $info
 */
function startAiCall(array $info = []): AiCall
{
    return AiCall::start($info);
}

/**
 * Runs the callback so that the AI calls made in it carry `$id` as their conversation id. Fibers
 * and Swoole coroutines do not see each other's.
 *
 * @template T
 * @param callable(): T $callback
 * @return T
 */
function withConversation(string $id, callable $callback): mixed
{
    return Ai\Context::withConversation($id, $callback);
}
