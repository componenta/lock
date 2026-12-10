# Componenta Lock — file adapter

Development integration package (`componenta/lock-file`) staged in the Lock repository until it is extracted. It implements `Componenta\Lock\LockManagerInterface` on top of the existing `componenta/file-lock` package; it delegates native locking and passes the sole `Componenta\Lock\LockMode` enum directly, without a second mode contract. The staged adapter requires the next breaking File Lock API (provisional `^2.0`); no release has been created. The core Lock package does not depend on this adapter. [Русский обзор](README.ru.md).

## Usage

```php
use Componenta\Lock\File\FileLockManager;
use Componenta\Lock\LockMode;
use Componenta\Lock\LockWaiter;

$manager = new FileLockManager('/var/lib/my-app/locks');
$lock = (new LockWaiter())->acquireWithin($manager, 'order:42', 200, LockMode::Exclusive);
if ($lock !== null) {
    try {
        // Cooperating local processes use the same directory and key.
    } finally {
        $lock->release();
    }
}
```

`tryAcquire()` also performs a single immediate attempt. Both shared and exclusive modes are supported. The adapter implements neither the lease nor fencing interfaces: `flock()` has no TTL or fencing sequence. The optional `LockWaiter` is the core's existing polling policy, not an I/O timeout.

## Coordination domain

- The directory must already exist, be application-private and trusted, and reside on a filesystem with suitable native whole-file locking and usable file identity. Its canonical absolute path is resolved when the manager is created (a later change of working directory has no effect).
- Every cooperating process must use the same directory and key mapping. Keys obey the core's byte-level policy (1–512 bytes, no ASCII controls), and are not interpreted as paths. A key maps to the filename `componenta-lock-v1-` followed by lowercase SHA-256 of its exact bytes and `.lock`. This portable mapping assumes no SHA-256 collision. The digest is not a confidentiality or authorization mechanism.
- The adapter delegates descriptor ownership, verification of the named file, locking and cleanup to `componenta/file-lock`. Existing lock files are not truncated or deleted. Do not write application data into lock files, rename, delete, rotate or replace the lock directory or its contents while any participant might use them. Directory replacement by an external actor is outside the guarantees. Lock-file count grows with the distinct key set; do not admit an unbounded attacker-controlled key space. Plan directory maintenance only while all participants and inherited descriptors are quiescent.
- Native advisory `flock()` is not a security boundary or a distributed lease. It is not guaranteed on arbitrary shared/network filesystems, threaded SAPIs or filesystems without stable identity. See the [underlying package's constraints](https://github.com/componenta/file-lock).
- An owned handle must be released explicitly. Dropping it delegates best-effort cleanup to the native guard. `isHeld()` is a logical snapshot. A handle cannot be cloned, serialized or used in a forked child; an independent manager may acquire through a newly opened descriptor. Inherited open descriptors can still retain kernel ownership; never fork while relying on the child to release the parent's lock. Async signal-handler interference is outside the supported execution model.

## Errors

`null` means confirmed contention only. Invalid key syntax raises `InvalidArgumentException`. Directory or native acquisition failures raise `LockException` with the original cause when available. A native composite cleanup failure during acquisition raises `IndeterminateLockException`. Successful explicit release returns `true`; later calls return `false` without affecting a new owner. Any release failure is conservatively indeterminate. That handle will continue to throw `IndeterminateLockException` for ownership inspection and release, rather than reporting false ownership loss; native cleanup already attempted to close the descriptor. Reconcile uncertain outcomes at the application boundary.

## Development

Generate the integration fixture from this directory. It uses the current Lock checkout and the exact unified File Lock revision `d5953f583d26922b4d496f2a65ce2b27d81d7f2e`; Clock comes from the stable dependency. Set `COMPONENTA_FILE_LOCK_CHECKOUT` to that native source checkout, or place it at `.integration-native` in the Lock repository root. The generated fixture version labels are local Composer path metadata, not published versions.

```sh
php tools/development.php
COMPOSER=composer.dev.json composer install
COMPOSER=composer.dev.json composer check
COMPOSER=composer.dev.json composer test:fork  # POSIX with pcntl
```

The generated manifest links the enclosing Lock checkout and mirrors the unified native File Lock dependency. A standalone checkout needs `COMPONENTA_LOCK_SRC` if the enclosing core directory is absent.

Without Composer, point `COMPONENTA_FILE_LOCK_SRC` to the actual `file-lock` source checkout (the adapter invokes only the native immediate acquisition path):

```sh
COMPONENTA_FILE_LOCK_SRC=/path/to/file-lock/src php tests/run.php
COMPONENTA_FILE_LOCK_SRC=/path/to/file-lock/src php tests/fork.php
```

The native verification used Linux PHP 8.4.24, Lock core at `7fd507a834f5eb0eca5268790824911f121e6774`, and 11 source files from `file-lock` at `c4c69af3a4603d62d259b1fe293724354bdb4f90` verified by Git blob hashes. Nine portable contract scenarios, inherited-handle isolation, injected composite cleanup failure and six concurrent workers performing 600 protected increments passed. The test fault injection replaces only the native `flock()` boundary in isolated children. PHP syntax and both JSON manifests were checked. This initial result is historical. The current [cross-platform CI](https://github.com/componenta/lock/actions/runs/47895028785) passed Linux/Windows × PHP 8.4/8.5: 11 native and Pest scenarios, 95 Pest assertions, PHPStan MAX, and five additional POSIX groups on each Linux job. The [quality audit](https://github.com/componenta/lock/actions/runs/47895028696) reports 41/44 covered statements (93.18%) and 63/67 detected mutants (94.03%) for this adapter alone. See the [complete verification record](../../docs/verification.md). No general distributed guarantee or stable-release certification is claimed.
