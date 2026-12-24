# DEC-023 — Linux Runtime Portability Check

| Field | Value |
|---|---|
| Decision ID | `DEC-023` |
| Status | `ACTIVE` |
| Scope | `/` |
| Concern | Platform and obligation of the runtime portability check |
| Date | `2026-12-24` |
| Decision authority | The repository owner approved the move, including the release condition, on 2026-12-24, as recorded in the [decision and assignment](https://github.com/Maatify-ltd/php-slug/issues/66#issuecomment-8039783581). |
| Supersedes | [DEC-022](DEC-022_MACOS_CHECK_RELEVANCE.md) |

## Context

The runtime portability check provides the runtime-diversity evidence that [DEC-001](DEC-001_BUILTIN_PROFILE_RUNTIME_COMPATIBILITY.md) assigns to CI. It ran on macOS because Homebrew PHP links a newer ICU than the PHP in the other jobs. GitHub often had no free macOS runner, so the required check failed without running. DEC-022 exempted only changes that cannot affect the check, so changes to code and tests remained blocked.

Homebrew provides the same PHP and ICU builds for Linux. Measurements on 2026-12-24:

| CI environment | PHP | ICU | Unicode |
|---|---|---|---|
| [setup-php on `ubuntu-24.04`](https://github.com/Maatify-ltd/php-slug/actions/runs/51626842764) | 8.4.29, 8.5.14, 8.6.1 | 74.2 | 15.1 |
| [Homebrew on `ubuntu-24.04`](https://github.com/Maatify-ltd/php-slug/actions/runs/51625345447) | 8.5.14 | 79.1 | 18.0 |

## Decision

- One runtime portability job runs with Homebrew PHP 8.5 on `ubuntu-24.04`. It replaces the macOS job and keeps all its stages, tests, and the example.
- The job is required on every pull request and every push to `main` or an integration branch. `CI Gate (stable)` accepts only `success` from it. Relevance detection and intentional skips are removed.
- macOS is no longer a condition for CI or release. The exact candidate commit on `main` must still pass Full Applicable CI, including this job, before release.
- Each CI job that verifies its PHP version also records its ICU and Unicode versions. These values are diagnostic and do not limit supported consumers.

## Alternatives Considered

- **Keep DEC-022 and rerun failed jobs.** Code changes and releases would still wait for macOS runners.
- **Keep macOS for releases only.** The same shortage could block a release.
- **Use Intel macOS runners.** Homebrew publishes no Intel macOS bottle for this PHP version.

## Rationale

The check exists to test behavior on another ICU version. Linux provides that difference without depending on macOS runners.

## Consequences

- CI no longer detects defects specific to macOS or arm64. The owner accepts this loss. Running the gate locally on macOS is optional supporting evidence.
- Linux runners can also be unavailable. In that case the gate still fails.
- The difference between the two environments can disappear when either one updates ICU. The recorded versions make that visible, but no gate enforces it.

## Canonical Contract / Current Owner

[Contributing §5](../../CONTRIBUTING.md#5-runtime-portability) describes the check, and `.github/workflows/ci.yml` implements it. DEC-001 and [DEC-008](DEC-008_UNICODE_NFC_CLOSURE.md) remain active.
