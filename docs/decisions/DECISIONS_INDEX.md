# Decision Index

This file is the canonical current-state discovery index for durable engineering decisions owned by `Maatify-ltd/php-slug`.

It is a discovery registry only. It is not a Decision Record, does not duplicate decision rationale, does not replace `STANDARDS_MANIFEST.md`, and does not create a new engineering policy.

## Current State

The active decisions cover profile compatibility and generated candidates, RC contract compatibility, PHP compatibility, shared pagination, Registry lock boundaries, PDO session compatibility and autocommit admission, read-safe PDO observations and write probes by transaction owner, the accepted waits after a replay from an older snapshot on MySQL and after a replay of the newest operation, owned rollback confirmation, the reservation policy transaction guard, Unicode NFC closure, public enum case naming, package transaction coordination alongside Stable Persistence, and verification of distributed releases.

The active decisions also cover the required runtime portability check on a second ICU version.

## Registered Decisions

| Decision ID | Title | Status | Scope / Concern | Decision Record | Canonical Contract / Current Owner | Supersedes | Superseded By |
|---|---|---|---|---|---|---|---|
| `DEC-001` | Built-in Profile Runtime Compatibility | `ACTIVE` | `/` — Built-in slug profile runtime compatibility | [DEC-001_BUILTIN_PROFILE_RUNTIME_COMPATIBILITY.md](DEC-001_BUILTIN_PROFILE_RUNTIME_COMPATIBILITY.md) | `SLUG_PACKAGE_REFERENCE.md` §§4–5 | — | — |
| `DEC-002` | Shared Pagination Persistence Trial | `SUPERSEDED` | `/` — Shared management pagination dependency and public pagination types | [DEC-002_SHARED_PAGINATION_PERSISTENCE_TRIAL.md](DEC-002_SHARED_PAGINATION_PERSISTENCE_TRIAL.md) | `SLUG_PACKAGE_REFERENCE.md` §§3–4, 6.2, 10 | — | `DEC-010` |
| `DEC-003` | Registry Lock Boundaries | `SUPERSEDED` | `/` — InnoDB lock boundaries for Registry lifecycle current reads | [DEC-003_REGISTRY_LOCK_PROJECTION.md](DEC-003_REGISTRY_LOCK_PROJECTION.md) | `SLUG_PACKAGE_REFERENCE.md` §§9, 10.2 and `schema/mysql/README.md` | — | `DEC-005` |
| `DEC-004` | Release Artifact Verification | `ACTIVE` | `/` — Verification of candidate and published release artifacts | [DEC-004_RELEASE_ARTIFACT_VERIFICATION.md](DEC-004_RELEASE_ARTIFACT_VERIFICATION.md) | `CONTRIBUTING.md` — Release Artifact Verification | — | — |
| `DEC-005` | Registry Lock Projection Index | `ACTIVE` | `/` — InnoDB lock boundaries for Registry lifecycle current reads | [DEC-005_REGISTRY_LOCK_PROJECTION_INDEX.md](DEC-005_REGISTRY_LOCK_PROJECTION_INDEX.md) | `SLUG_PACKAGE_REFERENCE.md` §§9, 10.2 and `schema/mysql/README.md` | `DEC-003` | — |
| `DEC-006` | PDO Session Compatibility | `ACTIVE` | `/` — Unbuffered PDO and transaction snapshot compatibility | [DEC-006_PDO_SESSION_COMPATIBILITY.md](DEC-006_PDO_SESSION_COMPATIBILITY.md) | `SLUG_PACKAGE_REFERENCE.md` §§4, 9, 12 | — | — |
| `DEC-007` | Custom Profile Generated Candidates | `ACTIVE` | `/` — Profile-owned canonical grammar in bounded generated allocation | [DEC-007_CUSTOM_PROFILE_GENERATED_CANDIDATES.md](DEC-007_CUSTOM_PROFILE_GENERATED_CANDIDATES.md) | `SLUG_PACKAGE_REFERENCE.md` §5.3 | — | — |
| `DEC-008` | Unicode NFC Closure | `ACTIVE` | `/` — Built-in Unicode normalization after lowercase | [DEC-008_UNICODE_NFC_CLOSURE.md](DEC-008_UNICODE_NFC_CLOSURE.md) | `SLUG_PACKAGE_REFERENCE.md` §5.3 | — | — |
| `DEC-009` | Read-safe PDO Observation | `SUPERSEDED` | `/` — Query verification and consistent availability | [DEC-009_READ_SAFE_PDO_OBSERVATION.md](DEC-009_READ_SAFE_PDO_OBSERVATION.md) | `SLUG_PACKAGE_REFERENCE.md` §§9–10 | — | `DEC-019` |
| `DEC-010` | Persistence RC.2 Pagination Trial | `SUPERSEDED` | `/` — Shared management pagination dependency and public pagination types | [DEC-010_PERSISTENCE_RC2_PAGINATION_TRIAL.md](DEC-010_PERSISTENCE_RC2_PAGINATION_TRIAL.md) | `SLUG_PACKAGE_REFERENCE.md` §§3–4, 6.2, 10 | `DEC-002` | `DEC-013` |
| `DEC-011` | PDO Autocommit Admission | `ACTIVE` | `/` — Persisted operation admission and Host transaction ownership | [DEC-011_PDO_AUTOCOMMIT_ADMISSION.md](DEC-011_PDO_AUTOCOMMIT_ADMISSION.md) | `SLUG_PACKAGE_REFERENCE.md` §§9, 12 | — | — |
| `DEC-012` | Owned Rollback Confirmation | `ACTIVE` | `/` — Outcome of explicit rollback requests in package-owned transactions | [DEC-012_OWNED_ROLLBACK_CONFIRMATION.md](DEC-012_OWNED_ROLLBACK_CONFIRMATION.md) | `SLUG_PACKAGE_REFERENCE.md` §§9, 11.3, 12 | — | — |
| `DEC-013` | Stable Persistence for Management Pagination | `SUPERSEDED` | `/` — Shared management pagination dependency | [DEC-013_PERSISTENCE_STABLE_PAGINATION.md](DEC-013_PERSISTENCE_STABLE_PAGINATION.md) | `SLUG_PACKAGE_REFERENCE.md` §§3–4, 6.2, 10 | `DEC-010` | `DEC-016` |
| `DEC-014` | PascalCase Public Enum Cases | `ACTIVE` | `/` — Case names of the public enums | [DEC-014_PASCALCASE_ENUM_CASES.md](DEC-014_PASCALCASE_ENUM_CASES.md) | `SLUG_PACKAGE_REFERENCE.md` §6.3 | — | — |
| `DEC-015` | Package Transaction Coordination with Stable Persistence | `ACTIVE` | `/` — Local transaction, savepoint, and matched-update mechanisms alongside Stable Persistence | [DEC-015_PACKAGE_TRANSACTION_COORDINATION.md](DEC-015_PACKAGE_TRANSACTION_COORDINATION.md) | `SLUG_PACKAGE_REFERENCE.md` §9 | — | — |
| `DEC-016` | Technical PHP Compatibility with Stable Persistence | `SUPERSEDED` | `/` — PHP constraint and shared management pagination dependency | [DEC-016_PHP_TECHNICAL_COMPATIBILITY.md](DEC-016_PHP_TECHNICAL_COMPATIBILITY.md) | `SLUG_PACKAGE_REFERENCE.md` §§3–4, 6.2, 10 | `DEC-013` | `DEC-017` |
| `DEC-017` | Release Candidate Contract Compatibility | `ACTIVE` | `/` — RC contract compatibility boundary, PHP constraint, and shared management pagination dependency | [DEC-017_RC_CONTRACT_COMPATIBILITY.md](DEC-017_RC_CONTRACT_COMPATIBILITY.md) | `SLUG_PACKAGE_REFERENCE.md` §§3–4, 6.2, 10 and `CHANGELOG.md` | `DEC-016` | — |
| `DEC-018` | Reservation Policy Transaction Guard | `ACTIVE` | `/` — Transaction continuity across Host reservation policy calls | [DEC-018_RESERVATION_POLICY_TRANSACTION_GUARD.md](DEC-018_RESERVATION_POLICY_TRANSACTION_GUARD.md) | `SLUG_PACKAGE_REFERENCE.md` §§9, 10.3, 12 | — | — |
| `DEC-019` | Write Probes by Transaction Owner | `ACTIVE` | `/` — Write verification by transaction owner, query verification, and consistent availability | [DEC-019_TRANSACTION_OWNER_WRITE_PROBES.md](DEC-019_TRANSACTION_OWNER_WRITE_PROBES.md) | `SLUG_PACKAGE_REFERENCE.md` §§9, 10, 12 | `DEC-009` | — |
| `DEC-020` | MySQL Wait after a Stale Replay | `ACTIVE` | `/` — Cross-Scope waits after an idempotent replay from an older Host snapshot | [DEC-020_MYSQL_STALE_REPLAY_WAIT.md](DEC-020_MYSQL_STALE_REPLAY_WAIT.md) | `SLUG_PACKAGE_REFERENCE.md` §9 | — | — |
| `DEC-021` | Wait after a Replay of the Newest Operation | `ACTIVE` | `/` — Complete participant verification and cross-Scope waits after a replay of the newest keyed operation | [DEC-021_NEWEST_OPERATION_REPLAY_WAIT.md](DEC-021_NEWEST_OPERATION_REPLAY_WAIT.md) | `SLUG_PACKAGE_REFERENCE.md` §9 | — | — |
| `DEC-022` | macOS Check Relevance | `SUPERSEDED` | `/` — When a pull request requires the macOS runtime portability check | [DEC-022_MACOS_CHECK_RELEVANCE.md](DEC-022_MACOS_CHECK_RELEVANCE.md) | `CONTRIBUTING.md` §5 and `.github/workflows/ci.yml` | — | `DEC-023` |
| `DEC-023` | Linux Runtime Portability Check | `ACTIVE` | `/` — Platform and obligation of the runtime portability check | [DEC-023_LINUX_RUNTIME_PORTABILITY.md](DEC-023_LINUX_RUNTIME_PORTABILITY.md) | `CONTRIBUTING.md` §5 and `.github/workflows/ci.yml` | `DEC-022` | — |
