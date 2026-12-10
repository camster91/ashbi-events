#!/usr/bin/env bash
# Check that the plugin version agrees everywhere it is written down:
# the plugin header, the ASHBEV_VERSION constant, readme.txt "Stable tag" and
# a readme.txt changelog entry. Pass a release tag (v1.2.3 or 1.2.3) to also
# check it matches.
#
# Usage: bash scripts/check-versions.sh [tag]
set -euo pipefail

repo_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
main="${repo_dir}/ashbi-events.php"
readme="${repo_dir}/readme.txt"

header="$(sed -n 's/^ \* Version:[[:space:]]*//p' "${main}" | head -n 1 | tr -d '[:space:]')"
constant="$(sed -n "s/^define( 'ASHBEV_VERSION', '\([^']*\)' );/\1/p" "${main}" | head -n 1)"
stable="$(sed -n 's/^Stable tag:[[:space:]]*//p' "${readme}" | head -n 1 | tr -d '[:space:]')"

status=0
fail() { echo "$1" >&2; status=1; }

[[ -n "${header}" ]] || fail "No Version: line in the plugin header."
[[ "${constant}" == "${header}" ]] || fail "ASHBEV_VERSION (${constant:-missing}) does not match the plugin header (${header})."
[[ "${stable}" == "${header}" ]] || fail "readme.txt Stable tag (${stable:-missing}) does not match the plugin header (${header})."
grep -qxF "= ${header} =" "${readme}" || fail "readme.txt has no changelog entry \"= ${header} =\"."

if [[ $# -gt 0 ]]; then
    tag="${1#v}"
    [[ "${tag}" == "${header}" ]] || fail "Release tag ${1} does not match the plugin version ${header}."
fi

if [[ ${status} -eq 0 ]]; then
    echo "Versions agree: ${header}"
fi
exit ${status}
