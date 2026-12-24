# DEC-022 — macOS Check Relevance

| Field | Value |
|---|---|
| Decision ID | `DEC-022` |
| Status | `SUPERSEDED` |
| Scope | `/` |
| Concern | When a pull request requires the macOS runtime portability check |
| Date | `2026-12-24` |
| Decision authority | The repository owner directed a solution for the runner shortage on 2026-12-24. The [approval record](https://github.com/Maatify-ltd/php-slug/issues/66#issuecomment-8037409823) quotes the owner and explains why Model B replaced the first proposal. The [Lead review](https://github.com/Maatify-ltd/php-slug/pull/67#issuecomment-8037785826) accepted Model B in principle and required this record. |
| Superseded by | [DEC-023](DEC-023_LINUX_RUNTIME_PORTABILITY.md) |

## Context

`CI Gate (stable)` required the macOS check on every pull request. GitHub sometimes assigns no macOS runner and ends the job after about 15 minutes without running a step. The gate then fails although no test failed. The [tracking issue](https://github.com/Maatify-ltd/php-slug/issues/66) records the measurements.

## Decision

Use Model B from the adopted [CI Workflow Standard](../php-engineering-standards/standards/packages/CI_WORKFLOW_STANDARD.md) §3 for this check only:

- The workflow always starts and detects relevance from the changed paths.
- A pull request skips the macOS job only when every changed path is listed as irrelevant. A path qualifies only if no stage of the check reads it.
- Every other path requires the job. This includes unknown paths and everything under `src/` and `tests/`, because the check scans both directories for the autoloader.
- Every push to `main` or an integration branch requires the job.
- A required job fails the gate if it fails, is cancelled, gets no runner, or is skipped. A failed or unclear detector also fails the gate.

The release rule is unchanged. The exact candidate commit on `main` must pass the macOS check before release.

## Alternatives Considered

- **Pass the gate when GitHub assigns no runner.** §16 of the standard forbids a gate from hiding an unsuccessful required job.
- **Exclude directories whose files the tests do not load.** A Linux trace does not cover the other stages of the check or a case-insensitive file system.
- **Use another hosted macOS label.** Public reports show the same shortage on the other arm64 labels.
- **Use a self-hosted runner.** The repository is public, so external pull requests could run code on it.

## Rationale

The check protects behavior that depends on the platform's Unicode libraries. A narrow list keeps that protection and avoids waiting for a runner when the change cannot affect the result.

## Consequences

- Few pull requests skip the job. A change that requires it can still wait for a runner and need a rerun.
- Adding a path to the list requires proof that no stage of the check reads it. The regression in `latest-quality` runs every stage without the listed files.

## Canonical Contract / Current Owner

[Contributing §5](https://github.com/Maatify-ltd/php-slug/blob/e23c2013efa7fbe06d0a75c33bbc6a0832ca451e/CONTRIBUTING.md#5-macos-runtime-portability) describes the rule. `.github/workflows/ci.yml` and `tools/ci/runtime-portability-relevance.sh` implement it. [DEC-001](DEC-001_BUILTIN_PROFILE_RUNTIME_COMPATIBILITY.md) remains active for runtime compatibility.
