<?php

declare(strict_types=1);

use Componenta\Lock\LockException;
use Componenta\Lock\MemoryLockManager;

require __DIR__ . '/bootstrap.php';

if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
    fwrite(STDERR, "SKIP: pcntl unavailable\n");
    exit(77);
}
$manager = new MemoryLockManager();
$lock = $manager->tryAcquire('parent');
$pid = pcntl_fork();
if ($pid === -1) {
    throw new RuntimeException('Cannot fork.');
}
if ($pid === 0) {
    foreach ([fn () => $manager->tryAcquire('child'), fn () => $lock->release(), fn () => $lock->isHeld()] as $operation) {
        try {
            $operation();
            exit(1);
        } catch (LockException) {
        }
    }
    exit((new MemoryLockManager())->tryAcquire('child') === null ? 1 : 0);
}
if (pcntl_waitpid($pid, $status) !== $pid || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0 || !$lock->isHeld() || !$lock->release()) {
    throw new RuntimeException('Fork isolation failed.');
}
echo "PASS inherited ownership is rejected and parent ownership is unchanged\n";

// A clock is an injected boundary: a fork can occur after run() checked the PID.
$operations = [
    'ordinary acquisition' => static fn ($m, $l): bool => $m->tryAcquire('new') !== null,
    'lease acquisition' => static fn ($m, $l): bool => $m->tryAcquireLease('new', 100) !== null,
    'fenced lease acquisition' => static fn ($m, $l): bool => $m->tryAcquireFencedLease('new', 100) !== null,
    'ownership inspection' => static fn ($m, $l): bool => $l->isHeld(),
    'lease renewal' => static fn ($m, $l): bool => $l->renew(100),
    'lease release' => static fn ($m, $l): bool => $l->release(),
    'pruning' => static fn ($m, $l): bool => $m->pruneExpired() === 0,
];
foreach ($operations as $name => $operation) {
    $forkOnRead = false;
    $child = null;
    $manager = new MemoryLockManager(lockClock(static function () use (&$forkOnRead, &$child): int {
        if ($forkOnRead) {
            $forkOnRead = false;
            $child = pcntl_fork();
            if ($child === -1) {
                throw new RuntimeException('Cannot fork.');
            }
        }
        return 0;
    }));
    $lease = $manager->tryAcquireLease('existing', 100);
    if ($lease === null) {
        throw new RuntimeException('Fixture acquisition failed.');
    }
    $forkOnRead = true;
    try {
        $success = $operation($manager, $lease);
        if ($child === 0) {
            fwrite(STDERR, "FAIL $name returned an outcome in the child process\n");
            exit(1);
        }
    } catch (LockException $e) {
        if ($child === 0) {
            exit(0);
        }
        throw $e;
    }
    if (!is_int($child) || $child <= 0 || pcntl_waitpid($child, $status) !== $child
        || !pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0 || !$success) {
        throw new RuntimeException("Fork during $name failed.");
    }
    if ($lease->isHeld() !== ($name !== 'lease release')) {
        throw new RuntimeException("Unexpected parent ownership after $name.");
    }
    echo "PASS fork during $name rejected in child; parent outcome preserved\n";
}
