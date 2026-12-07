<?php

declare(strict_types=1);

namespace Componenta\Lock;

use Closure;
use Componenta\Lock\Internal\MemoryFencedLease;
use Componenta\Lock\Internal\MemoryLease;
use Componenta\Lock\Internal\MemoryLock;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Throwable;

/** Process-local, non-reentrant reference implementation of all three acquisition capabilities. */
final class MemoryLockManager implements LockManagerInterface, LeaseManagerInterface, FencedLeaseManagerInterface
{
    /** @var array<string, array<int, array{token: object, mode: LockMode, started: int, ttl: ?int}>> */
    private array $owners = [];
    /** @var array<string, int> Conservative lower bound on each key's next representable expiry. */
    private array $nextExpiry = [];
    private int $count = 0;
    private int $lastFencingToken = 0;
    private ?int $lastTick = null;
    private bool $busy = false;
    private readonly int $pid;
    /** @var Closure(): mixed */
    private readonly Closure $clock;

    /** @param (Closure(): mixed)|null $nowNanoseconds Nonnegative, nondecreasing integer nanoseconds. */
    public function __construct(?Closure $nowNanoseconds = null, private readonly int $maxOwners = 10_000)
    {
        if (PHP_INT_SIZE !== 8) {
            throw new LockException('Memory locks require 64-bit PHP.');
        }
        if ($maxOwners < 1) {
            throw new InvalidArgumentException('Owner capacity must be positive.');
        }
        $pid = getmypid();
        if ($pid === false) {
            throw new LockException('Cannot identify the current process.');
        }
        $this->pid = $pid;
        $this->clock = $nowNanoseconds ?? static fn (): int|float|false => hrtime(true);
    }

    public function tryAcquire(string $key, LockMode $mode = LockMode::Exclusive): ?LockInterface
    {
        self::validateKey($key);
        return $this->run(function () use ($key, $mode): ?LockInterface {
            $owner = $this->claim($key, $mode, null);
            if ($owner === null) {
                return null;
            }
            return new MemoryLock(
                $key,
                $mode,
                fn (): bool => $this->access($key, $owner, false),
                fn (): bool => $this->access($key, $owner, true),
            );
        });
    }

    public function tryAcquireLease(string $key, int $ttlMilliseconds, LockMode $mode = LockMode::Exclusive): ?LeaseInterface
    {
        self::validateKey($key);
        $ttl = self::ttl($ttlMilliseconds);
        return $this->run(function () use ($key, $mode, $ttl): ?LeaseInterface {
            $owner = $this->claim($key, $mode, $ttl);
            if ($owner === null) {
                return null;
            }
            return new MemoryLease(
                $key,
                $mode,
                fn (): bool => $this->access($key, $owner, false),
                fn (): bool => $this->access($key, $owner, true),
                fn (int $milliseconds): bool => $this->access($key, $owner, false, self::ttl($milliseconds)),
            );
        });
    }

    public function tryAcquireFencedLease(string $key, int $ttlMilliseconds): ?FencedLeaseInterface
    {
        self::validateKey($key);
        $ttl = self::ttl($ttlMilliseconds);
        return $this->run(function () use ($key, $ttl): ?FencedLeaseInterface {
            $owner = $this->claim($key, LockMode::Exclusive, $ttl, fenced: true);
            if ($owner === null) {
                return null;
            }
            return new MemoryFencedLease(
                $key,
                $this->lastFencingToken,
                fn (): bool => $this->access($key, $owner, false),
                fn (): bool => $this->access($key, $owner, true),
                fn (int $milliseconds): bool => $this->access($key, $owner, false, self::ttl($milliseconds)),
            );
        });
    }

    /** Remove all expired records in this manager; return their number. */
    public function pruneExpired(): int
    {
        return $this->run(fn (): int => $this->sweep($this->sample()));
    }

    private static function validateKey(string $key): void
    {
        if ($key === '' || strlen($key) > 512 || preg_match('/[\x00-\x1f\x7f]/', $key) === 1) {
            throw new InvalidArgumentException('Lock key must contain 1–512 bytes without ASCII control characters.');
        }
    }

    private static function ttl(int $milliseconds): int
    {
        if ($milliseconds < 1 || $milliseconds > intdiv(PHP_INT_MAX, 1_000_000)) {
            throw new InvalidArgumentException('Lease TTL must be positive and representable in integer nanoseconds.');
        }
        return $milliseconds * 1_000_000;
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function run(Closure $operation): mixed
    {
        if (getmypid() !== $this->pid) {
            throw new LockException('Memory locks cannot be used after a fork.');
        }
        if ($this->busy) {
            throw new LockException('Reentrant or overlapping memory lock operation.');
        }
        $this->busy = true;
        try {
            return $operation();
        } finally {
            $this->busy = false;
        }
    }

    private function sample(): int
    {
        try {
            $now = ($this->clock)();
        } catch (Throwable $e) {
            throw new LockException('Monotonic clock failed.', 0, $e);
        }
        // An injected clock can fork after the operation's entry check.
        if (getmypid() !== $this->pid) {
            throw new LockException('Memory locks cannot be used after a fork.');
        }
        if (!is_int($now) || $now < 0 || ($this->lastTick !== null && $now < $this->lastTick)) {
            throw new LockException('Invalid monotonic clock reading.');
        }
        return $this->lastTick = $now;
    }

    private function claim(string $key, LockMode $mode, ?int $ttl, bool $fenced = false): ?object
    {
        $now = $this->sample();
        $slot = 'k:' . $key;
        $this->pruneKey($slot, $now);
        // All existing owners of a key have the same mode; an exclusive owner is alone.
        $first = array_key_first($this->owners[$slot] ?? []);
        if ($first !== null && ($mode === LockMode::Exclusive || $this->owners[$slot][$first]['mode'] === LockMode::Exclusive)) {
            return null;
        }
        if ($this->count >= $this->maxOwners) {
            $this->sweep($now);
            if ($this->count >= $this->maxOwners) {
                throw new CapacityException('Memory lock owner capacity exhausted.');
            }
        }
        if ($fenced) {
            if ($this->lastFencingToken === PHP_INT_MAX) {
                throw new FencingTokenExhaustedException('Memory fencing token sequence exhausted.');
            }
            ++$this->lastFencingToken;
        }
        $owner = new stdClass();
        $this->owners[$slot][spl_object_id($owner)] = ['token' => $owner, 'mode' => $mode, 'started' => $now, 'ttl' => $ttl];
        ++$this->count;
        if ($ttl !== null) {
            $this->recordExpiry($slot, $now, $ttl);
        }
        return $owner;
    }

    private function access(string $key, object $owner, bool $release, ?int $ttl = null): bool
    {
        return $this->run(function () use ($key, $owner, $release, $ttl): bool {
            $slot = 'k:' . $key;
            $id = spl_object_id($owner);
            $entry = $this->owners[$slot][$id] ?? null;
            if ($entry === null || $entry['token'] !== $owner) {
                return false;
            }
            if ($entry['ttl'] !== null) {
                $now = $this->sample();
                if ($now - $entry['started'] >= $entry['ttl']) {
                    $this->remove($slot, $id);
                    return false;
                }
                if ($ttl !== null) {
                    $this->owners[$slot][$id]['started'] = $now;
                    $this->owners[$slot][$id]['ttl'] = $ttl;
                    $this->recordExpiry($slot, $now, $ttl);
                }
            }
            if ($release) {
                $this->remove($slot, $id);
            }
            return true;
        });
    }

    private function remove(string $slot, int $id): void
    {
        unset($this->owners[$slot][$id]);
        --$this->count;
        if ($this->owners[$slot] === []) {
            unset($this->owners[$slot], $this->nextExpiry[$slot]);
        }
    }

    private function recordExpiry(string $slot, int $started, int $ttl): void
    {
        // Deadlines beyond the integer clock range cannot become due. Avoid float conversion.
        if ($ttl > PHP_INT_MAX - $started) {
            return;
        }
        $expiry = $started + $ttl;
        if (!isset($this->nextExpiry[$slot]) || $expiry < $this->nextExpiry[$slot]) {
            $this->nextExpiry[$slot] = $expiry;
        }
    }

    private function pruneKey(string $slot, int $now): void
    {
        $next = $this->nextExpiry[$slot] ?? null;
        if ($next === null || $next > $now) {
            return;
        }
        // Release and renewal can leave an earlier bound, never a later one.
        // Rebuild it only when that bound becomes due.
        unset($this->nextExpiry[$slot]);
        foreach ($this->owners[$slot] ?? [] as $id => $entry) {
            if ($entry['ttl'] === null) {
                continue;
            }
            if ($now - $entry['started'] >= $entry['ttl']) {
                $this->remove($slot, $id);
            } else {
                $this->recordExpiry($slot, $entry['started'], $entry['ttl']);
            }
        }
    }

    private function sweep(int $now): int
    {
        $before = $this->count;
        foreach (array_keys($this->nextExpiry) as $slot) {
            $this->pruneKey($slot, $now);
        }
        return $before - $this->count;
    }

    public function __clone(): void
    {
        throw new LogicException('A memory lock manager cannot be cloned.');
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('A memory lock manager cannot be serialized.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A memory lock manager cannot be unserialized.');
    }
}
