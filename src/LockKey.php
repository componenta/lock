<?php

declare(strict_types=1);

namespace Componenta\Lock;

use InvalidArgumentException;

/** Shared byte-level key contract for every lock and lease manager. */
final class LockKey
{
    private const string ASCII_CONTROLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";

    private function __construct() {}

    /** @throws InvalidArgumentException Invalid key. */
    public static function validate(string $key): void
    {
        if ($key === '' || strlen($key) > 512 || strpbrk($key, self::ASCII_CONTROLS) !== false) {
            throw new InvalidArgumentException('Lock key must contain 1–512 bytes without ASCII control characters.');
        }
    }
}
