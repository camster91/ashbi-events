#!/usr/bin/env bash
# Run every plain PHP test. No WordPress needed.
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
status=0
for test in tests/unit/*-test.php; do
	echo "== ${test}"
	php -d error_reporting=-1 -d display_errors=1 "${test}" || status=1
done
[ "${status}" -eq 0 ] && echo "All unit tests passed." || echo "Some unit tests failed." >&2
exit "${status}"
