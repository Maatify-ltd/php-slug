<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/** Claim selection mode used by scope transition intents. */
enum ClaimIntentModeEnum: string
{
    case Exact = 'EXACT';
    case Generated = 'GENERATED';
}
