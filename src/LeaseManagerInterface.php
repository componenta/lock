<?php

declare(strict_types=1);

namespace Componenta\Lock;

interface LeaseManagerInterface
{
    /**
     * Acquire with a strictly positive TTL in milliseconds. Null means confirmed contention only.
     * Keys follow LockKey::validate() (1–512 bytes without ASCII control characters). Both modes are supported.
     * @throws \InvalidArgumentException Invalid key or unsupported TTL value.
     * @throws LockException Operational failure, including indeterminate outcomes.
     */
    public function tryAcquireLease(string $key, int $ttlMilliseconds, LockMode $mode = LockMode::Exclusive): ?LeaseInterface;
}
