<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Mapper\ResultSnapshot;

use JsonException;
use Maatify\Slug\Lifecycle\DTO\AdoptionResultDTO;
use Maatify\Slug\Lifecycle\DTO\AtomicTransferResultDTO;
use Maatify\Slug\Lifecycle\DTO\HistoryEventDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeTransitionResultDTO;
use Maatify\Slug\Lifecycle\DTO\SlugMutationResultDTO;
use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\Exception\SlugPersistenceInvariantException;

/** Encodes typed lifecycle results into the versioned persisted snapshot shape. */
final class ResultSnapshotEncoder
{
    /** Serializes a supported result with its operation-specific replay evidence. */
    public static function encode(
        SlugMutationResultDTO|ScopeTransitionResultDTO|AtomicTransferResultDTO|AdoptionResultDTO $result,
    ): string {
        if ($result->replayed) {
            throw new SlugPersistenceInvariantException('A replay DTO cannot be written as an original snapshot.');
        }

        [$type, $allowed] = match (true) {
            $result instanceof SlugMutationResultDTO => ['mutation', self::mutationOperations()],
            $result instanceof ScopeTransitionResultDTO => ['transition', [OperationTypeEnum::TransitionScope]],
            $result instanceof AtomicTransferResultDTO => ['transfer', [OperationTypeEnum::AtomicTransfer]],
            default => ['adoption', [
                OperationTypeEnum::AdoptCurrent,
                OperationTypeEnum::AdoptHistorical,
                OperationTypeEnum::AdoptAlias,
            ]],
        };

        if (! in_array($result->operationType, $allowed, true)) {
            throw new SlugPersistenceInvariantException('Result type and operation type do not match.');
        }

        if ($result instanceof AtomicTransferResultDTO && $result->sourceReplacementResult !== null && $result->sourceReplacementResult->replayed) {
            throw new SlugPersistenceInvariantException('Nested transfer replacement cannot be replayed in an original snapshot.');
        }
        self::assertResultOperationKeys($result);

        try {
            return json_encode([
                'result_type' => $type,
                'result_schema_version' => 1,
                'result' => $result,
            ],
                JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES
                | JSON_PRESERVE_ZERO_FRACTION
                | JSON_THROW_ON_ERROR,
            );
        } catch (JsonException $exception) {
            throw new SlugPersistenceInvariantException('Result snapshot encoding failed.', 0, $exception);
        }
    }

    /** @return list<OperationTypeEnum> */
    private static function mutationOperations(): array
    {
        return [
            OperationTypeEnum::AssignExact,
            OperationTypeEnum::AssignGenerated,
            OperationTypeEnum::ChangeExact,
            OperationTypeEnum::ChangeGenerated,
            OperationTypeEnum::RestoreHistorical,
            OperationTypeEnum::Deactivate,
            OperationTypeEnum::Reactivate,
            OperationTypeEnum::ReleaseClaim,
            OperationTypeEnum::ReleaseAll,
            OperationTypeEnum::AddAlias,
            OperationTypeEnum::RetireAlias,
            OperationTypeEnum::ReactivateAlias,
            OperationTypeEnum::PromoteAlias,
        ];
    }

    /** Ensures encoded result history is consistent with its operation key. */
    private static function assertResultOperationKeys(
        SlugMutationResultDTO|ScopeTransitionResultDTO|AtomicTransferResultDTO|AdoptionResultDTO $result,
    ): void {
        if ($result instanceof SlugMutationResultDTO) {
            self::assertHistoryOperationKeys($result->historyEvents, $result->operationKey);
            return;
        }
        if ($result instanceof ScopeTransitionResultDTO) {
            self::assertHistoryOperationKeys($result->historyEvents, $result->operationKey);
            self::assertHistoryOperationKeys($result->sourceResult->historyEvents, $result->operationKey);
            self::assertHistoryOperationKeys($result->targetResult->historyEvents, $result->operationKey);
            return;
        }
        if ($result instanceof AtomicTransferResultDTO) {
            self::assertHistoryOperationKeys($result->historyEvents, $result->operationKey);
            self::assertHistoryOperationKeys($result->sourceResult->historyEvents, $result->operationKey);
            self::assertHistoryOperationKeys($result->targetResult->historyEvents, $result->operationKey);
            if ($result->sourceReplacementResult !== null) {
                self::assertHistoryOperationKeys($result->sourceReplacementResult->historyEvents, $result->operationKey);
            }
            return;
        }
        self::assertHistoryOperationKeys([$result->historyEvent], $result->operationKey);
    }

    /** @param list<HistoryEventDTO> $events */
    private static function assertHistoryOperationKeys(array $events, ?string $operationKey): void
    {
        foreach ($events as $event) {
            if ($event->operationKey !== $operationKey) {
                throw new SlugPersistenceInvariantException('History operation key does not match the result operation key.');
            }
        }
    }
}
