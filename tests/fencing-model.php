<?php

declare(strict_types=1);

use Componenta\Lock\CapacityException;
use Componenta\Lock\FencedLeaseInterface;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockMode;
use Componenta\Lock\MemoryLockManager;

require __DIR__ . '/bootstrap.php';

// Independent model: logical grant IDs, absolute millisecond expiry and live owners.
$comparisons = 0;
$grants = 0;
$operations = 0;
for ($seed = 1; $seed <= 100; ++$seed) {
    mt_srand($seed);
    $now = 0;
    $manager = new MemoryLockManager(lockClock(static function () use (&$now): int { return $now * 1_000_000; }), maxOwners: 12);
    $active = [];
    $handles = [];
    $tokens = [];
    $sequence = 0;
    for ($step = 0; $step < 1_000; ++$step) {
        ++$operations;
        $same = static function (mixed $expected, mixed $actual) use (&$comparisons, $seed, $step): void {
            ++$comparisons;
            if ($expected !== $actual) {
                throw new RuntimeException("Seed $seed step $step: expected " . var_export($expected, true) . ', got ' . var_export($actual, true));
            }
        };
        $now += mt_rand(0, 3);
        foreach ($active as $id => $entry) {
            if ($entry['until'] !== null && $entry['until'] <= $now) {
                unset($active[$id]);
            }
        }
        $operation = mt_rand(0, 8);
        if ($operation < 5 || $handles === []) {
            $type = $operation % 5;
            $key = 'resource:' . mt_rand(1, 6);
            $ttl = mt_rand(1, 20);
            $shared = $type === 0 || $type === 2;
            $mode = $shared ? LockMode::Shared : LockMode::Exclusive;
            $conflict = false;
            foreach ($active as $entry) {
                if ($entry['key'] === $key && (!$shared || !$entry['shared'])) {
                    $conflict = true;
                    break;
                }
            }
            $outcome = 'granted';
            $handle = null;
            try {
                $handle = match ($type) {
                    0, 1 => $manager->tryAcquire($key, $mode),
                    2, 3 => $manager->tryAcquireLease($key, $ttl, $mode),
                    4 => $manager->tryAcquireFencedLease($key, $ttl),
                };
                if ($handle === null) { $outcome = 'contended'; }
            } catch (CapacityException) {
                $outcome = 'capacity';
            }
            $same($conflict ? 'contended' : (count($active) >= 12 ? 'capacity' : 'granted'), $outcome);
            if ($handle !== null) {
                $same($key, $handle->key);
                $same($mode, $handle->mode);
                $same($type >= 2, $handle instanceof LeaseInterface);
                $same($type === 4, $handle instanceof FencedLeaseInterface);
                $id = count($handles);
                $handles[] = $handle;
                $active[$id] = ['key' => $key, 'shared' => $shared, 'until' => $type >= 2 ? $now + $ttl : null];
                if ($type === 4) {
                    ++$grants;
                    $tokens[$id] = ++$sequence;
                    $same($tokens[$id], $handle->fencingToken);
                }
            }
            continue;
        }
        $ids = array_keys($active);
        $id = $ids !== [] && mt_rand(0, 1) === 0 ? $ids[mt_rand(0, count($ids) - 1)] : mt_rand(0, count($handles) - 1);
        $handle = $handles[$id];
        $held = isset($active[$id]);
        if ($operation === 5 || ($operation >= 7 && !$handle instanceof LeaseInterface)) {
            $same($held, $handle->isHeld());
        } elseif ($operation === 6) {
            $same($held, $handle->release());
            unset($active[$id]);
        } else {
            $ttl = mt_rand(1, 20);
            $same($held, $handle->renew($ttl));
            if ($held) { $active[$id]['until'] = $now + $ttl; }
        }
        if ($handle instanceof FencedLeaseInterface) {
            $same($tokens[$id], $handle->fencingToken);
        }
    }
}
echo "PASS $operations operations, $comparisons comparisons, $grants fenced grants\n";
