# Fencing contract

## Scope and acquisition

A fencing token is an ordering value, not an owner ID, authentication credential, timestamp or proof of a live lease. Fenced leases are exclusively acquired through `FencedLeaseManagerInterface`. Shared and unfenced acquisitions retain their existing contracts; the memory manager coordinates all three in one namespace. For a resource protected by fencing, every writer must participate in the fencing protocol. Do not mix in writes authorized only by an ordinary lock or unfenced lease.

```php
use Componenta\Lock\FencedLeaseManagerInterface;

function writeOrder(FencedLeaseManagerInterface $manager, int $id, OrderRepository $orders): bool
{
    $lease = $manager->tryAcquireFencedLease('order:' . $id, 5_000);
    if ($lease === null) {
        return false;
    }
    try {
        return $orders->updateWithFence($id, $lease->fencingToken);
    } finally {
        $lease->release();
    }
}
```

`OrderRepository` is application code; `updateWithFence()` must atomically validate the token and perform the effect. This package does not provide such a repository.

## Resource-side enforcement

Persist the highest accepted token per protected resource and coordination domain. In a single atomic operation, reject a token lower than that high-water mark, or perform the authorized effect and advance the mark. For example, with an initially zero, non-null `BIGINT` fence column, a SQL implementation may use:

```sql
UPDATE orders
SET status = :status, fencing_token = :new_token
WHERE id = :id AND fencing_token <= :minimum_token;
```

Bind both token parameters to the same exact positive integer; a failed predicate must not produce an effect. This is an illustration of the atomic predicate, not a complete repository: scope the row to the correct tenant and domain, authorize the operation, distinguish absence from rejection as needed, and apply all protected changes in the same transaction. Do not read the high-water mark and then write unconditionally. Do not truncate or round tokens in serialization or storage.

Equal tokens may authorize multiple writes under the same grant; fencing alone does not deduplicate retries or impose ordering on operations within that grant. A stale owner can still write before the resource observes a higher token. If ownership must remain live at the exact effect boundary, use stronger resource-side coordination. A separate `isHeld()` or `renew()` call cannot make a later independent write safe.

## Sequence requirements

- For the same exact key and coordination domain, every distinct grant has a strictly higher positive integer token than every prior grant in grant order. This includes grants whose outcome was not confirmed to the caller. Gaps are permitted; reuse is not.
- Allocation must be ordered with the ownership grant. Concurrent responses can arrive out of grant order; response order is not the invariant.
- Renewal preserves the token. Release, expiry, key cleanup and capacity pruning must not permit reuse.
- Adapters must reject exhaustion rather than wrap or round. A confirmed inability to issue another token is `FencingTokenExhaustedException`; if an operation's outcome cannot be established, use `IndeterminateLockException`.
- The coordination domain and sequence must survive any restart, failover, backup restore or migration that can leave prior owners or protected high-water marks alive. Do not silently replace a domain with a fresh sequence. A reset requires a coordinated migration that excludes old writers and old grants. The protected resource must know which domain its token belongs to; tokens from unrelated domains are not comparable.

The memory implementation uses one increasing sequence for all fenced keys in a single manager instance. It allocates a token only after contention and capacity checks, under the same operation guard as ownership acquisition. It rejects the next fenced grant after `PHP_INT_MAX`; unfenced acquisition remains available. It is suitable for testing and process-local coordination only. A new instance, a restart or a fork does not establish a shared fencing domain.

## Distributed adapters

Implement `FencedLeaseManagerInterface` only if the backend can actually preserve its monotonicity and acquisition guarantees under the declared failure model. A random lock value, a wall-clock timestamp or a counter that can roll back after asynchronous replication or restore is not a substitute. Backends without those guarantees must expose only the unfenced capability and document their limits.

Further reading: [How to do distributed locking](https://martin.kleppmann.com/2016/02/08/how-to-do-distributed-locking.html) and [Redis distributed locks: disclaimer about consistency](https://redis.io/docs/latest/reference/patterns/distributed-locks/).
