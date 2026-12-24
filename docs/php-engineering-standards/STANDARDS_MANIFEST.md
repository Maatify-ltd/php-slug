# Maatify Engineering Standards Adoption Manifest

## Adoption Record

- **Overall Resolution Status:** `VALID`
- **Adoption Model:** Selective pinned adoption
- **Upstream Repository:** `https://github.com/Maatify-ltd/php-engineering-standards.git`
- **Adoption Commit:** `00b71f00231aaaca820703f40e429093cfebee2c`
- **Adoption Date:** `2026-12-23`
- **Latest Applicability Re-evaluation:** `2026-12-23` against the exact Adoption Commit.
- **Additional Standards:** None
- **Explicit Exceptions/Overrides:** None

## Pinned Adoption Control Set

All files below are copied from the exact Adoption Commit recorded above.

- [Standards Adoption Standard](standards/STANDARDS_ADOPTION_STANDARD_AR.md) — `std-standards-adoption` `5.1.0`
- [Composer Package Profile](standards/profiles/COMPOSER_PACKAGE_PROFILE.md) — `composer-package` `7.0.0`
- [Repository Governance Profile](standards/profiles/REPOSITORY_GOVERNANCE_PROFILE.md) — `repository-governance` `4.0.0`

## Pinned Operational Assets Set

| Kind | Upstream Path | Local Path | SHA-256 |
|---|---|---|---|
| `skill` | `.agents/skills/maatify-contract-verification/SKILL.md` | `.agents/skills/maatify-contract-verification/SKILL.md` | `6f7b90059b85dbe17f8c69971e55bfa407b4107725aed2a4b45f8a186c14749f` |
| `skill` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `.agents/skills/maatify-documentation-verification/SKILL.md` | `ce45de90a2fa4080d572c4ac4bcc684d3d72040f0c071e71d62473e1d67948e8` |
| `skill` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `.agents/skills/maatify-engineering-execution/SKILL.md` | `138ca28005a1a768b3d6389cf58ed1ee3079f43ff2adb4236eb6db30c2fe88e0` |
| `skill` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `.agents/skills/maatify-impact-analysis/SKILL.md` | `082d32d14b258857070061ec14ac4a38c7d19b94da917c63ee390a9b8e4e322b` |
| `skill` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `.agents/skills/maatify-lead-engineering-review/SKILL.md` | `b9656a02d8bb5ab50a08fade597ac87d65fca4c1d1e56ede6a8690dc9aa0d8e1` |
| `skill` | `.agents/skills/maatify-package-development/SKILL.md` | `.agents/skills/maatify-package-development/SKILL.md` | `80b808197e3c7f95dfaa137f5d3240b11a1b129f54c96a6b89f8e0fc6b90edbf` |
| `skill` | `.agents/skills/maatify-release-publication/SKILL.md` | `.agents/skills/maatify-release-publication/SKILL.md` | `ea7f1d20fb0ad0879ed387398618cc811abd7e97382fa48718d7ad285c485c01` |
| `skill` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `.agents/skills/maatify-standards-adoption-upgrade/SKILL.md` | `f37db0afb3f5bfd6ccdb404084eb7c3042b0607a2e3ba05f642b697ebe85c299` |
| `skill` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `.agents/skills/maatify-standards-context-lifecycle/SKILL.md` | `3d6d2fa486bd1a568e219472d66a3cdfa527d38c23731a51cf5177be115a582c` |
| `skill` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `.agents/skills/maatify-strict-release-acceptance/SKILL.md` | `5c14a650bf7babb708faee1206c0f1a57e60f10cefb1b62a370183a0ec6708e7` |
| `skill` | `.agents/skills/maatify-testing-verification/SKILL.md` | `.agents/skills/maatify-testing-verification/SKILL.md` | `0ea05e3527bce426baf31835c792425ae5ff0d72048e3abec4160be333ecbd5d` |
| `deterministic-helper` | `.agents/helpers/maatify-governance-context.php` | `.agents/helpers/maatify-governance-context.php` | `128884b90d195a1e593d1bea92e78f5686e99af55fea0bd4b89dce5731187697` |

## Active Profiles

### Activation 1: `composer-package`

- **Profile Version:** `7.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

### Activation 2: `repository-governance`

- **Profile Version:** `4.0.0`
- **Scope:** `/`
- **Resolution Status:** `VALID`
- **Exception State:** `NONE`

## Resolved Applicable Standards Set

The table records the final Stage 2 result for both activations.

| Standard ID | Version | Local path | Resolution provenance |
|---|---:|---|---|
| `std-package-building` | `7.3.0` | [PACKAGE_BUILDING_STANDARD.md](standards/packages/PACKAGE_BUILDING_STANDARD.md) | Direct requirement of composer-package. Slug owns a reusable PDO/MySQL package, including the schema for scoped slug lifecycle. |
| `std-composer-package` | `11.1.0` | [COMPOSER_PACKAGE_STANDARD.md](standards/packages/COMPOSER_PACKAGE_STANDARD.md) | Direct requirement of composer-package. The Composer manifest is at the standalone package root. |
| `std-ci-workflow` | `10.3.0` | [CI_WORKFLOW_STANDARD.md](standards/packages/CI_WORKFLOW_STANDARD.md) | Direct requirement of composer-package. CI verifies the package, including its database behavior. |
| `std-library-presentation` | `7.1.0` | [LIBRARY_PRESENTATION_STANDARD.md](standards/packages/LIBRARY_PRESENTATION_STANDARD.md) | Direct requirement of composer-package. Slug owns its consumer documentation and distribution presentation. |
| `std-testing` | `5.2.0` | [TESTING_STANDARD.md](standards/testing/TESTING_STANDARD.md) | Direct requirement of composer-package. Slug owns executable canonicalization, lifecycle, and persistence contracts. |
| `std-php-source-documentation` | `1.0.0` | [PHP_SOURCE_DOCUMENTATION_STANDARD.md](standards/php/PHP_SOURCE_DOCUMENTATION_STANDARD.md) | Direct requirement of composer-package. Slug owns maintained PHP source. |
| `std-php-coding-style` | `1.1.0` | [PHP_CODING_STYLE_STANDARD.md](standards/php/PHP_CODING_STYLE_STANDARD.md) | Direct requirement of composer-package. Slug owns maintained PHP source. |
| `std-public-contract-evolution` | `1.2.0` | [PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md](standards/contracts/PUBLIC_CONTRACT_EVOLUTION_STANDARD_AR.md) | Direct requirement of both profiles. Slug has published Pre-Stable consumer contracts in `v1.0.0-rc.1` and `v1.0.0-rc.2`. |
| `std-documentation-lifecycle` | `3.1.1` | [DOCUMENTATION_LIFECYCLE_STANDARD_AR.md](standards/governance/DOCUMENTATION_LIFECYCLE_STANDARD_AR.md) | Direct requirement of both profiles. Slug maintains consumer documents and repository governance records. |
| `std-decision-governance` | `1.1.0` | [DECISION_GOVERNANCE_STANDARD_AR.md](standards/governance/DECISION_GOVERNANCE_STANDARD_AR.md) | Direct requirement of repository-governance. Slug governs durable package decisions. |
| `std-ai-collaboration-workflow` | `14.0.0` | [AI_COLLABORATION_WORKFLOW_AR.md](standards/ai/AI_COLLABORATION_WORKFLOW_AR.md) | Direct requirement of repository-governance. Slug follows the Maatify engineering workflow. |
| `std-github-phase-stack-workflow` | `5.1.0` | [GITHUB_PHASE_STACK_WORKFLOW_AR.md](standards/GITHUB_PHASE_STACK_WORKFLOW_AR.md) | Direct requirement of repository-governance. Slug follows the Maatify GitHub phase workflow. |

## Resolution Summary

Both Profiles activate directly at the standalone package root and neither
inherits another Profile. Stage 1 resolves ten Composer Package requirements
and five Repository Governance requirements. Both reference Documentation
Lifecycle and Public Contract Evolution, giving 13 unique candidates.

Stage 2 excludes External Provider Verification because Slug owns no
provider-specific contract. Its built-in normalization uses PHP extensions,
and its persistence uses Host-supplied PDO and package-owned MySQL tables.
Public Contract Evolution applies because Slug has published Pre-Stable
releases. The 12 applicable Standards listed above include the corresponding
schema, persistence, verification, and contract evolution requirements.
