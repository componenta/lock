<?php

declare(strict_types=1);

namespace Componenta\Lock;

/** A backend operation may have taken effect, but its outcome is unknown. */
class IndeterminateLockException extends LockException {}
