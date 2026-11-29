<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Consumer\Enum;

/** Advisory availability outcomes for a canonical candidate. */
enum AvailabilityStatusEnum: string
{
    case Available = 'AVAILABLE';
    case OwnedBySameBinding = 'OWNED_BY_SAME_BINDING';
    case OwnedByOtherBinding = 'OWNED_BY_OTHER_BINDING';
    case Reserved = 'RESERVED';
    case Invalid = 'INVALID';
}
