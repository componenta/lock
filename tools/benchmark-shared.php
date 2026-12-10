<?php

declare(strict_types=1);

use Componenta\Lock\LockMode;
use Componenta\Lock\MemoryLockManager;

require dirname(__DIR__) . '/tests/bootstrap.php';

$count = (int) ($argv[1] ?? 10_000);
$runs = (int) ($argv[2] ?? 5);
if ($count < 1 || $runs < 1 || $count > 100_000 || $runs > 20) {
    throw new InvalidArgumentException('Use 1–100,000 owners and 1–20 runs.');
}
foreach ([false, true] as $lease) {
    $acquisition = [];
    $release = [];
    for ($run = 0; $run < $runs; ++$run) {
        $manager = new MemoryLockManager(lockClock(static fn (): int => 0), maxOwners: $count);
        $handles = [];
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $handle = $lease
                ? $manager->tryAcquireLease('shared', 100, LockMode::Shared)
                : $manager->tryAcquire('shared', LockMode::Shared);
            if ($handle === null) {
                throw new RuntimeException('Unexpected contention.');
            }
            $handles[] = $handle;
        }
        $acquisition[] = (hrtime(true) - $start) / 1e6;
        if ($manager->tryAcquire('shared') !== null) {
            throw new RuntimeException('Exclusive acquisition ignored readers.');
        }
        $start = hrtime(true);
        foreach ($handles as $handle) {
            if (!$handle->release()) {
                throw new RuntimeException('Unexpected ownership loss.');
            }
        }
        $release[] = (hrtime(true) - $start) / 1e6;
        if ($manager->tryAcquire('shared') === null) {
            throw new RuntimeException('Released owners still block acquisition.');
        }
        unset($handles, $handle, $manager);
    }
    sort($acquisition);
    sort($release);
    printf("%s: %d owners, %d runs; acquisition median %.3f ms; release median %.3f ms\n", $lease ? 'lease' : 'lock', $count, $runs, $acquisition[intdiv($runs, 2)], $release[intdiv($runs, 2)]);
}
