<?php

declare(strict_types=1);

namespace LogTide\Ai\Anthropic;

use Anthropic\Core\BaseClient;
use LogTide\Ai\Recording;
use LogTide\LogtideSdk;

/**
 * Copies a client, and the services that hold it, so that the copy carries the recording
 * middleware. The original is not touched.
 *
 * @internal
 */
final class Wrapper
{
    /** What the stand-in for the beta messages service implements. */
    private const BETA_METHODS = ['create', 'createStream', 'countTokens', 'thread', 'toolRunner'];

    private function __construct()
    {
    }

    /** @param array<string, mixed> $options */
    public static function wrap(BaseClient $client, array $options): BaseClient
    {
        // with an SDK to record the calls, the client's own spans would count each of them twice
        $quiet = LogtideSdk::getCurrentHub()->getClient() !== null && ($options['keep_client_telemetry'] ?? false) !== true;
        $copy = self::copy($client, new Middleware($options), $quiet);

        // The tool runner and the message threads send later, so the context is taken when they are
        // made. Older releases without them keep their own beta service, and so does a client wrapped
        // without an SDK, which has nothing to record with and must keep its classes.
        if (LogtideSdk::getCurrentHub()->getClient() !== null && self::canStandIn()) {
            try {
                /** @var \Closure(): \Anthropic\Client $bound only an Anthropic\Client takes the stand-in */
                $bound = static fn (): BaseClient => self::copy(
                    $client,
                    new Middleware($options, Recording::capture($options)),
                    $quiet,
                );
                $property = new \ReflectionProperty($copy, 'beta');
                $property->setValue($copy, new Beta($property->getValue($copy), $bound));
            } catch (\Throwable) {
                // a client whose beta service has its own type keeps it
            }
        }

        return $copy;
    }

    /**
     * Asked before the stand-in is loaded: a release with a method it lacks could not load it at all.
     */
    private static function canStandIn(): bool
    {
        return class_exists(\Anthropic\Lib\Threads\BetaMessageThread::class)
            && array_diff(get_class_methods(\Anthropic\ServiceContracts\Beta\MessagesContract::class), self::BETA_METHODS) === [];
    }

    private static function copy(BaseClient $client, Middleware $middleware, bool $quiet): BaseClient
    {
        /** @var \SplObjectStorage<object, object> $copies */
        $copies = new \SplObjectStorage();

        /** @var BaseClient */
        return self::rebind($client, $middleware, $quiet, $copies);
    }

    /** @param \SplObjectStorage<object, object> $copies */
    private static function rebind(object $object, Middleware $middleware, bool $quiet, \SplObjectStorage $copies): object
    {
        if ($object instanceof Beta) {
            $object = $object->inner;
        }
        if (isset($copies[$object])) {
            return $copies[$object];
        }
        $copy = clone $object;
        $copies[$object] = $copy;

        for ($class = new \ReflectionClass($object); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if ($property->isStatic() || $property->isReadOnly() || !$property->isInitialized($copy)) {
                    continue;
                }
                $value = $property->getValue($copy);
                if (is_object($value) && self::holdsAClient($value)) {
                    $property->setValue($copy, self::rebind($value, $middleware, $quiet, $copies));
                }
            }
        }

        if ($copy instanceof BaseClient) {
            $property = new \ReflectionProperty(BaseClient::class, 'options');
            $options = $property->getValue($copy);
            $others = array_filter($options->middleware ?? [], static fn (mixed $m): bool => !$m instanceof Middleware);
            $property->setValue($copy, $options->withMiddleware([$middleware, ...array_values($others)]));
            // there is no public switch on a client that exists; releases without spans of their own lack this
            if ($quiet && property_exists(BaseClient::class, 'traces')) {
                (new \ReflectionProperty(BaseClient::class, 'traces'))->setValue($copy, false);
            }
        }

        return $copy;
    }

    private static function holdsAClient(object $value): bool
    {
        return $value instanceof BaseClient
            || $value instanceof Beta
            || (str_starts_with($value::class, 'Anthropic\\') && str_ends_with($value::class, 'Service'));
    }
}
