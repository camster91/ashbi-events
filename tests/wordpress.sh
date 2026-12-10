#!/usr/bin/env bash
# Run every tests/integration/*.php inside WordPress. Pass the command that reaches WP-CLI:
#   bash tests/wordpress.sh npx --yes @wordpress/env@10 run cli
set -uo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
status=0
for test in tests/integration/*.php; do
	[ -f "${test}" ] || continue
	echo "== ${test}"
	"$@" wp eval-file "wp-content/plugins/ashbi-events/${test}" || status=1
done
exit "${status}"
