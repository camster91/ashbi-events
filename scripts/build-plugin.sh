#!/usr/bin/env bash
# Build the release zip: every file in the repository except those listed in
# .distignore, inside an ashbi-events/ folder.
#
# Usage: bash scripts/build-plugin.sh [output-dir]   (default: dist/)
set -euo pipefail

script_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repo_dir="$(cd "${script_dir}/.." && pwd)"
output_dir="${1:-${repo_dir}/dist}"
version="$(sed -n 's/^ \* Version:[[:space:]]*//p' "${repo_dir}/ashbi-events.php" | head -n 1 | tr -d ' ')"

if [[ -z "${version}" ]]; then
    echo "Could not determine plugin version." >&2
    exit 1
fi

if [[ ! -f "${repo_dir}/.distignore" ]]; then
    echo "Missing .distignore." >&2
    exit 1
fi

staging_dir="$(mktemp -d)"
trap 'rm -rf "${staging_dir}"' EXIT

package_dir="${staging_dir}/ashbi-events"
mkdir -p "${package_dir}" "${output_dir}"
output_dir="$(cd "${output_dir}" && pwd)"

rsync -a --exclude-from="${repo_dir}/.distignore" "${repo_dir}/" "${package_dir}/"

archive="${output_dir}/ashbi-events-${version}.zip"
rm -f "${archive}"
(
    cd "${staging_dir}"
    zip -qrX "${archive}" ashbi-events
)

unzip -t "${archive}" >/dev/null
# The shared look list must ship: the plugin cannot render without it.
unzip -l "${archive}" | grep -q 'ashbi-events/assets/ashbi-ui/looks.php' || { echo "Release zip is missing assets/ashbi-ui/looks.php." >&2; exit 1; }
echo "${archive}"
