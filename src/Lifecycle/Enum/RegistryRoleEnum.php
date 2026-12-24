<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/** Roles a slug claim may hold in the package-owned registry. */
enum RegistryRoleEnum: string
{
    case CurrentCanonical = 'CURRENT_CANONICAL';
    case HistoricalCanonical = 'HISTORICAL_CANONICAL';
    case ActiveAlias = 'ACTIVE_ALIAS';
    case RetiredAlias = 'RETIRED_ALIAS';
}
