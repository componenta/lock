<?php

declare(strict_types=1);

namespace Componenta\Lock\Internal;

use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\MonotonicReading;
use Componenta\Lock\LockException;
use RuntimeException;
use Throwable;

/** @internal Lock's exception boundary for the shared time source and validator. */
final class LockTime
{
    private function __construct() {}

    public static function read(MonotonicClockInterface $clock): int|float
    {
        try {
            return $clock->nowNanoseconds();
        } catch (Throwable $failure) {
            throw new LockException('Monotonic clock failed.', 0, $failure);
        }
    }

    /** Accept only an exact integer nanosecond tick; never narrow a float. */
    public static function accept(int|float $reading, ?int $previous = null): int
    {
        try {
            return MonotonicReading::validate($reading, $previous, integerOnly: true);
        } catch (RuntimeException) {
            throw new LockException('Invalid monotonic clock reading.');
        }
    }
}
