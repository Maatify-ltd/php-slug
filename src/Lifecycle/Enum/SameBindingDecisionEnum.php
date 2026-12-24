<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Enum;

/**
 * Outcomes used when a candidate already belongs to the requesting binding.
 *
 * @internal
 */
enum SameBindingDecisionEnum: string
{
    case NoMatch = 'NO_MATCH';
    case RejectAssignment = 'REJECT_ASSIGNMENT';
    case NaturalNoOp = 'NATURAL_NO_OP';
    case RestoreHistorical = 'RESTORE_HISTORICAL';
    case RejectHistoricalRestore = 'REJECT_HISTORICAL_RESTORE';
    case AddAlias = 'ADD_ALIAS';
    case RejectAliasOperation = 'REJECT_ALIAS_OPERATION';
    case RetireAlias = 'RETIRE_ALIAS';
    case ReactivateAlias = 'REACTIVATE_ALIAS';
    case PromoteAlias = 'PROMOTE_ALIAS';
}
