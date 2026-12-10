<?php

declare(strict_types=1);

use Componenta\Lock\FencedLeaseInterface;
use Componenta\Lock\FencedLeaseManagerInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;
use Componenta\Lock\IndeterminateLockException;
use Componenta\Lock\CapacityException;
use Componenta\Lock\LockException;
use Componenta\Lock\MemoryLockManager;

return [
    'successive fenced grants have strictly increasing immutable tokens' => static function (Closure $same): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $same(true, $manager instanceof FencedLeaseManagerInterface);
        $first = $manager->tryAcquireFencedLease('order', 100);
        $same(true, $first instanceof FencedLeaseInterface);
        $same(LockMode::Exclusive, $first->mode);
        $same(true, $first->fencingToken > 0);
        $token = $first->fencingToken;
        $same(true, $first->release());
        $second = $manager->tryAcquireFencedLease('order', 100);
        $same(true, $second !== null && $second->fencingToken > $token);
        $same($token, $first->fencingToken);
        $same(true, $second->release());
    },
    'fenced waiting preserves the acquired token and requested TTL' => static function (Closure $same): void {
        $now = 0;
        $clock = static function () use (&$now): int { return $now; };
        $manager = new MemoryLockManager(lockClock($clock));
        $first = $manager->tryAcquireFencedLease('key', 5);
        $waiter = new LockWaiter(2, lockClock($clock), lockSleeper(static function (int $ns) use (&$now): void { $now += $ns; }));
        $same(null, $waiter->acquireFencedLeaseWithin($manager, 'key', 10, 5));
        $same(5_000_000, $now);
        $second = $waiter->acquireFencedLeaseWithin($manager, 'key', 10, 0);
        $same(true, $second !== null && $second->fencingToken > $first->fencingToken);
        $same(false, $first->release());
        $now = 14_999_999;
        $same(true, $second->isHeld());
        $now = 15_000_000;
        $same(false, $second->isHeld());
    },
    'renewal preserves the token and expiry cannot resurrect an older grant' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }));
        $first = $manager->tryAcquireFencedLease('key', 5);
        $token = $first->fencingToken;
        $now = 4_000_000;
        $same(true, $first->renew(10));
        $same($token, $first->fencingToken);
        $now = 13_999_999;
        $same(null, $manager->tryAcquireFencedLease('key', 5));
        $now = 14_000_000;
        $same(1, $manager->pruneExpired());
        $second = $manager->tryAcquireFencedLease('key', 5);
        $same(true, $second !== null && $second->fencingToken > $token);
        $same(false, $first->renew(100));
        $same(false, $first->release());
        $same(false, $first->isHeld());
        $same($token, $first->fencingToken);
        $same(true, $second->isHeld());
        $same(true, $second->release());
    },
    'all acquisition capabilities share the same exclusion domain' => static function (Closure $same): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $shared = $manager->tryAcquire('key', LockMode::Shared);
        $sharedLease = $manager->tryAcquireLease('key', 100, LockMode::Shared);
        $same(null, $manager->tryAcquireFencedLease('key', 100));
        $same(true, $shared->release());
        $same(null, $manager->tryAcquireFencedLease('key', 100));
        $same(true, $sharedLease->release());
        $fenced = $manager->tryAcquireFencedLease('key', 100);
        $same(true, $fenced !== null);
        $same(null, $manager->tryAcquire('key', LockMode::Shared));
        $same(null, $manager->tryAcquire('key'));
        $same(null, $manager->tryAcquireLease('key', 100, LockMode::Shared));
        $same(null, $manager->tryAcquireLease('key', 100));
        $same(null, $manager->tryAcquireFencedLease('key', 100));
        $other = $manager->tryAcquireFencedLease('other', 100);
        $same(true, $other !== null && $other->fencingToken > $fenced->fencingToken);
        $same(true, $fenced->release());
        $same(true, $manager->tryAcquire('key') !== null);
        $same(true, $other->isHeld());
    },
    'invalid arguments and operational failures do not create fenced ownership' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }), maxOwners: 1);
        foreach ([['', 1], [str_repeat('x', 513), 1], ["x\n", 1], ['key', 0], ['key', -1], ['key', PHP_INT_MAX]] as [$key, $ttl]) {
            $caught = false;
            try { $manager->tryAcquireFencedLease($key, $ttl); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
        }
        $first = $manager->tryAcquireFencedLease('key', 5);
        $same(true, $first !== null);
        $caught = false;
        try { $manager->tryAcquireFencedLease('other', 5); } catch (CapacityException) { $caught = true; }
        $same(true, $caught);
        $same(true, $first->isHeld());
        $now = -1;
        $caught = false;
        try { $manager->tryAcquireFencedLease('key', 5); } catch (LockException) { $caught = true; }
        $same(true, $caught);
        $now = 5_000_000;
        $second = $manager->tryAcquireFencedLease('other', 5);
        $same(true, $second !== null && $second->fencingToken > $first->fencingToken);
        $same(false, $first->release());
        $same(true, $second->isHeld());
    },
    'fenced handles are immutable and cannot be cloned or serialized' => static function (Closure $same): void {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0));
        $lease = $manager->tryAcquireFencedLease('key', 100);
        $token = $lease->fencingToken;
        $caught = false;
        try { $lease->fencingToken = $token + 1; } catch (Error) { $caught = true; }
        $same(true, $caught);
        $caught = false;
        try { clone $lease; } catch (LogicException) { $caught = true; }
        $same(true, $caught);
        $caught = false;
        try { serialize($lease); } catch (LogicException) { $caught = true; }
        $same(true, $caught);
        $same($token, $lease->fencingToken);
        $same(true, $lease->isHeld());
    },
    'fenced waiting retries contention but propagates indeterminate results unchanged' => static function (Closure $same): void {
        $now = 0;
        $clock = static function () use (&$now): int { return $now; };
        $manager = new MemoryLockManager(lockClock($clock));
        $old = $manager->tryAcquireFencedLease('key', 3);
        $waiter = new LockWaiter(2, lockClock($clock), lockSleeper(static function (int $ns) use (&$now): void { $now += $ns; }));
        $new = $waiter->acquireFencedLeaseWithin($manager, 'key', 10, 5);
        $same(4_000_000, $now);
        $same(true, $new !== null && $new->fencingToken > $old->fencingToken);
        $same(true, $new->isHeld());
        $error = new IndeterminateLockException('Outcome unknown.');
        $adapter = new class($error) implements FencedLeaseManagerInterface {
            public function __construct(private readonly IndeterminateLockException $error) {}
            public function tryAcquireFencedLease(string $key, int $ttlMilliseconds): ?FencedLeaseInterface
            {
                throw $this->error;
            }
        };
        $observed = null;
        try { $waiter->acquireFencedLeaseWithin($adapter, 'key', 10, 5); } catch (IndeterminateLockException $e) { $observed = $e; }
        $same($error, $observed);
        $same(4_000_000, $now);
    },
];
