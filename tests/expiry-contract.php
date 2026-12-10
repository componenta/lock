<?php

declare(strict_types=1);

use Componenta\Lock\CapacityException;
use Componenta\Lock\LockMode;
use Componenta\Lock\MemoryLockManager;

return [
    'renewing or releasing the earliest shared lease preserves later expiry' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }));
        $a = $manager->tryAcquireLease('key', 2, LockMode::Shared);
        $b = $manager->tryAcquireLease('key', 5, LockMode::Shared);
        $c = $manager->tryAcquireLease('key', 8, LockMode::Shared);
        $ordinary = $manager->tryAcquire('key', LockMode::Shared);
        $same(true, $a->renew(10));
        $same(true, $b->release());
        $now = 2_000_000;
        $same(0, $manager->pruneExpired());
        $now = 5_000_000;
        $same(0, $manager->pruneExpired());
        $same(true, $a->isHeld());
        $same(true, $c->isHeld());
        $now = 8_000_000;
        $same(1, $manager->pruneExpired());
        $same(false, $c->isHeld());
        $same(true, $a->isHeld());
        $now = 10_000_000;
        $same(1, $manager->pruneExpired());
        $same(false, $a->isHeld());
        $same(null, $manager->tryAcquire('key'));
        $same(true, $ordinary->release());
        $same(true, $manager->tryAcquire('key') !== null);
    },
    'shortening a shared lease brings its expiry ahead of other owners' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }));
        $a = $manager->tryAcquireLease('key', 100, LockMode::Shared);
        $b = $manager->tryAcquireLease('key', 200, LockMode::Shared);
        $now = 1_000_000;
        $same(true, $b->renew(2));
        $now = 2_999_999;
        $same(0, $manager->pruneExpired());
        $now = 3_000_000;
        $same(1, $manager->pruneExpired());
        $same(false, $b->isHeld());
        $same(true, $a->isHeld());
        $same(null, $manager->tryAcquire('key'));
        $now = 100_000_000;
        $same(true, $manager->tryAcquire('key') !== null);
        $same(false, $a->release());
    },
    'an unreachable expiry can be shortened to the last representable tick' => static function (Closure $same): void {
        $now = PHP_INT_MAX - 2_000_000;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }));
        $a = $manager->tryAcquireLease('key', 10, LockMode::Shared);
        $b = $manager->tryAcquireLease('key', 20, LockMode::Shared);
        $same(0, $manager->pruneExpired());
        $same(true, $a->renew(2));
        $now = PHP_INT_MAX - 1;
        $same(0, $manager->pruneExpired());
        $now = PHP_INT_MAX;
        $same(1, $manager->pruneExpired());
        $same(false, $a->isHeld());
        $same(true, $b->isHeld());
        $same(0, $manager->pruneExpired());
        $same(null, $manager->tryAcquire('key'));
        $same(true, $b->release());
        $same(true, $manager->tryAcquireFencedLease('key', 1) !== null);
    },
    'extending a reachable deadline beyond the clock range does not expire its owner' => static function (Closure $same): void {
        $now = PHP_INT_MAX - 2_000_000;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }));
        $lease = $manager->tryAcquireFencedLease('key', 1);
        $same(true, $lease->renew(3));
        $now = PHP_INT_MAX;
        $same(0, $manager->pruneExpired());
        $same(true, $lease->isHeld());
        $same(null, $manager->tryAcquireFencedLease('key', 1));
        $same(true, $lease->release());
        $same(true, $manager->tryAcquireFencedLease('key', 1)->fencingToken > $lease->fencingToken);
    },
    'capacity reclamation and key reuse preserve unrelated live owners' => static function (Closure $same): void {
        $now = 0;
        $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now; }), maxOwners: 3);
        $ordinary = $manager->tryAcquire('ordinary');
        $expired = $manager->tryAcquireLease('old', 1);
        $live = $manager->tryAcquireFencedLease('new', 10);
        $caught = false;
        try { $manager->tryAcquire('other'); } catch (CapacityException) { $caught = true; }
        $same(true, $caught);
        $now = 1_000_000;
        $other = $manager->tryAcquire('other');
        $same(true, $other !== null);
        $same(false, $expired->release());
        $same(true, $ordinary->isHeld());
        $same(true, $live->isHeld());
        $same(true, $other->release());
        $replacement = $manager->tryAcquireLease('old', 2);
        $same(true, $replacement !== null);
        $now = 3_000_000;
        $same(1, $manager->pruneExpired());
        $same(false, $replacement->isHeld());
        $same(0, $manager->pruneExpired());
        $same(true, $live->isHeld());
    },
];
