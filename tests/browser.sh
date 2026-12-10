#!/usr/bin/env bash
# Run every tests/browser/*.cjs. The words passed in reach WP-CLI, for setting up each test's events.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
status=0
for test in tests/browser/*.cjs; do
	[ -f "${test}" ] || continue
	echo "== ${test}"
	WP_CLI="$*" node "${test}" || status=1
done
exit "${status}"
