<?php

declare(strict_types=1);

namespace Componenta\Lock;

interface LockManagerInterface
{
    /**
     * Acquire without a TTL. Null means confirmed contention only; do not wait for ownership.
     * Keys follow LockKey::validate() (1–512 bytes without ASCII control characters). Both modes are supported.
     * @throws \InvalidArgumentException Invalid key.
     * @throws LockException Operational failure, including indeterminate outcomes.
     */
    public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface;
}
