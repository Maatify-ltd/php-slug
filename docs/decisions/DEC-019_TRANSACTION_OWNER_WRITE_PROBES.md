# DEC-019 — Write Probes by Transaction Owner

| Field | Value |
|---|---|
| Decision ID | `DEC-019` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | PDO capability verification and advisory availability reads |
| Date | `2026-12-24` |
| Decision authority | The repository owner approved this decision with its constraints on 2026-12-24. The [approval record](https://github.com/Maatify-ltd/php-slug/pull/65#issuecomment-8032194067) quotes the owner and lists the constraints. The [acceptance record](https://github.com/Maatify-ltd/php-slug/pull/60#issuecomment-8030179413) defines F12. The read-side provisions keep the authority recorded in DEC-009. |
| Supersedes | [DEC-009](DEC-009_READ_SAFE_PDO_OBSERVATION.md) |

## Context

DEC-009 required the same rollback-protected write probes before the first mutation, whoever owned the transaction. Inside a Host transaction those probes insert rows and roll back to a savepoint. InnoDB does not release the locks at that point. They include the end of the index where every new Scope or Binding is inserted, so another session's first mutation waited until the Host transaction ended. This was reproduced on MySQL 8.0.36 and MariaDB 12.3.2.

A resulting lock timeout was also reported as an incompatible schema.

## Decision

When the package owns the transaction, run the full write probes in a separate transaction and roll it back before the mutation starts.

Inside a Host transaction, do not run a probe that rolls back an inserted row. Verify the write structure, savepoint support, and session settings. Prove duplicate rejection by inserting the primary key of the permanent Schema 003 marker. Cache the two results separately, so that the full probes still run at the first mutation in a package-owned transaction.

Protect that insert with a savepoint. If the server accepts the row, or any other error is thrown during the insert, roll back to the savepoint before reporting the failure. Never end the Host transaction and never leave a probe row in it.

Let lock wait timeouts (`1205`) and deadlocks (`1213`) raised during verification propagate as the original PDO exception. If the package cannot confirm the cleanup of its own probe, raise `SlugTransactionParticipationException` with the probe failure as `previous`. Do not retry.

### Provisions Carried Forward from DEC-009 Unchanged

Separate read-only connection and schema metadata validation from write verification. Public queries neither write package rows nor start, savepoint, commit, or roll back transactions. Check the session's current-locking-read requirement before every mutation.

PDO availability uses the consistent Scope, claim, and owner observation used by resolution. It retains profile validation and real owner-invariant failures, without acquiring lifecycle locks or opening another connection.

## Alternatives Considered

- **Keep the probes and document the wait.** A PHP application commonly creates one engine per request. Its first mutations in Host transactions would run one at a time across the whole installation.
- **Change where the probe inserts its rows.** Generated identities always fall at the end of the primary key, so the lock remains.

## Rationale

A rejected primary key inserts no row and takes only a shared lock on one permanent record. It still exercises the server's duplicate handling and message format, which claim conflicts depend on.

## Consequences

- A Host transaction no longer receives direct proof of foreign-key rejection. It relies on the verified foreign-key topology, InnoDB tables, and `foreign_key_checks=ON`. Slug's own checks remain in place for every mutation.
- SELECT-only queries and queries inside a Host READ ONLY transaction keep working. Read validation does not claim to prove write privileges or constraint enforcement.
- Availability remains advisory. The unique Registry constraint remains the final claim authority.

## Canonical Contract / Current Owner

[Slug Package Reference §§9, 10 and 12](../../SLUG_PACKAGE_REFERENCE.md#9-persistence-transactions-and-concurrency) owns the PDO, transaction, consistent-observation, and exception contracts. [DEC-006](DEC-006_PDO_SESSION_COMPATIBILITY.md) remains active for Host session requirements.
