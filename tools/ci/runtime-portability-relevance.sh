#!/usr/bin/env bash

# Reads changed paths from standard input, one per line, and prints whether the macOS
# runtime portability check is relevant: "true" or "false".
#
# Only paths that cannot affect that check are listed. Every other path, including an
# unknown one, makes the check relevant. An empty list is also relevant.
# tools/ci/test-runtime-portability-relevance.php proves that the check loads no listed file.

set -euo pipefail

relevant=false
count=0
while IFS= read -r path || [[ -n "$path" ]]; do
    count=$((count + 1))
    case "$path" in
        src/Lifecycle/Consumer/Enum/* | src/Lifecycle/Service/Allocation/* | \
            tests/Unit/Canonicalization/* | tests/Unit/Profile/* | tests/Unit/Validation/* | \
            examples/canonicalization.php)
            relevant=true
            ;;
        *.md | docs/* | schema/* | compose.integration.yml | phpstan.neon | .php-cs-fixer.php) ;;
        src/Facade/* | src/Factory/* | src/Lifecycle/* | examples/*) ;;
        tests/Consumer/* | tests/Integration/* | tests/Support/* | tests/System/* | tests/Unit/*) ;;
        tools/ci/run-integration.sh | tools/ci/*release-artifact* | tools/ci/*per-cs31*) ;;
        *)
            relevant=true
            ;;
    esac
done

if ((count == 0)); then
    relevant=true
fi

echo "$relevant"
