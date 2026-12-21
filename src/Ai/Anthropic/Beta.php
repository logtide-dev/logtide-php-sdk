<?php

declare(strict_types=1);

namespace LogTide\Ai\Anthropic;

use Anthropic\Client;
use Anthropic\ServiceContracts\BetaContract;

/**
 * `$client->beta` of a wrapped client: the beta service with a `messages` service that knows when
 * a tool runner or a thread is made. The SDK's services are final, hence the stand-ins.
 *
 * @property BetaMessages $messages
 */
final class Beta implements BetaContract
{
    private ?BetaMessages $messagesService = null;

    /**
     * @internal
     *
     * @param \Closure(): Client $bound
     */
    public function __construct(
        public readonly BetaContract $inner,
        private readonly \Closure $bound,
    ) {
    }

    public function __get(string $name): mixed
    {
        $service = $this->inner->{$name};
        if ($name !== 'messages') {
            return $service;
        }

        return $this->messagesService ??= new BetaMessages($service, $this->bound);
    }

    public function __isset(string $name): bool
    {
        return isset($this->inner->{$name});
    }
}
