<?php

declare(strict_types=1);

use Componenta\Lock\CapacityException;
use Componenta\Lock\LockException;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockKey;
use Componenta\Lock\LockManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\MemoryLockManager;

$error = static function (Closure $operation): Throwable {
    try { $operation(); } catch (Throwable $failure) { return $failure; }
    throw new RuntimeException('Expected an exception.');
};

return [
    'lock keys preserve all non-control bytes and reject every ASCII control' => static function (Closure $same): void {
        for ($byte = 0; $byte <= 255; ++$byte) {
            $accepted = true;
            try {
                LockKey::validate('prefix' . chr($byte) . 'suffix');
            } catch (InvalidArgumentException) {
                $accepted = false;
            }
            $same($byte >= 32 && $byte !== 127, $accepted);
        }
    },
    'all acquisition capabilities accept the exact key and TTL boundaries' => static function (Closure $same) use ($error): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $maximum = intdiv(PHP_INT_MAX, 1_000_000);
        $key = str_repeat('x', 511) . "\xff";
        foreach ([
            static fn (string $k) => $manager->tryAcquire($k),
            static fn (string $k) => $manager->tryAcquireLease($k, $maximum),
            static fn (string $k) => $manager->tryAcquireFencedLease($k, $maximum),
        ] as $acquire) {
            $lease = $acquire($key);
            $same($key, $lease->key);
            $same(true, $lease->release());
            foreach (['', $key . 'x', "a\x7f", "a\0b"] as $invalid) {
                $same(InvalidArgumentException::class, $error(static fn () => $acquire($invalid))::class);
            }
        }
        foreach ([$maximum + 1, 0] as $invalid) {
            $same(InvalidArgumentException::class, $error(static fn () => $manager->tryAcquireLease('key', $invalid))::class);
            $same(InvalidArgumentException::class, $error(static fn () => $manager->tryAcquireFencedLease('key', $invalid))::class);
        }
        $lease = $manager->tryAcquireLease('key', 1);
        $same(true, $lease->renew($maximum));
        $same(InvalidArgumentException::class, $error(static fn () => $lease->renew($maximum + 1))::class);
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
    },
    'default owner capacity admits exactly ten thousand live grants' => static function (Closure $same) use ($error): void {
        $same(InvalidArgumentException::class, $error(static fn () => new MemoryLockManager(maxOwners: 0))::class);
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $first = $manager->tryAcquire('key', LockMode::Shared);
        for ($i = 1; $i < 10_000; ++$i) {
            if ($manager->tryAcquire('key', LockMode::Shared) === null) {
                throw new RuntimeException('Unexpected shared contention.');
            }
        }
        $same(CapacityException::class, $error(static fn () => $manager->tryAcquire('other'))::class);
        $same(true, $first->release());
        $same(true, $manager->tryAcquire('other')->release());
    },
    'observing expiry removes the dead owner and never resurrects it' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }));
        $lease = $manager->tryAcquireLease('key', 1);
        $now = 1_000_000;
        $same(false, $lease->isHeld());
        $same(0, $manager->pruneExpired());
        $same(false, $lease->renew(100));
        $same(true, $manager->tryAcquire('key')->release());
    },
    'failed clock callbacks retain their cause and cannot mutate ownership' => static function (Closure $same) use ($error): void {
        $cause = new RuntimeException('Clock source failed.');
        $failed = false;
        $manager = new MemoryLockManager(lockClock(static function () use (&$failed, $cause): int {
            if ($failed) { throw $cause; }
            return 0;
        }));
        $lease = $manager->tryAcquireLease('key', 100);
        $failed = true;
        foreach ([$lease->release(...), $lease->isHeld(...), static fn () => $lease->renew(200),
            static fn () => $manager->tryAcquire('other')] as $operation) {
            $observed = $error($operation);
            $same(LockException::class, $observed::class);
            $same($cause, $observed->getPrevious());
        }
        $failed = false;
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
        $same(true, $manager->tryAcquire('other')->release());
    },
    'unserialization cannot manufacture an owner or reset a manager' => static function (Closure $same) use ($error): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $lock = $manager->tryAcquire('key');
        $lease = $manager->tryAcquireLease('lease', 100);
        $fenced = $manager->tryAcquireFencedLease('fenced', 100);
        foreach ([$manager, $lock, $lease, $fenced] as $object) {
            $class = $object::class;
            $payload = sprintf('O:%d:"%s":0:{}', strlen($class), $class);
            $same(LogicException::class, $error(static fn () => unserialize($payload, ['allowed_classes' => [$class]]))::class);
        }
        $same(true, $lock->isHeld());
        $same(true, $lease->isHeld());
        $same(true, $fenced->isHeld());
    },
    'default polling and interrupted sleeps respect absolute observed instants' => static function (Closure $same): void {
        foreach ([false, true] as $interrupted) {
            $now = 100_000_000;
            $reads = 0;
            $clock = static function () use (&$now, &$reads): int {
                if (++$reads > 32) { throw new RuntimeException('Polling failed to make progress.'); }
                return $now;
            };
            $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
            $held = $manager->tryAcquire('key');
            $sleeps = [];
            $sleep = static function (int $ns) use (&$now, &$sleeps, $held, $interrupted): void {
                if ($ns <= 0 || count($sleeps) > 16) { throw new RuntimeException('Invalid polling progress.'); }
                $sleeps[] = $ns;
                $now += $interrupted ? min($ns, 2_000_000) : $ns;
                if ($interrupted && $now >= 105_000_000) { $held->release(); }
            };
            $waiter = $interrupted
                ? new LockWaiter(5, lockClock($clock), lockSleeper($sleep))
                : new LockWaiter(clock: lockClock($clock), sleeper: lockSleeper($sleep));
            $lock = $waiter->acquireWithin($manager, 'key', $interrupted ? 10 : 25);
            if ($interrupted) {
                $same([5_000_000, 3_000_000, 1_000_000], $sleeps);
                $same(105_000_000, $now);
                $same(true, $lock !== null);
                $same(true, $lock->release());
            } else {
                $same([10_000_000, 10_000_000, 5_000_000], $sleeps);
                $same(125_000_000, $now);
                $same(null, $lock);
                $same(true, $held->release());
            }
        }
    },
    'observed deadline after contention does not invoke the sleeper' => static function (Closure $same): void {
        $now = 0;
        $manager = new class(static function () use (&$now): void { $now = 1_000_000; }) implements LockManagerInterface {
            public function __construct(private readonly Closure $elapsed) {}
            public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface
            {
                ($this->elapsed)();
                return null;
            }
        };
        $waiter = new LockWaiter(1, lockClock(static function () use (&$now): int { return $now; }),
            lockSleeper(static function (): never { throw new RuntimeException('Sleep after observed deadline.'); }));
        $same(null, $waiter->acquireWithin($manager, 'key', 1));
    },
    'waiter validates maximum durations and initial clock failures before acquisition' => static function (Closure $same) use ($error): void {
        $maximum = intdiv(PHP_INT_MAX, 1_000_000);
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $waiter = new LockWaiter($maximum, lockClock(static fn (): int => 0));
        $same(true, $waiter->acquireWithin($manager, 'key', $maximum)->release());
        $same(InvalidArgumentException::class, $error(static fn () => new LockWaiter($maximum + 1))::class);
        $same(InvalidArgumentException::class, $error(static fn () => $waiter->acquireWithin($manager, 'key', $maximum + 1))::class);
        $cause = new RuntimeException('Clock unavailable.');
        foreach ([-1, 1.5, 1.0, null, false, $cause] as $value) {
            $clock = static function () use ($value): mixed {
                if ($value instanceof Throwable) { throw $value; }
                return $value;
            };
            $waiter = new LockWaiter(1, lockClock($clock));
            $observed = $error(static fn () => $waiter->acquireWithin($manager, 'key', 1));
            $same(LockException::class, $observed::class);
            if ($value === null || $value === false) {
                // A source violating the shared typed interface throws before
                // the validator can see its returned value.
                $same(true, $observed->getPrevious() instanceof TypeError);
            } else {
                $same($value instanceof Throwable ? $value : null, $observed->getPrevious());
            }
            $same(true, $manager->tryAcquire('key')->release());
        }
    },
];
