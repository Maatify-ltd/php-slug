# Changelog

All notable changes to `maatify/php-slug` are documented here.
The format follows Keep a Changelog conventions and Semantic Versioning.

## [1.0.0-rc.3] - 2026-12-24

### Added

- Added `003_registry_lock_projection.sql` to backfill internal Registry lock keys and constrain targeted lifecycle reads to their Scope and Binding boundaries. See the [schema upgrade guide](schema/mysql/README.md#installation-and-upgrade).

### Changed

- **Breaking:** Lifecycle mutations and persisted queries require Schema 003. Apply `003_registry_lock_projection.sql` to an RC.2 database before enabling the RC.3 runtime. See the [schema upgrade guide](schema/mysql/README.md#installation-and-upgrade).
- **Breaking:** Public enum cases now use PascalCase, following PER Coding Style 3.1, for example `BindingStatusEnum::ACTIVE` is now `BindingStatusEnum::Active`. Backing values are unchanged, so stored rows, result snapshots, JSON, `->value`, `from()`, and `tryFrom()` keep working. Replace upper-case case references with the PascalCase name of the same value. Code that reads `->name`, uses Reflection on case names, or unserializes enum cases serialized natively by RC.2 must be updated or rebuilt. See the [Package Reference](SLUG_PACKAGE_REFERENCE.md#63-dtos-and-enums).
- CI verifies PHP 8.4, 8.5, and 8.6. The PHP constraint remains `^8.4`, as in RC.2.
- **Breaking:** Management pagination uses Stable `maatify/php-persistence ^1.0`. The request and result types of `SlugManagementQueryInterface`, `SlugEngine`, and the management Criteria changed from `Maatify\Persistence\Pdo\Pagination\PageRequest` and `PageResult` to `Maatify\PhpPersistence\Pagination\Criteria\PageRequest` and `Maatify\PhpPersistence\Pagination\DTO\PageResultDTO`. Update imports, type hints, and implementations of that interface. If you used a checkout with Persistence RC.2, see the [pagination upgrade notes](SLUG_PACKAGE_REFERENCE.md#pagination-upgrade) for enum case names and cached native serialized values.

### Fixed

- Reduced blocking and deadlocks between mutations with an idempotency key in different Scopes under `REPEATABLE READ`. Idempotency lookups and Binding creation no longer lock the gap of a missing key. Two limits remain until the Host transaction ends. On MySQL and MariaDB, a replay of the newest operation with an idempotency key can block new mutations with an idempotency key in other Scopes. On MySQL, a replay can also block other mutations if its snapshot is older than the first execution and that execution created the Binding or changed nothing. The [transaction rules](SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) describe both limits.
- Stopped the first mutation of a new engine from blocking other sessions until the Host transaction ends. Inside a Host transaction the package no longer runs probes that roll back inserted rows. See the [transaction rules](SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency).
- Lock wait timeouts and deadlocks during capability verification now propagate as the original `PDOException` instead of `SlugRuntimeCompatibilityException`. If the package cannot confirm the cleanup of its own probe, it raises `SlugTransactionParticipationException` with that exception as `previous`.
- PDO failures while reading the Claims of a Binding, such as lock wait timeouts and deadlocks, now propagate as the original `PDOException` instead of `SlugPersistenceInvariantException`. The [transaction rules](SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) describe when first assignments in new Scopes can deadlock.
- Ended package-owned transactions with `COMMIT AND NO CHAIN NO RELEASE` and `ROLLBACK AND NO CHAIN NO RELEASE`, so a Host session with another `completion_type` no longer starts a new transaction or closes the connection. A package-owned rollback that cannot be confirmed raises `SlugTransactionParticipationException`.
- Stopped lifecycle mutations when the server ends their transaction during a `ReservedSlugPolicyInterface` call, for example when a policy that queries the injected PDO swallows a deadlock. Later writes could previously be committed separately and leave an unreadable Binding. The mutation now fails with `SlugTransactionParticipationException` and writes nothing. Each policy call inside a mutation adds a `SAVEPOINT` and a `RELEASE SAVEPOINT` statement. See the [transaction rules](SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency).
- Confirmed that the identity returned after each operation, Registry claim, and History insert names the row that statement inserted. A foreign or invalid identity now fails with `SlugPersistenceInvariantException` and leaves no partial lifecycle write, instead of linking or returning another row.
- Validated the identity returned by the installed-schema probe as a positive integer and bound it to the complete unique key of the probe's own row (namespace, locale, and context) before using it as constraint and lock evidence. An invalid, out-of-range, or foreign identity now fails the compatibility check instead of using another row.
- Identified the violated unique key of a duplicate-key error from the key position of the complete MySQL or MariaDB message instead of any text in it, so a duplicated value that contains another key name no longer selects that key. The [Package Reference](SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) lists the recognized message languages. A key reported for another table, or a message with an unrecognized structure, keeps the original exception.
- Matched same-Binding lifecycle claims using Registry collation equality across changes, aliases, restoration, release, transfers and their replacements, preserving stored slug bytes, no-op behavior, and Host transaction ownership.
- Restored NFC after Unicode lowercasing before grammar, length checks, and generated truncation, preserving profile keys and existing valid outputs.
- Made advisory PDO availability observe the claim and its owner together during concurrent release, purge, reuse, and transfer.
- Kept public PDO query verification read-only; first mutations still perform the separate rollback-protected write probes.
- Made local gate and archive scripts independent of `CDPATH`, relative `TMPDIR`, and spaces in temporary paths, including child commands reached through direct script invocation, with maintained real-command regressions.
- Resolved relative temporary-directory names beginning with `-` as literal paths in all seven shell entry points and the published-artifact driver, including the name `-`, with maintained startup probes for absolute paths, spaces, and symlinks.
- Preserved custom profile grammars during generated allocation across assignment, change, scope transition, and transfer replacement. Profile-rejected numeric suffixes no longer prevent allocation of a free base.
- Applied input-safety and 160-code-point boundaries in the runnable custom-profile example, and corrected the management Criteria inventory and History sorting reference.
- Lifecycle mutations reject a missing or incomplete Schema 003 with `SlugRuntimeCompatibilityException` before taking lifecycle locks.
- Declared `ext-filter` for runtime integer validation and hardened the persisted lifecycle example against deleting pre-existing Slug tables or views.
- Made PDO consumer reads consistent across Scope, Binding, and Registry state. Fixed transition, lifecycle mutations, and operation replay when the Host transaction has an older snapshot.
- Closed capability-probe results before reusing unbuffered PDO connections. MariaDB writes require `innodb_snapshot_isolation=OFF` where available. Non-locking reads work with either setting, and connection failures retain their PDO exception type.
- Return `SlugNotFoundException` for absent mutation targets regardless of whether their Scope exists. Verify PDO and Schema 003 for persisted resolution, require enforced write constraints, and treat the package table prefix literally.
- Require the `CurrentSlugDTO` revision and current canonical Claim to match its Binding snapshot. A mismatched Claim raises `SlugInvalidArgumentException`. An equivalent Claim snapshot supplied as a separate object is accepted.
- Reject PDO session encodings that can change entity identities or result text, and report unsupported column casing as a connection compatibility error.
- Verify required column definitions, index keys and foreign keys before the first write. Reject foreign current Claims in management reads and replay, and enforce the declared roles and list element types in public result DTOs.
- Recheck persisted compatibility when the selected database changes. Reject replay revisions and current slugs that disagree with the after state, and reject inconsistent Registry ownership, Scope, and claim roles in `searchBindings()`.
- Reject persisted calls that could start an implicit transaction when `autocommit` is disabled and the Host has no active transaction. Reject incompatible additional required columns during schema verification.
- Reject replay snapshots with inconsistent before and after Binding identities, conflicting History, or transition and adoption evidence that disagrees with the operation. Verify participant IDs and roles against persisted operation evidence, current adoption and transfer against the target pointer, and History against the recorded sequence range.
- Reject mutation outcomes and History that contradict the operation, and reject adoption or transfer snapshots that unexpectedly replace a current Claim or change its Binding status.
- Validate the current Claim in mutation results and match alias History to the resulting Claim. Enforce transition and transfer participant revisions and keep the same source Claim in a MOVE.
- Reject contradictory replay evidence for released and duplicate claims, transfer and transition participants, and their counterpart identities in History.
- Verify the recorded transition source and requested mode during replay. Reject reused keys in current-claim replacements, missing former historical claims after an ordinary replacement, and duplicate release-all History.
- Accept compatible expression defaults on additional MySQL columns while continuing to reject generated columns.
- Kept management Registry results empty for a missing requested Binding and treated search prefixes literally with or without MySQL backslash escaping.

## [1.0.0-rc.2] - 2026-09-25

### Added

- Scope discovery, Scope operational summaries, and operational History/time-window reads.
- Additive operational-reporting indexes with an ordered fresh-install and published-RC1 upgrade path.
- Documentation, Extension Guide, and maintained custom-profile/persisted-lifecycle example closure.

## [1.0.0-rc.1] - 2026-09-24

### Added

- **Package Foundation:** Built-in profiles, exact claiming, generated allocation, and public API interfaces (`SlugTextServiceInterface`, `SlugProfileInterface`, `SlugLifecycleServiceInterface`, etc.).
- **Persistence & Schema:** PDO MySQL persistence, atomic transactions, CAS logic, result snapshots, and exception propagation.
- **Lifecycle & History:** Alias creation, scoped ownership, release, purge, scope transition, atomic transfer, and legacy adoption rules.
- **Resolution & Management:** Management queries with robust shared pagination (`maatify/persistence`).
- **Concurrency & Integration:** Lock ordering and safe concurrency behavior verified via integration tests.
- Added and updated the root `SLUG_PACKAGE_REFERENCE.md` to reflect the actual implemented public API and package boundaries.
- Created and updated `README.md`, `SECURITY.md`, `CONTRIBUTING.md`, and `CODE_OF_CONDUCT.md` to establish accurate baseline boundaries and requirements.

### Changed

- Removed exact ICU 74 and Unicode 15.1 host coupling for built-in profiles; runtime compatibility now uses capability and observable-behavior probes.
- Preserved the `ascii-v1` and `unicode-v1` algorithms and removed runtime compatibility skips from verification.
- **Release Lifecycle:** `v1.0.0-rc.1` is the first SemVer Release Candidate. It is Pre-Stable and does not create a Stable support line.
- **Publication Truth:** A CHANGELOG entry alone is not publication proof; Published state is determined by external Composer resolvability of the matching version through the approved distribution source.

[1.0.0-rc.3]: https://github.com/Maatify-ltd/php-slug/releases/tag/v1.0.0-rc.3
[1.0.0-rc.2]: https://github.com/Maatify-ltd/php-slug/releases/tag/v1.0.0-rc.2
[1.0.0-rc.1]: https://github.com/Maatify-ltd/php-slug/releases/tag/v1.0.0-rc.1
