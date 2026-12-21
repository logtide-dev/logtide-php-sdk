<?php

declare(strict_types=1);

namespace LogTide\Ai\Format;

use LogTide\Ai\AiCall;
use LogTide\Ai\Content;

/**
 * How one provider endpoint says what was asked and answered. An instance serves one call: it
 * collects the events of a streamed answer.
 *
 * @internal
 */
abstract class Format
{
    /** Bytes of each block of a streamed answer that are kept, well over what is exported. */
    private const MAX_BLOCK = 32768;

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
        $text = is_string($target) ? $target : '';
        if (is_string($delta) && !str_ends_with($text, Content::CUT)) {
            $target = Content::clamp($text . $delta, self::MAX_BLOCK);
        }
    }

    /**
     * The tool input a stream sent in pieces. Cut or cut off, it is no longer JSON, and what cannot
     * be parsed cannot be cleared of files and links: it is not kept.
     */
    protected static function arguments(string $json): string
    {
        json_decode($json);

        return $json === '' || json_last_error() === JSON_ERROR_NONE ? $json : '[truncated]';
    }

    /** A whole value a stream sent at once, with its strings cut to the size of a block. */
    protected static function bounded(mixed $value): mixed
    {
        if (is_string($value)) {
            return Content::clamp($value, self::MAX_BLOCK);
        }

        return is_array($value) ? array_map(self::bounded(...), $value) : $value;
    }
}
