# DEC-021 — Wait after a Replay of the Newest Operation

| Field | Value |
|---|---|
| Decision ID | `DEC-021` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Complete participant verification and cross-Scope waits after a replay of the newest keyed operation |
| Date | `2026-12-24` |
| Decision authority | The repository owner accepted alternative 1 with its constraints on 2026-12-24, as recorded in the [approval](https://github.com/Maatify-ltd/php-slug/pull/65#issuecomment-8034761016). |

## Context

A replay must prove that the stored operation has exactly the participants of the request. An older Host snapshot can hide a participant, so the proof needs a locking read of all current rows of the operation.

Under `REPEATABLE READ`, that read also locks the gap after the operation's last row. If the operation is the newest one with an idempotency key, the gap is the end of the index. Every new operation with an idempotency key inserts its participants there and waits.

The [measurements](https://github.com/Maatify-ltd/php-slug/pull/65#issuecomment-8034657320) on MySQL 8.0.36 and MariaDB 12.3.2 found no write-free form of the complete read that avoids this wait.

## Decision

Verify the complete current participant set on every replay with a locking read. No stored role is excluded, and verification never writes to the stored participants, even temporarily.

Accept the resulting wait when all of these conditions hold:

- The replayed operation is the newest one with an idempotency key.
- The replay runs in a Host transaction under `REPEATABLE READ`, with an older or a recent snapshot.
- The waiting mutation is new and has an idempotency key.

The wait lasts until the Host transaction ends or the lock wait timeout expires. The limit applies to MySQL and MariaDB. It does not cover mutations without a key.

[DEC-020](DEC-020_MYSQL_STALE_REPLAY_WAIT.md) and [DEC-019](DEC-019_TRANSACTION_OWNER_WRITE_PROBES.md) remain active and unchanged. On MySQL, both limits can apply to the same replay.

## Alternatives Considered

- **Move a stored participant temporarily to bound the read.** This avoids the wait but updates idempotency evidence. Row triggers and row-based binary logs observe the updates, and a role that sorts after the boundary is missed.
- **Verify only the expected or visible participants.** This avoids the wait but misses an additional stored participant.
- **Change the schema.** This may allow a proof without the lock. It needs a separate design and migration and was not measured.

## Rationale

The integrity of replay evidence and the absence of side effects take priority over fewer waits.

## Consequences

- Hosts should keep transactions that replay requests short.
- The wait existed before the RC.3 concurrency correction. The overall results are not identical to the earlier behavior. On MySQL, a replay that meets the conditions of both decisions blocked 9 of 12 measured mutations, compared with 5 before the correction.
- How often the wait occurs in practice and its behavior under other isolation levels have not been measured.
- The regression runs every mutation, permits a lock wait timeout only within the two accepted limits, and requires every wait to end with the Host transaction.

## Canonical Contract / Current Owner

[Slug Package Reference §9](../../SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) owns the transaction and concurrency contract.
