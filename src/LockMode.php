<?php

declare(strict_types=1);

namespace Componenta\Lock;

enum LockMode
{
    case Shared;
    case Exclusive;
}
