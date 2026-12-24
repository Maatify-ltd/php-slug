# DEC-013 — Stable Persistence for Management Pagination

| Field | Value |
|---|---|
| Decision ID | `DEC-013` |
| Status | `SUPERSEDED` |
| Scope | `/` |
| Concern | Stable dependency for shared management pagination |
| Date | `2026-11-29` |
| Decision authority | The repository owner directed the Stable dependency transition in [Slug #56](https://github.com/Maatify-ltd/php-slug/issues/56#issuecomment-7247868010) and accepted the documented PHP and pagination compatibility differences for the next RC. |
| Supersedes | [DEC-010](DEC-010_PERSISTENCE_RC2_PAGINATION_TRIAL.md) |
| Superseded by | [DEC-016](DEC-016_PHP_TECHNICAL_COMPATIBILITY.md) |

## Context

The temporary pre-release trial ended when `maatify/php-persistence` published Stable `1.0.0`. The [GitHub release](https://github.com/Maatify-ltd/php-persistence/releases/tag/v1.0.0), [Packagist metadata](https://repo.packagist.org/p2/maatify/php-persistence.json) and [published artifact verification](https://github.com/Maatify-ltd/php-persistence/issues/88#issuecomment-7246275845) identify source and distribution revision `c6aeab8863aa34a43387d0698c42e50841cfa263`.

## Decision

Require `maatify/php-persistence ^1.0` for shared management pagination. Keep `minimum-stability: stable` and `prefer-stable: true`. Record the actual dependency resolution in verification. The external consumer installs Slug through Composer and verifies that the resolved version of Persistence comes from its published distribution.

Keep the PHP eligibility already declared by Slug main because the Stable dependency requires the same security floors. Retain Slug's management signatures from main, including the shared `PageRequest` and `PageResultDTO` types. Slug owns the query semantics, mapping, schema and transaction coordination. The eligibility of other shared PDO mechanisms is evaluated per operation under [Slug #56](https://github.com/Maatify-ltd/php-slug/issues/56).

## Pre-Stable Compatibility Boundary

For the next Slug release candidate, the owner permits a necessary break in a published RC contract when compatibility cannot be achieved while meeting the required change. Evaluate compatible alternatives first. Record the exact affected contract, the reason compatibility cannot be preserved, and the consumer migration before accepting a necessary break. This decision records approval for the PHP eligibility and pagination differences described here for the next RC.

## Consequences

- Upgrading from published Slug RC.2 requires a supported PHP patch and migration of consumers that use the legacy pagination types. The versioned release and its own dependency graph remain available.
- Consumers of the former untagged trial may need to rebuild cached native serialized sort-direction values. The [Package Reference](../../SLUG_PACKAGE_REFERENCE.md#pagination-upgrade) records the consumer-facing changes.

## Canonical Contract / Current Owner

[Slug Package Reference §§3–4, 6.2 and 10](../../SLUG_PACKAGE_REFERENCE.md#3-supported-state-and-installation) defines the installation, runtime and pagination contracts.
