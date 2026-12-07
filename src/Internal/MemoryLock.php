<?php

declare(strict_types=1);

namespace Componenta\Lock\Internal;

use Closure;
use Componenta\Lock\LockInterface;
use Componenta\Lock\LockMode;
use LogicException;

/** @internal */
class MemoryLock implements LockInterface
{
    /**
     * @param Closure(): bool $held
     * @param Closure(): bool $release
     */
    public function __construct(
        public readonly string $key,
        public readonly LockMode $mode,
        private readonly Closure $held,
        private readonly Closure $release,
    ) {}

    final public function isHeld(): bool
    {
        return ($this->held)();
    }

    final public function release(): bool
    {
        return ($this->release)();
    }

    final public function __clone(): void
    {
        throw new LogicException('Lock ownership cannot be cloned.');
    }

    /** @return array<string, mixed> */
    final public function __serialize(): array
    {
        throw new LogicException('Lock ownership cannot be serialized.');
    }

    /** @param array<string, mixed> $data */
    final public function __unserialize(array $data): void
    {
        throw new LogicException('Lock ownership cannot be unserialized.');
    }
}
