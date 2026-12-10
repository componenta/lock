<?php

declare(strict_types=1);

use Componenta\Lock\MemoryLockManager;
use Componenta\Lock\LockMode;
use Componenta\Lock\CapacityException;
use Componenta\Lock\LockException;

require_once __DIR__ . '/Timing.php';

return [
    ...require __DIR__ . '/boundary-contract.php',
    'exclusive ownership excludes another acquisition until release' => static function (Closure $same): void {
        $manager = new MemoryLockManager();
        $lock = $manager->tryAcquire('order:1');
        $same(true, $lock !== null);
        $same(null, $manager->tryAcquire('order:1'));
        $same(true, $lock->release());
        $same(false, $lock->release());
        $same(true, $manager->tryAcquire('order:1') !== null);
    },
    'shared owners coexist and exclude an exclusive owner' => static function (Closure $same): void {
        $manager = new MemoryLockManager();
        $a = $manager->tryAcquire('catalog', LockMode::Shared);
        $b = $manager->tryAcquire('catalog', LockMode::Shared);
        $same(true, $a !== null && $b !== null);
        $same('catalog', $a->key);
        $same(LockMode::Shared, $b->mode);
        $same(null, $manager->tryAcquire('catalog'));
        $same(true, $a->release());
        $same(false, $a->isHeld());
        $same(true, $b->isHeld());
        $same(null, $manager->tryAcquire('catalog'));
        $same(true, $b->release());
        $same(true, $manager->tryAcquire('catalog') !== null);
    },
    'expired owners cannot release or renew their successor' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$now): int { return $now; }));
        $first = $manager->tryAcquireLease('payment', 10);
        $same(true, $first !== null);
        $now = 9_999_999;
        $same(true, $first->isHeld());
        $same(null, $manager->tryAcquire('payment'));
        $now = 10_000_000;
        $second = $manager->tryAcquireLease('payment', 10);
        $same(true, $second !== null);
        $same(false, $first->isHeld());
        $same(false, $first->renew(100));
        $same(false, $first->release());
        $same(true, $second->isHeld());
        $same(null, $manager->tryAcquire('payment'));
    },
    'renewal replaces the duration without changing ownership' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$now): int { return $now; }));
        $lease = $manager->tryAcquireLease('job', 100);
        $now = 20_000_000;
        $same(true, $lease->renew(10));
        $now = 29_999_999;
        $same(true, $lease->isHeld());
        $now = 30_000_000;
        $same(false, $lease->release());
        $same(false, $lease->renew(100));
        $same(true, $manager->tryAcquire('job') !== null);
    },
    'shared leases and nonexpiring locks share the same ownership namespace' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$now): int { return $now; }));
        $lease = $manager->tryAcquireLease('catalog', 1, LockMode::Shared);
        $reader = $manager->tryAcquire('catalog', LockMode::Shared);
        $same(true, $lease !== null && $reader !== null);
        $same(null, $manager->tryAcquireLease('catalog', 100));
        $now = 1_000_000;
        $same(false, $lease->isHeld());
        $same(true, $reader->isHeld());
        $same(null, $manager->tryAcquire('catalog'));
        $same(true, $reader->release());
        $same(true, $manager->tryAcquireLease('catalog', 100) !== null);
    },
    'capacity errors are not contention and expired entries free capacity' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$now): int { return $now; }), maxOwners: 2);
        $a = $manager->tryAcquire('a');
        $b = $manager->tryAcquireLease('b', 1);
        $same(null, $manager->tryAcquire('a'));
        $caught = false;
        try { $manager->tryAcquire('c'); } catch (CapacityException) { $caught = true; }
        $same(true, $caught);
        $same(true, $a->isHeld());
        $now = 1_000_000;
        $same(true, $manager->tryAcquire('c') !== null);
        $same(false, $b->isHeld());
        $same(0, $manager->pruneExpired());
        $same(true, $a->release());
        $same(true, $manager->tryAcquireLease('d', 1) !== null);
        $now = 2_000_000;
        $same(1, $manager->pruneExpired());
    },
    'keys are exact and invalid inputs do not change ownership' => static function (Closure $same): void {
        $manager = new MemoryLockManager();
        $a = $manager->tryAcquire('01');
        $same(true, $manager->tryAcquire('1') !== null);
        $same(true, $manager->tryAcquire('01 ') !== null);
        foreach (['', str_repeat('a', 513), "a\0b", "x\n"] as $key) {
            $caught = false;
            try { $manager->tryAcquire($key); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
        }
        foreach ([0, -1, PHP_INT_MAX] as $ttl) {
            $caught = false;
            try { $manager->tryAcquireLease('01', $ttl); } catch (InvalidArgumentException) { $caught = true; }
            $same(true, $caught);
        }
        $same(true, $a->isHeld());
        $same(null, $manager->tryAcquire('01'));
    },
    'clock failures and backward readings cannot release live leases' => static function (Closure $same): void {
        $now = 100;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$now): mixed { return $now; }));
        $lease = $manager->tryAcquireLease('lease', 10);
        $plain = $manager->tryAcquire('plain');
        foreach ([99, -1, 100.0, null] as $invalid) {
            $now = $invalid;
            $caught = false;
            try { $lease->release(); } catch (LockException) { $caught = true; }
            $same(true, $caught);
        }
        $same(true, $plain->release());
        $now = 101;
        $same(true, $lease->isHeld());
        $same(true, $lease->release());
    },
    'near integer limits lease arithmetic stays exact' => static function (Closure $same): void {
        $now = PHP_INT_MAX - 1_000_000;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$now): int { return $now; }));
        $lease = $manager->tryAcquireLease('edge', 1);
        $now = PHP_INT_MAX - 1;
        $same(true, $lease->isHeld());
        $now = PHP_INT_MAX;
        $same(false, $lease->isHeld());
        $same(true, $manager->tryAcquireLease('edge', 1) !== null);
    },
    'reentrant clock callbacks cannot mutate the manager' => static function (Closure $same): void {
        $manager = null;
        $reenter = true;
        $manager = new MemoryLockManager(clock: lockClock(static function () use (&$manager, &$reenter): int {
            if ($reenter) { $reenter = false; $manager->tryAcquire('nested'); }
            return 0;
        }));
        $caught = false;
        try { $manager->tryAcquire('outer'); } catch (LockException) { $caught = true; }
        $same(true, $caught);
        $reenter = false;
        $same(true, $manager->tryAcquire('nested') !== null);
        $same(true, $manager->tryAcquire('outer') !== null);
    },
    'ownership and manager cannot be cloned or serialized' => static function (Closure $same): void {
        $manager = new MemoryLockManager();
        $lock = $manager->tryAcquire('owned');
        $lease = $manager->tryAcquireLease('leased', 60_000);
        foreach ([$manager, $lock, $lease] as $object) {
            $caught = false;
            try { clone $object; } catch (LogicException) { $caught = true; }
            $same(true, $caught);
            $caught = false;
            try { serialize($object); } catch (LogicException) { $caught = true; }
            $same(true, $caught);
        }
        $same(true, $lock->isHeld());
        $same(true, $lease->isHeld());
        $same(null, $manager->tryAcquire('owned'));
    },
    'separate manager instances do not share ownership' => static function (Closure $same): void {
        $first = new MemoryLockManager();
        $second = new MemoryLockManager();
        $a = $first->tryAcquire('same');
        $b = $second->tryAcquire('same');
        $same(true, $a !== null && $b !== null);
        $same(true, $a->release());
        $same(true, $b->isHeld());
        $same(null, $second->tryAcquire('same'));
    },
    ...require __DIR__ . '/clock-contract.php',
    ...require __DIR__ . '/wait-contract.php',
    ...require __DIR__ . '/fencing-contract.php',
    ...require __DIR__ . '/expiry-contract.php',
];
