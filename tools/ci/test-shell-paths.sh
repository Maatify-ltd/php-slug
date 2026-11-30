#!/usr/bin/env bash

set -euo pipefail
unset CDPATH
if [[ $# -ne 0 ]]; then
    echo 'Usage: bash tools/ci/test-shell-paths.sh' >&2
    exit 2
fi

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
# Release Artifact Verification runs on test-owned active and inactive presentations,
# never on the live release documents of this checkout.
# shellcheck source=tools/ci/release-artifact-fixture.sh
source "$repo_root/tools/ci/release-artifact-fixture.sh"
temporary_root="${TMPDIR:-/tmp}"
if [[ "$temporary_root" != /* ]]; then
    temporary_root="./$temporary_root"
fi
temporary_root="$(cd -- "$temporary_root" && pwd -P)"
export TMPDIR="$temporary_root"
scratch="$(mktemp -d "$temporary_root/slug-shell-paths.XXXXXXXX")"
trap 'rm -rf -- "$scratch"' EXIT
export GIT_NO_REPLACE_OBJECTS=1

# Clones the checkout, applies working-tree shell edits and a test-owned release
# presentation, and commits them without changing the real source index.
build_fixture() {
    local fixture="$1"
    local presentation="$2"
    local script_paths=()

    git -c core.hooksPath=/dev/null clone --quiet --shared --no-hardlinks -- "$repo_root" "$fixture"
    for script in run-gate.sh run-integration.sh verify-release-artifact.sh \
        test-release-artifact-active.sh test-release-artifact-inactive.sh release-artifact-fixture.sh \
        install-release-markdown.sh verify-published-artifact.sh; do
        script_paths+=("tools/ci/$script")
        cp "$repo_root/tools/ci/$script" "$fixture/tools/ci/$script"
    done
    "write_${presentation}_release_presentation" "$fixture"
    git -C "$fixture" -c core.autocrlf=false add -- "${script_paths[@]}" README.md README_AR.md CHANGELOG.md \
        SECURITY.md SLUG_PACKAGE_REFERENCE.md
    if ! git -C "$fixture" diff --cached --quiet; then
        git -C "$fixture" -c core.hooksPath=/dev/null -c user.name='Shell Path Fixture' -c user.email='fixture@example.invalid' \
            -c commit.gpgsign=false commit --quiet -m 'Apply synthetic shell path fixture'
    fi
    mkdir -p "$fixture/vendor/path temporary"
}

active_fixture="$scratch/checkout with spaces"
inactive_fixture="$scratch/inactive checkout with spaces"
build_fixture "$active_fixture" active
build_fixture "$inactive_fixture" inactive
active_sha="$(git -C "$active_fixture" rev-parse HEAD)"
inactive_sha="$(git -C "$inactive_fixture" rev-parse HEAD)"
minor="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
caller="$scratch/caller with spaces"
mkdir -p "$caller/path temporary"
failures=0
cases=0

# Require the real command's outcome and reject the reported Composer temp-directory failure.
assert_command() {
    local label="$1"
    local expected="$2"
    shift 2
    local log actual_status=0
    cases=$((cases + 1))
    log="$scratch/case-$cases.log"
    (cd "$working_directory" && CDPATH="$cdpath_value" TMPDIR="$tmp_value" "$@") >"$log" 2>&1 || actual_status=$?
    if ((actual_status == 0)) \
        && { [[ -z "$expected" ]] || grep -Fq -- "$expected" "$log"; } \
        && ! grep -Eq 'PHP temp directory .* does not exist or is not writable' "$log"; then
        printf 'PASS %s\n' "$label"
    else
        failures=$((failures + 1))
        printf 'FAIL %s (exit %s)\n' "$label" "$actual_status" >&2
        cat "$log" >&2
    fi
}

for mode in active inactive; do
    fixture="$active_fixture"
    sha="$active_sha"
    target="$release_fixture_target"
    artifact_marker='RAV=PASS'
    if [[ "$mode" == inactive ]]; then
        fixture="$inactive_fixture"
        sha="$inactive_sha"
        target=''
        artifact_marker='Release Artifact Verification is not applicable. No release target is active.'
    fi
    for invocation in relative absolute; do
        working_directory="$caller"
        script_prefix="$fixture/"
        relative_tmp='path temporary'
        if [[ "$invocation" == relative ]]; then
            working_directory="$fixture"
            script_prefix=''
            relative_tmp='vendor/path temporary'
        fi
        for cdpath_mode in empty populated; do
            cdpath_value=''
            if [[ "$cdpath_mode" == populated ]]; then
                cdpath_value=".:$scratch"
            fi
            for tmp_mode in absolute relative; do
                tmp_value="$working_directory/$relative_tmp"
                if [[ "$tmp_mode" == relative ]]; then
                    tmp_value="$relative_tmp"
                fi
                assert_command "php-runtime mode=$mode invocation=$invocation CDPATH=$cdpath_mode TMPDIR=$tmp_mode" '' \
                    bash "${script_prefix}tools/ci/run-gate.sh" php-runtime "$minor"
                assert_command "release-artifact mode=$mode invocation=$invocation CDPATH=$cdpath_mode TMPDIR=$tmp_mode" "$artifact_marker" \
                    bash "${script_prefix}tools/ci/run-gate.sh" release-artifact "$sha" "$target"
            done
        done

        # These entry points must work directly, without run-gate.sh repairing their environment first.
        cdpath_value=".:$scratch"
        for tmp_mode in absolute relative; do
            tmp_value="$working_directory/$relative_tmp"
            if [[ "$tmp_mode" == relative ]]; then
                tmp_value="$relative_tmp"
            fi
            # The regression suites build their own fixtures, so one checkout covers them.
            if [[ "$mode" == active ]]; then
                assert_command "direct-active invocation=$invocation TMPDIR=$tmp_mode" 'Release Artifact Verification active regression passed (' \
                    bash "${script_prefix}tools/ci/test-release-artifact-active.sh"
                assert_command "direct-inactive invocation=$invocation TMPDIR=$tmp_mode" 'Release Artifact Verification inactive regression passed (' \
                    bash "${script_prefix}tools/ci/test-release-artifact-inactive.sh"
            fi
            assert_command "direct-archive mode=$mode invocation=$invocation TMPDIR=$tmp_mode" "$artifact_marker" \
                bash "${script_prefix}tools/ci/verify-release-artifact.sh" "$sha" "$target"
        done
    done
done
printf 'Shell path regression: %s cases; %s failures.\n' "$cases" "$failures"
((failures == 0))
