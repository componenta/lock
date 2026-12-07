<?php

declare(strict_types=1);

namespace Componenta\Lock\Internal;

use Closure;
use Componenta\Lock\LeaseInterface;
use Componenta\Lock\LockMode;

/** @internal */
final class MemoryLease extends MemoryLock implements LeaseInterface
{
    /**
     * @param Closure(): bool $held
     * @param Closure(): bool $release
     * @param Closure(int): bool $renew
     */
    public function __construct(
        string $key,
        LockMode $mode,
        Closure $held,
        Closure $release,
        private readonly Closure $renew,
    ) {
        parent::__construct($key, $mode, $held, $release);
    }

    public function renew(int $ttlMilliseconds): bool
    {
        return ($this->renew)($ttlMilliseconds);
    }
}
