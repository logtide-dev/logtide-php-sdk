<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\AiCall;

/**
 * How one provider endpoint says what was asked and answered. An instance serves one call: it
 * collects the events of a streamed answer.
 *
 * @internal
 */
abstract class Format
{
    /** @var array<string, mixed> what a stream has said so far */
    protected array $data = [];

    abstract public function operation(): string;

    /**
     * @param array<array-key, mixed> $body the request
     * @return array{input_messages?: list<mixed>, system_instructions?: list<mixed>}
     */
    public function input(array $body): array
    {
        return [];
    }

    /** @param array<array-key, mixed> $data a whole answer */
    abstract public function record(AiCall $call, array $data): void;

    /** @param array<array-key, mixed> $event one event of a streamed answer */
    public function add(array $event, bool $capture): void
    {
    }

    /** @param array<array-key, mixed> $event whether the provider sends nothing after it */
    public function isLast(array $event): bool
    {
        return false;
    }

    /** Records what the stream has said, as far as it got. */
    public function finish(AiCall $call): void
    {
    }

    /** @return list<mixed> */
    protected static function items(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    protected static function int(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    protected static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    protected static function append(mixed &$target, mixed $delta): void
    {
        if (is_string($delta)) {
            $target = (is_string($target) ? $target : '') . $delta;
        }
    }
}
