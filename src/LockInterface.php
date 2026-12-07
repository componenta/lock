<?php

declare(strict_types=1);

namespace Componenta\Lock;

interface LockInterface
{
    public string $key { get; }
    public LockMode $mode { get; }

    /**
     * Ownership snapshot, not permission for a later unguarded write.
     * @throws LockException Ownership cannot be established.
     */
    public function isHeld(): bool;

    /**
     * True only when this ownership was released; false when already lost.
     * @throws LockException Operational failure, including indeterminate outcomes.
     */
    public function release(): bool;
}
