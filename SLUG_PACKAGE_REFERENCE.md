# Maatify Slug — Package Reference

> **Canonical root Package Reference** for `maatify/php-slug`.
>
> **Release target:** `1.0.0-rc.3` (Pre-Stable Release Candidate). For RC.2, see its [versioned Package Reference](https://github.com/Maatify-ltd/php-slug/blob/v1.0.0-rc.2/SLUG_PACKAGE_REFERENCE.md).

## 1. Package Identity and Status

| Field | Current value |
|---|---|
| Composer package name | `maatify/php-slug` |
| Repository | [Maatify-ltd/php-slug](https://github.com/Maatify-ltd/php-slug) |
| Namespace | `Maatify\Slug\` |
| Artifact | Standalone reusable PHP/Composer library |
| Host model | Host-agnostic |
| Release lifecycle | Release Candidate / Pre-Stable |
| Exact release target | `1.0.0-rc.3` |
| Exact first RC identifier | `v1.0.0-rc.1` |
| Published RC at qualification | `1.0.0-rc.2` via Packagist |
| Published Stable line | None |
| RC.3 publication state at qualification | Unpublished |
| Publication truth source | Packagist |

The durable references associated with this document are:

- [`docs/guides/USAGE_GUIDE.md`](docs/guides/USAGE_GUIDE.md) — consumer usage and integration guidance.
- [`examples/`](examples/) — runnable consumer examples.

## 2. Purpose and Ownership Boundaries

The current Runtime is an **Authoritative Slug Lifecycle Engine**, not only a text-generation helper. The package owns generation, canonicalization, scoped ownership, allocation, lifecycle, aliases, history, resolution, adoption, and package-owned persistence, with defined concurrency, transaction, result, and exception contracts.

The package owns:

- slug generation, canonicalization, and lookup semantics;
- versioned profiles and the reserved-slug policy supplied by the Host;
- `SlugScope` and `EntityReference` as stable domain identity;
- current ownership, historical canonical ownership, and active or retired aliases;
- exact claiming, bounded generated allocation, and advisory availability;
- lifecycle transitions, release, purge, scope transition, and atomic transfer;
- immutable normal-lifecycle history, adoption, and management queries; and
- package-owned persistence when the persisted path is used.

The Host owns:

- connection setup, bootstrap, `PDO` configuration, and Host entity existence and lifecycle;
- `EntityReference` identity and validation of entity existence;
- reserved-slug vocabulary and patterns;
- routing, full path and URL construction, and percent encoding or decoding;
- HTTP controllers, middleware, status policy, and redirects;
- SEO records, canonical tags, hreflang, and any Slug-to-SEO integration; and
- authentication, authorization, Admin UI, and application bootstrap.

The package has no Host foreign keys, Host table joins, or Host repository dependencies, and does not depend on a framework, ORM, or `maatify/php-seo`.

## 3. Supported State and Installation

Once RC.3 is published through Packagist, install the exact Slug version with:

```bash
composer require maatify/php-slug:1.0.0-rc.3@RC
```

The explicit `@RC` allowance applies to Slug. Keep `minimum-stability` set to `stable` so Composer resolves the compatible Stable Persistence dependency declared by Slug. The examples below describe RC.3. For RC.2, see its [tagged Composer manifest](https://github.com/Maatify-ltd/php-slug/blob/v1.0.0-rc.2/composer.json).

The Runtime provides implemented examples. The current stateless construction path is:

```php
$profiles = SlugProfileRegistryFactory::createBuiltIn();
$profiles->register($customProfile); // optional before creating services
$text = SlugTextServiceFactory::create($profiles);
```

The persisted construction path is:

```php
$engine = SlugEngineFactory::create(
    $pdo,
    $profiles,
    $reservedPolicy,
    $clock,
);
```

These are supported Runtime paths. No Factory creates a hidden connection, reads `.env`, or acts as a Service Locator.

### 3.1 Source Topology

**Source Topology: Multi Capability**

Capabilities:

- Canonicalization
- Lifecycle

Dependency:

`Lifecycle → Canonicalization`

One public type crosses the other way: Canonicalization results use `InputFormCanonicalityEnum`, which is published in the Lifecycle namespace.

Package-wide responsibilities:

- Exception
- Factory
- Facade

Consumer and Management use cases remain inside `Lifecycle`; Persistence is not a separate Capability or architecture root.

## 4. Runtime and Platform Contract

The following requirements are implemented in the repository:

| Requirement | Value |
|---|---|
| PHP (Composer) | `^8.4` |
| PHP (CI matrix) | PHP 8.4, 8.5, and 8.6 |
| Extensions | `ext-filter`, `ext-intl`, `ext-mbstring`, `ext-pdo`, `ext-pdo_mysql` |
| Runtime compatibility | `ext-intl` capability and observable-behavior probes; no exact ICU or Unicode-data version pin |
| Database adapter | PDO MySQL with MySQL-compatible semantics |
| MySQL | Server `8.0.36` as the CI reproducibility target |
| MariaDB | Server `12.3.2` for focused PDO and snapshot verification, with the session requirement in [§9](#9-persistence-transactions-and-concurrency) |
| Runtime packages | `maatify/exceptions ^1.0`, `maatify/shared-common ^1.0`, `maatify/php-persistence ^1.0` |
| Evidence tools | `phpstan/phpstan ^2.4.1`, `phpunit/phpunit ^11.5`, `friendsofphp/php-cs-fixer ^3.94` in `require-dev` |

Newer PHP 8 minors admitted by Composer require minor-specific compatibility evidence before they can be listed as supported.

The implementation uses `ext-intl` for NFC and ICU lowercasing or transliteration and uses `ext-mbstring` for code-point length and truncation. Built-in runtime admission verifies the required normalization and transliteration behavior and fails closed with `SlugRuntimeCompatibilityException` when a capability is unavailable or incompatible. ICU and Unicode versions are diagnostics only, not consumer support boundaries.

## 5. Identity and Text

### 5.1 `Slug` and `Profile`

`Slug` is a decoded canonical URL path-segment token, not a full path, URL, or percent-encoded text. It has no public constructor; the only construction path is:

```php
Slug::fromProfile(SlugProfileInterface $profile, string $canonicalValue): Slug
```

This invokes `assertCanonicalSlug()` without conversion. There are no `fromRaw`, `fromTrusted`, or hydration bypass paths.

The built-in keys are only `unicode-v1` and `ascii-v1`. A profile key version fixes the algorithm and public semantic contract; it does not represent an ICU version. Custom profiles use a versioned key matching:

```text
^(?=.{1,63}$)[a-z][a-z0-9-]*-v[1-9][0-9]*$
```

A built-in key cannot be replaced and duplicate registration is rejected with `SlugProfileAlreadyRegisteredException`.

### 5.2 The Three Operations

| Operation | Meaning | Core rule |
|---|---|---|
| `generateFromSource` | Human source text | Allows the lossy transformations declared by the Profile |
| `canonicalizeClaim` | Exact candidate | Applies only NFC, lowercase, and declared equivalences; no source cleanup |
| `canonicalizeLookup` | Decoded URL segment | Uses the narrowest canonicalization; no generation-only transformations |

Each canonicalization operation is idempotent within its scope. `hello!!!` is rejected during lookup and is not converted to `hello`.

### 5.3 Profiles, Safety, and Length

`unicode-v1` uses NFC → ICU `Any-Lower` → NFC, preserves Arabic, and permits canonical code points from `L/M/Nd` plus the ASCII hyphen. `ascii-v1` uses NFC followed by ICU `Any-Latin; Latin-ASCII` and ASCII lowercase. The final NFC token determines length and generated truncation. Lowercasing can decompose an NFC input, so NFC is restored before grammar and length checks in generation, claims, and lookup. Locked examples are `آيفون ١٧ برو` → `آيفون-١٧-برو` and `Über Café` → `uber-cafe`.

The original runtime portability remediation preserved the built-in algorithms (`DEC-001`). The NFC-closure correctness repair is explicitly recorded in `DEC-008`. Incompatible profile semantic changes must not be introduced silently under the same key.

Before any lossy transformation, invalid UTF-8, NUL, `Cc`, `Cs`, `Cf`, `/`, `\\`, and an empty result are rejected. Mixed scripts are allowed in `unicode-v1` when the remaining rules are satisfied.

The maximum is 160 Unicode code points after canonicalization. An exact claim or lookup exceeding the limit is rejected. Generated allocation uses the base and then only `-2` through `-1000`; it accounts for the suffix before code-point truncation, removes a trailing hyphen, and raises `SlugAllocationExhaustedException` when exhausted.

Custom profiles own their canonical grammar. Generated allocation preserves a valid custom base without imposing built-in punctuation rules. It prepares bounded suffixes before taking mutation locks and skips suffixes rejected by `assertCanonicalSlug()` with `InvalidArgumentException` or `SlugValidationException`. Other exceptions propagate. A profile that permits no numeric suffix can still allocate its free base; an occupied or reserved base with no accepted alternative exhausts normally. The [custom-profile example](examples/custom-profile.php) demonstrates input safety, generation truncation, and exact-claim/lookup length checks without depending on internal helpers.

Persisted claim identity follows Registry collation equality, including when a custom profile permits byte-distinct representations that compare equal in the database. Lifecycle operations identify an existing claim by its locked Registry ID and retain its stored slug bytes in results, history, and replay; they do not trim or rewrite the profile's representation. Same-Binding role rules and no-op behavior apply to that identity, while a database-equivalent transfer replacement cannot reuse the claim being moved. Request fingerprints retain their existing input semantics; matching an existing claim does not rewrite fingerprint inputs.

`namespace` matches `^[a-z][a-z0-9-]{0,62}$`. The package does not interpret `localeKey`, `contextKey`, `entityType`, or `entityKey`, and compares them exactly, without trimming, normalization, or case folding. Each value must be non-empty valid UTF-8 without `/`, `\`, or control and format characters, and must not start or end with ASCII whitespace or a no-break space. `entityType` allows up to 63 Unicode code points and the others allow up to 191. A value outside these rules raises `SlugInvalidArgumentException`. A PHP class name such as `App\Models\Post` is therefore not a valid `entityType`; use a short stable name such as `post`. The same rules, with a limit of 191, apply to `actorKey`, `correlationKey`, and `idempotencyKey` in `AuditContextDTO`. `reason` allows up to 500 code points, including slashes and boundary spaces. A `null` locale or context is the exact empty dimension only; it is not a wildcard or fallback. `profileKey` is immutable Scope configuration and is not a uniqueness dimension.

## 6. Public API Inventory

All public types are under `Maatify\Slug\`. Every interface ends with `Interface`, every enum with `Enum`, every DTO, Command, and Criteria is `final readonly`, and every DTO implements `JsonSerializable`. Repositories, SQL builders, and lock coordinators are not Public API.

### 6.1 Interfaces and Operations

```text
SlugTextServiceInterface
  generateFromSource(SlugProfileKey, string): GeneratedSlugDTO
  canonicalizeClaim(SlugProfileKey, string): CanonicalSlugDTO
  canonicalizeLookup(SlugProfileKey, string): LookupCanonicalizationDTO

SlugProfileInterface
  key(): SlugProfileKey
  generateFromSource(string): GeneratedSlugDTO
  canonicalizeClaim(string): CanonicalSlugDTO
  canonicalizeLookup(string): LookupCanonicalizationDTO
  assertCanonicalSlug(string): void

SlugProfileRegistryInterface
  register(SlugProfileInterface): void
  get(SlugProfileKey): SlugProfileInterface
  has(SlugProfileKey): bool

ReservedSlugPolicyInterface
  isReserved(SlugScope, Slug): bool

SlugScopeRegistryInterface
  ensureScope(ScopeProfileRequestDTO): ScopeDTO

SlugLifecycleServiceInterface
  assignExact(AssignExactCommand): SlugMutationResultDTO
  assignGenerated(AssignGeneratedCommand): SlugMutationResultDTO
  changeExact(ChangeExactCommand): SlugMutationResultDTO
  changeGenerated(ChangeGeneratedCommand): SlugMutationResultDTO
  restoreHistorical(RestoreHistoricalCommand): SlugMutationResultDTO
  deactivate(DeactivateBindingCommand): SlugMutationResultDTO
  reactivate(ReactivateBindingCommand): SlugMutationResultDTO
  releaseClaim(ReleaseClaimCommand): SlugMutationResultDTO
  releaseAllOwnership(ReleaseAllOwnershipCommand): SlugMutationResultDTO
  transitionScope(TransitionScopeCommand): ScopeTransitionResultDTO
  atomicTransfer(AtomicTransferCommand): AtomicTransferResultDTO
  addAlias(AddAliasCommand): SlugMutationResultDTO
  retireAlias(RetireAliasCommand): SlugMutationResultDTO
  reactivateAlias(ReactivateAliasCommand): SlugMutationResultDTO
  promoteAliasToCurrent(PromoteAliasToCurrentCommand): SlugMutationResultDTO
  adoptCurrent(AdoptCurrentCommand): AdoptionResultDTO
  adoptHistorical(AdoptHistoricalCommand): AdoptionResultDTO
  adoptAlias(AdoptAliasCommand): AdoptionResultDTO
  purgeBinding(PurgeBindingCommand): void

SlugQueryServiceInterface
  checkAvailability(AvailabilityCriteria): SlugAvailabilityDTO
  getCurrent(CurrentSlugCriteria): ?CurrentSlugDTO
  resolve(ResolutionCriteria): SlugResolutionDTO

SlugManagementQueryInterface
  getBinding(BindingCriteria): ?BindingDTO
  getCurrent(CurrentSlugCriteria): ?CurrentSlugDTO
  listAliases(AliasCriteria): PageResultDTO<AliasDTO>
  getHistory(HistoryCriteria): PageResultDTO<HistoryEventDTO>
  inspectRegistry(RegistryCriteria): PageResultDTO<RegistryClaimDTO>
  inspectScope(ScopeCriteria): ?ScopeDTO
  searchScopes(ScopeSearchCriteria): PageResultDTO<ScopeDTO>
  getScopeOperationalSummary(ScopeCriteria): ?ScopeOperationalSummaryDTO
  searchHistory(HistorySearchCriteria): PageResultDTO<HistoryEventDTO>
  searchBindings(BindingSearchCriteria): PageResultDTO<BindingDTO>
  searchRegistry(RegistrySearchCriteria): PageResultDTO<RegistryClaimDTO>
```

`SlugProfileRegistryFactory::createBuiltIn()` and `SlugTextServiceFactory::create(SlugProfileRegistryInterface)` are stateless paths. `SlugEngineFactory::create(PDO, SlugProfileRegistryInterface, ReservedSlugPolicyInterface, ClockInterface)` returns the final `SlugEngine` for the persisted path; it does not add another `SlugEngine` contract.

### 6.2 Commands and Criteria

Every mutation method accepts one Command rather than a raw parameter list. The complete Command index is:

```text
AssignExactCommand, AssignGeneratedCommand,
ChangeExactCommand, ChangeGeneratedCommand, RestoreHistoricalCommand,
DeactivateBindingCommand, ReactivateBindingCommand,
ReleaseClaimCommand, ReleaseAllOwnershipCommand,
TransitionScopeCommand, AtomicTransferCommand,
AddAliasCommand, RetireAliasCommand, ReactivateAliasCommand,
PromoteAliasToCurrentCommand,
AdoptCurrentCommand, AdoptHistoricalCommand, AdoptAliasCommand,
PurgeBindingCommand
```

Commands use `BindingIdentityDTO` or `ScopeProfileRequestDTO` and, where applicable, `AuditContextDTO`, `expectedRevision`, `ScopeTransitionClaimIntentDTO`, `TransferReplacementIntentDTO`, and `originalOccurredAt`. `expectedRevision = null` asserts that the Binding is absent; every existing Binding, including `RELEASED`, requires its current revision.

The locked public constructors are:

```text
AssignExactCommand(BindingIdentityDTO, string slugCandidate, ?int expectedRevision, AuditContextDTO)
AssignGeneratedCommand(BindingIdentityDTO, string sourceText, ?int expectedRevision, AuditContextDTO)
ChangeExactCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
ChangeGeneratedCommand(BindingIdentityDTO, string sourceText, int expectedRevision, AuditContextDTO)
RestoreHistoricalCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
DeactivateBindingCommand(BindingIdentityDTO, int expectedRevision, AuditContextDTO)
ReactivateBindingCommand(BindingIdentityDTO, int expectedRevision, AuditContextDTO)
ReleaseClaimCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
ReleaseAllOwnershipCommand(BindingIdentityDTO, int expectedRevision, AuditContextDTO)
TransitionScopeCommand(BindingIdentityDTO source, ScopeProfileRequestDTO targetScope, ScopeTransitionModeEnum mode, ScopeTransitionClaimIntentDTO targetClaimIntent, int sourceExpectedRevision, AuditContextDTO audit)
AtomicTransferCommand(BindingIdentityDTO source, BindingIdentityDTO target, string slugCandidate, ?TransferReplacementIntentDTO sourceReplacementIntent, int sourceExpectedRevision, int targetExpectedRevision, AuditContextDTO audit)
AddAliasCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
RetireAliasCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
ReactivateAliasCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
PromoteAliasToCurrentCommand(BindingIdentityDTO, string slugCandidate, int expectedRevision, AuditContextDTO)
AdoptCurrentCommand(BindingIdentityDTO, string slugCandidate, ?DateTimeImmutable originalOccurredAt, ?int expectedRevision, AuditContextDTO)
AdoptHistoricalCommand(BindingIdentityDTO, string slugCandidate, ?DateTimeImmutable originalOccurredAt, int expectedRevision, AuditContextDTO)
AdoptAliasCommand(BindingIdentityDTO, string slugCandidate, ?DateTimeImmutable originalOccurredAt, int expectedRevision, AuditContextDTO)
PurgeBindingCommand(BindingIdentityDTO, int expectedRevision)
```

Every Command is `final readonly` and validates only its input contract; it does not perform orchestration or persistence. `PurgeBindingCommand` alone has no `AuditContextDTO` or idempotency contract.

The complete Criteria index is:

```text
AvailabilityCriteria, ResolutionCriteria, BindingCriteria,
CurrentSlugCriteria, AliasCriteria, HistoryCriteria, RegistryCriteria,
ScopeCriteria, ScopeSearchCriteria, HistorySearchCriteria,
BindingSearchCriteria, RegistrySearchCriteria
```

Criteria use `Maatify\PhpPersistence\Pagination\Criteria\PageRequest` as the only pagination and sorting input where required. There are no local `PageRequest`, `PageResultDTO`, `SortDirectionEnum`, or `*PageDTO` types.

The locked Criteria constructors are:

```text
AvailabilityCriteria(ScopeProfileRequestDTO, string candidate, ?BindingIdentityDTO requestingBinding = null)
ResolutionCriteria(ScopeProfileRequestDTO, string decodedSegment)
BindingCriteria(BindingIdentityDTO)
CurrentSlugCriteria(BindingIdentityDTO)
AliasCriteria(BindingIdentityDTO, PageRequest pageRequest)
HistoryCriteria(BindingIdentityDTO, PageRequest pageRequest, ?HistoryEventTypeEnum eventType = null)
RegistryCriteria(ScopeProfileRequestDTO, PageRequest pageRequest, ?BindingIdentityDTO binding = null, ?RegistryRoleEnum role = null)
ScopeCriteria(ScopeProfileRequestDTO)
ScopeSearchCriteria(PageRequest pageRequest, ?string namespacePrefix = null, ?SlugProfileKey profileKey = null)
HistorySearchCriteria(PageRequest pageRequest, ?ScopeProfileRequestDTO scopeProfile = null, ?HistoryEventTypeEnum eventType = null, ?DateTimeImmutable occurredFromInclusive = null, ?DateTimeImmutable occurredUntilExclusive = null)
BindingSearchCriteria(ScopeProfileRequestDTO, PageRequest pageRequest, ?string entityType = null, ?string entityKeyPrefix = null, ?BindingStatusEnum status = null)
RegistrySearchCriteria(ScopeProfileRequestDTO, PageRequest pageRequest, ?string slugPrefix = null, ?RegistryRoleEnum role = null, ?BindingStatusEnum bindingStatus = null)
```

Criteria provide query validation only; they do not redefine result DTOs or pagination mechanics.

### 6.3 DTOs and Enums

The public DTOs are:

```text
GeneratedSlugDTO, CanonicalSlugDTO, LookupCanonicalizationDTO,
ScopeProfileRequestDTO, BindingIdentityDTO,
ScopeTransitionClaimIntentDTO, TransferReplacementIntentDTO,
ScopeDTO, BindingStateDTO, BindingDTO, RegistryClaimDTO, CurrentSlugDTO,
AliasDTO, HistoryEventDTO, AuditContextDTO,
ScopeOperationalSummaryDTO,
SlugAvailabilityDTO, SlugResolutionDTO, SlugMutationResultDTO,
BindingStateResultDTO, ScopeTransitionResultDTO,
AtomicTransferResultDTO, AdoptionResultDTO
```

Every public enum is string-backed. Each case name is the PascalCase form of its backing value; for example, `BindingStatusEnum::Active` has the value `'ACTIVE'` and `RegistryRoleEnum::CurrentCanonical` has the value `'CURRENT_CANONICAL'`. Persist, transmit, and compare enum values with `->value`, `from()`, or `tryFrom()`. Case names changed in `1.0.0-rc.3`; the [CHANGELOG](CHANGELOG.md) records the migration from `1.0.0-rc.2`.

Locked enum values are:

```text
BindingStatusEnum: ACTIVE, INACTIVE, RELEASED
RegistryRoleEnum: CURRENT_CANONICAL, HISTORICAL_CANONICAL, ACTIVE_ALIAS, RETIRED_ALIAS
MatchKindEnum: CURRENT, ALIAS, HISTORICAL, RETIRED_ALIAS, NONE
InputFormCanonicalityEnum: CANONICAL, NON_CANONICAL, INVALID, NOT_APPLICABLE
AvailabilityStatusEnum: AVAILABLE, OWNED_BY_SAME_BINDING, OWNED_BY_OTHER_BINDING, RESERVED, INVALID
ScopeTransitionModeEnum: MOVE, PARALLEL
ClaimIntentModeEnum: EXACT, GENERATED
ChangeTypeEnum: ASSIGNED, CHANGED, RESTORED, DEACTIVATED, REACTIVATED, RELEASED, RELEASED_ALL, ALIAS_ADDED, ALIAS_RETIRED, ALIAS_REACTIVATED, ALIAS_PROMOTED
OperationTypeEnum: ASSIGN_EXACT, ASSIGN_GENERATED, CHANGE_EXACT, CHANGE_GENERATED, RESTORE_HISTORICAL, DEACTIVATE, REACTIVATE, RELEASE_CLAIM, RELEASE_ALL, TRANSITION_SCOPE, ATOMIC_TRANSFER, ADD_ALIAS, RETIRE_ALIAS, REACTIVATE_ALIAS, PROMOTE_ALIAS, ADOPT_CURRENT, ADOPT_HISTORICAL, ADOPT_ALIAS
HistoryEventTypeEnum: ASSIGNED, CHANGED, RESTORED, ALIAS_ADDED, ALIAS_RETIRED, ALIAS_REACTIVATED, ALIAS_PROMOTED, DEACTIVATED, REACTIVATED, SCOPE_TRANSITIONED_OUT, SCOPE_TRANSITIONED_IN, OWNERSHIP_RELEASED, OWNERSHIP_RELEASED_ALL, OWNERSHIP_TRANSFERRED_OUT, OWNERSHIP_TRANSFERRED_IN, ADOPTED_CURRENT, ADOPTED_HISTORICAL, ADOPTED_ALIAS
```

Result DTOs carry before and after state, revisions, claims, and history according to the operation. `SlugResolutionDTO` distinguishes match kind from Binding status and input canonicality. `SlugAvailabilityDTO` is always advisory and never becomes a claim guarantee.

The locked public DTO fields are:

```text
GeneratedSlugDTO: SlugProfileKey $profileKey, string $source, Slug $slug
CanonicalSlugDTO: SlugProfileKey $profileKey, string $input, Slug $slug
LookupCanonicalizationDTO: SlugProfileKey $profileKey, string $decodedSegment, InputFormCanonicalityEnum $canonicality, ?Slug $canonicalSlug
ScopeDTO: int $id, SlugScope $scope, SlugProfileKey $profileKey, DateTimeImmutable $createdAt, DateTimeImmutable $updatedAt
ScopeOperationalSummaryDTO: ScopeDTO $scope, int $bindingsTotal, int $bindingsActive, int $bindingsInactive, int $bindingsReleased, int $registryClaimsTotal, int $registryCurrentCanonical, int $registryHistoricalCanonical, int $registryActiveAliases, int $registryRetiredAliases, int $historyEventsTotal
BindingStateDTO: BindingStatusEnum $status, ?Slug $currentSlug, int $revision, int $historySequence
BindingDTO: int $id, BindingIdentityDTO $identity, BindingStateDTO $state, ?RegistryClaimDTO $currentClaim, DateTimeImmutable $createdAt, DateTimeImmutable $updatedAt
RegistryClaimDTO: int $id, BindingIdentityDTO $binding, Slug $slug, RegistryRoleEnum $role, DateTimeImmutable $claimedAt, DateTimeImmutable $updatedAt
CurrentSlugDTO: BindingDTO $binding, RegistryClaimDTO $claim, int $revision
AliasDTO: RegistryClaimDTO $claim, bool $resolvableAsAlias, int $bindingRevision
SlugAvailabilityDTO: ScopeProfileRequestDTO $scopeProfile, string $requestedInput, ?Slug $canonicalSlug, AvailabilityStatusEnum $status, ?BindingDTO $owner, bool $advisory
SlugResolutionDTO: ScopeProfileRequestDTO $scopeProfile, string $requestedSegment, InputFormCanonicalityEnum $inputCanonicality, ?Slug $lookupCanonicalSlug, ?Slug $matchedSlug, MatchKindEnum $matchKind, ?BindingStatusEnum $bindingStatus, ?Slug $currentSlug, ?EntityReference $entity, ?int $bindingRevision
SlugMutationResultDTO: OperationTypeEnum $operationType, ?string $operationKey, bool $replayed, ?BindingDTO $before, BindingDTO $after, list<RegistryClaimDTO> $affectedClaims, ?Slug $previousSlug, ?Slug $currentSlug, ChangeTypeEnum $changeType, int $revision, list<HistoryEventDTO> $historyEvents
BindingStateResultDTO: ?BindingDTO $before, BindingDTO $after, bool $mutated, int $revision, list<HistoryEventDTO> $historyEvents
ScopeTransitionResultDTO: OperationTypeEnum $operationType, ?string $operationKey, bool $replayed, ScopeTransitionModeEnum $mode, bool $targetCreated, BindingStateResultDTO $sourceResult, BindingStateResultDTO $targetResult, ?BindingDTO $sourceBefore, BindingDTO $sourceAfter, ?BindingDTO $targetBefore, BindingDTO $targetAfter, ?Slug $sourceClaim, ?Slug $targetClaim, int $sourceRevision, int $targetRevision, list<HistoryEventDTO> $historyEvents
AtomicTransferResultDTO: OperationTypeEnum $operationType, ?string $operationKey, bool $replayed, BindingStateResultDTO $sourceResult, BindingStateResultDTO $targetResult, RegistryClaimDTO $transferredClaim, ?SlugMutationResultDTO $sourceReplacementResult, int $sourceRevision, int $targetRevision, list<HistoryEventDTO> $historyEvents
AdoptionResultDTO: OperationTypeEnum $operationType, ?string $operationKey, bool $replayed, ?BindingDTO $before, BindingDTO $after, RegistryClaimDTO $adoptedClaim, HistoryEventDTO $historyEvent
```

`CurrentSlugDTO` requires a non-negative revision equal to the Binding state revision and a Claim that matches the Binding's current canonical Claim snapshot. The constructor accepts a separately constructed Claim with the same ID, Binding identity, slug text, canonical role, and timestamp instants. It throws `SlugInvalidArgumentException` for an invalid revision, a missing current Claim, or a Claim that differs from that snapshot.

`BindingDTO` requires the current Claim of an active or inactive Binding to be canonical, to belong to that Binding, and to match the current slug. `AliasDTO` accepts only active and retired alias Claims, with `resolvableAsAlias` true for an active alias and false for a retired alias. Mutation result claim and history lists accept objects of their declared DTO types. Violations raise `SlugInvalidArgumentException`.

`ScopeProfileRequestDTO` carries `SlugScope $scope` and `SlugProfileKey $expectedProfileKey`; `BindingIdentityDTO` carries `ScopeProfileRequestDTO $scopeProfile` and `EntityReference $entity`. Intent DTOs carry `ClaimIntentModeEnum $mode` and `string $value`. `AuditContextDTO` has optional `?string $actorKey`, `?string $reason`, `?string $correlationKey`, and `?string $idempotencyKey`. `HistoryEventDTO` and its role-snapshot fields follow the applicability defined by the current lifecycle implementation.

## 7. Ownership and Lifecycle

The live claim identity is `(Scope, canonical Slug)`. `EntityReference` is `(entityType, entityKey)` supplied by the Host; the package does not validate entity existence or reinterpret that identity.

### 7.1 Registry and Binding

| Concept | Contract |
|---|---|
| Scope identity | `namespace + localeKey + contextKey`; `profileKey` is not part of uniqueness |
| Binding states | `ACTIVE`, `INACTIVE`, `RELEASED` |
| Live roles | `CURRENT_CANONICAL`, `HISTORICAL_CANONICAL`, `ACTIVE_ALIAS`, `RETIRED_ALIAS` |
| ACTIVE/INACTIVE | Must have a current pointer and a valid Registry claim |
| RELEASED | Has no Registry claims and no current pointer |
| History | Immutable normal-lifecycle snapshots; does not depend on Registry retention |

An ordinary change preserves the previous canonical as historical and does not release ownership. Retired aliases remain reserved. `releaseClaim` releases only a non-current claim, and `releaseAllOwnership` clears all claims and places the Binding in `RELEASED`. `purgeBinding` is destructive and is allowed only for `RELEASED` Bindings with no claims; after success, replay guarantees for that Binding end.

### 7.2 Composite Operations

- `transitionScope` creates a new target Binding after target-profile canonicalization. `MOVE` makes the source `INACTIVE`, while `PARALLEL` leaves the source unchanged; it does not rewrite `scope_id`. Cross-scope transfer remains unsupported in the current Runtime.
- `atomicTransfer` is same-Scope only and requires a target Binding that exists before the operation. It moves a claim in one transaction; transferring a current claim requires a different replacement, and the target preserves the original role exactly.
- `adoptCurrent` permits an absent or `RELEASED` Binding according to `expectedRevision`, while `adoptHistorical` and `adoptAlias` require an `ACTIVE` or `INACTIVE` Binding with a current claim.
- `originalOccurredAt` in adoption is a `DateTimeImmutable` in any timezone, converted to UTC while preserving the six fractional-second digits. It is rejected only outside the MySQL `DATETIME(6)` range; it is not compared with the Clock for future or past validation.

## 8. Replay and Result Snapshot

Idempotency is optional. Without a key, a mutation has no operation or participant evidence, `operationKey = null`, and `replayed = false`. With a key, operation evidence, a request fingerprint SHA-256, and an immutable Result Snapshot are stored.

Result Snapshot JSON v1 has only four discriminators:

| `result_type` | Aggregate |
|---|---|
| `mutation` | `SlugMutationResultDTO` for single operations only |
| `transition` | `ScopeTransitionResultDTO` |
| `transfer` | `AtomicTransferResultDTO` |
| `adoption` | `AdoptionResultDTO` |

`result_schema_version` is JSON integer `1`, and the top-level key order is `result_type`, then `result_schema_version`, then `result`. The snapshot is compact UTF-8 and immutable; it is not a dump of live state. Replay reads the committed snapshot and returns the same DTO with `replayed = true` in memory only. It does not rebuild the result from the current Registry or create new History or revisions. Any metadata, schema, or nested-shape mismatch raises `SlugPersistenceInvariantException`.

Only a current `atomicTransfer` result may contain nested `sourceReplacementResult`; its `operationKey` and `replayed` values equal those of the outer result. A top-level `mutation` cannot use `ATOMIC_TRANSFER`.

The mutation result's `revision` and `currentSlug` must agree with its `after` state, including for a nested transfer replacement. Transition and transfer revisions must agree with the participants' `after` states. A transition's outer states and history must agree with its participant results, and its source and target claims must match the source before and target after states. Each before state and its history must identify the corresponding after Binding. Mutation claims, transferred claims, and adoption claims must belong to the corresponding Binding.

A mutated transition or transfer participant records History and advances one revision. A newly created participant starts at revision 1. An unchanged participant retains its before state and records no History. A MOVE retains the source current Claim, and a PARALLEL transition leaves the source state unchanged. A transition event records the corresponding canonical claim slug and role. Each mutation outcome must match its operation, Binding state change, and History event types. The affected claim list includes the exact current Claim from the after state when present. Alias History identifies the resulting Claim and role in that list. Only change and alias addition may return a no-op, with unchanged Binding state and empty History. Current adoption activates a new or released Binding. Current transfer activates a released target and replaces the source's current Claim. Non-current adoption and transfer preserve the status and current Claim of each affected Binding.

A transfer uses distinct Bindings with the same Scope and profile. A transition keeps the same Host entity across distinct Scopes. Its recorded source must have a current Claim, and the replay mode must match the request. The recorded source remains valid after later changes to that Binding. Transfer and transition History identifies the counterpart Scope and entity.

Within a result, Registry claim keys are compared using the package's utf8mb4_bin PAD SPACE equality, preserving the recorded slug bytes. A current-claim replacement uses a distinct Registry key. An ordinary replacement retains the former current Claim as historical. A transfer moves it to the target. The final claim list excludes a released key, and release-all History records each released key once. A non-current adoption or transfer cannot duplicate a current claim in the same Scope.

History lists cover the sequence positions created by the operation. The nested transfer replacement covers its own History, and the enclosing transfer also covers its transfer-out event. Replay also verifies the snapshot's Binding IDs and roles against the stored operation participants. A mismatch raises `SlugPersistenceInvariantException`.

## 9. Persistence, Transactions, and Concurrency

The persisted path uses direct PDO inside package infrastructure only:

- `PDO::ATTR_ERRMODE = PDO::ERRMODE_EXCEPTION`, `PDO::ATTR_EMULATE_PREPARES = false`, and `PDO::ATTR_CASE = PDO::CASE_NATURAL`.
- PDO queries can be buffered or unbuffered. The package releases its own results before reusing the connection. The Host closes any unbuffered result it owns before calling Slug.
- The Host keeps `character_set_client` and `character_set_connection` on `utf8mb4`. Use `utf8mb4` or `NULL` for `character_set_results` so result data is not converted to a narrower charset. The package checks these settings on the active PDO session. Timestamps come from `ClockInterface` as UTC `DATETIME(6)`. Database defaults are not a behavioral source.
- MySQL and compatible MariaDB sessions use the same PDO adapter and schema. On MariaDB servers that expose `innodb_snapshot_isolation`, lifecycle writes require `OFF` on the injected PDO before beginning a Host write transaction. Non-locking reads work with either setting. The package leaves session settings under Host control.
- There is no ORM, external query builder, or SQLite or PostgreSQL fallback.
- Public query verification uses only connection/schema metadata reads; SELECT-only accounts and Host READ ONLY transactions are supported. It does not prove write privileges or execute DML/transaction probes. Valid persisted lookups, including `resolve()`, require the completed Schema 003 projection. Before the first mutation the package verifies the required column definitions, index keys and foreign-key topology, then verifies transaction and savepoint support. When the package owns the transaction, it also runs write probes in a separate transaction that it rolls back, including actual rejection of a duplicate and of a missing parent. Inside a Host transaction it proves only duplicate rejection, against the permanent Schema 003 marker, because InnoDB would keep the locks of rolled-back inserts until the Host transaction ends. That check holds a shared lock on the marker row, which does not block other mutations. A savepoint protects it: if the server accepts the row, or any error follows the write, the package discards the row before reporting the failure, so the Host cannot commit it. Foreign-key enforcement then rests on the verified topology and the session setting. The full probes run at the first mutation in a package-owned transaction. Additional columns in package tables must allow inserts that omit them. A compatible default expression can supply an omitted value. Mutation calls require `foreign_key_checks=ON` on the Host PDO session. The package checks the current setting without changing it.
- Keep `autocommit=ON` when calling persisted operations without an active Host transaction. A session with `autocommit=OFF` requires an active Host transaction before calling Slug. Otherwise the package raises `SlugRuntimeCompatibilityException` before accessing Slug tables. For mutations without an outer transaction, the package owns the transaction. Slug explicitly ends its own MySQL/MariaDB transactions without chaining or releasing the session, including transactions it starts for capability probes. Slug leaves `completion_type` unchanged. The Host controls commit and rollback of any transaction it opened.
- Schema and write capability checks apply to the database selected on the Host PDO session. Selecting another database invalidates both checks. The next persisted call verifies the selected database, and its first mutation verifies write capabilities before acquiring lifecycle row locks. The Host selects the database between calls.
- Nested participation uses a savepoint when the capability is supported; otherwise execution fails before mutation with `SlugTransactionParticipationException`.
- Unique database constraints are the final claim authority. A duplicate is converted semantically only when the driver error number in `errorInfo[1]` is `1062`, as an integer or numeric string, and the complete message in `errorInfo[2]` has the structure of a known MySQL or MariaDB duplicate-key message whose key position holds the expected unique key. When the server qualifies the key with a table name, it must be the package table that owns the key. Text inside the duplicated value is not used. The recognized messages are the built-in translations found in server sources examined between MySQL 8.0.16 and 9.5.0 and between MariaDB 10.6.0 and 12.3.2: Chinese, Czech, Danish, Dutch, English, Estonian, French, Georgian, German, Greek, Hungarian, Italian, Japanese, Korean, Norwegian, Norwegian Nynorsk, Polish, Portuguese, Romanian, Russian, Serbian, Slovak, Spanish, Swahili, Swedish, and Ukrainian. Server languages without a translation use English. Some MariaDB versions, including 11.4.14, print the duplicated value in place of the key name in Swahili, so that message is not recognized. When a session reports an unrecognized message, the first mutation fails the write-capability check with `SlugRuntimeCompatibilityException`. The package never changes `lc_messages`. Any other error, including a duplicate on another key or table, propagates unchanged; other infrastructure throwables are rethrown, retaining `previous` when wrapping.
- First-create races on Binding and Scope are reread under lock in the defined paths. The package does not retry after a deadlock.
- Idempotency lookups and Binding creation do not take locking reads of missing keys. A matching request whose first execution is hidden by an older Host snapshot still replays the stored result.
- Every replay verifies the operation's complete current participant set with a locking read, including rows hidden by an older Host snapshot. This verification does not write to the stored participants.
- **Accepted limit on MySQL and MariaDB:** Under `REPEATABLE READ`, a replay of the newest operation with an idempotency key inside a Host transaction can block new mutations with an idempotency key in other Scopes. The age of the Host snapshot does not matter. The verification locks the end of the participant index, where new operations are inserted. The wait lasts until the Host transaction ends or `innodb_lock_wait_timeout` expires. A replay of an older operation does not cause this wait. Other isolation levels have not been measured. See [DEC-021](https://github.com/Maatify-ltd/php-slug/blob/main/docs/decisions/DEC-021_NEWEST_OPERATION_REPLAY_WAIT.md).
- **Additional accepted limit on MySQL:** A replay in a Host transaction can also block other Scopes when the transaction's snapshot is older than the first execution and that execution either created the Binding or changed nothing. MySQL keeps the locks of the discarded duplicate insert. If the first execution created the Binding, mutations that create Bindings in other Scopes can wait. If it changed nothing, new mutations with an idempotency key can wait. The wait lasts until the Host transaction ends or `innodb_lock_wait_timeout` expires. The replay result stays correct and adds no rows. The maintained MariaDB tests do not show this additional wait. See [DEC-020](https://github.com/Maatify-ltd/php-slug/blob/main/docs/decisions/DEC-020_MYSQL_STALE_REPLAY_WAIT.md).
- `revision` protects same-Binding CAS, and multi-row lifecycle and History mutations are atomic. Lock ordering in transfer and transition is part of the execution contract.

Gap-sensitive Registry current reads for lifecycle mutations use an internal InnoDB projection with per-Scope and per-Binding lock boundaries. The package initializes new partitions when first needed and maintains the projection in the Registry write transaction on the Host PDO. Registry uniqueness remains authoritative. The lock boundaries cover these targeted reads. Requests for shared keys can still contend. First assignments in two different Scopes can also contend if neither Scope has lock anchors yet. The second assignment can wait for the Host transaction holding the first assignment to release its locks. Under `REPEATABLE READ`, several first assignments in new Scopes at the same time can also end in a deadlock (`1213`), even when the package owns each transaction. The deadlock arrives as the original `PDOException`, or as the `previous` of a `SlugTransactionParticipationException` when it also removed a package savepoint. The Host decides whether to repeat the whole unit of work. Creating the Scopes in advance with `ensureScope()` makes these deadlocks less likely but does not prevent them. A Scope keeps its lock anchors after its first assignment. After a mutation fails inside a Host transaction, InnoDB can keep the locks of its discarded writes until that transaction ends, so roll back promptly. During `purgeBinding()`, InnoDB's `fk_registry_binding_scope` check can take a gap lock on the underlying Registry index and contend with writes in another Scope, even when the Registry is empty.

On failure or invariant violation, the operation uses its transaction or savepoint to discard partial mutation, uncommitted History, and uncommitted operations. The original throwable is rethrown unless a documented exception mapping applies.

When the package owns the transaction and an internal callback returns a `PdoTransactionRollback` request, the coordinator returns the carried value only after PDO reports an active transaction and the server acknowledges the rollback command. This confirms rollback of the active transaction seen by PDO. Callbacks and Host collaborators must leave transaction control to its owner, including avoiding statements that implicitly end the transaction. Ending or replacing the transaction inside a callback is outside the supported contract. See [the exception contract](#12-exception-contract) for an unconfirmed rollback.

The server can also end the transaction by itself, for example when it chooses the connection as a deadlock victim. Each mutation calls `ReservedSlugPolicyInterface` inside a guard savepoint, whether the package or the Host owns the transaction. If the savepoint no longer exists after the call, the mutation stops with `SlugTransactionParticipationException` before any further package write, even when the policy swallowed the error. Advisory availability checks call the policy directly without a savepoint.

A policy may run queries on the injected PDO. It must let database errors propagate and close its results before returning. The guard covers only the reservation policy. `ClockInterface` and custom profiles also run inside mutations and must not use this connection.

After any `SlugTransactionParticipationException` in a Host transaction, roll back that transaction and repeat the whole unit of work if needed. Do not commit it. When the server has already ended the transaction, earlier Host writes are lost, but `PDO::inTransaction()` and `PDO::commit()` can still return `true`.

## 10. Management, Resolution, and Pagination

`resolve` reads a decoded segment and returns `SlugResolutionDTO` even for `NONE` and `INVALID`. `MatchKindEnum` distinguishes `CURRENT`, `ALIAS`, `HISTORICAL`, `RETIRED_ALIAS`, and `NONE`, and does not return live resolution for `RELEASED`. `INACTIVE` remains matchable; the Host owns the 404, 410, or redirect decision.

When `getBinding()`, `getCurrent()`, `resolve()`, or `checkAvailability()` consults persisted state through the PDO factory, it observes the Scope, Binding, and relevant registry state in a single consistent read under `READ COMMITTED` or `REPEATABLE READ` isolation. These reads use the Host's PDO and leave its transaction and isolation settings under its control.

Management queries separate the live Registry from History:

```text
listAliases, getHistory, inspectRegistry, searchScopes, searchHistory,
searchBindings, searchRegistry
```

For each Binding in its result page, `searchBindings()` checks Registry ownership, Scope, and role values. It raises `SlugPersistenceInvariantException` when these checks fail. A `RELEASED` Binding must have no Claims or current pointer. An `ACTIVE` or `INACTIVE` Binding must point to its only current canonical Claim.

Use `Maatify\PhpPersistence\Pagination\Criteria\PageRequest` for paging requests and `Maatify\PhpPersistence\Pagination\Enum\SortDirectionEnum` where a sort direction enum is used.

Every unbounded list or search returns `Maatify\PhpPersistence\Pagination\DTO\PageResultDTO` from `maatify/php-persistence`. The `data` and `pagination` keys and their metadata have the same shape as in RC.2. Slug owns filters, selected columns, count/data predicate alignment, and row mapping; `PdoPaginator` owns shared mechanics. Current package-specific values are:

```text
defaultPerPage = 25
minPerPage = 1
maxPerPage = 100
```

| Query | Default sort | Tie-breaker |
|---|---|---|
| `getHistory` | `occurred_at ASC` | `id ASC` |
| `searchHistory` | `occurred_at DESC` | `id DESC` |
| `listAliases`, `inspectRegistry`, `searchScopes`, `searchBindings`, `searchRegistry` | `id ASC` | `id ASC` |

There are no local pagination DTOs, enums, or paginator, and the Host does not interpret these contracts through generic filters or an Admin UI.

### Pagination upgrade

- From published Slug RC.2, replace imports of the legacy `Maatify\Persistence\Pdo\Pagination\PageRequest` and `PageResult` with the request and result types above. Update consumer type hints and implementations of `SlugManagementQueryInterface` to match. The pagination response still uses `data` and `pagination` keys.
- From a checkout that used `maatify/php-persistence 1.0.0-rc.2`, sort-direction aliases `ASC` and `DESC` still work and their backing values stay uppercase. The case names now use `Asc` and `Desc`. Decode native serialized enum values from Persistence RC.2 before upgrading or rebuild affected caches. When constructing Persistence result DTOs directly, use canonical sort keys without trailing newlines. See the [Persistence 1.0.0 upgrade notes](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0).

If the former checkout trial left a direct `maatify/php-persistence:1.0.0-rc.2@RC` requirement in your application, follow the [Composer upgrade steps](README.md#upgrading-from-the-persistence-rc2-trial). Stage the removal or the Stable replacement of the root requirement before updating Slug and its dependencies together. The revised lock file should resolve Persistence to a Stable 1.x release.

### 10.1 Operational Read / Reporting

```text
Classification: IN SCOPE
```

The package owns meaningful persisted Slug state, including:

- `Scopes`;
- `Bindings`;
- Registry claims;
- History; and
- lifecycle states and `revisions`.

Therefore the package does not classify Operational Read / Reporting as out of scope, and the Host does not need to query package tables directly to reconstruct these meanings. The stable public operational-read contract is `SlugManagementQueryInterface`, which is read-only. Management and Consumer APIs have separate contracts; exposing both through `SlugEngine` does not change that separation.

The current contracts and semantics are:

```text
getBinding(BindingCriteria)
→ exact Binding identity; returns BindingDTO or null

getCurrent(CurrentSlugCriteria)
→ current canonical slug read; returns CurrentSlugDTO or null

listAliases(AliasCriteria)
→ aliases for one Binding with pagination

getHistory(HistoryCriteria)
→ History for one Binding with optional HistoryEventTypeEnum and pagination

inspectRegistry(RegistryCriteria)
→ Registry for one Scope with optional Binding, optional RegistryRoleEnum, and pagination. If the requested same-Scope Binding is missing, data is empty and filtered is zero. total still counts all claims in the Scope.

inspectScope(ScopeCriteria)
→ Scope matching ScopeProfileRequestDTO; returns ScopeDTO or null

searchScopes(ScopeSearchCriteria)
→ all persisted package Scopes with `total` equal to all Scopes and `filtered` equal to the literal `namespacePrefix` and/or exact `profileKey` filter result. Namespace prefixes are literal prefixes, not SQL wildcard syntax. Pagination uses the shared paginator; supported sort fields are `id`, `namespace`, `locale_key`, `context_key`, `profile_key`, and `updated_at`, with deterministic `id ASC` as the default.

getScopeOperationalSummary(ScopeCriteria)
→ one exact Scope snapshot or `null` when the Scope is missing. The DTO contains exactly:
```

```text
ScopeDTO scope
int bindingsTotal, bindingsActive, bindingsInactive, bindingsReleased
int registryClaimsTotal, registryCurrentCanonical, registryHistoricalCanonical,
    registryActiveAliases, registryRetiredAliases
int historyEventsTotal
```

All counts are non-negative. `bindingsTotal = bindingsActive + bindingsInactive + bindingsReleased`; `registryClaimsTotal = registryCurrentCanonical + registryHistoricalCanonical + registryActiveAliases + registryRetiredAliases`. Binding counts describe current Binding rows, Registry counts describe live Registry rows, and History counts use each event's persisted Scope snapshot.

```text
searchHistory(HistorySearchCriteria)
→ package-wide History when `scopeProfile` is null, or History attributed to the exact persisted Scope snapshot when it is supplied. A missing Scope produces an empty page. `eventType` and the half-open UTC window `[occurredFromInclusive, occurredUntilExclusive)` are optional filters; when both bounds exist, `from < until` is required. Inputs are normalized to UTC and compared at the package's microsecond persistence precision. Filtering uses `occurredAt`, not `originalOccurredAt`. `total` is the unfiltered base boundary; `filtered` is the result after event-type and time-window filters. The deterministic default sort is `occurred_at DESC`, then `id DESC`; callers may use the supported paginator sort fields.

searchBindings(BindingSearchCriteria)
→ Scope with optional entityType, literal entityKeyPrefix, BindingStatusEnum, and pagination

searchRegistry(RegistrySearchCriteria)
→ Scope with optional literal slugPrefix, RegistryRoleEnum, BindingStatusEnum, and pagination
```

These Management APIs do not mutate state and are not an alternate mutation path. The package owns the meanings of Slug scopes, Bindings, claims, History, status, and revision; the Host owns presentation, permissions, HTTP, exports, entity meaning and names, and cross-package aggregation.

The current Runtime intentionally supports:

```text
Scope discovery and filtering
Scope-local operational totals
Package-wide or exact-Scope History reads
Event-type and half-open UTC time-window filtering
```

It intentionally does not expose public reporting contracts for:

```text
generic Dashboard
generic global metrics API
chart/day/week/month buckets
presentation timezone aggregation
separate grouped-History API
CSV/PDF/Excel exports
Host actor/name resolution
Host joins
cross-package analytics
public reporting for internal operations or idempotency tables
```

The package does not add APIs for these dimensions merely to satisfy a Reporting standard. Internal operation or idempotency rows, although persisted, are not public reporting contracts.

### 10.2 Ordered Schema Assets and Upgrade

The published `v1.0.0-rc.1` baseline contains `schema/mysql/001_slug_rc1.sql`. Published `v1.0.0-rc.2` adds `schema/mysql/002_operational_reporting_indexes.sql`. The RC.3 persisted runtime also requires the additive `schema/mysql/003_registry_lock_projection.sql` asset.

Apply the outstanding assets in order. The [schema installation and upgrade guide](schema/mysql/README.md#installation-and-upgrade) lists the order for fresh, RC1, and RC2 installations and the quiesced backfill procedure for installed databases. Verify the upgraded schema before resuming Slug traffic.

### 10.3 Extension Guide

#### Custom Slug Profiles

Implement `SlugProfileInterface` when the Host needs a canonicalization contract not supplied by the built-in `unicode-v1` or `ascii-v1` profiles. The implementation owns `key()`, source generation, exact-claim canonicalization, lookup classification, and `assertCanonicalSlug()`.

Register the implementation through `SlugProfileRegistryInterface::register()` on the supported registry path, normally the registry returned by `SlugProfileRegistryFactory::createBuiltIn()`, before creating or using the text service or persisted engine. Custom keys must use the actual versioned format `^[a-z][a-z0-9-]*-v[1-9][0-9]*$`. The same profile key is a stable semantic contract: incompatible canonicalization changes require a new versioned key rather than silently changing the old one.

Built-in keys cannot be replaced, and duplicate registration is rejected. Persisted Scope profile configuration is immutable. A read or lifecycle operation whose expected profile differs from the persisted Scope profile fails with the documented profile-mismatch behavior; it does not reinterpret stored data under another profile. Use `assertCanonicalSlug()` as the profile's validation gate and `Slug::fromProfile(...)` as the only public value-object construction path.

#### Reserved policy

`ReservedSlugPolicyInterface` is a Host-owned extension point. The Host owns its reserved vocabulary and policy, while the Package invokes it through the Public contract during lifecycle operations. The Package must not be documented as owning Host-specific reservation data. A policy that queries the injected PDO must follow the [transaction rules for Host callbacks](#9-persistence-transactions-and-concurrency).

#### Extension boundaries

The following are not Public extension surfaces: internal repositories; direct package SQL; Host table joins; framework adapters or providers as a requirement; HTTP controllers, middleware, or routes; Host persistence; and UI/Admin layers. Extend through the public profile registry, text service, lifecycle/management contracts, and injected Host policy collaborators only.

## 11. Technical Consumer Workflow

The normative current-Runtime consumer workflow is one connected path:

```text
Host Input
→ Public API
→ Domain Service
→ Integration Boundary
→ Observable Result
```

### 11.1 Host Input and Construction

The Host supplies these inputs and contracts:

```text
PDO matching the Runtime contract
SlugProfileRegistryInterface
ReservedSlugPolicyInterface
ClockInterface

BindingIdentityDTO
slug candidate
expectedRevision
AuditContextDTO
```

Built-in profiles are configured through the supported public path, then the stateful engine is created through the Factory:

```php
$profiles = SlugProfileRegistryFactory::createBuiltIn();

$engine = SlugEngineFactory::create(
    $pdo,
    $profiles,
    $reservedPolicy,
    $clock,
);
```

```text
SlugEngineFactory::create(
    PDO,
    SlugProfileRegistryInterface,
    ReservedSlugPolicyInterface,
    ClockInterface
)
→ SlugEngine
```

The Factory does not create a hidden connection or read Host configuration or `.env` automatically.

### 11.2 Public API and Domain Path

The consumer uses `assignExact` through one Command:

```php
$result = $engine->assignExact(
    new AssignExactCommand(
        $binding,
        $slugCandidate,
        $expectedRevision,
        $audit,
    ),
);
```

The actual domain path is:

```text
SlugEngine
→ PersistedSlugLifecycleService
→ SlugLifecycleService
```

No additional assumed Domain Service layer exists in this path. `SlugEngine` passes the operation to `PersistedSlugLifecycleService`, which passes `assignExact` to `SlugLifecycleService`.

### 11.3 Integration Boundary and Concurrency

The path enters package-owned persistence through:

```text
Scope
Binding / Registry
History
Operation / Result Snapshot
Transaction coordination
```

These boundaries own the package repositories and mappers. The Host does not use their tables or reimplement their invariants. The unique Registry constraint is the final authority in an exact-claim race, and the result is mapped to the lifecycle contract without an automatic retry.

The transaction participation contract is:

```text
No outer transaction
→ package owns begin/commit/rollback

Outer transaction exists
→ package participates without committing/rolling back the caller transaction
→ savepoint is used when required and supported

Concurrent exact claim race
→ unique Registry constraint is authoritative
→ semantic duplicate handling follows the lifecycle contract
```

If the environment does not support the required participation capability, the path fails before mutation with `SlugTransactionParticipationException`. This does not change the Host's ownership of the outer transaction.

If rollback of a package-owned transaction is unconfirmed, the Host is responsible for isolating or replacing the suspect PDO connection before further operations. See [the exception contract](#12-exception-contract).

### 11.4 Observable Result

`assignExact` returns:

```text
SlugMutationResultDTO
```

Depending on the operation, the consumer receives:

```text
operationType
operationKey
replayed
before
after
affectedClaims
previousSlug
currentSlug
changeType
revision
historyEvents
```

[`docs/guides/USAGE_GUIDE.md`](docs/guides/USAGE_GUIDE.md) explains this same path for consumers but does not create a competing technical contract; this Package Reference is the normative technical-contract source.

## 12. Exception Contract

The public markers are `SlugExceptionInterface` and `SlugDomainExceptionInterface`. The general families are:

```text
SlugValidationException
SlugBusinessRuleException
SlugConflictException
SlugNotFoundBaseException
SlugUnsupportedException
SlugSystemException
```

The locked concrete exceptions are:

```text
SlugInvalidArgumentException, SlugCannotBeGeneratedException,
SlugNotFoundException, SlugProfileConfigurationException,
SlugRuntimeCompatibilityException, SlugProfileAlreadyRegisteredException,
SlugProfileNotFoundException, SlugScopeProfileMismatchException,
SlugAssignmentNotPermittedException, SlugAliasOperationNotPermittedException,
SlugHistoricalRestoreNotPermittedException, SlugAlreadyClaimedException,
SlugReservedException, SlugRevisionConflictException,
SlugAllocationExhaustedException, SlugIdempotencyConflictException,
SlugTransferReplacementConflictException, SlugCurrentClaimReleaseException,
SlugPurgeNotPermittedException, SlugTransactionParticipationException,
SlugUnsupportedDriverException, SlugPersistenceInvariantException
```

The package uses the published hierarchy from `maatify/exceptions ^1.0`. It does not convert every SQLSTATE `23xxx` into a conflict; duplicate conversion is limited to driver error `1062` on the expected unique key, as described in the claim rules above. When a callback throws, the coordinator rethrows the original throwable if transaction cleanup does not raise a failure. A cleanup failure is reported as `SlugTransactionParticipationException` with the original throwable as `previous`. If the transaction ends during a reservation policy call, the failure is `SlugTransactionParticipationException` with the message `Unable to confirm the transaction after a Host callback.`. In a Host transaction it arrives as the `previous` of the cleanup failure. An exception thrown by the policy itself follows the callback rule above. Management pagination uses the shared paginator’s exception types under `Maatify\PhpPersistence\Pagination\Exception`. PDO and row-mapping exceptions outside the documented mappings propagate unchanged. This includes a lock wait timeout (`1205`) or deadlock (`1213`) during capability verification, which says nothing about the installed schema, and a PDO failure while the package reads the Claims of a Binding, which says nothing about the stored row. The package does not retry. The one exception is unconfirmed cleanup: if the package cannot roll back its own probe transaction, or cannot release or roll back the probe savepoint in a Host transaction, it raises `SlugTransactionParticipationException` with the message `Unable to confirm rollback of the schema capability probe.` and the probe failure as `previous`. After a deadlock the server has already ended the whole transaction, including earlier Host writes, so a Host must roll back and repeat its unit of work.

For an [owned rollback request](#9-persistence-transactions-and-concurrency), if `PDO::inTransaction()` returns `false` before rollback, the coordinator raises `SlugTransactionParticipationException` with the message `Unable to confirm rollback of the package-owned transaction.` and `previous === null`. This reports an unconfirmed outcome. The state reading establishes neither rollback nor commit and gives the Host no assurance that the connection was cleaned up or can be reused. The package performs no automatic retry. A throwable from the state check propagates unchanged. If the rollback command returns `false` or throws a PDO exception, the coordinator reports `Unable to roll back the package transaction.`, retaining the PDO exception as `previous` when present.

Persisted queries, including `resolve()` when it consults persisted state, and lifecycle mutations throw `SlugRuntimeCompatibilityException` during schema verification if the Schema 003 projection table or backfill marker is missing, the partition index is unusable, or the projection slug column uses a collation other than `utf8mb4_bin`. For mutations, this verification precedes the Scope lock.

Mutations throw `SlugRuntimeCompatibilityException` before taking the Scope lock if `foreign_key_checks` is disabled or if an exposed `innodb_snapshot_isolation` setting is enabled. These checks run even after successful schema verification. The settings stay under Host control, and a PDO failure while reading either setting propagates unchanged.

Incompatible PDO column case, session charset, or a disabled `autocommit` setting without an active Host transaction also raises `SlugRuntimeCompatibilityException`. The first mutation reports an incompatible physical write schema through that exception, retaining the schema invariant failure as its cause. A current pointer referencing another Binding's Claim or a replay snapshot with inconsistent operation or participant evidence raises `SlugPersistenceInvariantException`.

## 13. Release State

This artifact targets `1.0.0-rc.3` as a Pre-Stable Release Candidate. At qualification, `1.0.0-rc.3` is unpublished and `1.0.0-rc.2` is available through Packagist. No Stable support line is established.

The current adopted Standards baseline is recorded by [repository Standards Manifest](https://github.com/Maatify-ltd/php-slug/blob/main/docs/php-engineering-standards/STANDARDS_MANIFEST.md) with the pinned upstream commit and applicable Standard versions.

## 14. Supporting Documents

- [`docs/guides/USAGE_GUIDE.md`](docs/guides/USAGE_GUIDE.md) — consumer usage and integration.
- [`examples/`](examples/) — runnable consumer examples.
- [`CHANGELOG.md`](CHANGELOG.md) — documentation change history and publication state.
- [`SECURITY.md`](SECURITY.md) — support state and security reporting.
