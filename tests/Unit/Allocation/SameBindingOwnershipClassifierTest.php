<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Unit\Allocation;

use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Lifecycle\Enum\SameBindingDecisionEnum;
use Maatify\Slug\Lifecycle\Service\Ownership\SameBindingOwnershipClassifier;
use PHPUnit\Framework\TestCase;

final class SameBindingOwnershipClassifierTest extends TestCase
{
    public function testAssignNeverPromotesAnyRetainedRole(): void
    {
        $classifier = new SameBindingOwnershipClassifier();

        foreach (RegistryRoleEnum::cases() as $role) {
            self::assertSame(
                SameBindingDecisionEnum::RejectAssignment,
                $classifier->classify(OperationTypeEnum::AssignExact, $role),
            );
            self::assertSame(
                SameBindingDecisionEnum::RejectAssignment,
                $classifier->classify(OperationTypeEnum::AssignGenerated, $role),
            );
        }
    }

    public function testChangeRestoreAliasAndPromotionMatrixIsExplicit(): void
    {
        $classifier = new SameBindingOwnershipClassifier();

        self::assertSame(
            SameBindingDecisionEnum::NaturalNoOp,
            $classifier->classify(OperationTypeEnum::ChangeExact, RegistryRoleEnum::CurrentCanonical),
        );
        self::assertSame(
            SameBindingDecisionEnum::RestoreHistorical,
            $classifier->classify(OperationTypeEnum::ChangeGenerated, RegistryRoleEnum::HistoricalCanonical),
        );
        self::assertSame(
            SameBindingDecisionEnum::NaturalNoOp,
            $classifier->classify(OperationTypeEnum::AddAlias, RegistryRoleEnum::ActiveAlias),
        );
        self::assertSame(
            SameBindingDecisionEnum::ReactivateAlias,
            $classifier->classify(OperationTypeEnum::ReactivateAlias, RegistryRoleEnum::RetiredAlias),
        );
        self::assertSame(
            SameBindingDecisionEnum::PromoteAlias,
            $classifier->classify(OperationTypeEnum::PromoteAlias, RegistryRoleEnum::ActiveAlias),
        );
        self::assertSame(
            SameBindingDecisionEnum::RejectAliasOperation,
            $classifier->classify(OperationTypeEnum::ChangeExact, RegistryRoleEnum::RetiredAlias),
        );
    }
}
