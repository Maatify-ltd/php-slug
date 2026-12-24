<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Consumer\Enum;

/** Registry role matched by a consumer lookup. */
enum MatchKindEnum: string
{
    case Current = 'CURRENT';
    case Alias = 'ALIAS';
    case Historical = 'HISTORICAL';
    case RetiredAlias = 'RETIRED_ALIAS';
    case None = 'NONE';
}
