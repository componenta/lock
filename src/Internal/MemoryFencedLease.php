<?php

declare(strict_types=1);

namespace Componenta\Lock\Internal;

use Closure;
use Componenta\Lock\FencedLeaseInterface;
use Componenta\Lock\LockMode;

/** @internal */
final class MemoryFencedLease extends MemoryLease implements FencedLeaseInterface
{
    /**
     * @param Closure(): bool $held
     * @param Closure(): bool $release
     * @param Closure(int): bool $renew
     */
    public function __construct(
        string $key,
        public readonly int $fencingToken,
        Closure $held,
        Closure $release,
        Closure $renew,
    ) {
        parent::__construct($key, LockMode::Exclusive, $held, $release, $renew);
    }
}
