<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\DTO;

use JsonSerializable;
use Maatify\Slug\Exception\SlugInvalidArgumentException;
use Maatify\Slug\Lifecycle\Enum\BindingStatusEnum;
use Maatify\Slug\Lifecycle\Enum\HistoryEventTypeEnum;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Lifecycle\Enum\ChangeTypeEnum;
use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\DTO\HistoryEventDTO;
use Maatify\Slug\Lifecycle\DTO\BindingDTO;
use Maatify\Slug\Lifecycle\DTO\RegistryClaimDTO;
use Maatify\Slug\Canonicalization\ValueObject\Slug;

/** Immutable result of one binding or alias mutation and its persisted history. */
final readonly class SlugMutationResultDTO implements JsonSerializable
{
    /**
     * Validates operation metadata, state consistency, and ordered history events.
     *
     * @param list<RegistryClaimDTO> $affectedClaims
     * @param list<HistoryEventDTO> $historyEvents
     */
    public function __construct(
        public OperationTypeEnum $operationType,
        public ?string $operationKey,
        public bool $replayed,
        public ?BindingDTO $before,
        public BindingDTO $after,
        /** @var list<RegistryClaimDTO> */
        public array $affectedClaims,
        public ?Slug $previousSlug,
        public ?Slug $currentSlug,
        public ChangeTypeEnum $changeType,
        public int $revision,
        /** @var list<HistoryEventDTO> */
        public array $historyEvents,
    ) {
        if ($operationKey !== null && preg_match('/\A[a-f0-9]{32}\z/', $operationKey) !== 1) {
            throw new SlugInvalidArgumentException('Operation key must be lowercase hexadecimal of length 32.');
        }
        if ($revision < 0) {
            throw new SlugInvalidArgumentException('revision must be non-negative.');
        }
        if ($revision !== $after->state->revision || $currentSlug?->value !== $after->state->currentSlug?->value) {
            throw new SlugInvalidArgumentException('Mutation result revision and current slug must match the after state.');
        }
        $this->assertAffectedClaims($affectedClaims, $after);
        // The enclosing transfer carries the out event after its nested replacement.
        $trailingEvents = $operationType === OperationTypeEnum::AtomicTransfer ? 1 : 0;
        $after->assertResultEvidence($before, $historyEvents, $trailingEvents);
        $this->assertOutcome();
    }

    /** Matches the operation to its outcome and verifies the recorded state change. */
    private function assertOutcome(): void
    {
        $allowed = match ($this->operationType) {
            OperationTypeEnum::AssignExact, OperationTypeEnum::AssignGenerated => [ChangeTypeEnum::Assigned],
            OperationTypeEnum::ChangeExact, OperationTypeEnum::ChangeGenerated, OperationTypeEnum::AtomicTransfer => [ChangeTypeEnum::Changed, ChangeTypeEnum::Restored],
            OperationTypeEnum::RestoreHistorical => [ChangeTypeEnum::Restored],
            OperationTypeEnum::Deactivate => [ChangeTypeEnum::Deactivated],
            OperationTypeEnum::Reactivate => [ChangeTypeEnum::Reactivated],
            OperationTypeEnum::ReleaseClaim => [ChangeTypeEnum::Released],
            OperationTypeEnum::ReleaseAll => [ChangeTypeEnum::ReleasedAll],
            OperationTypeEnum::AddAlias => [ChangeTypeEnum::AliasAdded],
            OperationTypeEnum::RetireAlias => [ChangeTypeEnum::AliasRetired],
            OperationTypeEnum::ReactivateAlias => [ChangeTypeEnum::AliasReactivated],
            OperationTypeEnum::PromoteAlias => [ChangeTypeEnum::AliasPromoted],
            default => [],
        };
        if (! in_array($this->changeType, $allowed, true)) {
            throw new SlugInvalidArgumentException('Mutation outcome must match its operation.');
        }

        if ($this->historyEvents === []) {
            $this->assertNoOp();
            return;
        }

        if ($this->revision - ($this->before?->state->revision ?? 0) !== 1) {
            throw new SlugInvalidArgumentException('A recorded mutation must advance the Binding revision once.');
        }
        $this->assertStateChange();
        $this->assertHistoryOutcome($this->historyEvents[0]);
    }

    /** Requires a live and unchanged Binding for the operations that allow a no-op. */
    private function assertNoOp(): void
    {
        $before = $this->before;
        if (
            ! in_array($this->operationType, [OperationTypeEnum::ChangeExact, OperationTypeEnum::ChangeGenerated, OperationTypeEnum::AddAlias], true)
            || ! in_array($this->changeType, [ChangeTypeEnum::Changed, ChangeTypeEnum::AliasAdded], true)
            || $before === null || $before->currentClaim?->matches($this->after->currentClaim) !== true
            || $before->state->jsonSerialize() !== $this->after->state->jsonSerialize()
            || $before->createdAt != $this->after->createdAt || $before->updatedAt != $this->after->updatedAt
            || $this->previousSlug?->value !== $this->currentSlug?->value
        ) {
            throw new SlugInvalidArgumentException('An empty mutation history requires a supported no-op with an unchanged Binding.');
        }
    }

    /** Verifies whether the mutation may create, remove, keep, or replace the current claim. */
    private function assertStateChange(): void
    {
        $beforeStatus = $this->before?->state->status;
        $afterStatus = $this->after->state->status;
        $beforeClaim = $this->before?->currentClaim;
        $sameCurrent = $beforeClaim?->matches($this->after->currentClaim) === true;
        $valid = match ($this->changeType) {
            ChangeTypeEnum::Assigned => ($beforeStatus === null || $beforeStatus === BindingStatusEnum::Released)
                && $afterStatus === BindingStatusEnum::Active && $this->previousSlug === null,
            ChangeTypeEnum::Changed, ChangeTypeEnum::Restored, ChangeTypeEnum::AliasPromoted
                => $beforeClaim !== null && $beforeStatus === $afterStatus
                && ! $beforeClaim->sharesKeyWithinScope($this->after->currentClaim)
                && $this->previousSlug?->value === $beforeClaim->slug->value
                && ($this->operationType === OperationTypeEnum::AtomicTransfer || $this->retainsFormerCurrent($beforeClaim)),
            ChangeTypeEnum::Deactivated => $beforeStatus === BindingStatusEnum::Active && $afterStatus === BindingStatusEnum::Inactive && $sameCurrent,
            ChangeTypeEnum::Reactivated => $beforeStatus === BindingStatusEnum::Inactive && $afterStatus === BindingStatusEnum::Active && $sameCurrent,
            ChangeTypeEnum::ReleasedAll => $beforeClaim !== null && $afterStatus === BindingStatusEnum::Released
                && $this->affectedClaims === [] && $this->previousSlug?->value === $beforeClaim->slug->value,
            ChangeTypeEnum::Released, ChangeTypeEnum::AliasAdded, ChangeTypeEnum::AliasRetired, ChangeTypeEnum::AliasReactivated
                => $beforeStatus === $afterStatus && $sameCurrent,
        };
        if (! $valid) {
            throw new SlugInvalidArgumentException('Mutation Binding states must match the recorded outcome.');
        }
    }

    /** Checks the former current claim retained as historical by an ordinary replacement. */
    private function retainsFormerCurrent(RegistryClaimDTO $before): bool
    {
        return array_any(
            $this->affectedClaims,
            static fn(RegistryClaimDTO $claim): bool => $claim->id === $before->id
                && $claim->slug->value === $before->slug->value
                && $claim->role === RegistryRoleEnum::HistoricalCanonical,
        );
    }

    /** Checks the event type and the claim evidence recorded for this mutation. */
    private function assertHistoryOutcome(HistoryEventDTO $event): void
    {
        $expected = match ($this->changeType) {
            ChangeTypeEnum::Released => HistoryEventTypeEnum::OwnershipReleased,
            ChangeTypeEnum::ReleasedAll => HistoryEventTypeEnum::OwnershipReleasedAll,
            default => HistoryEventTypeEnum::from($this->changeType->value),
        };
        if ($event->eventType !== $expected) {
            throw new SlugInvalidArgumentException('Mutation history must match its outcome.');
        }
        if ($expected === HistoryEventTypeEnum::OwnershipReleasedAll) {
            $this->assertReleaseAllHistory();
            return;
        }
        if (count($this->historyEvents) !== 1) {
            throw new SlugInvalidArgumentException('Mutation must record exactly one history event.');
        }

        $valid = match ($this->changeType) {
            ChangeTypeEnum::Assigned => $event->slugSnapshot?->value === $this->currentSlug?->value
                && $event->claimRoleSnapshot === RegistryRoleEnum::CurrentCanonical && $event->previousSlugSnapshot === null,
            ChangeTypeEnum::Changed, ChangeTypeEnum::Restored, ChangeTypeEnum::AliasPromoted => $event->slugSnapshot?->value === $this->currentSlug?->value
                && $event->claimRoleSnapshot === RegistryRoleEnum::CurrentCanonical
                && $event->previousSlugSnapshot?->value === $this->previousSlug?->value
                && $event->previousClaimRoleSnapshot === RegistryRoleEnum::CurrentCanonical,
            ChangeTypeEnum::Released => $event->slugSnapshot?->value === $this->previousSlug?->value
                && $event->claimRoleSnapshot !== RegistryRoleEnum::CurrentCanonical,
            ChangeTypeEnum::AliasAdded, ChangeTypeEnum::AliasReactivated => $event->claimRoleSnapshot === RegistryRoleEnum::ActiveAlias
                && $this->containsHistoryClaim($event),
            ChangeTypeEnum::AliasRetired => $event->claimRoleSnapshot === RegistryRoleEnum::RetiredAlias
                && $this->containsHistoryClaim($event),
            default => true,
        };
        if (! $valid) {
            throw new SlugInvalidArgumentException('Mutation history claim evidence must match its outcome.');
        }
    }

    /** Matches alias history to the stored slug bytes and role in the result's claim list. */
    private function containsHistoryClaim(HistoryEventDTO $event): bool
    {
        return array_any(
            $this->affectedClaims,
            static fn(RegistryClaimDTO $claim): bool => $claim->role === $event->claimRoleSnapshot
                && $claim->slug->value === $event->slugSnapshot?->value,
        );
    }

    /** Requires one event per released Registry key following the marker, including the old current claim. */
    private function assertReleaseAllHistory(): void
    {
        $releasedCurrent = false;
        $releasedSlugs = [];
        foreach (array_slice($this->historyEvents, 1) as $event) {
            if ($event->eventType !== HistoryEventTypeEnum::OwnershipReleased || $event->slugSnapshot === null) {
                throw new SlugInvalidArgumentException('Release-all history must follow its marker with ownership releases.');
            }
            $key = RegistryClaimDTO::scopeSlugKey($event->slugSnapshot);
            if (isset($releasedSlugs[$key])) {
                throw new SlugInvalidArgumentException('Release-all history must record each released Registry key once.');
            }
            $releasedSlugs[$key] = true;
            if ($event->claimRoleSnapshot === RegistryRoleEnum::CurrentCanonical) {
                if ($releasedCurrent || $event->slugSnapshot->value !== $this->previousSlug?->value) {
                    throw new SlugInvalidArgumentException('Release-all history must identify the one former current claim.');
                }
                $releasedCurrent = true;
            }
        }
        if (! $releasedCurrent) {
            throw new SlugInvalidArgumentException('Release-all history must include the former current claim.');
        }
    }

    /**
     * Checks ownership, ordering, and unique Registry keys, excluding a released slug from the final claims.
     * A current claim in the after state must be present by exact value.
     *
     * @param array<int, mixed> $items
     */
    private function assertAffectedClaims(array $items, BindingDTO $after): void
    {
        if (! array_is_list($items)) {
            throw new SlugInvalidArgumentException('affectedClaims must be a list.');
        }
        $previous = null;
        $foundCurrent = false;
        $seenSlugs = [];
        $releasedKey = $this->changeType === ChangeTypeEnum::Released && $this->previousSlug !== null
            ? RegistryClaimDTO::scopeSlugKey($this->previousSlug) : null;
        foreach ($items as $item) {
            if (! $item instanceof RegistryClaimDTO || ! $after->identity->equals($item->binding)) {
                throw new SlugInvalidArgumentException('affectedClaims must contain only Registry claims owned by the result Binding.');
            }
            if ($previous !== null && $item->id <= $previous) {
                throw new SlugInvalidArgumentException('affectedClaims must be strictly ordered by id.');
            }
            $previous = $item->id;
            $key = RegistryClaimDTO::scopeSlugKey($item->slug);
            if (isset($seenSlugs[$key]) || $key === $releasedKey) {
                throw new SlugInvalidArgumentException('The claim list cannot contain duplicate Registry slugs or the released slug.');
            }
            $seenSlugs[$key] = true;
            if ($item->role === RegistryRoleEnum::CurrentCanonical) {
                if ($foundCurrent || ! $item->matches($after->currentClaim)) {
                    throw new SlugInvalidArgumentException('The claim list must agree with the after state on its single current claim.');
                }
                $foundCurrent = true;
            }
        }
        if ($after->currentClaim !== null && ! $foundCurrent) {
            throw new SlugInvalidArgumentException('The claim list must include the current claim from the after state.');
        }
    }

    /** Returns the same result with the replay flag supplied by idempotency handling. */
    public function withReplayed(bool $replayed): self
    {
        return new self(
            $this->operationType,
            $this->operationKey,
            $replayed,
            $this->before,
            $this->after,
            $this->affectedClaims,
            $this->previousSlug,
            $this->currentSlug,
            $this->changeType,
            $this->revision,
            $this->historyEvents,
        );
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'operation_type' => $this->operationType->value,
            'operation_key' => $this->operationKey,
            'replayed' => $this->replayed,
            'before' => $this->before,
            'after' => $this->after,
            'affected_claims' => $this->affectedClaims,
            'previous_slug' => $this->previousSlug?->value,
            'current_slug' => $this->currentSlug?->value,
            'change_type' => $this->changeType->value,
            'revision' => $this->revision,
            'history_events' => $this->historyEvents,
        ];
    }
}
