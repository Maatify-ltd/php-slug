<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Service\Ownership;

use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Lifecycle\Enum\SameBindingDecisionEnum;

/**
 * Policy for repeating a claim operation on a Binding-owned row.
 *
 * This class deliberately has no persistence dependency. The matrix is the
 * single classification point used by claim/allocation code and later
 * lifecycle components.
 */
final class SameBindingOwnershipClassifier
{
    /** Classifies a same-binding candidate according to operation and existing registry role. */
    public function classify(OperationTypeEnum $operation, RegistryRoleEnum $role): SameBindingDecisionEnum
    {
        return match ($operation) {
            OperationTypeEnum::AssignExact,
            OperationTypeEnum::AssignGenerated => SameBindingDecisionEnum::RejectAssignment,

            OperationTypeEnum::ChangeExact,
            OperationTypeEnum::ChangeGenerated => match ($role) {
                RegistryRoleEnum::CurrentCanonical => SameBindingDecisionEnum::NaturalNoOp,
                RegistryRoleEnum::HistoricalCanonical => SameBindingDecisionEnum::RestoreHistorical,
                RegistryRoleEnum::ActiveAlias,
                RegistryRoleEnum::RetiredAlias => SameBindingDecisionEnum::RejectAliasOperation,
            },

            OperationTypeEnum::RestoreHistorical => $role === RegistryRoleEnum::HistoricalCanonical
                ? SameBindingDecisionEnum::RestoreHistorical
                : SameBindingDecisionEnum::RejectHistoricalRestore,

            OperationTypeEnum::AddAlias => match ($role) {
                RegistryRoleEnum::HistoricalCanonical => SameBindingDecisionEnum::AddAlias,
                RegistryRoleEnum::ActiveAlias => SameBindingDecisionEnum::NaturalNoOp,
                RegistryRoleEnum::CurrentCanonical,
                RegistryRoleEnum::RetiredAlias => SameBindingDecisionEnum::RejectAliasOperation,
            },

            OperationTypeEnum::RetireAlias => $role === RegistryRoleEnum::ActiveAlias
                ? SameBindingDecisionEnum::RetireAlias
                : SameBindingDecisionEnum::RejectAliasOperation,

            OperationTypeEnum::ReactivateAlias => $role === RegistryRoleEnum::RetiredAlias
                ? SameBindingDecisionEnum::ReactivateAlias
                : SameBindingDecisionEnum::RejectAliasOperation,

            OperationTypeEnum::PromoteAlias => $role === RegistryRoleEnum::ActiveAlias
                ? SameBindingDecisionEnum::PromoteAlias
                : SameBindingDecisionEnum::RejectAliasOperation,

            default => SameBindingDecisionEnum::NoMatch,
        };
    }
}
