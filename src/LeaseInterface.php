<?php

declare(strict_types=1);

namespace Componenta\Lock;

interface LeaseInterface extends LockInterface
{
    /**
     * Replace the TTL from the renewal instant; false if ownership was lost.
     * @throws \InvalidArgumentException Invalid or unrepresentable TTL.
     * @throws LockException Operational failure, including indeterminate outcomes.
     */
    public function renew(int $ttlMilliseconds): bool;
}
