<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Consumer\Enum;

/** Classification of lookup input relative to its profile canonical form. */
enum InputFormCanonicalityEnum: string
{
    case Canonical = 'CANONICAL';
    case NonCanonical = 'NON_CANONICAL';
    case Invalid = 'INVALID';
    case NotApplicable = 'NOT_APPLICABLE';
}
