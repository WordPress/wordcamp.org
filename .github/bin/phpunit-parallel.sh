#!/usr/bin/env bash
#
# Runs every PHPUnit suite in phpunit.xml.dist, split over parallel processes. Each has its own database, WordPress
# copy and temp folder, so they can't see each other's data.
#
#   DB_HOST=127.0.0.1:3306 phpunit-parallel.sh        Runs everything.
#   DB_HOST=127.0.0.1:3306 phpunit-parallel.sh 1/2    Runs the first half, for one of two CI jobs.
#
# Expects Linux, /tmp/wp from install-wp-tests.sh, and a new database server whose root password is `root`.

set -euo pipefail

# Split into roughly equal runtimes. The last shard runs every suite not named here, so new suites are covered.
shards=(
	'WordCamp Groups'
	'WordCamp Groups Network'
	'CampTix,CampTix Activity Tickets,CampTix Visa Letters,Multi-Event Sponsors,Sponsor Vetting,WordCamp Payments'
)

all=$( grep -oE '<testsuite name="[^"]+' phpunit.xml.dist | sed 's/.*name="//' )
named=$( printf '%s\n' "${shards[@]}" | tr ',' '\n' )

# PHPUnit passes when a suite name matches nothing, so a renamed suite would silently stop running.
unknown=$( grep -vxF "$all" <<< "$named" || true )
if [ -n "$unknown" ]; then
	echo "Not in phpunit.xml.dist: $unknown" >&2
	exit 1
fi

shards+=( "$( grep -vxF "$named" <<< "$all" | paste -sd, - )" )

part=${1:-1/1}
total=${#shards[@]}
start=$(( total * ( ${part%/*} - 1 ) / ${part#*/} ))
end=$(( total * ${part%/*} / ${part#*/} ))
shards=( "${shards[@]:$start:$(( end - start ))}" )
if [ ${#shards[@]} -eq 0 ]; then
	echo "Nothing to run for part $part" >&2
	exit 1
fi

root=$( mktemp -d )
pids=()

for i in "${!shards[@]}"; do
	(
		# The bootstrap finds the test library, and keeps its error log, in the temp folder.
		export TMPDIR="$root/$i"
		mkdir "$TMPDIR"
		cp -a /tmp/wp "$TMPDIR/wp"
		sed -i "s:/tmp/wp/:$TMPDIR/wp/:; s/'DB_NAME', '[^']*'/'DB_NAME', 'wcorg_test_$i'/" "$TMPDIR/wp/wordpress-tests-lib/wp-tests-config.php"

		php -r '
			[ $host, $port ] = explode( ":", $argv[1] );
			( new mysqli( $host, "root", "root", "", (int) $port ) )->query( "CREATE DATABASE $argv[2]" );
		' "$DB_HOST" "wcorg_test_$i"

		./public_html/wp-content/mu-plugins/vendor/bin/phpunit -c phpunit.xml.dist --do-not-cache-result --testsuite "${shards[$i]}"
	) > "$root/$i.log" 2>&1 &
	pids+=( $! )
done

status=0

for i in "${!shards[@]}"; do
	result=passed
	if ! wait "${pids[$i]}"; then
		result=failed
	elif ! grep -qE '^(OK|Tests: )' "$root/$i.log"; then
		result='failed: it ran no tests'
	fi

	# Passed shards are folded, so a failure is what shows in the log.
	if [ passed = "$result" ]; then
		echo "::group::${shards[$i]}: $( grep -E '^(OK|Tests: |Time: )' "$root/$i.log" | paste -sd' ' - )"
		cat "$root/$i.log"
		echo '::endgroup::'
	else
		status=1
		cat "$root/$i.log"
		echo "::error::${shards[$i]} $result"
	fi
done

exit "$status"
