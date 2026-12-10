<?php

declare(strict_types=1);

use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
use Componenta\Clock\SleeperInterface;
use Componenta\Clock\MonotonicClockInterface;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockException;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\MemoryLockManager;

return [
    'shared clock and sleeper drive exact lease and polling boundaries' => static function (Closure $same): void {
        $clock = new ManualMonotonicClock(123);
        $manager = new MemoryLockManager($clock);
        $held = $manager->tryAcquireLease('key', 2);
        $waiter = new LockWaiter(1, $clock, new ManualSleeper($clock));
        $lease = $waiter->acquireLeaseWithin($manager, 'key', 3, 5);
        $same(true, $lease !== null);
        $same(2_000_123, $clock->nowNanoseconds());
        $same(false, $held->isHeld());
        $clock->advance(2_999_999);
        $same(true, $lease->isHeld());
        $clock->advance(1);
        $same(false, $lease->isHeld());
        $same(false, $lease->release());
        $same(true, $manager->tryAcquire('key')->release());
    },
    'fractional microsecond interruption cannot poll before the full integer interval or after the budget' => static function (Closure $same): void {
        foreach ([2, 1] as $budget) {
            $clock = new ManualMonotonicClock(123);
            $manager = new MemoryLockManager($clock);
            $held = $manager->tryAcquire('key');
            $sleeper = new class($clock, $held) implements SleeperInterface {
                public array $requests = [];
                public function __construct(private ManualMonotonicClock $clock, private LockInterface $held) {}
                public function sleepMicroseconds(int $microseconds): void
                {
                    $this->requests[] = $microseconds;
                    if (count($this->requests) === 1) {
                        $this->clock->advance(999_999);
                        $this->held->release();
                    } elseif (count($this->requests) === 2) {
                        $this->clock->advance($microseconds * 1000);
                    } else {
                        throw new RuntimeException('Unexpected additional polling wait.');
                    }
                }
            };
            $probe = new class($manager, $clock) implements LockManagerInterface {
                public array $attempts = [];
                public function __construct(private MemoryLockManager $manager, private ManualMonotonicClock $clock) {}
                public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface
                {
                    $this->attempts[] = $this->clock->nowNanoseconds();
                    return $this->manager->tryAcquire($key, $mode);
                }
            };
            $lock = (new LockWaiter(1, $clock, $sleeper))->acquireWithin($probe, 'key', $budget);
            $same([1000, 1], $sleeper->requests);
            $same(1_001_122, $clock->nowNanoseconds());
            $same($budget === 2 ? [123, 1_001_122] : [123], $probe->attempts);
            if ($budget === 2) {
                $same(true, $lock !== null);
                $same(true, $lock->release());
            } else {
                $same(null, $lock);
                $same(true, $manager->tryAcquire('key')->release());
            }
        }
    },
    'shared integer validation keeps the memory high-water mark after a rejected float' => static function (Closure $same): void {
        $clock = new class implements MonotonicClockInterface {
            public int|float $tick = 100;
            public function nowNanoseconds(): int|float { return $this->tick; }
        };
        $manager = new MemoryLockManager($clock);
        $lease = $manager->tryAcquireLease('key', 1);
        foreach ([100.0, PHP_INT_MAX + 1.0, NAN, INF, -1, 99] as $invalid) {
            $clock->tick = $invalid;
            $caught = null;
            try { $lease->release(); } catch (LockException $error) { $caught = $error; }
            $same(true, $caught instanceof LockException);
            $same(null, $caught->getPrevious());
        }
        $clock->tick = 100;
        $same(true, $lease->isHeld());
        $clock->tick = 1_000_100;
        $same(false, $lease->isHeld());
        $same(true, $manager->tryAcquire('key')->release());
    },
];
