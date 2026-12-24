# DEC-015 — Package Transaction Coordination with Stable Persistence

| Field | Value |
|---|---|
| Decision ID | `DEC-015` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Local transaction, rollback, and savepoint coordination and matched updates alongside Stable `maatify/php-persistence` |
| Date | `2026-11-30` |
| Decision authority | The repository owner approved this decision in [Slug #63](https://github.com/Maatify-ltd/php-slug/pull/63#issuecomment-7271260541). The evaluation is recorded in [Slug #56](https://github.com/Maatify-ltd/php-slug/issues/56#issuecomment-7262042566). |
| Supersedes | — |

## Context

[Package Building §11](../php-engineering-standards/standards/packages/PACKAGE_BUILDING_STANDARD.md) requires a package to use an eligible shared Persistence capability instead of a local transaction runner, savepoint control, or matched update. Retaining a local mechanism requires documenting the missing behavior or guarantee and an approved architectural decision.

Slug requires `maatify/php-persistence ^1.0` for management pagination under [DEC-013](DEC-013_PERSISTENCE_STABLE_PAGINATION.md). It keeps `PdoTransactionCoordinator` for lifecycle mutations. The evaluation against Persistence `1.0.0@c6aeab8863aa34a43387d0698c42e50841cfa263` found these gaps:

- **Owned begin, commit, and rollback.** The raw runners rethrow the original throwable when cleanup fails. Slug's contract reports an unknown cleanup outcome as `SlugTransactionParticipationException` with the original as `previous`. The runners also leave `completion_type` chaining or release in effect after `COMMIT`, which Slug ends explicitly with `AND NO CHAIN NO RELEASE` ([Persistence #118](https://github.com/Maatify-ltd/php-persistence/issues/118)).
- **Owned discard result.** A callback's rollback request is returned as an ordinary value by the raw runner. Slug returns it only after a confirmed rollback, as [DEC-012](DEC-012_OWNED_ROLLBACK_CONFIRMATION.md) requires.
- **Participation in a Host transaction.** Verified apply and discard require an idle, exclusive connection. Slug joins a transaction the Host has already started, uses `ROLLBACK TO` and `RELEASE` on its own savepoint, and returns a discard result without ending the outer transaction.
- **Matched updates.** Slug's updates are compare-and-swap writes on revision or status under locks, where zero rows is a conflict or invariant failure, not absence. Safe Matched Mutation proves a single unique-key match and does not carry that contract.

## Decision

Retain `PdoTransactionCoordinator` for owned transactions, owned discard, and savepoint participation in a Host transaction. Do not adopt Safe Matched Mutation for Binding, Registry, or result snapshot updates. Keep pagination on the shared API under DEC-013. Reservation, replay, duplicate handling, domain SQL, Scope, Registry, and locks remain owned by Slug.

## Re-evaluation Condition

Re-evaluate when a published, qualified Persistence 1.x release offers all of the following: participation in a transaction already started by the Host on a raw PDO, confirmed savepoint rollback and release with a discard result, a cleanup-failure contract that lets the consumer report an unknown outcome with the original as `previous`, and completion that does not chain or release under any `completion_type`. The consumer requirements are recorded in [Persistence #121](https://github.com/Maatify-ltd/php-persistence/issues/121#issuecomment-7263689243) and adoption is tracked in [Persistence #64](https://github.com/Maatify-ltd/php-persistence/issues/64). A replacement must preserve Host ownership, exception precedence, idempotency, and the R1 and R2 evidence.

## Consequences

- Slug keeps maintaining and testing its coordinator on MySQL and MariaDB, including Host, savepoint, and owned paths.
- The outcome limitation for a stale PDO state after a server rollback remains tracked in [Slug #62](https://github.com/Maatify-ltd/php-slug/issues/62).

## Canonical Contract / Current Owner

[Slug Package Reference §9](../../SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) defines transaction ownership, savepoints, and exception precedence.
