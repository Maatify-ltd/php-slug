#!/usr/bin/env bash
# shellcheck shell=bash
#
# Test-owned release presentation shared by the Release Artifact Verification
# regression tests. Source this file; it defines variables and functions only.
# The values describe a simulated qualification state and never read the
# repository's live release documents, network state, or local tags.

release_fixture_target='1.0.0-rc.3'
release_fixture_install="composer require maatify/php-slug:${release_fixture_target}@RC"

# Writes the qualified presentation of an unpublished release target into a directory.
write_active_release_presentation() {
    local directory="$1"
    local badge_target="${release_fixture_target//-/--}"

    cat > "$directory/SLUG_PACKAGE_REFERENCE.md" <<MARKDOWN
# Slug Release Fixture Reference

## 1. Package Identity and Status

| Field | Current value |
|---|---|
| Exact release target | \`${release_fixture_target}\` |
MARKDOWN
    cat > "$directory/README.md" <<MARKDOWN
# Slug

[![Artifact target](https://img.shields.io/badge/Artifact%20target-${badge_target}-blue.svg)](#publication-state)
[![Install after publication](https://img.shields.io/badge/Install%20after%20publication-${badge_target}%40RC-blue.svg)](#installation)

## Publication State

**Release target:** \`${release_fixture_target}\`, a Pre-Stable Release Candidate.

At qualification, \`${release_fixture_target}\` is unpublished.

## Installation

MARKDOWN
    printf '%s\n' '```bash' "$release_fixture_install" '```' >> "$directory/README.md"
    cat > "$directory/README_AR.md" <<MARKDOWN
# Slug

## حالة النشر

**الإصدار المستهدف:** \`${release_fixture_target}\`، نسخة Release Candidate قبل الإصدار المستقر.

حالة النشر عند التأهيل: \`${release_fixture_target}\` غير منشورة.

## التثبيت

MARKDOWN
    printf '%s\n' '~~~bash' "$release_fixture_install" '~~~' >> "$directory/README_AR.md"
    cat > "$directory/SECURITY.md" <<MARKDOWN
# Security Policy

This artifact targets \`${release_fixture_target}\` as a Pre-Stable Release Candidate.

| Version | Supported |
| --- | --- |
| \`${release_fixture_target}\` pre-release (artifact target) | No |
MARKDOWN
    printf '%s\n' '# Changelog' '' "## ${release_fixture_target}" > "$directory/CHANGELOG.md"
}

release_fixture_inactive_readme=$'# Slug\n\nA consumer-facing package.\n'
release_fixture_inactive_arabic_readme=$'# Slug\n\nمكتبة قابلة لإعادة الاستخدام.\n'
release_fixture_inactive_changelog=$'# Changelog\n\n## [1.0.0-rc.2] - 2026-09-25\n\n## 1.0.0-rc.1 - 2026-09-24\n'

# Writes a presentation with no active release target into a directory.
write_inactive_release_presentation() {
    local directory="$1"

    printf '%s' "$release_fixture_inactive_readme" > "$directory/README.md"
    printf '%s' "$release_fixture_inactive_arabic_readme" > "$directory/README_AR.md"
    printf '%s' "$release_fixture_inactive_changelog" > "$directory/CHANGELOG.md"
}
