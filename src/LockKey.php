<?php

declare(strict_types=1);

namespace Componenta\Lock;

use InvalidArgumentException;

/** Shared byte-level key contract for every lock and lease manager. */
final class LockKey
{
    private function __construct() {}

    /** @throws InvalidArgumentException Invalid key. */
    public static function validate(string $key): void
    {
        if ($key === '' || strlen($key) > 512 || preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
            throw new InvalidArgumentException('Lock key must contain 1–512 bytes without ASCII control characters.');
        }
    }
}
