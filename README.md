# Componenta Lock

Framework-independent lock ownership and renewable lease contracts for PHP 8.4+.
The included reference adapter is process-local and requires 64-bit PHP. The package uses `componenta/clock:^2.1` for monotonic time and sleeping. [Русский обзор](README.ru.md).

## Installation

```sh
composer require componenta/lock
```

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
| `FencedLeaseManagerInterface` | Immediate acquisition of an exclusive lease with an ordering token. |
| `FencedLeaseInterface` | Lease with an immutable positive `fencingToken`. |
| `LockMode` | Shared or exclusive; neither interface assumes reentrancy or upgrade. |
| `LockKey` | Shared byte-level key validation for all manager implementations. |
| `LockWaiter` | Bounded polling for all three manager contracts; no ownership state. |

The ordinary lock and unfenced lease managers support both modes; fenced leases are exclusive. Within the same coordination domain, shared owners coexist; an exclusive owner excludes every other owner for its key. Keys are exact byte strings of 1–512 bytes without ASCII control characters, not paths or normalized identifiers. Namespace tenant and resource identities at the application boundary. Manager implementations use `LockKey::validate($key)`; it throws `InvalidArgumentException` on invalid input and never changes the key.

`tryAcquire*` returns `null` only for confirmed contention; it does not wait for contention to resolve. Backend I/O can still take time. Invalid input throws `InvalidArgumentException`. Operational failures throw `LockException`; a backend that cannot establish whether a mutation took effect must throw `IndeterminateLockException`, not return `null` or `false`. Reconcile uncertain outcomes according to the adapter's contract; do not blindly repeat acquisition.

`isHeld()` is a snapshot, not an authorization or fencing check. `release()` returns true only for confirmed release of this acquisition, false when that ownership is already gone. It cannot release a successor. `renew()` replaces the TTL from the renewal instant (can shorten it), never revives expired ownership and returns false when ownership was lost. Expiration is inclusive. TTL uses positive integer milliseconds. Implementations must reject values outside their representable range before mutation. Errors are not contention or ownership loss unless explicitly established.

## Memory adapter

Only callers using the same live `MemoryLockManager` instance in the same process coordinate. All three acquisition capabilities share its namespace. It rejects use after `fork`, overlapping/reentrant operations and cloning or serialization of the manager and handles. Use a fresh manager after a fork. Explicitly release ordinary locks; dropping a handle does not release it. Dropped leases expire normally. No automatic renewal, owner transfer, fairness, built-in waiting, lock upgrading or cross-process synchronization. Forking or re-entering the manager from arbitrary asynchronous signal handlers during its execution is outside the supported model. A fork inside an injected clock is checked before its sample can affect state.

The default clock is Componenta Clock's `MonotonicClock`. Inject any `MonotonicClockInterface` via the `clock` argument. Memory locks require nonnegative, nondecreasing integer nanosecond readings, validated by the shared `MonotonicReading` API; floating readings are rejected without narrowing. Invalid readings or thrown exceptions fail closed. Acquisition samples it even for ordinary locks to account for existing leases; releasing an ordinary lock does not require the clock. The TTL range is `1..intdiv(PHP_INT_MAX, 1_000_000)` milliseconds. Elapsed-time subtraction avoids deadline addition overflow.

`maxOwners` bounds retained records (default 10,000). Expired records are removed on access/acquisition of their key, on explicit `pruneExpired()`, or by a full sweep before capacity failure. Capacity exhaustion raises `CapacityException`; it is not contention. A per-key conservative expiry bound avoids scanning owners until some lease could expire. Between expiry bounds and away from capacity reclamation, conflict detection and acquisition do not iterate over existing owners; a due key is still scanned linearly. A full sweep visits keys with indexed expiry bounds and scans only due keys. Index storage is bounded by the number of retained keys. Live handles retain their manager; callers remain responsible for their lifetimes.

## Bounded waiting

```php
use Componenta\Lock\LockWaiter;

$waiter = new LockWaiter(pollIntervalMilliseconds: 10);
$lock = $waiter->acquireWithin($locks, 'order:42', waitMilliseconds: 200);
$lease = $waiter->acquireLeaseWithin($locks, 'job:42', ttlMilliseconds: 5_000, waitMilliseconds: 200);
$fenced = $waiter->acquireFencedLeaseWithin($locks, 'payment:42', ttlMilliseconds: 5_000, waitMilliseconds: 200);
```

The waiter composes with any corresponding manager. It does not own, renew or release acquired handles. A zero budget performs one immediate attempt without consulting the waiter's clock or sleeper. A positive budget starts with an immediate attempt after sampling a monotonic clock. Only confirmed contention (`null`) is polled; every manager exception propagates unchanged. The deadline is inclusive: after observing expiry, no new attempt starts. A started attempt may complete after the deadline and a successful result is returned to the caller without further timing calls. The budget limits waiting/retry decisions, not blocking I/O, scheduling delays or the duration of a critical section. `null` means no acquisition after contention within this policy. The lease TTL is unchanged by waiting.

The polling interval is positive and defaults to 10 milliseconds. Polling intervals are capped by the remaining budget; a final submicrosecond remainder is rounded up to one microsecond at the shared sleeper boundary. Early wakeups resume waiting before the next polling attempt; no attempt starts after observing expiry. Wait durations and intervals must fit integer nanoseconds on 64-bit PHP. Elapsed-time subtraction avoids addition overflow. The native defaults are Componenta Clock's `MonotonicClock` and `NativeSleeper`. Inject `MonotonicClockInterface` and `SleeperInterface` using the `clock` and `sleeper` arguments. The clock must provide nonnegative, nondecreasing integer nanoseconds and eventually advance during waiting; the sleeper accepts microseconds. Injected clock/sleep failures become `LockException`. Native polling blocks the calling thread; use a cooperative sleeper for an event loop if needed. No fairness, asynchronous cancellation or hard real-time deadline is promised.

## Fencing tokens

`tryAcquireFencedLease()` returns an exclusive lease with a positive, immutable integer token. Tokens strictly increase in grant order for the same key and coordination domain; gaps are allowed. Renewal never changes the token. The memory manager uses one sequence across all fenced keys for its own lifetime, and refuses further fenced acquisitions on exhaustion instead of wrapping. Its sequence is not durable or shared between manager instances.

Fencing is effective only if the protected resource atomically rejects older tokens and applies the requested effect. It does not prove that the lease is still held. See [the fencing contract and integration requirements](docs/fencing.md).

## Integration boundaries

This package does not replace `componenta/file-lock` (native file synchronization) or `componenta/cqrs-lock` (CQRS middleware). File and Redis implementations belong in their respective packages. Waiting remains a policy separate from the manager contracts. Distributed lease ownership alone cannot prevent an expired owner from writing to an external resource: use atomic conditional writes or backend-validated fencing where necessary. The memory adapter provides fencing only within its own lifetime and is not suitable for durable or cross-process fencing. No distributed safety or exactly-once effect is claimed.

[Componenta File Lock](https://github.com/componenta/file-lock) owns both native file synchronization and `Componenta\Stdlib\FileLockManager`, which implements the shared `LockManagerInterface` for ordinary keyed local locks. It depends on this core; this core does not depend on it.

## Development

```sh
php tests/run.php        # standalone contracts with installed or explicit Clock source
php -d pcre.jit=0 -d pcre.backtrack_limit=0 tests/run.php # byte-level key validation with restricted PCRE
php tests/fork.php       # optional pcntl process-isolation check
php tests/fencing-model.php # deterministic mixed-acquisition model
php tools/benchmark-shared.php 3000 3 # shared-owner microbenchmark
composer install
composer test:pest       # same contract scenarios through Pest
composer analyse
```

The current verified CI passes Linux/Windows × PHP 8.4/8.5, 42 Pest contracts (323 assertions), maximum-level PHPStan, eight POSIX fork checks and the independent 100,000-operation model. The Linux quality audit requires at least 90% statement coverage and strict mutation score, including all generated mutants in the denominator. The latest result is 182/187 covered statements (97.33%) and 229/251 detected mutants (91.24%). See [verification](docs/verification.md), [compatibility CI](https://github.com/componenta/lock/actions/runs/48582056980) and [quality CI](https://github.com/componenta/lock/actions/runs/48582056998).

The [Redis lease adapter](https://github.com/componenta/lock-redis) is independently verified against the reviewed core source. File Lock runs its own combined native and keyed-manager contract, process-coverage and mutation suites.

### Shared time contracts (unreleased)

Lock requires the provisional Clock ^2.1 API. The old closure-based constructor arguments are removed; no compatibility adapters are shipped. CI verifies the exact unpublished Clock revision `728700c39c9524abb3e13b954aab1b21bdd35151` using local test-only package metadata. A source exception (including a typed return violation) is preserved as the cause of LockException; a numeric reading rejected by the shared validator yields LockException without a source cause. Memory ownership, exact TTL arithmetic, process checks and polling admission remain in Lock. No release authorized.
