<?php

declare(strict_types=1);

use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\ManualSleeper;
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
];
