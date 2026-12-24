<?php

declare(strict_types=1);

namespace Maatify\Slug\Lifecycle\Repository\Pdo\Scope;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Maatify\Slug\Lifecycle\DTO\BindingDTO;
use Maatify\Slug\Lifecycle\DTO\BindingIdentityDTO;
use Maatify\Slug\Lifecycle\DTO\BindingStateDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeDTO;
use Maatify\Slug\Lifecycle\DTO\ScopeProfileRequestDTO;
use Maatify\Slug\Lifecycle\DTO\RegistryClaimDTO;
use Maatify\Slug\Lifecycle\Enum\BindingStatusEnum;
use Maatify\Slug\Lifecycle\Enum\RegistryRoleEnum;
use Maatify\Slug\Lifecycle\Exception\SlugPersistenceInvariantException;
use Maatify\Slug\Lifecycle\Exception\SlugScopeProfileMismatchException;
use Maatify\Slug\Lifecycle\ValueObject\EntityReference;
use Maatify\Slug\Canonicalization\ValueObject\Slug;
use Maatify\Slug\Canonicalization\ValueObject\SlugProfileKey;
use Maatify\Slug\Lifecycle\Repository\Pdo\Registry\PdoRegistryLockProjection;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoCapabilityGuard;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoDuplicateClassifier;
use Maatify\Slug\Lifecycle\Repository\Pdo\Support\PdoRowHydrator;
use Maatify\Slug\Lifecycle\Repository\Pdo\Transaction\PdoTransactionCoordinator;
use Maatify\Slug\Lifecycle\Repository\Registry\RegistryResolutionReaderInterface;
use Maatify\Slug\Lifecycle\Repository\Scope\ScopePersistenceInterface;
use Maatify\Slug\Canonicalization\Service\SlugProfileRegistryInterface;
use Maatify\Slug\Lifecycle\ValueObject\SlugScope;
use Throwable;

/** PDO scope persistence adapter for scope and binding read models. */
final readonly class PdoScopeRepository implements ScopePersistenceInterface, RegistryResolutionReaderInterface
{
    private PdoCapabilityGuard $capabilities;

    private PdoTransactionCoordinator $transactions;

    private PdoRegistryLockProjection $lockProjection;

    /** Injects PDO and the profile, clock, capability, and transaction boundaries. */
    public function __construct(
        private PDO $pdo,
        private SlugProfileRegistryInterface $profiles,
        private ClockInterface $clock,
        ?PdoCapabilityGuard $capabilities = null,
        ?PdoTransactionCoordinator $transactions = null,
    ) {
        $this->capabilities = $capabilities ?? new PdoCapabilityGuard($pdo);
        $this->transactions = $transactions ?? new PdoTransactionCoordinator($pdo);
        $this->lockProjection = new PdoRegistryLockProjection($pdo);
    }

    /** Ensures and returns a scope/profile association. */
    public function ensureScope(ScopeProfileRequestDTO $request): ScopeDTO
    {
        $this->profiles->get($request->expectedProfileKey);
        $this->capabilities->assertMutationSupported();

        return $this->transactions->run(fn(): ScopeDTO => $this->ensureScopeInsideTransaction($request));
    }

    /** Ensures an empty binding placeholder and returns its public snapshot. */
    public function ensureBindingPlaceholder(ScopeProfileRequestDTO $request, EntityReference $entity): BindingDTO
    {
        $this->profiles->get($request->expectedProfileKey);
        $this->capabilities->assertMutationSupported();

        return $this->transactions->run(function () use ($request, $entity): BindingDTO {
            $scope = $this->ensureScopeInsideTransaction($request);
            $row = $this->findBindingRow($scope->id, $entity, true);

            if ($row === null) {
                $now = $this->timestamp();
                try {
                    $statement = $this->pdo->prepare(
                        'INSERT INTO maa_slug_bindings '
                        . '(scope_id, entity_type, entity_key, current_registry_id, status, revision, history_sequence, created_at, updated_at) '
                        . 'VALUES (:scope_id, :entity_type, :entity_key, NULL, :status, :revision, :history_sequence, :created_at, :updated_at)',
                    );
                    if ($statement === false) {
                        throw new SlugPersistenceInvariantException('Unable to prepare the Binding placeholder insert.');
                    }
                    $statement->execute([
                        'scope_id' => $scope->id,
                        'entity_type' => $entity->entityType,
                        'entity_key' => $entity->entityKey,
                        'status' => BindingStatusEnum::Released->value,
                        'revision' => 0,
                        'history_sequence' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } catch (PDOException $exception) {
                    if (! PdoDuplicateClassifier::matches($exception, 'maa_slug_bindings', 'uk_binding_identity')) {
                        throw $exception;
                    }
                }

                $row = $this->findBindingRow($scope->id, $entity, true);
            }

            if ($row === null) {
                throw new SlugPersistenceInvariantException('Binding placeholder disappeared during bootstrap.');
            }

            return $this->hydrateBinding($row, $request->expectedProfileKey, true);
        });
    }

    /** Finds a binding by scope/profile and entity identity, optionally under lock. */
    public function findBinding(ScopeProfileRequestDTO $request, EntityReference $entity, bool $forUpdate = false): ?BindingDTO
    {
        $this->profiles->get($request->expectedProfileKey);
        if (! $forUpdate) {
            $rows = $this->observe($request, $entity);
            if ($rows === [] || $rows[0]['id'] === null) {
                return null;
            }

            return $this->hydrateBinding($rows[0], $request->expectedProfileKey, false, $this->observedClaimRows($rows));
        }

        $scope = $this->findScopeRow($request, $forUpdate);
        if ($scope === null) {
            return null;
        }

        $row = $this->findBindingRow(PdoRowHydrator::nonNegativeInt($scope, 'id'), $entity, $forUpdate);
        return $row === null ? null : $this->hydrateBinding($row, $request->expectedProfileKey, $forUpdate);
    }

    /** @return array{claim: RegistryClaimDTO, owner: BindingDTO}|null */
    public function findResolution(ScopeProfileRequestDTO $request, Slug $slug): ?array
    {
        $rows = $this->observe($request, $slug);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];
        $this->scopeRecordFromRow([
            'id' => $row['observed_scope_id'],
            'namespace' => $row['namespace'],
            'locale_key' => $row['locale_key'],
            'context_key' => $row['context_key'],
            'profile_key' => $row['profile_key'],
            'created_at' => $row['scope_created_at'],
            'updated_at' => $row['scope_updated_at'],
        ]);
        if ($row['matched_claim_id'] === null) {
            return null;
        }

        $claimRows = $this->observedClaimRows($rows);
        $matchId = PdoRowHydrator::nonNegativeInt($row, 'matched_claim_id');
        foreach ($claimRows as $claimRow) {
            if (PdoRowHydrator::nonNegativeInt($claimRow, 'id') === $matchId) {
                $claim = $this->claimFromRow($claimRow);
                $owner = $this->hydrateBinding($row, $request->expectedProfileKey, false, $claimRows);

                return ['claim' => $claim, 'owner' => $owner];
            }
        }

        throw new SlugPersistenceInvariantException('Resolution claim owner Binding cannot be read.');
    }

    /**
     * Reads the Scope, optional Binding and all its claims in one statement.
     * The caller keeps ownership of transactions and isolation.
     *
     * @return list<array<string, mixed>>
     */
    private function observe(ScopeProfileRequestDTO $request, EntityReference|Slug $subject): array
    {
        $parameters = [
            'namespace' => $request->scope->namespace,
            'locale_key' => $request->scope->localeKey ?? '',
            'context_key' => $request->scope->contextKey ?? '',
        ];
        if ($subject instanceof Slug) {
            $matchedId = 'm.id';
            $bindingJoin = 'LEFT JOIN (maa_slug_registry m INNER JOIN maa_slug_bindings b ON b.id = m.binding_id) '
                . 'ON m.scope_id = s.id AND m.slug = :slug ';
            $parameters['slug'] = $subject->value;
        } else {
            $matchedId = 'NULL';
            $bindingJoin = 'LEFT JOIN maa_slug_bindings b ON b.scope_id = s.id AND b.entity_type = :entity_type AND b.entity_key = :entity_key ';
            $parameters['entity_type'] = $subject->entityType;
            $parameters['entity_key'] = $subject->entityKey;
        }

        $statement = $this->pdo->prepare(
            'SELECT s.id AS observed_scope_id, s.namespace, s.locale_key, s.context_key, s.profile_key, '
            . 's.created_at AS scope_created_at, s.updated_at AS scope_updated_at, '
            . 'b.id, b.scope_id, b.entity_type, b.entity_key, b.current_registry_id, b.status, '
            . 'b.revision, b.history_sequence, b.created_at, b.updated_at, ' . $matchedId . ' AS matched_claim_id, '
            . 'r.id AS claim_id, r.scope_id AS claim_scope_id, r.binding_id AS claim_binding_id, r.slug, r.claim_role, r.claimed_at, '
            . 'r.updated_at AS claim_updated_at, rs.namespace AS claim_namespace, rs.locale_key AS claim_locale_key, '
            . 'rs.context_key AS claim_context_key, rs.profile_key AS claim_profile_key '
            . 'FROM maa_slug_scopes s ' . $bindingJoin
            . 'LEFT JOIN (maa_slug_registry r INNER JOIN maa_slug_scopes rs ON rs.id = r.scope_id) ON r.binding_id = b.id '
            . 'WHERE s.namespace = :namespace AND s.locale_key = :locale_key AND s.context_key = :context_key '
            . 'ORDER BY r.scope_id ASC, r.slug ASC, r.id ASC',
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the Scope and Binding observation.');
        }
        $statement->execute($parameters);
        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $statement->fetchAll(PDO::FETCH_ASSOC);
        $rows = PdoRowHydrator::many($rawRows);
        if ($rows !== [] && PdoRowHydrator::string($rows[0], 'profile_key') !== $request->expectedProfileKey->value) {
            throw new SlugScopeProfileMismatchException('The existing Scope uses a different slug profile.');
        }

        return $rows;
    }

    /**
     * Extracts the claims of the observed owner for the shared invariant checks.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function observedClaimRows(array $rows): array
    {
        $claims = [];
        foreach ($rows as $row) {
            if ($row['claim_id'] === null) {
                continue;
            }
            $claims[] = [
                'id' => $row['claim_id'],
                'scope_id' => $row['claim_scope_id'],
                'binding_id' => $row['claim_binding_id'],
                'slug' => $row['slug'],
                'claim_role' => $row['claim_role'],
                'claimed_at' => $row['claimed_at'],
                'updated_at' => $row['claim_updated_at'],
                'namespace' => $row['claim_namespace'],
                'locale_key' => $row['claim_locale_key'],
                'context_key' => $row['claim_context_key'],
                'profile_key' => $row['claim_profile_key'],
                'entity_type' => $row['entity_type'],
                'entity_key' => $row['entity_key'],
            ];
        }

        return $claims;
    }

    /** Finds a binding by identifier, optionally under lock. */
    public function findBindingById(int $bindingId, bool $forUpdate = false): ?BindingDTO
    {
        if ($bindingId < 0) {
            throw new SlugPersistenceInvariantException('Binding id cannot be negative.');
        }

        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare(
            'SELECT b.id, b.scope_id, b.entity_type, b.entity_key, b.current_registry_id, b.status, '
            . 'b.revision, b.history_sequence, b.created_at, b.updated_at, '
            . 's.namespace, s.locale_key, s.context_key, s.profile_key '
            . 'FROM maa_slug_bindings b INNER JOIN maa_slug_scopes s ON s.id = b.scope_id '
            . 'WHERE b.id = :binding_id' . $suffix,
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the Binding lookup.');
        }
        $statement->execute(['binding_id' => $bindingId]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
        $row = PdoRowHydrator::one($rawRow);

        return $row === null ? null : $this->hydrateBinding($row, null, $forUpdate);
    }

    /** @return array<string, mixed> */
    private function ensureScopeRow(ScopeProfileRequestDTO $request): array
    {
        $scope = $request->scope;
        $namespace = $scope->namespace;
        $localeKey = $scope->localeKey ?? '';
        $contextKey = $scope->contextKey ?? '';
        $row = $this->findScopeRowByValues($namespace, $localeKey, $contextKey, true);

        if ($row === null) {
            $now = $this->timestamp();
            try {
                $statement = $this->pdo->prepare(
                    'INSERT INTO maa_slug_scopes '
                    . '(namespace, locale_key, context_key, profile_key, created_at, updated_at) '
                    . 'VALUES (:namespace, :locale_key, :context_key, :profile_key, :created_at, :updated_at)',
                );
                if ($statement === false) {
                    throw new SlugPersistenceInvariantException('Unable to prepare the Scope insert.');
                }
                $statement->execute([
                    'namespace' => $namespace,
                    'locale_key' => $localeKey,
                    'context_key' => $contextKey,
                    'profile_key' => $request->expectedProfileKey->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } catch (PDOException $exception) {
                if (! PdoDuplicateClassifier::matches($exception, 'maa_slug_scopes', 'uk_scope_identity')) {
                    throw $exception;
                }
            }

            $row = $this->findScopeRowByValues($namespace, $localeKey, $contextKey, true);
        }

        if ($row === null) {
            throw new SlugPersistenceInvariantException('Scope disappeared during bootstrap.');
        }

        if (PdoRowHydrator::string($row, 'profile_key') !== $request->expectedProfileKey->value) {
            throw new SlugScopeProfileMismatchException('The existing Scope uses a different slug profile.');
        }

        return $row;
    }

    /** Ensures a scope exists inside the caller transaction and returns its identity. */
    private function ensureScopeInsideTransaction(ScopeProfileRequestDTO $request): ScopeDTO
    {
        return $this->scopeFromRow($this->ensureScopeRow($request));
    }

    /** @return array<string, mixed>|null */
    private function findScopeRow(ScopeProfileRequestDTO $request, bool $forUpdate): ?array
    {
        $row = $this->findScopeRowByValues(
            $request->scope->namespace,
            $request->scope->localeKey ?? '',
            $request->scope->contextKey ?? '',
            $forUpdate,
        );
        if ($row !== null && PdoRowHydrator::string($row, 'profile_key') !== $request->expectedProfileKey->value) {
            throw new SlugScopeProfileMismatchException('The existing Scope uses a different slug profile.');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    private function findScopeRowByValues(string $namespace, string $localeKey, string $contextKey, bool $forUpdate): ?array
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare(
            'SELECT id, namespace, locale_key, context_key, profile_key, created_at, updated_at '
            . 'FROM maa_slug_scopes '
            . 'WHERE namespace = :namespace AND locale_key = :locale_key AND context_key = :context_key' . $suffix,
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the Scope lookup.');
        }
        $statement->execute([
            'namespace' => $namespace,
            'locale_key' => $localeKey,
            'context_key' => $contextKey,
        ]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        return PdoRowHydrator::one($rawRow);
    }

    /** @return array<string, mixed>|null */
    private function findBindingRow(int $scopeId, EntityReference $entity, bool $forUpdate): ?array
    {
        $suffix = $forUpdate ? ' FOR UPDATE' : '';
        $statement = $this->pdo->prepare(
            'SELECT b.id, b.scope_id, b.entity_type, b.entity_key, b.current_registry_id, b.status, '
            . 'b.revision, b.history_sequence, b.created_at, b.updated_at, '
            . 's.namespace, s.locale_key, s.context_key, s.profile_key '
            . 'FROM maa_slug_bindings b INNER JOIN maa_slug_scopes s ON s.id = b.scope_id '
            . 'WHERE b.scope_id = :scope_id AND b.entity_type = :entity_type AND b.entity_key = :entity_key' . $suffix,
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the Binding lookup.');
        }
        $statement->execute([
            'scope_id' => $scopeId,
            'entity_type' => $entity->entityType,
            'entity_key' => $entity->entityKey,
        ]);
        /** @var array<string, mixed>|false $rawRow */
        $rawRow = $statement->fetch(PDO::FETCH_ASSOC);
        return PdoRowHydrator::one($rawRow);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>>|null $observedClaims
     */
    private function hydrateBinding(array $row, ?SlugProfileKey $expectedProfileKey, bool $forUpdate, ?array $observedClaims = null): BindingDTO
    {
        try {
            $profileKey = new SlugProfileKey(PdoRowHydrator::string($row, 'profile_key'));
            if ($expectedProfileKey !== null && $profileKey->value !== $expectedProfileKey->value) {
                throw new SlugScopeProfileMismatchException('The existing Scope uses a different slug profile.');
            }
            $profile = $this->profiles->get($profileKey);
            $scope = new SlugScope(
                PdoRowHydrator::string($row, 'namespace'),
                PdoRowHydrator::string($row, 'locale_key') === '' ? null : PdoRowHydrator::string($row, 'locale_key'),
                PdoRowHydrator::string($row, 'context_key') === '' ? null : PdoRowHydrator::string($row, 'context_key'),
            );
            $entity = new EntityReference(PdoRowHydrator::string($row, 'entity_type'), PdoRowHydrator::string($row, 'entity_key'));
            $identity = new BindingIdentityDTO(new ScopeProfileRequestDTO($scope, $profileKey), $entity);
            $status = BindingStatusEnum::tryFrom(PdoRowHydrator::string($row, 'status'));
            if ($status === null) {
                throw new SlugPersistenceInvariantException('Binding contains an unknown status.');
            }
            $revision = $this->nonNegativeInt($row['revision'], 'binding.revision');
            $historySequence = $this->nonNegativeInt($row['history_sequence'], 'binding.history_sequence');
            $currentRegistryId = $row['current_registry_id'] === null ? null : $this->nonNegativeInt($row['current_registry_id'], 'binding.current_registry_id');
            $bindingId = $this->nonNegativeInt($row['id'], 'binding.id');
            $scopeId = $this->nonNegativeInt($row['scope_id'], 'binding.scope_id');
            $claims = $this->hydrateRegistryClaims(
                $observedClaims ?? $this->registryClaimRows($scopeId, $bindingId, $forUpdate),
                $bindingId,
                $scopeId,
                $entity->entityType,
                $entity->entityKey,
            );

            if ($status === BindingStatusEnum::Released) {
                if ($currentRegistryId !== null || $claims !== []) {
                    throw new SlugPersistenceInvariantException('Released Binding has live ownership or a current pointer.');
                }
                $currentClaim = null;
                $currentSlug = null;
            } else {
                $currentClaims = array_values(array_filter(
                    $claims,
                    static fn(RegistryClaimDTO $claim): bool => $claim->role === RegistryRoleEnum::CurrentCanonical,
                ));
                if ($currentRegistryId === null || count($currentClaims) !== 1) {
                    throw new SlugPersistenceInvariantException('Active or inactive Binding has an invalid current pointer.');
                }
                $currentClaim = $currentClaims[0];
                if ($currentClaim->id !== $currentRegistryId || $currentClaim->role !== RegistryRoleEnum::CurrentCanonical) {
                    throw new SlugPersistenceInvariantException('Binding current pointer does not reference its current claim.');
                }
                $currentSlug = $currentClaim->slug;
            }

            return new BindingDTO(
                $bindingId,
                $identity,
                new BindingStateDTO($status, $currentSlug, $revision, $historySequence),
                $currentClaim,
                $this->date(PdoRowHydrator::string($row, 'created_at'), 'binding.created_at'),
                $this->date(PdoRowHydrator::string($row, 'updated_at'), 'binding.updated_at'),
            );
        } catch (SlugScopeProfileMismatchException $exception) {
            throw $exception;
        } catch (SlugPersistenceInvariantException $exception) {
            throw $exception;
        } catch (PDOException $exception) {
            // The claim read can fail with a deadlock or lock wait timeout, which is not invalid row data.
            throw $exception;
        } catch (Throwable $throwable) {
            throw new SlugPersistenceInvariantException('Binding row violates the persistence invariant.', 0, $throwable);
        }
    }

    /** @return list<array<string, mixed>> */
    private function registryClaimRows(int $scopeId, int $bindingId, bool $forUpdate): array
    {
        if ($forUpdate) {
            return $this->lockProjection->readCurrentClaims($this->lockProjection->lockBinding($scopeId, $bindingId));
        }
        $statement = $this->pdo->prepare(
            'SELECT r.id, r.binding_id, r.scope_id, r.slug, r.claim_role, r.claimed_at, r.updated_at, '
            . 's.namespace, s.locale_key, s.context_key, s.profile_key, '
            . 'b.entity_type, b.entity_key '
            . 'FROM maa_slug_registry r '
            . 'INNER JOIN maa_slug_scopes s ON s.id = r.scope_id '
            . 'INNER JOIN maa_slug_bindings b ON b.id = r.binding_id '
            . 'WHERE r.binding_id = :binding_id ORDER BY r.scope_id ASC, r.slug ASC, r.id ASC',
        );
        if ($statement === false) {
            throw new SlugPersistenceInvariantException('Unable to prepare the current claim lookup.');
        }
        $statement->execute([
            'binding_id' => $bindingId,
        ]);
        /** @var list<array<string, mixed>> $rawRows */
        $rawRows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return PdoRowHydrator::many($rawRows);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<RegistryClaimDTO>
     */
    private function hydrateRegistryClaims(array $rows, int $bindingId, int $scopeId, string $entityType, string $entityKey): array
    {
        $claims = [];
        foreach ($rows as $row) {
            if ($this->nonNegativeInt($row['binding_id'], 'registry.binding_id') !== $bindingId
                || $this->nonNegativeInt($row['scope_id'], 'registry.scope_id') !== $scopeId
                || PdoRowHydrator::string($row, 'entity_type') !== $entityType
                || PdoRowHydrator::string($row, 'entity_key') !== $entityKey) {
                throw new SlugPersistenceInvariantException('Registry claim does not match its Binding identity.');
            }
            $claims[] = $this->claimFromRow($row);
        }

        return $claims;
    }

    /** @param array<string, mixed> $row */
    private function claimFromRow(array $row): RegistryClaimDTO
    {
        $profileKey = new SlugProfileKey(PdoRowHydrator::string($row, 'profile_key'));
        $profile = $this->profiles->get($profileKey);
        $scope = new SlugScope(
            PdoRowHydrator::string($row, 'namespace'),
            PdoRowHydrator::string($row, 'locale_key') === '' ? null : PdoRowHydrator::string($row, 'locale_key'),
            PdoRowHydrator::string($row, 'context_key') === '' ? null : PdoRowHydrator::string($row, 'context_key'),
        );
        $entity = new EntityReference(PdoRowHydrator::string($row, 'entity_type'), PdoRowHydrator::string($row, 'entity_key'));
        $role = RegistryRoleEnum::tryFrom(PdoRowHydrator::string($row, 'claim_role'));
        if ($role === null) {
            throw new SlugPersistenceInvariantException('Registry contains an unknown claim role.');
        }
        return new RegistryClaimDTO(
            $this->nonNegativeInt($row['id'], 'registry.id'),
            new BindingIdentityDTO(new ScopeProfileRequestDTO($scope, $profileKey), $entity),
            Slug::fromProfile($profile, PdoRowHydrator::string($row, 'slug')),
            $role,
            $this->date(PdoRowHydrator::string($row, 'claimed_at'), 'registry.claimed_at'),
            $this->date(PdoRowHydrator::string($row, 'updated_at'), 'registry.updated_at'),
        );
    }

    /** @param array<string, mixed> $row */
    private function scopeFromRow(array $row): ScopeDTO
    {
        try {
            return $this->scopeRecordFromRow($row);
        } catch (Throwable $throwable) {
            throw new SlugPersistenceInvariantException('Scope row violates the persistence invariant.', 0, $throwable);
        }
    }

    /** @param array<string, mixed> $row */
    private function scopeRecordFromRow(array $row): ScopeDTO
    {
        return new ScopeDTO(
            $this->nonNegativeInt($row['id'], 'scope.id'),
            new SlugScope(
                PdoRowHydrator::string($row, 'namespace'),
                PdoRowHydrator::string($row, 'locale_key') === '' ? null : PdoRowHydrator::string($row, 'locale_key'),
                PdoRowHydrator::string($row, 'context_key') === '' ? null : PdoRowHydrator::string($row, 'context_key'),
            ),
            new SlugProfileKey(PdoRowHydrator::string($row, 'profile_key')),
            $this->date(PdoRowHydrator::string($row, 'created_at'), 'scope.created_at'),
            $this->date(PdoRowHydrator::string($row, 'updated_at'), 'scope.updated_at'),
        );
    }

    /** Formats the injected clock value for scope persistence. */
    private function timestamp(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    /** Parses a UTC timestamp with microsecond precision from a scope row. */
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
