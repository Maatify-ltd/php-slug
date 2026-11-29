<?php

declare(strict_types=1);

namespace Maatify\Slug\Tests\Unit\Lifecycle;

use Maatify\Slug\Lifecycle\Service\SlugLifecycleServiceInterface;
use Maatify\Slug\Lifecycle\Command\AtomicTransferCommand;
use Maatify\Slug\Lifecycle\DTO\AuditContextDTO;
use Maatify\Slug\Lifecycle\DTO\AtomicTransferResultDTO;
use Maatify\Slug\Lifecycle\DTO\BindingStateResultDTO;
use Maatify\Slug\Lifecycle\DTO\HistoryEventDTO;
use Maatify\Slug\Lifecycle\DTO\SlugMutationResultDTO;
use Maatify\Slug\Lifecycle\Enum\BindingStatusEnum;
use Maatify\Slug\Lifecycle\Enum\ChangeTypeEnum;
use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\Enum\HistoryEventTypeEnum;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Exception\SlugInvalidArgumentException;
use Maatify\Slug\Lifecycle\Repository\History\HistoryEventDraft;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Lifecycle\Enum\SameBindingDecisionEnum;
use Maatify\Slug\Lifecycle\Service\Ownership\SameBindingOwnershipClassifier;
use Maatify\Slug\Canonicalization\Service\SlugProfileRegistry;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Maatify\Slug\Tests\Unit\Allocation\TestSlugProfile;
use Maatify\Slug\Tests\Unit\Contracts\ContractFixtures;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class Wu05BoundaryTest extends TestCase
{
    public function testConcreteServiceExposesOnlyTheWu05OperationSet(): void
    {
        $reflection = new ReflectionClass(\Maatify\Slug\Lifecycle\Service\SlugLifecycleService::class);
        $publicMethods = array_values(array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            array_filter(
                $reflection->getMethods(\ReflectionMethod::IS_PUBLIC),
                static fn(\ReflectionMethod $method): bool => $method->getName() !== '__construct'
                    && $method->getDeclaringClass()->getName() === $reflection->getName(),
            ),
        ));
        sort($publicMethods);

        $expected = [
            'addAlias',
            'assignExact',
            'assignGenerated',
            'atomicTransfer',
            'changeExact',
            'changeGenerated',
            'deactivate',
            'promoteAliasToCurrent',
            'purgeBinding',
            'reactivate',
            'reactivateAlias',
            'releaseAllOwnership',
            'releaseClaim',
            'restoreHistorical',
            'retireAlias',
        ];
        sort($expected);

        self::assertSame($expected, $publicMethods);
        self::assertFalse($reflection->implementsInterface(SlugLifecycleServiceInterface::class));
        self::assertNotContains('transitionScope', $publicMethods);
        self::assertNotContains('adoptCurrent', $publicMethods);
        self::assertNotContains('adoptHistorical', $publicMethods);
        self::assertNotContains('adoptAlias', $publicMethods);
    }

    public function testHistoryDraftCanRepresentAnImmutableClaimSnapshot(): void
    {
        $profile = new SlugProfileRegistry();
        $profile->register(new TestSlugProfile());
        $slugProfile = $profile->get(new SlugProfileKey('ascii-v1'));
        $scope = new SlugScope('unit', null, null);
        $entity = new EntityReference('product', '1');
        $slug = Slug::fromProfile($slugProfile, 'current');
        $draft = new HistoryEventDraft(
            10,
            4,
            HistoryEventTypeEnum::Changed,
            $scope,
            $entity,
            $slug,
            Slug::fromProfile($slugProfile, 'previous'),
            RegistryRoleEnum::CurrentCanonical,
            RegistryRoleEnum::HistoricalCanonical,
            null,
            null,
            null,
            null,
            new AuditContextDTO(actorKey: 'unit-test'),
            new DateTimeImmutable('2026-01-01T00:00:00.123456Z'),
        );

        self::assertNotNull($draft->slugSnapshot);
        self::assertSame('current', $draft->slugSnapshot->value);
        self::assertSame('previous', $draft->previousSlugSnapshot?->value);
        self::assertSame(RegistryRoleEnum::HistoricalCanonical, $draft->previousClaimRoleSnapshot);
    }

    public function testHistoryClaimSnapshotsMustKeepPreviousValuesPaired(): void
    {
        $profile = new TestSlugProfile();

        $this->expectException(SlugInvalidArgumentException::class);
        new HistoryEventDTO(
            1,
            10,
            1,
            HistoryEventTypeEnum::Assigned,
            new SlugScope('unit', null, null),
            new EntityReference('product', '1'),
            Slug::fromProfile($profile, 'current'),
            Slug::fromProfile($profile, 'previous'),
            RegistryRoleEnum::CurrentCanonical,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            new DateTimeImmutable('2026-01-01T00:00:00.123456Z'),
            null,
        );
    }

    public function testWu05SameBindingDecisionMatrixCoversAssignChangeRestoreAndAliasPaths(): void
    {
        $classifier = new SameBindingOwnershipClassifier();
        $roles = [
            RegistryRoleEnum::CurrentCanonical,
            RegistryRoleEnum::HistoricalCanonical,
            RegistryRoleEnum::ActiveAlias,
            RegistryRoleEnum::RetiredAlias,
        ];
        $assignmentExpected = array_fill(0, count($roles), SameBindingDecisionEnum::RejectAssignment);
        foreach ([OperationTypeEnum::AssignExact, OperationTypeEnum::AssignGenerated] as $operation) {
            foreach ($roles as $index => $role) {
                self::assertSame($assignmentExpected[$index], $classifier->classify($operation, $role));
            }
        }

        foreach ([OperationTypeEnum::ChangeExact, OperationTypeEnum::ChangeGenerated] as $operation) {
            self::assertSame(SameBindingDecisionEnum::NaturalNoOp, $classifier->classify($operation, RegistryRoleEnum::CurrentCanonical));
            self::assertSame(SameBindingDecisionEnum::RestoreHistorical, $classifier->classify($operation, RegistryRoleEnum::HistoricalCanonical));
            self::assertSame(SameBindingDecisionEnum::RejectAliasOperation, $classifier->classify($operation, RegistryRoleEnum::ActiveAlias));
            self::assertSame(SameBindingDecisionEnum::RejectAliasOperation, $classifier->classify($operation, RegistryRoleEnum::RetiredAlias));
        }

        self::assertSame(SameBindingDecisionEnum::RestoreHistorical, $classifier->classify(OperationTypeEnum::RestoreHistorical, RegistryRoleEnum::HistoricalCanonical));
        foreach ([RegistryRoleEnum::CurrentCanonical, RegistryRoleEnum::ActiveAlias, RegistryRoleEnum::RetiredAlias] as $role) {
            self::assertSame(SameBindingDecisionEnum::RejectHistoricalRestore, $classifier->classify(OperationTypeEnum::RestoreHistorical, $role));
        }

        self::assertSame(SameBindingDecisionEnum::AddAlias, $classifier->classify(OperationTypeEnum::AddAlias, RegistryRoleEnum::HistoricalCanonical));
        self::assertSame(SameBindingDecisionEnum::NaturalNoOp, $classifier->classify(OperationTypeEnum::AddAlias, RegistryRoleEnum::ActiveAlias));
        foreach ([RegistryRoleEnum::CurrentCanonical, RegistryRoleEnum::RetiredAlias] as $role) {
            self::assertSame(SameBindingDecisionEnum::RejectAliasOperation, $classifier->classify(OperationTypeEnum::AddAlias, $role));
        }

        self::assertSame(SameBindingDecisionEnum::RetireAlias, $classifier->classify(OperationTypeEnum::RetireAlias, RegistryRoleEnum::ActiveAlias));
        self::assertSame(SameBindingDecisionEnum::ReactivateAlias, $classifier->classify(OperationTypeEnum::ReactivateAlias, RegistryRoleEnum::RetiredAlias));
        self::assertSame(SameBindingDecisionEnum::PromoteAlias, $classifier->classify(OperationTypeEnum::PromoteAlias, RegistryRoleEnum::ActiveAlias));
    }

    public function testHistoryEventApplicabilityMatrixAcceptsMarkersClaimsPreviousSnapshotsAndAdoptionTimestamps(): void
    {
        $profile = new TestSlugProfile();
        $scope = new SlugScope('unit', null, null);
        $entity = new EntityReference('product', '1');
        $slug = Slug::fromProfile($profile, 'current');
        $previous = Slug::fromProfile($profile, 'previous');
        $accepted = 0;

        foreach ([HistoryEventTypeEnum::Deactivated, HistoryEventTypeEnum::Reactivated, HistoryEventTypeEnum::OwnershipReleasedAll] as $eventType) {
            new HistoryEventDTO(1, 10, ++$accepted, $eventType, $scope, $entity, null, null, null, null, null, null, null, null, null, null, new DateTimeImmutable('2026-01-01T00:00:00.123456Z'), null);
        }
        foreach ([HistoryEventTypeEnum::Assigned, HistoryEventTypeEnum::AliasAdded, HistoryEventTypeEnum::AliasRetired, HistoryEventTypeEnum::AliasReactivated, HistoryEventTypeEnum::OwnershipReleased, HistoryEventTypeEnum::OwnershipTransferredOut, HistoryEventTypeEnum::OwnershipTransferredIn] as $eventType) {
            new HistoryEventDTO(1, 10, ++$accepted, $eventType, $scope, $entity, $slug, null, RegistryRoleEnum::ActiveAlias, null, null, null, null, null, null, null, new DateTimeImmutable('2026-01-01T00:00:00.123456Z'), null);
        }
        foreach ([HistoryEventTypeEnum::Changed, HistoryEventTypeEnum::Restored, HistoryEventTypeEnum::AliasPromoted] as $eventType) {
            new HistoryEventDTO(1, 10, ++$accepted, $eventType, $scope, $entity, $slug, $previous, RegistryRoleEnum::CurrentCanonical, RegistryRoleEnum::HistoricalCanonical, null, null, null, null, null, null, new DateTimeImmutable('2026-01-01T00:00:00.123456Z'), null);
        }
        foreach ([HistoryEventTypeEnum::AdoptedCurrent, HistoryEventTypeEnum::AdoptedHistorical, HistoryEventTypeEnum::AdoptedAlias] as $eventType) {
            new HistoryEventDTO(1, 10, ++$accepted, $eventType, $scope, $entity, $slug, null, RegistryRoleEnum::CurrentCanonical, null, null, null, null, null, null, null, new DateTimeImmutable('2026-01-01T00:00:00.123456Z'), new DateTimeImmutable('2025-12-31T23:59:59.123456Z'));
        }

        self::assertSame(16, $accepted);
    }

    public function testFingerprintV1UsesTheCanonicalPayloadContract(): void
    {
        $reflection = new ReflectionClass(\Maatify\Slug\Lifecycle\Service\SlugLifecycleService::class);
        $service = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('fingerprints')->setValue($service, new \Maatify\Slug\Lifecycle\Mapper\OperationFingerprintMapper());
        $method = $reflection->getMethod('fingerprint');
        $identity = new \Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO(
            new \Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO(new SlugScope('catalog', null, null), new SlugProfileKey('ascii-v1')),
            new EntityReference('product', '1'),
        );
        $actual = $method->invoke(
            $service,
            OperationTypeEnum::AssignExact,
            $identity,
            ['mode' => 'EXACT', 'value' => 'hello'],
            ['mode' => 'EXACT', 'value' => 'replacement'],
            null,
            7,
            8,
        );
        $payload = [
            'contract_version' => 1,
            'operation_type' => 'ASSIGN_EXACT',
            'source_scope' => ['namespace' => 'catalog', 'locale_key' => null, 'context_key' => null, 'profile_key' => 'ascii-v1'],
            'source_binding' => ['entity_type' => 'product', 'entity_key' => '1'],
            'target_scope' => null,
            'target_binding' => null,
            'claim_intent' => ['mode' => 'EXACT', 'value' => 'hello'],
            'source_replacement_intent' => ['mode' => 'EXACT', 'value' => 'replacement'],
            'transition_mode' => null,
            'expected_revision' => null,
            'source_expected_revision' => 7,
            'target_expected_revision' => 8,
            'original_occurred_at' => null,
        ];
        self::assertSame(hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)), $actual);
    }

    public function testAtomicTransferCommandRejectsCrossScopeInputs(): void
    {
        $source = $this->transferIdentity('source', 'catalog');
        $target = $this->transferIdentity('target', 'store');

        $this->expectException(SlugInvalidArgumentException::class);
        new AtomicTransferCommand($source, $target, 'slug', null, 1, 1, new AuditContextDTO());
    }

    public function testAtomicTransferCommandRejectsTheSameBinding(): void
    {
        $identity = $this->transferIdentity('same', 'catalog');

        $this->expectException(SlugInvalidArgumentException::class);
        new AtomicTransferCommand($identity, $identity, 'slug', null, 1, 1, new AuditContextDTO());
    }

    public function testTransferResultMatrixPreservesCurrentChangedRestoredAndAllNonCurrentRoles(): void
    {
        $changed = ContractFixtures::transfer();
        self::assertSame(RegistryRoleEnum::CurrentCanonical, $changed->transferredClaim->role);
        self::assertSame(ChangeTypeEnum::Changed, $changed->sourceReplacementResult?->changeType);
        self::assertSame(BindingStatusEnum::Released, $changed->targetResult->before?->state->status);

        $restored = $this->restoredTransfer($changed);
        self::assertSame(RegistryRoleEnum::CurrentCanonical, $restored->transferredClaim->role);
        self::assertSame(ChangeTypeEnum::Restored, $restored->sourceReplacementResult?->changeType);

        foreach ([RegistryRoleEnum::HistoricalCanonical, RegistryRoleEnum::ActiveAlias, RegistryRoleEnum::RetiredAlias] as $role) {
            $nonCurrent = ContractFixtures::nonCurrentTransfer($role);
            self::assertSame($role, $nonCurrent->transferredClaim->role);
            self::assertNull($nonCurrent->sourceReplacementResult);
            self::assertSame(BindingStatusEnum::Active, $nonCurrent->targetResult->before?->state->status);
        }
    }

    private function restoredTransfer(AtomicTransferResultDTO $changed): AtomicTransferResultDTO
    {
        $sourceBefore = $changed->sourceResult->before;
        $sourceAfter = $changed->sourceResult->after;
        $targetResult = $changed->targetResult;
        if ($sourceBefore === null || $changed->sourceReplacementResult === null || $sourceAfter->currentClaim === null) {
            throw new \LogicException('Changed transfer fixture is incomplete.');
        }
        $moved = $changed->sourceReplacementResult->previousSlug;
        $replacement = $sourceAfter->currentClaim->slug;
        if ($moved === null) {
            throw new \LogicException('Changed transfer fixture has no moved slug.');
        }
        $restoredEvent = ContractFixtures::history(
            $sourceAfter->id,
            506,
            2,
            $sourceAfter->identity,
            HistoryEventTypeEnum::Restored,
            $replacement,
            RegistryRoleEnum::CurrentCanonical,
            $moved,
            RegistryRoleEnum::CurrentCanonical,
        );
        $sourceTransferEvent = $changed->sourceResult->historyEvents[1];
        $targetTransferEvent = $targetResult->historyEvents[0];
        $replacementResult = new SlugMutationResultDTO(
            OperationTypeEnum::AtomicTransfer,
            null,
            false,
            $sourceBefore,
            $sourceAfter,
            [$sourceAfter->currentClaim],
            $moved,
            $replacement,
            ChangeTypeEnum::Restored,
            2,
            [$restoredEvent],
        );

        return new AtomicTransferResultDTO(
            OperationTypeEnum::AtomicTransfer,
            null,
            false,
            new BindingStateResultDTO($sourceBefore, $sourceAfter, true, 2, [$restoredEvent, $sourceTransferEvent]),
            $targetResult,
            $changed->transferredClaim,
            $replacementResult,
            2,
            1,
            [$restoredEvent, $sourceTransferEvent, $targetTransferEvent],
        );
    }

    private function transferIdentity(string $entityKey, string $namespace): \Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO
    {
        return new \Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO(
            new \Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO(new SlugScope($namespace, null, null), new SlugProfileKey('ascii-v1')),
            new EntityReference('product', $entityKey),
        );
    }
}
