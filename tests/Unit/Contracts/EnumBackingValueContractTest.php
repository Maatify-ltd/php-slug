<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Unit\Contracts;

use Maatify\Slug\Lifecycle\Consumer\Enum\AvailabilityStatusEnum;
use Maatify\Slug\Lifecycle\Consumer\Enum\InputFormCanonicalityEnum;
use Maatify\Slug\Lifecycle\Consumer\Enum\MatchKindEnum;
use Maatify\Slug\Lifecycle\Enum\BindingStatusEnum;
use Maatify\Slug\Lifecycle\Enum\ChangeTypeEnum;
use Maatify\Slug\Lifecycle\Enum\ClaimIntentModeEnum;
use Maatify\Slug\Lifecycle\Enum\HistoryEventTypeEnum;
use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Lifecycle\Enum\SameBindingDecisionEnum;
use Maatify\Slug\Lifecycle\Enum\ScopeTransitionModeEnum;
use PHPUnit\Framework\TestCase;
use UnitEnum;

/**
 * Pins the case names and backing values of every public enum.
 *
 * RC.3 renamed the cases to PascalCase without changing any backing value, so
 * persisted rows, result snapshots, JSON, and `from()`/`tryFrom()` keep working.
 */
final class EnumBackingValueContractTest extends TestCase
{
    public function testEveryPublicEnumKeepsItsPublishedBackingValues(): void
    {
        foreach (self::expectedCases() as $enum => $expected) {
            $actual = [];

            foreach ($enum::cases() as $case) {
                $actual[$case->name] = $case->value;
            }

            self::assertSame($expected, $actual, $enum);
        }
    }

    public function testPublishedValuesStillResolveToTheRenamedCases(): void
    {
        foreach (self::expectedCases() as $enum => $expected) {
            foreach ($expected as $name => $value) {
                $case = $enum::from($value);

                self::assertInstanceOf(UnitEnum::class, $case);
                self::assertSame($name, $case->name, $enum . '::from(' . $value . ')');
            }
        }
    }

    /** @return array<class-string<\BackedEnum>, array<string, string>> */
    private static function expectedCases(): array
    {
        return [
            AvailabilityStatusEnum::class => [
                'Available' => 'AVAILABLE',
                'OwnedBySameBinding' => 'OWNED_BY_SAME_BINDING',
                'OwnedByOtherBinding' => 'OWNED_BY_OTHER_BINDING',
                'Reserved' => 'RESERVED',
                'Invalid' => 'INVALID',
            ],
            BindingStatusEnum::class => [
                'Active' => 'ACTIVE',
                'Inactive' => 'INACTIVE',
                'Released' => 'RELEASED',
            ],
            ChangeTypeEnum::class => [
                'Assigned' => 'ASSIGNED',
                'Changed' => 'CHANGED',
                'Restored' => 'RESTORED',
                'Deactivated' => 'DEACTIVATED',
                'Reactivated' => 'REACTIVATED',
                'Released' => 'RELEASED',
                'ReleasedAll' => 'RELEASED_ALL',
                'AliasAdded' => 'ALIAS_ADDED',
                'AliasRetired' => 'ALIAS_RETIRED',
                'AliasReactivated' => 'ALIAS_REACTIVATED',
                'AliasPromoted' => 'ALIAS_PROMOTED',
            ],
            ClaimIntentModeEnum::class => [
                'Exact' => 'EXACT',
                'Generated' => 'GENERATED',
            ],
            HistoryEventTypeEnum::class => [
                'Assigned' => 'ASSIGNED',
                'Changed' => 'CHANGED',
                'Restored' => 'RESTORED',
                'AliasAdded' => 'ALIAS_ADDED',
                'AliasRetired' => 'ALIAS_RETIRED',
                'AliasReactivated' => 'ALIAS_REACTIVATED',
                'AliasPromoted' => 'ALIAS_PROMOTED',
                'Deactivated' => 'DEACTIVATED',
                'Reactivated' => 'REACTIVATED',
                'ScopeTransitionedOut' => 'SCOPE_TRANSITIONED_OUT',
                'ScopeTransitionedIn' => 'SCOPE_TRANSITIONED_IN',
                'OwnershipReleased' => 'OWNERSHIP_RELEASED',
                'OwnershipReleasedAll' => 'OWNERSHIP_RELEASED_ALL',
                'OwnershipTransferredOut' => 'OWNERSHIP_TRANSFERRED_OUT',
                'OwnershipTransferredIn' => 'OWNERSHIP_TRANSFERRED_IN',
                'AdoptedCurrent' => 'ADOPTED_CURRENT',
                'AdoptedHistorical' => 'ADOPTED_HISTORICAL',
                'AdoptedAlias' => 'ADOPTED_ALIAS',
            ],
            InputFormCanonicalityEnum::class => [
                'Canonical' => 'CANONICAL',
                'NonCanonical' => 'NON_CANONICAL',
                'Invalid' => 'INVALID',
                'NotApplicable' => 'NOT_APPLICABLE',
            ],
            MatchKindEnum::class => [
                'Current' => 'CURRENT',
                'Alias' => 'ALIAS',
                'Historical' => 'HISTORICAL',
                'RetiredAlias' => 'RETIRED_ALIAS',
                'None' => 'NONE',
            ],
            OperationTypeEnum::class => [
                'AssignExact' => 'ASSIGN_EXACT',
                'AssignGenerated' => 'ASSIGN_GENERATED',
                'ChangeExact' => 'CHANGE_EXACT',
                'ChangeGenerated' => 'CHANGE_GENERATED',
                'RestoreHistorical' => 'RESTORE_HISTORICAL',
                'Deactivate' => 'DEACTIVATE',
                'Reactivate' => 'REACTIVATE',
                'ReleaseClaim' => 'RELEASE_CLAIM',
                'ReleaseAll' => 'RELEASE_ALL',
                'TransitionScope' => 'TRANSITION_SCOPE',
                'AtomicTransfer' => 'ATOMIC_TRANSFER',
                'AddAlias' => 'ADD_ALIAS',
                'RetireAlias' => 'RETIRE_ALIAS',
                'ReactivateAlias' => 'REACTIVATE_ALIAS',
                'PromoteAlias' => 'PROMOTE_ALIAS',
                'AdoptCurrent' => 'ADOPT_CURRENT',
                'AdoptHistorical' => 'ADOPT_HISTORICAL',
                'AdoptAlias' => 'ADOPT_ALIAS',
            ],
            RegistryRoleEnum::class => [
                'CurrentCanonical' => 'CURRENT_CANONICAL',
                'HistoricalCanonical' => 'HISTORICAL_CANONICAL',
                'ActiveAlias' => 'ACTIVE_ALIAS',
                'RetiredAlias' => 'RETIRED_ALIAS',
            ],
            SameBindingDecisionEnum::class => [
                'NoMatch' => 'NO_MATCH',
                'RejectAssignment' => 'REJECT_ASSIGNMENT',
                'NaturalNoOp' => 'NATURAL_NO_OP',
                'RestoreHistorical' => 'RESTORE_HISTORICAL',
                'RejectHistoricalRestore' => 'REJECT_HISTORICAL_RESTORE',
                'AddAlias' => 'ADD_ALIAS',
                'RejectAliasOperation' => 'REJECT_ALIAS_OPERATION',
                'RetireAlias' => 'RETIRE_ALIAS',
                'ReactivateAlias' => 'REACTIVATE_ALIAS',
                'PromoteAlias' => 'PROMOTE_ALIAS',
            ],
            ScopeTransitionModeEnum::class => [
                'Move' => 'MOVE',
                'Parallel' => 'PARALLEL',
            ],
        ];
    }
}
