#!/usr/bin/env bash

# Reads changed paths from standard input, one per line, and prints whether the macOS
# runtime portability check is relevant: "true" or "false".
#
# Only paths that no stage of the check reads are listed. The check resolves Composer
# dependencies, scans all of src/ and tests/ for the autoloader, and runs focused tests, so
# those directories, tools, and configuration are always relevant. Matching is case-sensitive.
# Every other path, including a new one, makes the check relevant. So does an empty list.
# tools/ci/test-runtime-portability-relevance.php runs the check without the listed files.

set -euo pipefail

relevant=false
count=0
while IFS= read -r path || [[ -n "$path" ]]; do
    count=$((count + 1))
    case "$path" in
        docs/*.md) ;;
        CHANGELOG.md | CONTRIBUTING.md | README.md | README_AR.md | SLUG_PACKAGE_REFERENCE.md) ;;
        schema/mysql/001_slug_rc1.sql | schema/mysql/002_operational_reporting_indexes.sql | schema/mysql/003_registry_lock_projection.sql) ;;
        *)
            relevant=true
            ;;
    esac
done

if ((count == 0)); then
    relevant=true
fi

echo "$relevant"
