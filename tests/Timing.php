<?php

declare(strict_types=1);

use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\SleeperInterface;

/** Test-only clock boundary retaining each existing controlled timeline. */
function lockClock(Closure $read): MonotonicClockInterface
{
    return new readonly class($read) implements MonotonicClockInterface {
        public function __construct(private Closure $read) {}
        public function nowNanoseconds(): int|float
        {
            return ($this->read)();
        }
    };
}

/** Keep the independent nanosecond expectations in the existing test cases. */
function lockSleeper(Closure $wait): SleeperInterface
{
    return new readonly class($wait) implements SleeperInterface {
        public function __construct(private Closure $wait) {}
        public function sleepMicroseconds(int $microseconds): void
        {
            ($this->wait)($microseconds * 1000);
        }
    };
}
