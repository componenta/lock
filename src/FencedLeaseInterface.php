<?php

declare(strict_types=1);

namespace Componenta\Lock;

/** An exclusive lease with an immutable ordering token, not an authorization credential. */
interface FencedLeaseInterface extends LeaseInterface
{
    /** Positive integer, unchanged by renewal, release or loss of ownership. */
    public int $fencingToken { get; }
}
