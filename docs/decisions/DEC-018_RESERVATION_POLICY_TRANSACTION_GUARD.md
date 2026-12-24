# DEC-018 — Reservation Policy Transaction Guard

| Field | Value |
|---|---|
| Decision ID | `DEC-018` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Transaction continuity across Host reservation policy calls |
| Date | `2026-12-24` |
| Decision authority | The repository owner approved the guard on 2026-12-24: «نفذ الحارس» ("Implement the guard"). The approval and scope are recorded in [Slug #62](https://github.com/Maatify-ltd/php-slug/issues/62#issuecomment-8028460821). |

## Context

Mutations call the Host's `ReservedSlugPolicyInterface` inside their transaction. A policy that queries the injected PDO can become a deadlock victim. The server then rolls back the whole transaction. If the policy swallows that error, the following package writes run in autocommit mode.

The [evaluation of #62](https://github.com/Maatify-ltd/php-slug/issues/62#issuecomment-8028416113) reproduced this through the public API on MySQL 8.0.36 and MariaDB 12.3.2. The mutation raised an exception but left committed partial writes, and some Bindings became unreadable.

## Decision

Call the reservation policy of every mutation inside a guard savepoint on the same connection. Release the savepoint before using the policy's answer. If the release fails, stop the mutation with `SlugTransactionParticipationException`. An exception thrown by the policy propagates under the existing callback rules.

Advisory availability checks do not use the guard because they perform no writes. The public signatures and the transaction coordinator's `run()` contract are unchanged. [DEC-012](DEC-012_OWNED_ROLLBACK_CONFIRMATION.md) and [DEC-015](DEC-015_PACKAGE_TRANSACTION_COORDINATION.md) remain in force.

## Rationale

The server removes a transaction's savepoints when that transaction ends. The release therefore detects the loss even when PDO still reports an active transaction or another transaction has started.

Documentation alone would leave permanent data damage dependent on every Host policy. `PdoOneShotTransactionAttempt` in `maatify/php-persistence` 1.2.0 detects the loss only after the callback, when the partial writes are already committed. It also refuses persistent connections and PDO subclasses that Slug accepts today.

## Consequences

- Each policy call inside a mutation adds two SQL statements.
- A Host transaction that the server ended cannot be recovered. The Host rolls it back and repeats its unit of work.
- The guard does not cover `ClockInterface` or custom profiles. They must not use the injected connection.

## Canonical Contract / Current Owner

[Slug Package Reference §§9, 10.3 and 12](../../SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) defines the transaction, Host, and exception contracts.
