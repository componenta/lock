<?php

declare(strict_types=1);

namespace Componenta\Lock;

use Closure;
use Componenta\Clock\MonotonicClock;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Clock\NativeSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Lock\Internal\LockTime;
use InvalidArgumentException;
use Throwable;

/** Bounded polling policy, independent of the underlying ownership manager. */
final readonly class LockWaiter
{
    private int $pollNanoseconds;

    public function __construct(
        int $pollIntervalMilliseconds = 10,
        private MonotonicClockInterface $clock = new MonotonicClock(),
        private SleeperInterface $sleeper = new NativeSleeper(),
    ) {
        if (PHP_INT_SIZE !== 8) {
            throw new LockException('Lock waiting requires 64-bit PHP.');
        }
        if ($pollIntervalMilliseconds < 1) {
            throw new InvalidArgumentException('Polling interval must be positive.');
        }
        $this->pollNanoseconds = self::nanoseconds($pollIntervalMilliseconds);
    }

    /**
     * Null means contention persisted until the wait budget ended. Zero waits for nothing.
     * An already-started acquisition may return after the deadline, including with ownership.
     * @throws InvalidArgumentException Invalid arguments.
     * @throws LockException Operational failure.
     */
    public function acquireWithin(LockManagerInterface $manager, string $key, int $waitMilliseconds, LockMode $mode = LockMode::Exclusive): ?LockInterface
    {
        return $this->wait(static fn (): ?LockInterface => $manager->tryAcquire($key, $mode), $waitMilliseconds);
    }

    /**
     * Like acquireWithin(), with the same lease TTL on each attempted acquisition.
     * The wait budget does not reduce the requested TTL.
     * @throws InvalidArgumentException Invalid arguments.
     * @throws LockException Operational failure.
     */
    public function acquireLeaseWithin(LeaseManagerInterface $manager, string $key, int $ttlMilliseconds, int $waitMilliseconds, LockMode $mode = LockMode::Exclusive): ?LeaseInterface
    {
        return $this->wait(static fn (): ?LeaseInterface => $manager->tryAcquireLease($key, $ttlMilliseconds, $mode), $waitMilliseconds);
    }

    /**
     * Wait for an exclusive fenced lease, with the original TTL on every attempt.
     * @throws InvalidArgumentException Invalid arguments.
     * @throws LockException Operational failure.
     */
    public function acquireFencedLeaseWithin(FencedLeaseManagerInterface $manager, string $key, int $ttlMilliseconds, int $waitMilliseconds): ?FencedLeaseInterface
    {
        return $this->wait(static fn (): ?FencedLeaseInterface => $manager->tryAcquireFencedLease($key, $ttlMilliseconds), $waitMilliseconds);
    }

    /**
     * @template T of LockInterface
     * @param Closure(): ?T $attempt
     * @return ?T
     */
    private function wait(Closure $attempt, int $waitMilliseconds): ?LockInterface
    {
        $budget = self::nanoseconds($waitMilliseconds);
        if ($budget === 0) {
            return $attempt();
        }
        $start = $last = $this->sample();
        while (true) {
            $lock = $attempt();
            if ($lock !== null) {
                // No clock read or sleep after acquiring ownership.
                return $lock;
            }
            $last = $this->sample($last);
            $remaining = $budget - ($last - $start);
            if ($remaining <= 0) {
                return null;
            }
            // Sleep until the next polling instant, even if a sleep is interrupted.
            $interval = min($this->pollNanoseconds, $remaining);
            $sleepStart = $last;
            do {
                $this->pause($interval - ($last - $sleepStart));
                $last = $this->sample($last);
                if ($last - $start >= $budget) {
                    return null;
                }
            } while ($last - $sleepStart < $interval);
        }
    }

    private static function nanoseconds(int $milliseconds): int
    {
        if ($milliseconds < 0 || $milliseconds > intdiv(PHP_INT_MAX, 1_000_000)) {
            throw new InvalidArgumentException('Wait duration must be nonnegative and representable in integer nanoseconds.');
        }
        return $milliseconds * 1_000_000;
    }

    private function sample(?int $previous = null): int
    {
        return LockTime::accept(LockTime::read($this->clock), $previous);
    }

    private function pause(int $nanoseconds): void
    {
        // Requests are positive. Round a partial microsecond up, then recheck.
        $microseconds = intdiv($nanoseconds - 1, 1000) + 1;
        try {
            $this->sleeper->sleepMicroseconds($microseconds);
        } catch (Throwable $failure) {
            throw new LockException('Lock polling sleep failed.', 0, $failure);
        }
    }
}
