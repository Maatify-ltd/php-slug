# DEC-017 — Release Candidate Contract Compatibility

| Field | Value |
|---|---|
| Decision ID | `DEC-017` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Compatibility boundary for published RC contracts, PHP constraint, and Stable dependency for shared management pagination |
| Date | `2026-12-24` |
| Decision authority | The repository owner directed on 2026-12-24: «طول ما احنا في rc مسموح بكسر العقود» ("While we are in RC, breaking contracts is allowed"). The policy is recorded in [Slug #58](https://github.com/Maatify-ltd/php-slug/issues/58). The PHP, Persistence, and pagination provisions keep the authority recorded in DEC-016 and DEC-013. |
| Supersedes | [DEC-016](DEC-016_PHP_TECHNICAL_COMPATIBILITY.md) |

## Context

DEC-016 kept the Pre-Stable Compatibility Boundary of DEC-013 for the next release candidate. That boundary permitted a break in a published RC contract only when compatibility could not be preserved, after evaluating alternatives and with owner approval of the specific break. The owner has replaced it with a general permission for the whole RC line.

The adopted [Public Contract Evolution Standard §3.2](../php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) leaves the actual guarantee of a published Pre-Stable contract to the release owner. It still requires each change to be classified, recorded, and documented.

## Decision

### Release Candidate Compatibility Boundary

Until the first Stable release, a release candidate may break a contract published in an earlier release candidate. A break does not require proof of necessity or separate owner approval. Release candidates carry no Stable compatibility guarantee.

Classify each break and record the affected contract and the consumer migration in the [CHANGELOG](../../CHANGELOG.md). This permission ends when the first Stable version is published.

### Provisions Carried Forward from DEC-016 Unchanged

Require PHP `^8.4` and set `config.platform.php` to `8.4.0`, the lowest version it admits. CI verifies that each lane runs a Stable patch of the expected minor and records that patch. It enforces no security patch floor.

Require `maatify/php-persistence ^1.0` for shared management pagination, with `minimum-stability: stable` and `prefer-stable: true`. Record the actual dependency resolution in verification. The external consumer installs Slug through Composer and verifies that the resolved version of Persistence comes from its published distribution.

Retain Slug's management signatures, including the shared `PageRequest` and `PageResultDTO` types. Slug owns the query semantics, mapping, schema and transaction coordination.

## Rationale

The RC line exists to settle the contracts before Stable. Requiring proof and approval for every break slows that work without a Stable guarantee to protect. Recording each break keeps upgrades between release candidates possible.

The reasons for the PHP and Persistence provisions remain in [DEC-016](DEC-016_PHP_TECHNICAL_COMPATIBILITY.md) and [DEC-013](DEC-013_PERSISTENCE_STABLE_PAGINATION.md).

## Consequences

- Consumers of a release candidate must read the CHANGELOG before upgrading to the next one.
- This decision does not reopen other active decisions. Changing one still requires a new record.
- It does not authorize a merge or a release.
- The consequences recorded in DEC-016 for the PHP constraint and for Persistence resolution remain unchanged.

## Canonical Contract / Current Owner

[Slug Package Reference §§3–4, 6.2 and 10](../../SLUG_PACKAGE_REFERENCE.md#3-supported-state-and-installation) defines the installation, runtime and pagination contracts. The [CHANGELOG](../../CHANGELOG.md) records contract breaks and migrations. This record owns the compatibility boundary during the RC line.
