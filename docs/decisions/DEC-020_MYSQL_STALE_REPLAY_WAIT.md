# DEC-020 — MySQL Wait after a Stale Replay

| Field | Value |
|---|---|
| Decision ID | `DEC-020` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Cross-Scope waits after an idempotent replay from an older Host snapshot |
| Date | `2026-12-24` |
| Decision authority | The repository owner accepted option A with its constraints on 2026-12-24. The [approval record](https://github.com/Maatify-ltd/php-slug/pull/65#issuecomment-8033449427) quotes the owner and lists the constraints. |

## Context

A Host transaction can start reading before another session executes a request for the first time. When the Host then sends the same request, the first execution is hidden from its snapshot. The package can find it through the Binding's History, unless the Binding itself is hidden or the first execution wrote no History. In those two cases only a duplicate insert reveals it.

MySQL keeps the locks of that discarded insert at the end of the index until the Host transaction ends. New rows in other Scopes are inserted at the same place, so they wait.

The regression covers six first executions in two Scope orders. The [measurements](https://github.com/Maatify-ltd/php-slug/pull/65#issuecomment-8033244329) before the correction show waits in 12 of 12 cases on MySQL 8.0.36 and MariaDB 12.3.2. After it, waits remain in 10 of 12 cases on MySQL and in none on MariaDB.

## Decision

Accept the remaining wait on MySQL only when both conditions hold:

- The Host snapshot is older than the first execution.
- The first execution created the Binding, or it had an idempotency key and changed nothing.

Mutations in other Scopes can then wait until the Host transaction ends or their lock wait timeout expires. The limit does not extend to MariaDB, other operations, or other conditions.

The replay must still return the first result, reject a different request, verify every current participant and role, and leave no additional rows.

## Alternatives Considered

- **Lock the slug key before the Binding.** This changes the lock order, covers only the case of a new Binding, and can add deadlocks on the same Binding.
- **Add permanent markers for hidden rows.** This needs a new migration, which is outside the approved scope.

## Rationale

The two conditions existed before the correction, and the result stays correct. Removing them needs a change to the lock order or the schema. How often they occur in practice has not been measured.

## Consequences

- The ten cases are not fixed. Hosts should keep transactions that replay requests short.
- The regression permits a lock wait timeout in the accepted cases and requires no wait in the others. It does not require the wait, so a server improvement does not break the contract.

## Canonical Contract / Current Owner

[Slug Package Reference §9](../../SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) owns the transaction and concurrency contract. [DEC-019](DEC-019_TRANSACTION_OWNER_WRITE_PROBES.md) remains active for write probes.
