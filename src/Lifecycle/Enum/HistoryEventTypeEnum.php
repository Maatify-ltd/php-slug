<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/** Durable history event categories exposed by lifecycle reads. */
enum HistoryEventTypeEnum: string
{
    case Assigned = 'ASSIGNED';
    case Changed = 'CHANGED';
    case Restored = 'RESTORED';
    case AliasAdded = 'ALIAS_ADDED';
    case AliasRetired = 'ALIAS_RETIRED';
    case AliasReactivated = 'ALIAS_REACTIVATED';
    case AliasPromoted = 'ALIAS_PROMOTED';
    case Deactivated = 'DEACTIVATED';
    case Reactivated = 'REACTIVATED';
    case ScopeTransitionedOut = 'SCOPE_TRANSITIONED_OUT';
    case ScopeTransitionedIn = 'SCOPE_TRANSITIONED_IN';
    case OwnershipReleased = 'OWNERSHIP_RELEASED';
    case OwnershipReleasedAll = 'OWNERSHIP_RELEASED_ALL';
    case OwnershipTransferredOut = 'OWNERSHIP_TRANSFERRED_OUT';
    case OwnershipTransferredIn = 'OWNERSHIP_TRANSFERRED_IN';
    case AdoptedCurrent = 'ADOPTED_CURRENT';
    case AdoptedHistorical = 'ADOPTED_HISTORICAL';
    case AdoptedAlias = 'ADOPTED_ALIAS';
}
