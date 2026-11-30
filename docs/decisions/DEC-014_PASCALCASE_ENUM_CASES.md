# DEC-014 — PascalCase Public Enum Cases

| Field | Value |
|---|---|
| Decision ID | `DEC-014` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Case names of the public enums |
| Date | `2026-11-30` |
| Decision authority | The repository owner approved this break for `1.0.0-rc.3` in [Slug #57](https://github.com/Maatify-ltd/php-slug/issues/57#issuecomment-7264176987), under the Pre-Stable compatibility boundary recorded in [DEC-013](DEC-013_PERSISTENCE_STABLE_PAGINATION.md). |
| Supersedes | — |

## Context

The eleven public enums published in `1.0.0-rc.1` and `1.0.0-rc.2` used upper-case case names such as `BindingStatusEnum::ACTIVE`. The adopted [PHP Coding Style Standard](../php-engineering-standards/standards/php/PHP_CODING_STYLE_STANDARD.md) requires every maintained PHP file to conform to PER Coding Style 3.1. [PER Coding Style 3.1 §9](https://github.com/php-fig/per-coding-style/blob/3.1.0/spec.md#9-enumerations) states that enum case declarations MUST use PascalCase capitalization. The PHP Coding Style Standard records no exception for published names. The composed style gate accepted the upper-case names because no rule checked them.

Every case name equalled its backing value. Persisted rows, result snapshots, JSON output, and the package's own reads use the backing value through `->value`, `from()`, and `tryFrom()`. The package never reads a case name or uses native serialization.

## Decision

Rename every public enum case to the PascalCase form of its backing value, for example `ACTIVE` to `Active` and `CURRENT_CANONICAL` to `CurrentCanonical`. Keep every backing value unchanged. Do not keep the upper-case names as aliases.

The supplemental PER-CS verifier rejects enum case names that are not PascalCase. A contract test pins the case names and backing values of every public enum.

## Alternatives Considered

- **Keep the published names with a documented exception.** The owner rejected this. It would leave a permanent violation of the adopted coding style in the public API.
- **Rename and keep the old names as enum constants.** Constants would keep `Enum::ACTIVE` references compiling, but they cannot preserve `->name`, `cases()`, Reflection, or native unserialization of RC.2 values. [Public Contract Evolution](../php-engineering-standards/standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) §5 does not treat an alias as a migration strategy or permit a deprecation for naming. The alias surface would also have to be removed in a second break before Stable.

## Compatibility Impact

Classified `BREAKING` against the published `PUBLISHED_PRE_STABLE` contract of `1.0.0-rc.2`:

- Source references to the upper-case case names no longer compile.
- `->name`, `cases()` names, and Reflection return the PascalCase names.
- Native `unserialize()` of an enum case serialized by RC.2 fails.

Unchanged: backing values, `->value`, `from()`, `tryFrom()`, JSON output, the database schema and stored rows, result snapshots and replay, and method signatures.

## Migration

Replace each upper-case case reference with its PascalCase name. Code that compares or stores `->value` needs no change. Rebuild any value that a consumer cached with native PHP serialization; values stored as `->value` remain valid. The [CHANGELOG](../../CHANGELOG.md) records the consumer-facing change.

## Canonical Contract / Current Owner

[Slug Package Reference §6.3](../../SLUG_PACKAGE_REFERENCE.md#63-dtos-and-enums) defines the public enums and their locked values.
