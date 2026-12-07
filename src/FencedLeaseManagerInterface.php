<?php

declare(strict_types=1);

namespace Componenta\Lock;

interface FencedLeaseManagerInterface
{
    /**
     * Acquire an exclusive lease with a positive TTL in milliseconds.
     * Null means confirmed contention only. Key rules match LeaseManagerInterface.
     * For the same key and coordination domain, tokens strictly increase in grant
     * order, including grants with unconfirmed outcomes. Gaps are permitted; reuse
     * is forbidden. Renewal preserves the original token. The domain must not
     * silently reset its sequence while protected resources or old clients survive.
     * @throws \InvalidArgumentException Invalid key or unsupported TTL value.
     * @throws FencingTokenExhaustedException No further token can be safely issued.
     * @throws LockException Operational failure, including indeterminate outcomes.
     */
    public function tryAcquireFencedLease(string $key, int $ttlMilliseconds): ?FencedLeaseInterface;
}
