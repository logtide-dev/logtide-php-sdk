<?php

declare(strict_types=1);

namespace LogTide\Ai\Anthropic;

use Anthropic\Beta\Messages\BetaMessage;
use Anthropic\Beta\Messages\BetaMessageTokensCount;
use Anthropic\Client;
use Anthropic\Core\Contracts\BaseStream;
use Anthropic\Lib\Threads\BetaMessageThread;
use Anthropic\Lib\Tools\BetaToolRunner;
use Anthropic\ServiceContracts\Beta\MessagesContract;

/**
 * `$client->beta->messages` of a wrapped client. Same methods and results; `toolRunner()` is served
 * by a copy of the client that remembers the conversation and parent span of the moment it was
 * called. A thread is an object the application keeps: each of its sends takes its own.
 */
final class BetaMessages implements MessagesContract
{
    /**
     * @internal
     *
     * @param \Closure(): Client $bound
     */
    public function __construct(
        private readonly MessagesContract $inner,
        private readonly \Closure $bound,
    ) {
    }

    public function create(mixed ...$params): BetaMessage
    {
        return $this->inner->create(...$params);
    }

    public function createStream(mixed ...$params): BaseStream
    {
        return $this->inner->createStream(...$params);
    }

    public function countTokens(mixed ...$params): BetaMessageTokensCount
    {
        return $this->inner->countTokens(...$params);
    }

    public function thread(mixed ...$params): BetaMessageThread
    {
        return $this->inner->thread(...$params);
    }

    public function toolRunner(mixed ...$params): BetaToolRunner
    {
        return ($this->bound)()->beta->messages->toolRunner(...$params);
    }

    public function __get(string $name): mixed
    {
        return $this->inner->{$name};
    }

    public function __isset(string $name): bool
    {
        return isset($this->inner->{$name});
    }
}
