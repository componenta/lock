<?php

declare(strict_types=1);

namespace Componenta\Lock;

/** The ordering sequence cannot issue another token without risking reuse. */
final class FencingTokenExhaustedException extends LockException {}
