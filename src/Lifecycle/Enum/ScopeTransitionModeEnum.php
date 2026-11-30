<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/** Supported scope transition semantics. */
enum ScopeTransitionModeEnum: string
{
    case Move = 'MOVE';
    case Parallel = 'PARALLEL';
}
