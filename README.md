# Componenta Lock

Framework-independent lock ownership and renewable lease contracts for PHP 8.4+.
The included reference adapter is process-local and requires 64-bit PHP. No runtime Composer dependencies. [Русский обзор](README.ru.md).

Development preview; no stable release is claimed.

## Usage

```php
use Componenta\Lock\MemoryLockManager;
use Componenta\Lock\LockMode;

$locks = new MemoryLockManager();
$lock = $locks->tryAcquire('order:42', LockMode::Exclusive);
if ($lock !== null) {
    try {
        // Critical section for callers sharing this manager.
    } finally {
        $lock->release();
    }
}

$lease = $locks->tryAcquireLease('job:42', 5_000);
if ($lease !== null) {
    try {
        if (!$lease->renew(5_000)) {
            throw new RuntimeException('Lease lost');
        }
        // A successful renewal is not a guarantee of future ownership.
    } finally {
        $lease->release();
    }
}
```

## Contracts

| Type | Responsibility |
| --- | --- |
| `LockManagerInterface` | Immediate acquisition without a TTL. |
| `LeaseManagerInterface` | Immediate acquisition with a positive TTL. |
| `LockInterface` | Read-only key and mode, ownership snapshot, explicit release. |
| `LeaseInterface` | Lock plus conditional TTL renewal. |
| `LockMode` | Shared or exclusive; neither interface assumes reentrancy or upgrade. |

Both manager interfaces support both modes. Within the same coordination domain, shared owners coexist; an exclusive owner excludes every other owner for its key. Keys are exact byte strings of 1–512 bytes without ASCII control characters, not paths or normalized identifiers. Namespace tenant and resource identities at the application boundary.

`tryAcquire*` returns `null` only for confirmed contention; it does not wait for contention to resolve. Backend I/O can still take time. Invalid input throws `InvalidArgumentException`. Operational failures throw `LockException`; a backend that cannot establish whether a mutation took effect must throw `IndeterminateLockException`, not return `null` or `false`. Reconcile uncertain outcomes according to the adapter's contract; do not blindly repeat acquisition.

`isHeld()` is a snapshot, not an authorization or fencing check. `release()` returns true only for confirmed release of this acquisition, false when that ownership is already gone. It cannot release a successor. `renew()` replaces the TTL from the renewal instant (can shorten it), never revives expired ownership and returns false when ownership was lost. Expiration is inclusive. TTL uses positive integer milliseconds. Implementations must reject values outside their representable range before mutation. Errors are not contention or ownership loss unless explicitly established.

## Memory adapter

Only callers using the same live `MemoryLockManager` instance in the same process coordinate. Both lock types share its namespace. It rejects use after `fork`, overlapping/reentrant operations and cloning or serialization of the manager and handles. Use a fresh manager after a fork. Explicitly release ordinary locks; dropping a handle does not release it. Dropped leases expire normally. No automatic renewal, owner transfer, fairness, waiting, lock upgrading or cross-process synchronization.

The default clock is `hrtime(true)`. The optional `nowNanoseconds` closure must return a nonnegative, nondecreasing integer nanosecond reading; invalid readings or thrown exceptions fail closed. Acquisition samples it even for ordinary locks to account for existing leases; releasing an ordinary lock does not require the clock. The TTL range is `1..intdiv(PHP_INT_MAX, 1_000_000)` milliseconds. Elapsed-time subtraction avoids deadline addition overflow.

`maxOwners` bounds retained records (default 10,000). Expired records are removed on access/acquisition of their key, on explicit `pruneExpired()`, or by a full sweep before capacity failure. Capacity exhaustion raises `CapacityException`; it is not contention. Key pruning is linear in owners of that key; a full sweep is linear in retained records. Live handles retain their manager; callers remain responsible for their lifetimes.

## Integration boundaries

This package does not replace `componenta/file-lock` (native file synchronization) or `componenta/cqrs-lock` (CQRS middleware). File, Redis and database adapters belong in separate packages, as do waiting policies. Distributed lease ownership alone cannot prevent an expired owner from writing to an external resource: use atomic conditional writes or backend-validated fencing where necessary. The memory adapter does not provide fencing tokens. No distributed safety or exactly-once effect is claimed.

## Development

```sh
php tests/run.php        # standalone contract scenarios; no vendor directory needed
php tests/fork.php       # optional pcntl process-isolation check
composer install
composer test:pest       # same contract scenarios through Pest
composer analyse
```

The initial local verification uses PHP 8.4.24 and the standalone runner. Pest, PHPStan, coverage, mutation and PHP 8.5 verification are separate gates; see `docs/verification.md`.
