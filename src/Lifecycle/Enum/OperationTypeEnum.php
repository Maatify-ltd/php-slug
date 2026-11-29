<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/** Idempotency operation identifiers persisted for lifecycle mutations. */
enum OperationTypeEnum: string
{
    case AssignExact = 'ASSIGN_EXACT';
    case AssignGenerated = 'ASSIGN_GENERATED';
    case ChangeExact = 'CHANGE_EXACT';
    case ChangeGenerated = 'CHANGE_GENERATED';
    case RestoreHistorical = 'RESTORE_HISTORICAL';
    case Deactivate = 'DEACTIVATE';
    case Reactivate = 'REACTIVATE';
    case ReleaseClaim = 'RELEASE_CLAIM';
    case ReleaseAll = 'RELEASE_ALL';
    case TransitionScope = 'TRANSITION_SCOPE';
    case AtomicTransfer = 'ATOMIC_TRANSFER';
    case AddAlias = 'ADD_ALIAS';
    case RetireAlias = 'RETIRE_ALIAS';
    case ReactivateAlias = 'REACTIVATE_ALIAS';
    case PromoteAlias = 'PROMOTE_ALIAS';
    case AdoptCurrent = 'ADOPT_CURRENT';
    case AdoptHistorical = 'ADOPT_HISTORICAL';
    case AdoptAlias = 'ADOPT_ALIAS';
}
