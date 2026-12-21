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
 * `$client->beta->messages` of a wrapped client. Same methods and results; `thread()` and
 * `toolRunner()` are served by a copy of the client that remembers the conversation and parent
 * span of the moment they were called.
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
        return ($this->bound)()->beta->messages->thread(...$params);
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
