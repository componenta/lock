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
