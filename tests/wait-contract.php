<?php

declare(strict_types=1);

use Componenta\Lock\CapacityException;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\LockException;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\MemoryLockManager;

return [
    'zero wait attempts once without clock or sleep' => static function (Closure $same): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $unexpected = static function (): never { throw new RuntimeException('Unexpected timing call.'); };
        $waiter = new LockWaiter(clock: lockClock($unexpected), sleeper: lockSleeper($unexpected));
        $first = $waiter->acquireWithin($manager, 'key', 0);
        $same(true, $first !== null);
        $same(null, $waiter->acquireWithin($manager, 'key', 0));
        $same(true, $first->release());
        $lease = $waiter->acquireLeaseWithin($manager, 'key', 10, 0);
        $same(true, $lease !== null);
        $same(null, $waiter->acquireWithin($manager, 'key', 0));
        $same(true, $lease->release());
    },
    'waiting acquires after an earlier lease expires before the deadline' => static function (Closure $same): void {
        $now = 0;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Polling failed to make progress.'); }
            return $now;
        };
        $manager = new MemoryLockManager(lockClock($clock));
        $held = $manager->tryAcquireLease('key', 12);
        $waiter = new LockWaiter(5, lockClock($clock), lockSleeper(static function (int $ns) use (&$now): void { $now += $ns; }));
        $acquired = $waiter->acquireWithin($manager, 'key', 20);
        $same(true, $acquired !== null);
        $same(15_000_000, $now);
        $same(false, $held->isHeld());
        $same(true, $acquired->isHeld());
        $same(true, $acquired->release());
    },
    'deadline is inclusive even when the previous lease expires at that instant' => static function (Closure $same): void {
        $now = 0;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Polling failed to make progress.'); }
            return $now;
        };
        $manager = new MemoryLockManager(lockClock($clock));
        $held = $manager->tryAcquireLease('key', 12);
        $sleeps = [];
        $waiter = new LockWaiter(5, lockClock($clock), lockSleeper(static function (int $ns) use (&$now, &$sleeps): void {
            $sleeps[] = $ns;
            $now += $ns;
        }));
        $same(null, $waiter->acquireWithin($manager, 'key', 12));
        $same(12_000_000, $now);
        $same([5_000_000, 5_000_000, 2_000_000], $sleeps);
        $same(false, $held->isHeld());
        $same(true, $manager->tryAcquire('key') !== null);
    },
    'waiting for a lease preserves its requested TTL and mode' => static function (Closure $same): void {
        $now = 0;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Polling failed to make progress.'); }
            return $now;
        };
        $manager = new MemoryLockManager(lockClock($clock));
        $held = $manager->tryAcquire('key');
        $waiter = new LockWaiter(5, lockClock($clock), lockSleeper(static function (int $ns) use (&$now, $held): void {
            $now += $ns;
            $held->release();
        }));
        $lease = $waiter->acquireLeaseWithin($manager, 'key', 10, 6, LockMode::Shared);
        $same(true, $lease !== null);
        $same(LockMode::Shared, $lease->mode);
        $same(5_000_000, $now);
        $same(true, $manager->tryAcquire('key', LockMode::Shared) !== null);
        $now = 14_999_999;
        $same(true, $lease->isHeld());
        $now = 15_000_000;
        $same(false, $lease->isHeld());
    },
    'interrupted sleep does not cause an early polling attempt' => static function (Closure $same): void {
        $now = 0;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Polling failed to make progress.'); }
            return $now;
        };
        $manager = new MemoryLockManager(lockClock($clock));
        $manager->tryAcquireLease('key', 1);
        $waiter = new LockWaiter(5, lockClock($clock), lockSleeper(static function (int $ns) use (&$now): void {
            $now += min(1_000_000, $ns);
        }));
        $lock = $waiter->acquireWithin($manager, 'key', 10);
        $same(true, $lock !== null);
        $same(5_000_000, $now);
    },
    'successful in-flight acquisition is returned even after the wait budget' => static function (Closure $same): void {
        $now = 0;
        $clock = static function () use (&$now): int {
            if ($now >= 10_000_000) { throw new RuntimeException('Unexpected post-acquisition clock read.'); }
            return $now;
        };
        $memory = new MemoryLockManager(lockClock(static fn (): int => 0));
        $adapter = new class(static function () use (&$now, $memory): ?LockInterface {
            $now = 10_000_000;
            return $memory->tryAcquire('key');
        }) implements LockManagerInterface {
            public function __construct(private readonly Closure $acquire) {}
            public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface
            {
                return ($this->acquire)();
            }
        };
        $waiter = new LockWaiter(5, lockClock($clock));
        $lock = $waiter->acquireWithin($adapter, 'key', 1);
        $same(true, $lock !== null);
        $same(true, $lock->isHeld());
        $same(null, $memory->tryAcquire('key'));
        $same(true, $lock->release());
    },
    'backend failures are propagated without retry or sleep' => static function (Closure $same): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0), maxOwners: 1);
        $held = $manager->tryAcquire('existing');
        $unexpected = static function (): never { throw new RuntimeException('Unexpected sleep.'); };
        $waiter = new LockWaiter(5, lockClock(static fn (): int => 0), lockSleeper($unexpected));
        $caught = false;
        try { $waiter->acquireWithin($manager, 'other', 100); } catch (CapacityException) { $caught = true; }
        $same(true, $caught);
        $same(true, $held->isHeld());
        $error = new IndeterminateLockException('Outcome unknown.');
        $adapter = new class($error) implements LockManagerInterface {
            public function __construct(private readonly IndeterminateLockException $error) {}
            public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface
            {
                throw $this->error;
            }
        };
        $observed = null;
        try { $waiter->acquireWithin($adapter, 'key', 100); } catch (IndeterminateLockException $e) { $observed = $e; }
        $same($error, $observed);
    },
    'invalid budgets and clock or sleep failures fail closed' => static function (Closure $same): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $held = $manager->tryAcquire('key');
        foreach ([0, -1, PHP_INT_MAX] as $interval) {
            $caught = false;
            try { new LockWaiter($interval); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
        }
        $waiter = new LockWaiter();
        foreach ([-1, PHP_INT_MAX] as $budget) {
            $caught = false;
            try { $waiter->acquireWithin($manager, 'other', $budget); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
            $same(true, $manager->tryAcquire('other')->release());
        }
        $now = 1;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Polling failed to make progress.'); }
            return $now;
        };
        $waiter = new LockWaiter(5, lockClock($clock), lockSleeper(static function () use (&$now): void { $now = 0; }));
        $caught = null;
        try { $waiter->acquireWithin($manager, 'key', 10); } catch (LockException $error) { $caught = $error; }
        $same(true, $caught !== null);
        $same(null, $caught->getPrevious());
        $cause = new RuntimeException('Sleep failed.');
        $reads = 0;
        $waiter = new LockWaiter(5, lockClock(static function () use (&$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Failed sleep did not terminate polling.'); }
            return 0;
        }), lockSleeper(static function () use ($cause): never { throw $cause; }));
        $observed = null;
        try { $waiter->acquireWithin($manager, 'key', 10); } catch (LockException $e) { $observed = $e->getPrevious(); }
        $same($cause, $observed);
        $same(true, $held->isHeld());
    },
    'wait arithmetic remains exact at the maximum clock reading' => static function (Closure $same): void {
        $now = PHP_INT_MAX - 1_000_000;
        $reads = 0;
        $clock = static function () use (&$now, &$reads): int {
            if (++$reads > 64) { throw new RuntimeException('Polling failed to make progress.'); }
            return $now;
        };
        $manager = new MemoryLockManager(lockClock($clock));
        $manager->tryAcquire('key');
        $waiter = new LockWaiter(100, lockClock($clock), lockSleeper(static function (int $ns) use (&$now): void { $now += $ns; }));
        $same(null, $waiter->acquireWithin($manager, 'key', 1));
        $same(PHP_INT_MAX, $now);
    },
    'native polling honors a positive budget under permanent contention' => static function (Closure $same): void {
        $manager = new MemoryLockManager();
        $held = $manager->tryAcquire('key');
        $waiter = new LockWaiter(1);
        $start = hrtime(true);
        $same(null, $waiter->acquireWithin($manager, 'key', 3));
        $same(true, hrtime(true) - $start >= 3_000_000);
        $same(true, $held->isHeld());
        $same(true, $held->release());
    },
];
