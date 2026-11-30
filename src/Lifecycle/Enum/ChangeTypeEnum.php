<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/** Mutation categories emitted by binding and alias lifecycle operations. */
enum ChangeTypeEnum: string
{
    case Assigned = 'ASSIGNED';
    case Changed = 'CHANGED';
    case Restored = 'RESTORED';
    case Deactivated = 'DEACTIVATED';
    case Reactivated = 'REACTIVATED';
    case Released = 'RELEASED';
    case ReleasedAll = 'RELEASED_ALL';
    case AliasAdded = 'ALIAS_ADDED';
    case AliasRetired = 'ALIAS_RETIRED';
    case AliasReactivated = 'ALIAS_REACTIVATED';
    case AliasPromoted = 'ALIAS_PROMOTED';
}
