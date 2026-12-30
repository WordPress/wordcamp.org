#!/usr/bin/env bash
#
# Saves and restores what `npm run build` generates, so a job with unchanged sources can skip the build.
#
#   built-assets.sh key            Prints a hash of everything the build reads.
#   built-assets.sh pack <file>    Saves the generated files.
#   built-assets.sh unpack <file>  Restores them.

set -euo pipefail

mapfile -t workspaces < <( jq -r '.workspaces[]' package.json )

case "$1" in
	key)
		# Tests and PHP outside the source folders don't end up in a build.
		git ls-files -s -- .github/bin/{built-assets,npm-run-parallel}.sh .nvmrc package.json package-lock.json "${workspaces[@]}" \
			| awk -F'\t' '$2 !~ /\/tests?(-js)?\// && ( $2 !~ /\.php$/ || $2 ~ /\/(src|source|routes)\// )' \
			| sha256sum | cut -d' ' -f1
		;;

	pack)
		# Ignored files the build created, and tracked ones it rewrote.
		{
			git ls-files -z --others --ignored --exclude-standard -- "${workspaces[@]}" ':!**/node_modules/**'
			git ls-files -z --modified -- "${workspaces[@]}"
		} | tar --null --files-from=- -czf "$2"
		;;

	unpack)
		tar -xzf "$2"
		;;

	*)
		echo "Unknown action: $1" >&2
		exit 1
		;;
esac
