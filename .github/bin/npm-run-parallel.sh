#!/usr/bin/env bash
#
# Runs npm scripts in every workspace that has them, four at a time. Fails if any of them fails.
#
#   npm-run-parallel.sh <script...>

set -euo pipefail

manifests=$( jq -r '.workspaces[] + "/package.json"' package.json )
tasks=''

for script in "$@"; do
	# Unquoted so Bash expands globs like routes/*.
	found=$( jq -r --arg script "$script" 'select( .scripts[ $script ] ) | "\( $script ) \( input_filename | rtrimstr( "/package.json" ) )"' $manifests )
	if [ -z "$found" ]; then
		echo "No workspace has a '$script' script." >&2
		exit 1
	fi
	tasks+="$found"$'\n'
done

# Each task prints its output in one piece when it ends.
printf '%s' "$tasks" | xargs -P 4 -L 1 bash -c '
	status=0
	output=$( npm run "$0" --workspace="$1" 2>&1 ) || status=$?
	printf "::group::%s %s (exit code %s)\n%s\n::endgroup::\n" "$0" "$1" "$status" "$output"
	exit "$status"
'
