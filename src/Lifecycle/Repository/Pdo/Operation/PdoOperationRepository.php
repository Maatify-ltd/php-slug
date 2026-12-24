<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Operation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Slug\Lifecycle\DTO\AdoptionResultDTO;
use Maatify\Slug\Lifecycle\DTO\AtomicTransferResultDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeTransitionResultDTO;
use Maatify\Slug\Lifecycle\DTO\SlugMutationResultDTO;
use Maatify\Slug\Lifecycle\Enum\OperationTypeEnum;
use Maatify\Slug\Lifecycle\Exception\SlugIdempotencyConflictException;
use Maatify\Slug\Lifecycle\Exception\SlugPersistenceInvariantException;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoCapabilityGuard;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoDuplicateClassifier;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoInsertedRowIdentity;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoRowHydrator;
use Maatify\Slug\Lifecycle\Repository\Operation\OperationSnapshotState;
use Maatify\Slug\Lifecycle\Repository\Operation\ResultSnapshotMetadata;
use Maatify\Slug\Lifecycle\Mapper\ResultSnapshot\ResultSnapshotStorage;
use Maatify\Slug\Lifecycle\Repository\Pdo\Transaction\PdoTransactionCoordinator;
use Maatify\Slug\Lifecycle\Repository\Pdo\Transaction\PdoTransactionRollback;
use Maatify\Slug\Lifecycle\Exception\SlugTransactionParticipationException;
use Maatify\Slug\Lifecycle\Repository\Operation\OperationParticipant;
use Maatify\Slug\Lifecycle\Repository\Operation\OperationPersistenceInterface;
use Maatify\Slug\Lifecycle\Repository\Operation\OperationRecord;
use Maatify\Slug\Lifecycle\Repository\Operation\OperationReservation;
use Maatify\Slug\Canonicalization\Service\SlugProfileRegistryInterface;
use Throwable;

/** PDO implementation of operation reservation and immutable result-snapshot persistence. */
final readonly class PdoOperationRepository implements OperationPersistenceInterface
{
    private PdoCapabilityGuard $capabilities;

    private PdoTransactionCoordinator $transactions;

    /** Injects PDO, clock, capability, and transaction boundaries for idempotency storage. */
    public function __construct(
        private PDO $pdo,
        private ClockInterface $clock,
        ?PdoCapabilityGuard $capabilities = null,
        ?PdoTransactionCoordinator $transactions = null,
        private ?Closure $beforeParticipantInsert = null,
    ) {
        $this->capabilities = $capabilities ?? new PdoCapabilityGuard($pdo);
        $this->transactions = $transactions ?? new PdoTransactionCoordinator($pdo);
    }

    /**
     * Reserves an operation or returns the existing participant reservation.
     *
     * @param list<OperationParticipant> $participants
     */
    public function reserve(
        string $operationKey,
        OperationTypeEnum $operationType,
        string $requestFingerprint,
        string $resultType,
        int $resultSchemaVersion,
        array $participants,
    ): OperationReservation {
        $this->assertReservationInput($operationKey, $requestFingerprint, $resultType, $resultSchemaVersion, $participants);
        $this->assertResultOperationCompatibility($resultType, $operationType);
        $this->assertCallerTransaction();
        $this->capabilities->assertMutationSupported();

        /** @var OperationReservation|OperationRecord $result */
        $result = $this->transactions->run(function () use ($operationKey, $operationType, $requestFingerprint, $resultType, $resultSchemaVersion, $participants): OperationReservation|PdoTransactionRollback {
            foreach ($participants as $participant) {
                $visible = $this->findParticipantRow($participant->bindingId, $participant->idempotencyKey, false) !== null;
                if (! $visible && ! $this->hasHiddenExecution($participant->bindingId, $requestFingerprint)) {
                    continue;
                }
                $existing = $this->findParticipantRow($participant->bindingId, $participant->idempotencyKey, true);
                if ($existing !== null) {
                    $operation = $this->operationFromRow($existing);
                    // A caller that could not see the operation proposed a new key, so keep the stored one.
                    $stored = $this->assertReservationMatches($operation, $participants, $visible ? $operationKey : $operation->operationKey, $operationType, $requestFingerprint, $resultType, $resultSchemaVersion);
                    $this->assertCommittedReplayEvidence($operation);

                    return new OperationReservation($operation, false, $stored);
                }
            }

            $operationId = $this->insertOperation($operationKey, $operationType, $requestFingerprint, $resultType, $resultSchemaVersion);
            if ($operationId instanceof PdoTransactionRollback) {
                return $operationId;
            }
            if ($this->beforeParticipantInsert !== null) {
                ($this->beforeParticipantInsert)($operationId);
            }
            foreach ($participants as $participant) {
                try {
                    $this->insertParticipant($operationId, $participant);
                } catch (PDOException $exception) {
                    if (! PdoDuplicateClassifier::matches($exception, 'maa_slug_operation_bindings', 'uk_operation_binding_idempotency')) {
                        throw $exception;
                    }

                    $existing = $this->findParticipantRow($participant->bindingId, $participant->idempotencyKey, true);
                    if ($existing === null) {
                        throw new SlugPersistenceInvariantException('Operation participant duplicate has no readable evidence.', 0, $exception);
                    }

                    return new PdoTransactionRollback($this->operationFromRow($existing));
                }
            }

            $operation = $this->findOperationById($operationId, true);
            if ($operation === null) {
                throw new SlugPersistenceInvariantException('Operation disappeared after reservation.');
            }

            return new OperationReservation($operation, true, $participants);
        });

        if ($result instanceof OperationRecord) {
            // The caller could not see this operation and proposed a new key. The participant
            // key, fingerprint, and participants identify the request, so keep the stored key.
            $stored = $this->transactions->run(
                fn(): array => $this->assertReservationMatches($result, $participants, $result->operationKey, $operationType, $requestFingerprint, $resultType, $resultSchemaVersion),
            );
            $this->assertCommittedReplayEvidence($result);

            return new OperationReservation($result, false, $stored);
        }
        return $result;
    }

    /** Finds an operation by participant/idempotency key, optionally with a row lock. */
    public function findByParticipant(int $bindingId, string $idempotencyKey, bool $forUpdate = false): ?OperationRecord
    {
        if ($bindingId < 0) {
            throw new SlugPersistenceInvariantException('Binding id cannot be negative.');
        }
        OperationParticipant::assertIdempotencyKey($idempotencyKey);
        $row = $this->findParticipantRow($bindingId, $idempotencyKey, $forUpdate);

        return $row === null ? null : $this->operationFromRow($row);
    }

    /** Commits one immutable result snapshot and marks the operation complete. */
    public function commitSnapshot(int $operationId, ResultSnapshotMetadata $metadata, SlugProfileRegistryInterface $profiles): void
    {
        if ($operationId < 0) {
            throw new SlugPersistenceInvariantException('Operation id cannot be negative.');
        }
        $this->assertCallerTransaction();
        $this->capabilities->assertMutationSupported();

        $this->transactions->run(function () use ($operationId, $metadata, $profiles): void {
            $operation = $this->findOperationById($operationId, true);
            if ($operation === null) {
                throw new SlugPersistenceInvariantException('Operation does not exist.');
            }
            $state = new OperationSnapshotState(
                $operation->operationKey,
                $operation->operationType,
                $operation->resultType,
                $operation->resultSchemaVersion,
                $operation->status,
                $operation->resultSnapshot,
                $operation->completedAt,
            );
            ResultSnapshotStorage::assertImmutableUpdate($state, $metadata);
            ResultSnapshotStorage::decodeCommitted($metadata, $profiles);

            $statement = $this->pdo->prepare(
                'UPDATE maa_slug_operations SET result_type = :result_type, result_schema_version = :result_schema_version, '
                . 'result_snapshot = :result_snapshot, status = :committed_status, completed_at = :completed_at '
                . 'WHERE id = :operation_id AND status = :in_progress_status '
                . 'AND result_snapshot IS NULL AND completed_at IS NULL',
            );
            if ($statement === false) {
                throw new SlugPersistenceInvariantException('Unable to prepare the operation commit.');
            }
            $statement->execute([
                'result_type' => $metadata->resultType,
                'result_schema_version' => $metadata->resultSchemaVersion,
                'result_snapshot' => $metadata->snapshot,
                'committed_status' => 'COMMITTED',
                'completed_at' => $this->timestamp(),
                'operation_id' => $operationId,
                'in_progress_status' => 'IN_PROGRESS',
            ]);
            if ($statement->rowCount() !== 1) {
                throw new SlugPersistenceInvariantException('Operation snapshot was not committed exactly once.');
            }
        });
    }

    /** Decodes the committed snapshot for typed idempotent replay. */
    public function decodeCommitted(int $operationId, SlugProfileRegistryInterface $profiles): SlugMutationResultDTO|ScopeTransitionResultDTO|AtomicTransferResultDTO|AdoptionResultDTO
    {
        $operation = $this->findOperationById($operationId, false);
        if ($operation === null) {
            throw new SlugPersistenceInvariantException('Only a complete COMMITTED operation can be replayed.');
        }

        return ResultSnapshotStorage::decodeOperation($operation, $profiles, $this->participantsForOperation($operation->id));
    }

    /** @param list<OperationParticipant> $participants */
    private function assertReservationInput(string $operationKey, string $requestFingerprint, string $resultType, int $resultSchemaVersion, array $participants): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $operationKey) !== 1 || preg_match('/\A[a-f0-9]{64}\z/', $requestFingerprint) !== 1) {
            throw new SlugPersistenceInvariantException('Operation reservation identity is invalid.');
        }
        if (! in_array($resultType, ['mutation', 'transition', 'transfer', 'adoption'], true) || $resultSchemaVersion !== 1 || $participants === []) {
            throw new SlugPersistenceInvariantException('Operation reservation metadata is invalid.');
        }
        $keys = [];
        $roles = [];
        foreach ($participants as $participant) {
            $keys[] = $participant->idempotencyKey;
            $roles[] = $participant->role;
        }
        if (count(array_unique($keys, SORT_STRING)) !== 1) {
            throw new SlugPersistenceInvariantException('All participants must share one idempotency key.');
        }
        if (count($participants) === 1 && $roles !== ['SINGLE']) {
            throw new SlugPersistenceInvariantException('A single participant operation requires the SINGLE role.');
        }
        if (count($participants) === 2 && $roles !== ['SOURCE', 'TARGET']) {
            throw new SlugPersistenceInvariantException('A two participant operation requires SOURCE then TARGET roles.');
        }
        if (count($participants) > 2 || count(array_unique(array_map(static fn(OperationParticipant $participant): int => $participant->bindingId, $participants))) !== count($participants)) {
            throw new SlugPersistenceInvariantException('Operation participants must be distinct and bounded.');
        }
    }

    /** Enforces the one-to-one relationship between result snapshots and operations. */
    private function assertResultOperationCompatibility(string $resultType, OperationTypeEnum $operationType): void
    {
        $valid = match ($resultType) {
            'mutation' => ! in_array($operationType, [OperationTypeEnum::TransitionScope, OperationTypeEnum::AtomicTransfer, OperationTypeEnum::AdoptCurrent, OperationTypeEnum::AdoptHistorical, OperationTypeEnum::AdoptAlias], true),
            'transition' => $operationType === OperationTypeEnum::TransitionScope,
            'transfer' => $operationType === OperationTypeEnum::AtomicTransfer,
            'adoption' => in_array($operationType, [OperationTypeEnum::AdoptCurrent, OperationTypeEnum::AdoptHistorical, OperationTypeEnum::AdoptAlias], true),
            default => false,
        };
        if (! $valid) {
            throw new SlugPersistenceInvariantException('Operation and Result Snapshot types are incompatible.');
        }
    }

    /**
     * Requires the stored operation and its complete current participant set to match the request.
     *
     * @param list<OperationParticipant> $participants
     * @return list<OperationParticipant> The stored participants.
     */
    private function assertReservationMatches(OperationRecord $operation, array $participants, string $operationKey, OperationTypeEnum $operationType, string $requestFingerprint, string $resultType, int $resultSchemaVersion): array
    {
        if ($operation->operationKey !== $operationKey || $operation->operationType !== $operationType || $operation->requestFingerprint !== $requestFingerprint || $operation->resultType !== $resultType || $operation->resultSchemaVersion !== $resultSchemaVersion) {
            throw new SlugIdempotencyConflictException('Idempotency evidence does not match the requested operation.');
        }

        // Requiring each expected row by its full unique key first keeps a mismatch from reading an absent range.
        $rowId = null;
        foreach ($participants as $participant) {
            $rowId = $this->lockParticipant($operation->id, $participant);
            if ($rowId === null) {
                throw new SlugIdempotencyConflictException('Idempotency participants do not match the requested operation.');
            }
        }
        if ($rowId === null) {
            throw new SlugPersistenceInvariantException('Operation reservation metadata is invalid.');
        }

        $stored = $this->currentParticipants($operation->id, $rowId, $participants[count($participants) - 1]->role);
        $describe = static fn(OperationParticipant $participant): string => $participant->role . ':' . $participant->bindingId . ':' . $participant->idempotencyKey;
        $expected = array_map($describe, $participants);
        $actual = array_map($describe, $stored);
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new SlugIdempotencyConflictException('Idempotency participants do not match the requested operation.');
        }

        return $stored;
    }

    /** Requires complete committed evidence before an idempotent replay is returned. */
    private function assertCommittedReplayEvidence(OperationRecord $operation): void
    {
        if ($operation->status !== 'COMMITTED' || $operation->resultSnapshot === null || $operation->completedAt === null) {
            throw new SlugPersistenceInvariantException('Existing operation evidence is incomplete and cannot be replayed.');
        }
    }

    /** Inserts an in-progress operation and resolves a concurrent key race. */
    private function insertOperation(string $operationKey, OperationTypeEnum $operationType, string $requestFingerprint, string $resultType, int $resultSchemaVersion): int|PdoTransactionRollback
    {
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO maa_slug_operations '
                . '(operation_key, operation_type, request_fingerprint, result_type, result_schema_version, result_snapshot, status, created_at, completed_at) '
                . 'VALUES (:operation_key, :operation_type, :request_fingerprint, :result_type, :result_schema_version, NULL, :status, :created_at, NULL)',
            );
            if ($statement === false) {
                throw new SlugPersistenceInvariantException('Unable to prepare the operation reservation.');
            }
            $executed = $statement->execute([
                'operation_key' => $operationKey,
                'operation_type' => $operationType->value,
                'request_fingerprint' => $requestFingerprint,
                'result_type' => $resultType,
                'result_schema_version' => $resultSchemaVersion,
                'status' => 'IN_PROGRESS',
                'created_at' => $this->timestamp(),
            ]);
        } catch (PDOException $exception) {
            if (! PdoDuplicateClassifier::matches($exception, 'maa_slug_operations', 'uk_operation_key')) {
                throw $exception;
            }
            $existing = $this->findOperationByKey($operationKey, true);
            if ($existing === null) {
                throw new SlugPersistenceInvariantException('Operation key duplicate has no readable evidence.', 0, $exception);
            }
            return new PdoTransactionRollback($existing);
        }
        if (! $executed) {
            throw new SlugPersistenceInvariantException('Operation insert was not executed.');
        }

        return PdoInsertedRowIdentity::require(
            $this->pdo,
            'maa_slug_operations',
            ['operation_key' => $operationKey],
            'Operation insert did not return a valid id.',
        );
    }

    /** Requires the caller to own the transaction containing the operation. */
    private function assertCallerTransaction(): void
    {
        if (! $this->pdo->inTransaction()) {
            throw new SlugTransactionParticipationException(
                'Operation reservation and snapshot commit require a caller-owned transaction; an IN_PROGRESS operation cannot be committed independently.',
            );
        }
    }

    /** Persists one participant idempotency reservation for an operation. */
    private function insertParticipant(int $operationId, OperationParticipant $participant): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO maa_slug_operation_bindings (idempotency_key, operation_id, binding_id, participant_role) '
            . 'VALUES (:idempotency_key, :operation_id, :binding_id, :participant_role)',
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation participant reservation.');
        }
        $statement->execute([
            'idempotency_key' => $participant->idempotencyKey,
            'operation_id' => $operationId,
            'binding_id' => $participant->bindingId,
            'participant_role' => $participant->role,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function findParticipantRow(int $bindingId, string $idempotencyKey, bool $forUpdate): ?array
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare(
            'SELECT o.id, o.operation_key, o.operation_type, o.request_fingerprint, o.result_type, '
            . 'o.result_schema_version, o.result_snapshot, o.status, o.created_at, o.completed_at '
            . 'FROM maa_slug_operation_bindings p INNER JOIN maa_slug_operations o ON o.id = p.operation_id '
            . 'WHERE p.binding_id = :binding_id AND p.idempotency_key = :idempotency_key' . $suffix,
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation participant lookup.');
        }
        $statement->execute([
            'binding_id' => $bindingId,
            'idempotency_key' => $idempotencyKey,
        ]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return PdoRowHydrator::one($rawRow);
    }

    /**
     * Reports whether the Binding history after this transaction's snapshot contains the same request.
     *
     * A locking read of an absent participant key would lock an index gap that new Bindings in other
     * Scopes also insert into. The caller already holds the Binding row lock, so its current history
     * sequence identifies every hidden event. Each read locks one existing row by its full unique key.
     * A request that changed nothing has no event and is found when the participant is inserted.
     */
    private function hasHiddenExecution(int $bindingId, string $requestFingerprint): bool
    {
        $known = $this->historySequence($bindingId, false);
        for ($sequence = $this->historySequence($bindingId, true); $sequence > $known; $sequence--) {
            $statement = $this->pdo->prepare(
                'SELECT o.request_fingerprint FROM maa_slug_history h INNER JOIN maa_slug_operations o ON o.id = h.operation_id '
                . 'WHERE h.binding_id = :binding_id AND h.sequence_no = :sequence_no LOCK IN SHARE MODE',
            );
            if ($statement === false) {
                throw new SlugPersistenceInvariantException('Unable to prepare the Binding history lookup.');
            }
            $statement->execute(['binding_id' => $bindingId, 'sequence_no' => $sequence]);
            $fingerprint = $statement->fetchColumn();
            $statement->closeCursor();
            if ($fingerprint === $requestFingerprint) {
                return true;
            }
        }

        return false;
    }

    /** Returns the last history sequence of a Binding, or zero when this transaction's snapshot hides the row. */
    private function historySequence(int $bindingId, bool $current): int
    {
        $statement = $this->pdo->prepare('SELECT history_sequence FROM maa_slug_bindings WHERE id = :id' . ($current ? ' LOCK IN SHARE MODE' : ''));
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the Binding sequence read.');
        }
        $statement->execute(['id' => $bindingId]);
        $sequence = $statement->fetchColumn();
        $statement->closeCursor();

        return $sequence === false ? 0 : $this->nonNegativeInt($sequence, 'binding.history_sequence');
    }

    /** Loads an operation by id, optionally acquiring its row lock. */
    private function findOperationById(int $id, bool $forUpdate): ?OperationRecord
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare(
            'SELECT id, operation_key, operation_type, request_fingerprint, result_type, result_schema_version, '
            . 'result_snapshot, status, created_at, completed_at FROM maa_slug_operations WHERE id = :id' . $suffix,
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation lookup.');
        }
        $statement->execute(['id' => $id]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        $row = PdoRowHydrator::one($rawRow);

        return $row === null ? null : $this->operationFromRow($row);
    }

    /** Loads an operation by key, optionally acquiring its row lock. */
    private function findOperationByKey(string $operationKey, bool $forUpdate): ?OperationRecord
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare('SELECT id, operation_key, operation_type, request_fingerprint, result_type, result_schema_version, result_snapshot, status, created_at, completed_at FROM maa_slug_operations WHERE operation_key = :operation_key' . $suffix);
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation-key lookup.');
        }
        $statement->execute(['operation_key' => $operationKey]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        $row = PdoRowHydrator::one($rawRow);

        return $row === null ? null : $this->operationFromRow($row);
    }

    /** Locks the participant row and returns its id if it belongs to the operation in the expected role. */
    private function lockParticipant(int $operationId, OperationParticipant $participant): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT id, operation_id, participant_role FROM maa_slug_operation_bindings '
            . 'WHERE binding_id = :binding_id AND idempotency_key = :idempotency_key FOR UPDATE',
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation participant lock.');
        }
        $statement->execute(['binding_id' => $participant->bindingId, 'idempotency_key' => $participant->idempotencyKey]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        $row = PdoRowHydrator::one($rawRow);

        return $row !== null
            && PdoRowHydrator::nonNegativeInt($row, 'operation_id') === $operationId
            && PdoRowHydrator::string($row, 'participant_role') === $participant->role
            ? PdoRowHydrator::nonNegativeInt($row, 'id')
            : null;
    }

    /**
     * Reads every current participant of a locked operation, including rows hidden by an older Host snapshot.
     *
     * The caller holds the operation row lock, which blocks new participants through the foreign key. A
     * locking read of the operation's range also locks the gap up to the next operation. That gap receives
     * no inserts unless this operation is the newest one, because operation ids only grow. For the newest
     * operation, one of its own locked rows moves to the end of the role index for the duration of the read
     * and becomes the end of the range. The enclosing savepoint restores the row if any step fails.
     *
     * @return list<OperationParticipant>
     */
    private function currentParticipants(int $operationId, int $rowId, string $role): array
    {
        $next = $this->pdo->prepare('SELECT 1 FROM maa_slug_operation_bindings WHERE operation_id > :operation_id LIMIT 1');
        if ($next === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the next participant read.');
        }
        $next->execute(['operation_id' => $operationId]);
        $newest = $next->fetchColumn() === false;
        $next->closeCursor();
        if (! $newest) {
            return $this->participantsForOperation($operationId, ' LOCK IN SHARE MODE');
        }

        // DEL is the last ASCII character. The random suffix avoids the index entries of earlier replays.
        $boundary = str_repeat("\x7F", 8) . bin2hex(random_bytes(4));
        $this->moveParticipant($rowId, $role, $boundary);
        $others = $this->participantsForOperation($operationId, ' LOCK IN SHARE MODE', $boundary);
        $this->moveParticipant($rowId, $boundary, $role);
        $own = $this->findParticipantById($rowId);

        return [...$others, $own];
    }

    /** Changes the role index position of one locked participant row. */
    private function moveParticipant(int $rowId, string $from, string $to): void
    {
        $statement = $this->pdo->prepare('UPDATE maa_slug_operation_bindings SET participant_role = :to_role WHERE id = :id AND participant_role = :from_role');
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the participant range boundary.');
        }
        $statement->execute(['to_role' => $to, 'id' => $rowId, 'from_role' => $from]);
        if ($statement->rowCount() !== 1) {
            throw new SlugPersistenceInvariantException('The participant range boundary was not updated exactly once.');
        }
    }

    /** Reads one participant row that this transaction has locked. */
    private function findParticipantById(int $rowId): OperationParticipant
    {
        $statement = $this->pdo->prepare('SELECT binding_id, idempotency_key, participant_role FROM maa_slug_operation_bindings WHERE id = :id FOR UPDATE');
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation participant read.');
        }
        $statement->execute(['id' => $rowId]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        $row = PdoRowHydrator::one($rawRow);
        if ($row === null) {
            throw new SlugPersistenceInvariantException('Operation participant disappeared during replay.');
        }

        return $this->participantFromRow($row);
    }

    /** @param array<string, mixed> $row */
    private function participantFromRow(array $row): OperationParticipant
    {
        return new OperationParticipant(
            PdoRowHydrator::nonNegativeInt($row, 'binding_id'),
            PdoRowHydrator::string($row, 'idempotency_key'),
            PdoRowHydrator::string($row, 'participant_role'),
        );
    }

    /**
     * Reads the participants of an operation, optionally with locks and only below a role boundary.
     *
     * @return list<OperationParticipant>
     */
    private function participantsForOperation(int $operationId, string $lock = '', ?string $boundary = null): array
    {
        $statement = $this->pdo->prepare(
            'SELECT binding_id, idempotency_key, participant_role FROM maa_slug_operation_bindings FORCE INDEX (uk_operation_binding_role) '
            . 'WHERE operation_id = :operation_id' . ($boundary === null ? '' : ' AND participant_role < :boundary')
            . ' ORDER BY participant_role ASC' . $lock,
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the operation participant read.');
        }
        $statement->execute(['operation_id' => $operationId] + ($boundary === null ? [] : ['boundary' => $boundary]));
        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $statement->closeCursor();

        return array_map($this->participantFromRow(...), PdoRowHydrator::many($rawRows));
    }

    /** @param array<string, mixed> $row */
    private function operationFromRow(array $row): OperationRecord
    {
        try {
            $operationType = OperationTypeEnum::tryFrom(PdoRowHydrator::string($row, 'operation_type'));
            if ($operationType === null) {
                throw new SlugPersistenceInvariantException('Operation row contains an unknown operation type.');
            }
            $this->assertResultOperationCompatibility(PdoRowHydrator::string($row, 'result_type'), $operationType);

            return new OperationRecord(
                $this->nonNegativeInt($row['id'], 'operation.id'),
                PdoRowHydrator::string($row, 'operation_key'),
                $operationType,
                PdoRowHydrator::string($row, 'request_fingerprint'),
                PdoRowHydrator::string($row, 'result_type'),
                $this->nonNegativeInt($row['result_schema_version'], 'operation.result_schema_version'),
                PdoRowHydrator::nullableString($row, 'result_snapshot'),
                PdoRowHydrator::string($row, 'status'),
                $this->date(PdoRowHydrator::string($row, 'created_at'), 'operation.created_at'),
                PdoRowHydrator::nullableString($row, 'completed_at') === null ? null : $this->date(PdoRowHydrator::string($row, 'completed_at'), 'operation.completed_at'),
            );
        } catch (SlugPersistenceInvariantException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            throw new SlugPersistenceInvariantException('Operation row violates the persistence invariant.', 0, $throwable);
        }
    }

    /** Formats the injected clock value for DATETIME(6) persistence. */
    private function timestamp(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** Parses a UTC timestamp with microsecond precision from an operation row. */
    private function date(mixed $value, string $field): DateTimeImmutable
    {
        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}\z/', $value) !== 1) {
            throw new SlugPersistenceInvariantException(sprintf('%s must contain six fractional-second digits.', $field));
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, new DateTimeZone('UTC'));
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new SlugPersistenceInvariantException(sprintf('%s is not a valid UTC timestamp.', $field));
        }

        return $date;
    }

    /** Converts PDO integer representations while rejecting negatives and overflow. */
    private function nonNegativeInt(mixed $value, string $field): int
    {
        if (is_int($value)) {
            $integer = $value;
        } elseif (is_string($value) && preg_match('/\A\d+\z/', $value) === 1) {
            $integer = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($integer === false) {
                throw new SlugPersistenceInvariantException(sprintf('%s exceeds PHP integer range.', $field));
            }
        } else {
            throw new SlugPersistenceInvariantException(sprintf('%s must be a non-negative integer.', $field));
        }
        if ($integer < 0) {
            throw new SlugPersistenceInvariantException(sprintf('%s must be non-negative.', $field));
        }

        return $integer;
    }
}
