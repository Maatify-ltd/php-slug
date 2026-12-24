# DEC-016 — Technical PHP Compatibility with Stable Persistence

| Field | Value |
|---|---|
| Decision ID | `DEC-016` |
| Status | `SUPERSEDED` |
| Scope | `/` |
| Concern | PHP constraint and Stable dependency for shared management pagination |
| Date | `2026-12-23` |
| Decision authority | The repository owner directed the return to `^8.4` for `1.0.0-rc.3` on 2026-12-23, after the standards upgrade to `00b71f00231aaaca820703f40e429093cfebee2c`. |
| Supersedes | [DEC-013](DEC-013_PERSISTENCE_STABLE_PAGINATION.md) |
| Superseded by | [DEC-017](DEC-017_RC_CONTRACT_COMPATIBILITY.md) |

## Context

Published Slug `1.0.0-rc.2` declares PHP `^8.4`. The unpublished RC.3 tree narrowed it to `>=8.4.27 <8.5.0 || >=8.5.12 <9.0.0`. DEC-013 kept that range because Persistence `1.0.0` required the same security patch floors.

The pinned [Composer Package Standard §15.1](../php-engineering-standards/standards/packages/COMPOSER_PACKAGE_STANDARD.md#151-php-constraint) now defines `require.php` as technical compatibility. A patch minimum needs a documented technical reason, and interpreter security policy belongs to the project that owns the runtime. Slug has no technical reason for the patch floors. Persistence `1.1.0` and `1.2.0` declare `^8.4`.

## Decision

Require PHP `^8.4` and set `config.platform.php` to `8.4.0`, the lowest version it admits. CI verifies that each lane runs a Stable patch of the expected minor and records that patch. It enforces no security patch floor.

Continue to require `maatify/php-persistence ^1.0` for shared management pagination, with `minimum-stability: stable` and `prefer-stable: true`. Record the actual dependency resolution in verification. The external consumer installs Slug through Composer and verifies that the resolved version of Persistence comes from its published distribution.

Retain Slug's management signatures, including the shared `PageRequest` and `PageResultDTO` types. Slug owns the query semantics, mapping, schema and transaction coordination.

The Pre-Stable Compatibility Boundary recorded in DEC-013 continues to apply to the next release candidate, except for its PHP eligibility difference, which no longer exists.

## Consequences

- RC.3 keeps the PHP constraint published in RC.2. Upgrading requires no PHP patch change. Consumers that use the legacy pagination types still need to migrate.
- Persistence `1.0.0` keeps its own patch floors. On a PHP patch below them, Composer selects Persistence `1.1.0` or later.
- The lowest-dependency graph resolves for PHP `8.4.0` and therefore selects Persistence `1.1.0`.
- Host projects select and update their PHP patch under their own security policy.

## Canonical Contract / Current Owner

[Slug Package Reference §§3–4, 6.2 and 10](../../SLUG_PACKAGE_REFERENCE.md#3-supported-state-and-installation) defines the installation, runtime and pagination contracts.
