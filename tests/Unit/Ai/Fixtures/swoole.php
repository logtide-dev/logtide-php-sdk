<?php

namespace Swoole;

/** Stands in for the extension: coroutine 3 is a child of coroutine 1. */
class Coroutine
{
    public static int $current = -1;

    /** @var array<int, \ArrayObject<string, mixed>> */
    private static array $contexts = [];

    public static function getCid(): int
    {
        return self::$current;
    }

    public static function getPcid(int $cid = 0): int
    {
        return $cid === 3 ? 1 : -1;
    }

    public static function getContext(int $cid = 0): \ArrayObject
    {
        return self::$contexts[$cid ?: self::$current] ??= new \ArrayObject();
    }
}
