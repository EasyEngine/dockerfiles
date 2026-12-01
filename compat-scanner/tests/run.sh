#!/usr/bin/env bash
# Fixture test for the compat-scanner image: runs it with the flags EE uses and checks the results.
# Usage: tests/run.sh [image]   (default easyengine/compat-scanner:test)
set -euo pipefail

IMAGE=${1:-easyengine/compat-scanner:test}
HERE=$(cd "$(dirname "$0")" && pwd)
WORK=$(mktemp -d "${TMPDIR:-/tmp}/compat-scanner-test.XXXXXX")
RES="$WORK/results"
mkdir -p "$RES"
# shellcheck source=fixture.sh
. "$HERE/fixture.sh"

cleanup() { chmod -R u+rwX "$WORK" 2>/dev/null || true; rm -rf "$WORK" 2>/dev/null || sudo rm -rf "$WORK"; }
[ -n "${KEEP:-}" ] || trap cleanup EXIT

# EE's out dir is 0700 and owned by 33; without root a world-writable dir stands in for it.
new_out() {
	local d="$WORK/out-$1"
	mkdir -p "$d"
	if [ "$(id -u)" = 0 ]; then chown 33:33 "$d" && chmod 0700 "$d"; else chmod 0777 "$d"; fi
	echo "$d"
}

tree_sum() { (cd "$1" && find . -printf '%p %s %T@ %m\n' | LC_ALL=C sort | md5sum | cut -d' ' -f1); }

# Entrypoint memory override: ENTRY_MEMORY=4M scan ... runs the script with that limit.
entry() {
	if [ -n "${ENTRY_MEMORY:-}" ]; then
		echo --entrypoint php "$IMAGE" -d "memory_limit=$ENTRY_MEMORY" /opt/compat-scanner/bin/compat-scanner.php
	else
		echo "$IMAGE"
	fi
}

# The env site-command v3.11.2 passes: COMPAT_SERVED is the scan path unless the caller's own -e follows.
# OLD_CALL=1 calls the way v3.11.1 does, with none of it.
v2_env() { [ -n "${OLD_CALL:-}" ] || printf -- '-e COMPAT_SERVED=%s' "$1"; }

# The --mount arguments among docker args, for the manifest check to see the same tree.
mounts_of() { while [ $# -gt 0 ]; do [ "$1" = --mount ] && printf '%s\n' --mount "$2"; shift; done; }

# scan <name> <app> <type> <path> <version> <timeout> [docker args...]
scan() {
	local name=$1 app=$2 type=$3 path=$4 ver=$5 timeout=$6
	shift 6
	local out rc=0 mounts
	mapfile -t mounts < <(mounts_of "$@")
	out=$(new_out "$name")
	# OUT_DIR_AT=report.json: a directory already there, so publishing the report fails.
	if [ -n "${OUT_DIR_AT:-}" ]; then mkdir "$out/$OUT_DIR_AT" && chmod 0777 "$out/$OUT_DIR_AT"; fi
	# The outer timeout keeps a hanging scan from blocking the test run.
	# shellcheck disable=SC2046
	timeout 900 docker run --rm --init --name "ee-php-compat-test-$name" \
		--network none --read-only --tmpfs /tmp:size=64m \
		--cap-drop ALL --security-opt no-new-privileges --pids-limit 64 \
		--memory 2g --memory-swap 2g --cpus 1 --cpu-shares 256 \
		--user 33:33 \
		-e COMPAT_SITE=fixture.test -e COMPAT_IMAGE="$IMAGE" -e COMPAT_MANIFEST="${MANIFEST-1}" $(v2_env "$path") "$@" \
		--mount "type=bind,src=$(realpath "$app"),dst=/var/www,readonly" \
		--mount "type=bind,src=$out,dst=/out" \
		$(entry) scan "$type" "$path" "$ver" "$timeout" > "$RES/$name.stdout" 2> "$RES/$name.stderr" || rc=$?
	docker rm -f "ee-php-compat-test-$name" > /dev/null 2>&1 || true
	echo "$rc" > "$RES/$name.rc"
	if [ -f "$out/report.json" ]; then cp "$out/report.json" "$RES/$name.report.json"; fi
	# The manifest against the tree it describes, with the manifest's own rules (tests/manifest-check.php): as uid 33,
	# and as root with the default capabilities (DAC_OVERRIDE), which walks what uid 33 can't, as EE does.
	if [ -f "$out/manifest.json" ]; then
		cp "$out/manifest.json" "$RES/$name.manifest.json"
		local who
		for who in 33 0; do
			docker run --rm --network none --read-only --user "$who:$who" \
				--mount "type=bind,src=$(realpath "$app"),dst=/var/www,readonly" "${mounts[@]}" \
				--mount "type=bind,src=$out/manifest.json,dst=/m.json,readonly" \
				--mount "type=bind,src=$HERE/manifest-check.php,dst=/t/manifest-check.php,readonly" \
				--entrypoint php "$IMAGE" /t/manifest-check.php /m.json > "$RES/$name.mcheck$( [ "$who" = 0 ] && echo -root )" 2>&1 || true
		done
	fi
	(cd "$out" && find . -mindepth 1 | LC_ALL=C sort) > "$RES/$name.outdir" 2>/dev/null || sudo sh -c "cd '$out' && find . -mindepth 1" > "$RES/$name.outdir"
	echo "scan $name: rc=$rc $(head -c 300 "$RES/$name.stdout")"
}

# PID of the container's PHPCS process, if one is running.
phpcs_pid() { docker top "$1" -o pid,args 2>/dev/null | awk '$2 ~ /\/php$/ && /php_codesniffer\/bin\/phpcs/ { print $1; exit }'; }

# during <name> <command...>: runs the command while scan <name> (COMPAT_DEBUG=1) is in its first PHPCS run, so
# after the listing, with the container paused; writes ok or why not to $RES/<name>.sync.
during() {
	local name=$1
	shift
	(
		set +e
		c="ee-php-compat-test-$name" res="no PHPCS run seen"
		for _ in $(seq 1 1200); do
			[ -e "$RES/$name.rc" ] && break
			pid=$(phpcs_pid "$c")
			if [ -n "$pid" ]; then
				res="PHPCS run $pid ended before the pause"
				if docker pause "$c" > /dev/null 2>&1; then
					# Still the same run and no batch finished yet: the next file isn't checked before the change.
					if [ "$(phpcs_pid "$c")" = "$pid" ] && ! grep -q '] batch ' "$RES/$name.stderr"; then
						if "$@"; then res=ok; else res="command failed"; fi
					fi
					docker unpause "$c" > /dev/null 2>&1
				fi
				break
			fi
			sleep 0.05
		done
		echo "$res" > "$RES/$name.sync"
	) &
}

switch_release() { ln -sfn releases/B "$1/htdocs/current.new" && mv -T "$1/htdocs/current.new" "$1/htdocs/current"; }
grow_file() { echo 'each( $a );' >> "$1"; }

# estimate <name> <app> <type> <path> <version> [docker args...]
estimate() {
	local name=$1 app=$2 type=$3 path=$4 ver=$5 rc=0
	shift 5
	# shellcheck disable=SC2046
	docker run --rm --init \
		--network none --read-only --tmpfs /tmp:size=64m \
		--cap-drop ALL --security-opt no-new-privileges --pids-limit 64 \
		--memory 2g --memory-swap 2g --cpus 1 --cpu-shares 256 \
		--user 33:33 \
		-e COMPAT_SITE=fixture.test $(v2_env "$path") "$@" \
		--mount "type=bind,src=$(realpath "$app"),dst=/var/www,readonly" \
		$(entry) estimate "$type" "$path" "$ver" 120 > "$RES/$name.stdout" 2> "$RES/$name.stderr" || rc=$?
	echo "$rc" > "$RES/$name.rc"
	echo "estimate $name: rc=$rc $(head -c 300 "$RES/$name.stdout")"
}

wp_fixture "$WORK/wp" 1 1
wp_fixture "$WORK/wp-clean" 0 0
wp_fixture "$WORK/wp-null" 0 1
php_fixture "$WORK/php"
oom_fixture "$WORK/oom"
flood_fixture "$WORK/flood"
wide_fixture "$WORK/wide"
wpcfg_fixture "$WORK/wpcfg-dir" dir
wpcfg_fixture "$WORK/wpcfg-parent" parent
php_release_fixture "$WORK/php-rel" real
php_release_fixture "$WORK/php-rel-link" link
switch_fixture "$WORK/switch"
changed_fixture "$WORK/changed"
locked_root_fixture "$WORK/rootlock"
bigmsg_fixture "$WORK/bigmsg"
mkdir -p "$WORK/empty/htdocs" && chmod -R a+rX "$WORK/empty"

before=$(tree_sum "$WORK/wp")
scan full "$WORK/wp" wp /var/www/htdocs/current 8.4 600
scan clean "$WORK/wp-clean" wp /var/www/htdocs/current 8.4 600
scan null "$WORK/wp-null" wp /var/www/htdocs/current 8.4 600
scan batchmem "$WORK/wp" wp /var/www/htdocs/current 8.4 600 -e COMPAT_BATCH_MEMORY=8M -e COMPAT_FILE_MEMORY=448M
scan filemem "$WORK/wp" wp /var/www/htdocs/current 8.4 600 -e COMPAT_BATCH_MEMORY=8M -e COMPAT_FILE_MEMORY=8M -e COMPAT_RETRY_MEMORY=448M
scan allmem "$WORK/wp" wp /var/www/htdocs/current 8.4 600 -e COMPAT_BATCH_MEMORY=8M -e COMPAT_FILE_MEMORY=8M -e COMPAT_RETRY_MEMORY=8M
scan timeout "$WORK/wp" wp /var/www/htdocs/current 8.4 1 -e COMPAT_BATCH_SIZE=1
scan php "$WORK/php" php /var/www/htdocs/public 8.4 600
scan nocode "$WORK/empty" wp /var/www/htdocs 8.4 600
scan badargs "$WORK/wp" wp /etc 8.4 600
estimate est "$WORK/wp" wp /var/www/htdocs/current 8.4
estimate est-php "$WORK/php" php /var/www/htdocs/public 8.4
estimate est-80 "$WORK/wp" wp /var/www/htdocs/current 8.0
estimate est-nocode "$WORK/empty" wp /var/www/htdocs 8.4

# wp-config.php: the one WordPress loads, as component other/wp-config.php.
scan wpcfg-dir "$WORK/wpcfg-dir" wp /var/www/htdocs 8.4 600
scan wpcfg-parent "$WORK/wpcfg-parent" wp /var/www/htdocs 8.4 600
# php CI/CD layout: only the live release; a symlinked releases/ isn't the layout.
scan php-rel "$WORK/php-rel" php /var/www/htdocs/current/public 8.4 600
estimate est-php-rel "$WORK/php-rel" php /var/www/htdocs/current/public 8.4
scan php-rel-link "$WORK/php-rel-link" php /var/www/htdocs/current/public 8.4 600
relshared_fixture "$WORK/relshared"
scan relshared "$WORK/relshared" php /var/www/htdocs/current/public 8.4 600

# A deploy re-points current mid-scan: no verdict. A file that grows before its batch: checked as it is now.
during switch switch_release "$WORK/switch"
scan switch "$WORK/switch" php /var/www/htdocs/current/public 8.4 600 -e COMPAT_BATCH_SIZE=1 -e COMPAT_DEBUG=1
wait || true
during changed grow_file "$WORK/changed/htdocs/wp-content/plugins/p/z.php"
scan changed "$WORK/changed" wp /var/www/htdocs 8.4 600 -e COMPAT_BATCH_SIZE=1 -e COMPAT_DEBUG=1
wait || true
stat -c %s "$WORK/changed/htdocs/wp-content/plugins/p/"*.php | awk '{ s += $1 } END { print s }' > "$RES/changed.bytes"
# A root uid 33 can't reach isn't no_code_found; a report that can't be published is a tool_error.
scan rootlock "$WORK/rootlock" wp /var/www/htdocs 8.4 600
estimate est-rootlock "$WORK/rootlock" wp /var/www/htdocs 8.4
OUT_DIR_AT=report.json scan reportdir "$WORK/empty" wp /var/www/htdocs 8.4 600
# A message longer than the reader's line limit is cut, not a failed scan.
# 7.4: no lint, which would stop at the parse error PHP 7 gives that line.
scan bigmsg "$WORK/bigmsg" wp /var/www/htdocs 7.4 600
# Estimate settings: non-finite, and a range that doesn't contain the estimate.
estimate est-inf "$WORK/wp" wp /var/www/htdocs/current 8.4 -e COMPAT_SECONDS_PER_BATCH=1e309
estimate est-factors "$WORK/wp" wp /var/www/htdocs/current 8.4 -e COMPAT_LOW_FACTOR=2 -e COMPAT_HIGH_FACTOR=0.5

# A kernel OOM kill of PHPCS (container limit below PHP's) is reason memory.
scan oom "$WORK/oom" wp /var/www/htdocs 8.4 600 --memory 300m --memory-swap 300m \
	-e COMPAT_BATCH_MEMORY=8M -e COMPAT_FILE_MEMORY=8M -e COMPAT_RETRY_MEMORY=4G -e COMPAT_DEBUG=1
# The entrypoint streams findings and the file list: small memory, many findings or files.
ENTRY_MEMORY=12M scan flood "$WORK/flood" wp /var/www/htdocs 8.4 600
ENTRY_MEMORY=8M estimate wide-est "$WORK/wide" wp /var/www/htdocs 8.4
# A fatal error still prints one tool_error document.
ENTRY_MEMORY=4M scan fatal "$WORK/wide" wp /var/www/htdocs 8.4 600
# Report size cap: PHPCS's own output (SIGXFSZ) and the spool.
scan flood-cap "$WORK/flood" wp /var/www/htdocs 8.4 600 -e COMPAT_REPORT_MAX=1024 -e COMPAT_DEBUG=1
scan full-cap "$WORK/wp" wp /var/www/htdocs/current 8.4 600 -e COMPAT_REPORT_MAX=100000
scan wide-cap "$WORK/wide" wp /var/www/htdocs 8.4 600 -e COMPAT_REPORT_MAX=100000
# Estimate deadline hit while calibrating; a version with a trailing newline.
estimate est-timeout "$WORK/wp" wp /var/www/htdocs/current 8.4 -e COMPAT_ESTIMATE_TIMEOUT=1
estimate badver "$WORK/wp" wp /var/www/htdocs/current $'8.4\n'

# Scope: everything in the WordPress directory but core; php code beside htdocs; roots behind bad links.
wpscope_fixture "$WORK/wpscope"
wpmoved_fixture "$WORK/wpmoved"
badlink_fixture "$WORK/wplink-dangling" wp /var/www/nowhere
badlink_fixture "$WORK/wplink-out" wp /etc
badlink_fixture "$WORK/phplink-dangling" php /var/www/nowhere
phpbeside_fixture "$WORK/phpbeside"
nohtdocs_fixture "$WORK/nohtdocs" missing
nohtdocs_fixture "$WORK/badhtdocs" dangling
bedrock_fixture "$WORK/bedrock"
scan wpscope "$WORK/wpscope" wp /var/www/htdocs 8.4 600
estimate est-wpscope "$WORK/wpscope" wp /var/www/htdocs 8.4
scan wpmoved "$WORK/wpmoved" wp /var/www/htdocs 8.4 600
scan wplink-dangling "$WORK/wplink-dangling" wp /var/www/htdocs 8.4 600
scan wplink-out "$WORK/wplink-out" wp /var/www/htdocs 8.4 600
scan phplink-dangling "$WORK/phplink-dangling" php /var/www/htdocs 8.4 600
scan phpbeside "$WORK/phpbeside" php /var/www/htdocs 8.4 600
# Without a usable htdocs, the code beside it, the mounts and the prepend targets are still checked.
for n in nohtdocs badhtdocs; do
	scan "$n" "$WORK/$n" php /var/www/htdocs 8.4 600 --mount "type=bind,src=$WORK/$n-mnt,dst=/mnt/lib,readonly" \
		-e COMPAT_EXTRA_ROOTS=/mnt/lib -e COMPAT_REQUIRE=/usr/local/x.php
done
phpdeep_fixture "$WORK/phpdeep"
scan phpdeep "$WORK/phpdeep" php /var/www/htdocs 8.4 600
estimate est-phpbeside "$WORK/phpbeside" php /var/www/htdocs 8.4
# Bedrock scanned from its project root: config/, vendor/ and web/ but not core.
scan bedrock "$WORK/bedrock" wp /var/www/htdocs 8.4 600

# A full /out: a tool_error, not a quietly incomplete result.
rc=0
docker run --rm --init --network none --read-only --tmpfs /tmp:size=64m \
	--cap-drop ALL --security-opt no-new-privileges --pids-limit 64 \
	--memory 2g --memory-swap 2g --cpus 1 --user 33:33 \
	--mount "type=bind,src=$(realpath "$WORK/flood"),dst=/var/www,readonly" \
	--mount type=tmpfs,dst=/out,tmpfs-size=262144,tmpfs-mode=1777 \
	"$IMAGE" scan wp /var/www/htdocs 8.4 600 > "$RES/fullout.stdout" 2> "$RES/fullout.stderr" || rc=$?
echo "$rc" > "$RES/fullout.rc"
echo "scan fullout: rc=$rc $(head -c 300 "$RES/fullout.stdout")"
after=$(tree_sum "$WORK/wp")
[ "$before" = "$after" ] && echo unchanged > "$RES/tree" || echo changed > "$RES/tree"

# The code mount is read-only for the scanner: a directory uid 33 can write to takes the write without readonly, not with it.
mkdir -p "$WORK/mountprobe/htdocs" && chmod 0755 "$WORK/mountprobe" && chmod 0777 "$WORK/mountprobe/htdocs"
for m in rw ro; do
	opt=""; [ "$m" = ro ] && opt=",readonly"
	docker run --rm --network none --read-only --cap-drop ALL --user 33:33 \
		--mount "type=bind,src=$(realpath "$WORK/mountprobe"),dst=/var/www$opt" \
		--entrypoint sh "$IMAGE" -c "touch /var/www/htdocs/x-$m 2>/dev/null && echo writable || echo readonly" > "$RES/mount-$m"
done

# PHP code in other extensions and upper/mixed-case names; COMPAT_DEBUG=1 shows the batch/STDIN routing.
ext_fixture "$WORK/ext"
ext_php_fixture "$WORK/ext-php"
scan ext "$WORK/ext" wp /var/www/htdocs 8.4 600 -e COMPAT_DEBUG=1
estimate est-ext "$WORK/ext" wp /var/www/htdocs 8.4
scan ext-php "$WORK/ext-php" php /var/www/htdocs 8.4 600
estimate est-ext-php "$WORK/ext-php" php /var/www/htdocs 8.4

# A file deleted before its batch: unreadable.
changed_fixture "$WORK/changed-gone"
during changed-gone rm -f "$WORK/changed-gone/htdocs/wp-content/plugins/p/z.php"
scan changed-gone "$WORK/changed-gone" wp /var/www/htdocs 8.4 600 -e COMPAT_BATCH_SIZE=1 -e COMPAT_DEBUG=1
wait || true

# Repeated slashes in the path (site-command keeps --public-dir=a//b as typed); `..` is still refused.
scan slashes "$WORK/wp" wp /var/www//htdocs//current/ 8.4 600
scan php-rel-slashes "$WORK/php-rel" php /var/www/htdocs//current//public 8.4 600
estimate est-slashes "$WORK/wp" wp //var/www/htdocs//current 8.4
scan badargs-dotdot "$WORK/wp" wp /var/www/../etc 8.4 600
scan badargs-slashdot "$WORK/wp" wp /var/www//..//etc 8.4 600

# WordPress' rollback copies in wp-content/upgrade-temp-backup/: skipped as a dir, but their code files are checked.
tempbackup_fixture "$WORK/tempbackup"
scan tempbackup "$WORK/tempbackup" wp /var/www/htdocs 8.4 600

# Nothing in scope is skipped silently: skipped dirs that hold code, content roots other than wp-content, plugin and theme
# dirs named node_modules or .git, languages/, PHP under other names, phars, and other WordPress installs.
skipdirs_fixture "$WORK/skipdirs"
contentlike_fixture "$WORK/contentlike"
pluginnm_fixture "$WORK/pluginnm"
l10n_fixture "$WORK/l10n"
sniff_fixture "$WORK/sniff"
nested_fixture "$WORK/nested"
wordfence_fixture "$WORK/wordfence"
scan skipdirs "$WORK/skipdirs" wp /var/www/htdocs 8.4 600
scan wordfence "$WORK/wordfence" wp /var/www/htdocs 8.4 600
estimate est-skipdirs "$WORK/skipdirs" wp /var/www/htdocs 8.4
scan skipdirs-php "$WORK/skipdirs" php /var/www/htdocs 8.4 600
scan contentlike "$WORK/contentlike" wp /var/www/htdocs 8.4 600
scan pluginnm "$WORK/pluginnm" wp /var/www/htdocs 8.4 600
scan l10n "$WORK/l10n" wp /var/www/htdocs 8.4 600
scan sniff "$WORK/sniff" wp /var/www/htdocs 8.4 600
estimate est-sniff "$WORK/sniff" wp /var/www/htdocs 8.4
scan sniff-php "$WORK/sniff" php /var/www/htdocs 8.4 600
scan nested "$WORK/nested" wp /var/www/htdocs 8.4 600
hang_fixture "$WORK/hang"
cache_fixture "$WORK/cache" 2500
cache_fixture "$WORK/cache50k" 50000
scan hang "$WORK/hang" wp /var/www/htdocs 8.4 120 -e COMPAT_SNIFFED_TIMEOUT=1
scan cache "$WORK/cache" wp /var/www/htdocs 8.4 600 -e COMPAT_DEBUG=1
estimate est-cache "$WORK/cache" wp /var/www/htdocs 8.4
scan cache50k "$WORK/cache50k" wp /var/www/htdocs 8.4 600
estimate est-nested "$WORK/nested" wp /var/www/htdocs 8.4

# STDIN files whose first line starts `phpcs_input_file:`, odd names on the php_tag route, php dot entries of /var/www,
# directories uid 33 can list but not search, and many not_checked entries in little memory.
stdin_fixture "$WORK/stdin"
phpdot_fixture "$WORK/phpdot" beside
phpdot_fixture "$WORK/phpdot-root" root
untraversable_fixture "$WORK/untrav"
pharflood_fixture "$WORK/pharflood" 20000
scan stdin "$WORK/stdin" wp /var/www/htdocs 8.4 600
scan phpdot "$WORK/phpdot" php /var/www/htdocs 8.4 600
scan phpdot-root "$WORK/phpdot-root" php /var/www/htdocs 8.4 600
scan untrav "$WORK/untrav" wp /var/www/htdocs 8.4 600
OLD_CALL=1 ENTRY_MEMORY=10M scan pharflood "$WORK/pharflood" wp /var/www/htdocs 8.4 600
ENTRY_MEMORY=10M scan pharflood-info "$WORK/pharflood" wp /var/www/htdocs 8.4 600

# Links into old releases and core are entries; links leaving /var/www by non-asset names; php home dot dirs (dot links,
# dirs uid 33 can't open, links that don't resolve); the per-file cap; the STDIN copy cap.
oldlink_fixture "$WORK/oldlink"
corelink_fixture "$WORK/corelink"
phphome_fixture "$WORK/phphome"
slowcode_fixture "$WORK/slowcode"
bigstdin_fixture "$WORK/bigstdin"
scan oldlink "$WORK/oldlink" php /var/www/htdocs/current/public 8.4 600
scan corelink "$WORK/corelink" wp /var/www/htdocs 8.4 600
scan phphome "$WORK/phphome" php /var/www/htdocs 8.4 600
# 7.4: no lint, which would find the unterminated string before PHPCS loops on it.
scan slowcode "$WORK/slowcode" wp /var/www/htdocs 7.4 600 -e COMPAT_FILE_TIMEOUT=5 -e COMPAT_DEBUG=1
scan bigstdin "$WORK/bigstdin" wp /var/www/htdocs 8.4 600
estimate est-bigstdin "$WORK/bigstdin" wp /var/www/htdocs 8.4

# A data-only candidate over 8 MiB isn't read to its end: it is listed as code.
datacap_fixture "$WORK/datacap"
estimate est-datacap "$WORK/datacap" wp /var/www/htdocs 8.4

# Backup copies aren't read; production runs write no manifest.
bak_fixture "$WORK/bak"
scan bak "$WORK/bak" wp /var/www/htdocs 8.4 600
MANIFEST= scan nomanifest "$WORK/wp-clean" wp /var/www/htdocs/current 8.4 600

# The whole of /var/www on WordPress sites; every install found and judged by its version (COMPAT_WP_SUPPORTED).
wpapp_fixture "$WORK/wpapp"
scan wpapp "$WORK/wpapp" wp /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6.8,6.9
scan wpapp-supported "$WORK/wpapp" wp /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6.1,6.8
estimate est-wpapp "$WORK/wpapp" wp /var/www/htdocs 8.4 -e COMPAT_WP_SUPPORTED=6.8,6.9
OLD_CALL=1 scan oldcall "$WORK/wpapp" wp /var/www/htdocs 8.4 600
nolive_fixture "$WORK/nolive"
scan nolive "$WORK/nolive" wp /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6.8
phpwpcore_fixture "$WORK/phpwpcore"
scan phpwpcore "$WORK/phpwpcore" php /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6.8,6.9
scan phpwpcore-old "$WORK/phpwpcore" php /var/www/htdocs 8.4 600
OLD_CALL=1 scan oldcall-php "$WORK/phpwpcore" php /var/www/htdocs 8.4 600
# A mount over the live root's wp-includes: the version PHP runs, not the one left underneath.
mountcore_fixture "$WORK/mountcore"
scan mountcore "$WORK/mountcore" wp /var/www/htdocs 8.4 600 --mount "type=bind,src=$WORK/mountcore-61,dst=/var/www/htdocs/wp-includes,readonly"
wpquotes_fixture "$WORK/wpquotes"
scan wpquotes "$WORK/wpquotes" wp /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6.8,6.9

# Old releases: left out only when what nginx serves (COMPAT_SERVED) passes `current`.
wpold_fixture "$WORK/wpold"
scan wpold-served "$WORK/wpold" wp /var/www/htdocs/current 8.4 600
scan wpold-hint "$WORK/wpold" wp /var/www/htdocs/releases/1 8.4 600 -e COMPAT_SERVED=/var/www/htdocs/current -e COMPAT_WP_SUPPORTED=6.8
scan wpold-noserved "$WORK/wpold" wp /var/www/htdocs/current 8.4 600 -e COMPAT_SERVED=
scan wpold-above "$WORK/wpold" wp /var/www/htdocs/current 8.4 600 -e COMPAT_SERVED=/var/www/htdocs
OLD_CALL=1 scan wpold-oldcall "$WORK/wpold" wp /var/www/htdocs/current 8.4 600
scan phpold-noserved "$WORK/php-rel" php /var/www/htdocs/current/public 8.4 600 -e COMPAT_SERVED=

# Mounts outside /var/www (COMPAT_EXTRA_ROOTS), searched by name; without the mount, the link dangles.
extraroot_fixture "$WORK/extraroot"
scan extraroot "$WORK/extraroot/app" wp /var/www/htdocs 8.4 600 \
	--mount "type=bind,src=$WORK/extraroot/media,dst=/mnt/media,readonly" --mount "type=bind,src=$WORK/extraroot/shared,dst=/srv/shared,readonly" \
	-e COMPAT_EXTRA_ROOTS=$'/mnt/media\n/srv/shared'
scan extraroot-none "$WORK/extraroot/app" wp /var/www/htdocs 8.4 600

# wp-config.php linked into a mount is checked there; a file mounted where a directory is expected is unreadable.
secretroot_fixture "$WORK/secretroot"
scan secretroot "$WORK/secretroot/app" wp /var/www/htdocs 8.4 600 \
	--mount "type=bind,src=$WORK/secretroot/secrets,dst=/mnt/secrets,readonly" --mount "type=bind,src=$WORK/secretroot/one.php,dst=/srv/one.php,readonly" \
	-e COMPAT_EXTRA_ROOTS=$'/mnt/secrets\n/srv/one.php'

# wp-content linked out of the WordPress directory: the code beside its target is walked too.
for v in shared away app mount; do contentout_fixture "$WORK/contentout-$v" "$v"; done
scan contentout-shared "$WORK/contentout-shared" wp /var/www/htdocs/current 8.4 600
for v in away app; do scan "contentout-$v" "$WORK/contentout-$v" wp /var/www/htdocs 8.4 600; done
scan contentout-mount "$WORK/contentout-mount" wp /var/www/htdocs 8.4 600 \
	--mount "type=bind,src=$WORK/contentout-mount-mnt,dst=/mnt/shared,readonly" -e COMPAT_EXTRA_ROOTS=/mnt/shared

# Prepend and append targets (COMPAT_REQUIRE, .user.ini): each must be a file the scan read.
require_fixture "$WORK/require"
scan require "$WORK/require" wp /var/www/htdocs 8.4 600 \
	-e COMPAT_REQUIRE=$'/var/www/htdocs/wordfence-waf.php\n/usr/local/etc/php/xhprof.php\n/var/www/htdocs/wp-includes/version.php\n/var/www/htdocs/wp-cli.phar\n/var/www/htdocs/notes.txt\nrel.php\n'

# One huge line in a .user.ini or version.php, read in little entrypoint memory: an entry and an unknown version.
longline_fixture "$WORK/longline"
ENTRY_MEMORY=32M scan longline "$WORK/longline" php /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6.8
bigdecl_fixture "$WORK/bigdecl"
scan bigdecl "$WORK/bigdecl" php /var/www/htdocs 8.0 600

# Each line style of a .user.ini PHP reads; a .user.ini is read though another name of it is listed first.
userini_fixture "$WORK/userini"
scan userini "$WORK/userini" php /var/www/htdocs 8.4 600
inialias_fixture "$WORK/inialias"
scan inialias "$WORK/inialias" php /var/www/htdocs 8.4 600

# A .user.ini in core, which the walk leaves out, is still read; one in an old release nginx doesn't serve isn't.
coreini_fixture "$WORK/coreini"
scan coreini "$WORK/coreini" wp /var/www/htdocs/current 8.4 600 -e COMPAT_WP_SUPPORTED=6.8

# Phars are information unless scanned code names one (in any case, also across a 64 KiB read).
phar_fixture "$WORK/phar-info" none
phar_fixture "$WORK/phar-named" named
phar_fixture "$WORK/phar-upper" upper
phar_fixture "$WORK/phar-split" split
phar_fixture "$WORK/phar-pharmacy" pharmacy
for f in info named upper split pharmacy; do scan "phar-$f" "$WORK/phar-$f" wp /var/www/htdocs 8.4 600; done
# The search for a phar reference in a huge file stops at the deadline.
pharslow_fixture "$WORK/pharslow"
start=$SECONDS
scan pharslow "$WORK/pharslow" wp /var/www/htdocs 8.4 3
echo $(( SECONDS - start )) > "$RES/pharslow.secs"
rm -f "$WORK/pharslow/htdocs/wp-content/plugins/p/big.php"
OLD_CALL=1 scan phar-oldcall "$WORK/phar-info" wp /var/www/htdocs 8.4 600

# The syntax lint: PHP 8 parse errors PHPCompatibility misses; above the scanner's PHP, unparseable instead.
lint_fixture "$WORK/lint"
history_fixture "$WORK/history"
native_fixture "$WORK/native"
for v in 8.3 8.4 8.5 8.6; do scan "native-$v" "$WORK/native" wp /var/www/htdocs "$v" 600; done
scan history "$WORK/history" wp /var/www/htdocs 8.4 600
scan history-83 "$WORK/history" wp /var/www/htdocs 8.3 600
scan lint "$WORK/lint" wp /var/www/htdocs 8.4 600
scan lint-85 "$WORK/lint" wp /var/www/htdocs 8.5 600
scan lint-74 "$WORK/lint" wp /var/www/htdocs 7.4 600

lintnames_fixture "$WORK/lintnames"
scan lintnames "$WORK/lintnames" php /var/www/htdocs 8.4 600
scan lintnames-80 "$WORK/lintnames" php /var/www/htdocs 8.0 600

# Guard shapes (tests/guards.php), one file each, per target; PHP itself (8.5.0 for 8.5) says which of them run.
for v in 8.2 8.3 8.4 8.5 8.6; do
	mkdir -p "$WORK/guards-$v/htdocs/g"
	docker run --rm --network none --user "$(id -u):$(id -g)" --mount "type=bind,src=$WORK/guards-$v/htdocs/g,dst=/g" \
		--mount "type=bind,src=$HERE/guards.php,dst=/t/guards.php,readonly" --entrypoint php "$IMAGE" /t/guards.php write /g "$v"
	chmod -R a+rX "$WORK/guards-$v"
	scan "guards-$v" "$WORK/guards-$v" php /var/www/htdocs "$v" 600
	php=php:$( [ "$v" = 8.5 ] && echo 8.5.0 || echo "$v" )-cli
	docker pull -q "$php" > /dev/null
	docker run --rm --network none --mount "type=bind,src=$HERE/guards.php,dst=/t/guards.php,readonly" \
		"$php" php /t/guards.php truth "$v" > "$RES/guards-$v.truth" 2>&1 || true
done

# Uses of names PHPCompatibility flags, guarded or not (tests/use-guards.php); PHP itself says which of them run.
for v in 7.4 8.0; do
	mkdir -p "$WORK/useguards-$v/htdocs/u"
	docker run --rm --network none --user "$(id -u):$(id -g)" --mount "type=bind,src=$WORK/useguards-$v/htdocs/u,dst=/u" \
		--mount "type=bind,src=$HERE/use-guards.php,dst=/t/use-guards.php,readonly" --entrypoint php "$IMAGE" /t/use-guards.php write /u "$v"
	chmod -R a+rX "$WORK/useguards-$v"
	scan "useguards-$v" "$WORK/useguards-$v" php /var/www/htdocs "$v" 600
	docker pull -q "php:$v-cli" > /dev/null
	docker run --rm --network none --mount "type=bind,src=$HERE/use-guards.php,dst=/t/use-guards.php,readonly" \
		"php:$v-cli" php /t/use-guards.php truth "$v" > "$RES/useguards-$v.truth" 2>&1 || true
done

# Names PHP added in 8.0 and 8.3, declared unguarded.
nativetables_fixture "$WORK/nativetables"
for v in 7.4 8.0 8.3; do scan "nativetables-$v" "$WORK/nativetables" php /var/www/htdocs "$v" 600; done

# symfony/polyfill files PHP never loads or runs on the target, and look-alikes it would.
polyfill_fixture "$WORK/polyfill"
for v in 8.0 8.1 8.2 8.4 8.5; do scan "polyfill-$v" "$WORK/polyfill" php /var/www/htdocs "$v" 600; done
for m in big unread; do
	autoloadunknown_fixture "$WORK/autoload-$m" "$m"
	scan "autoload-$m" "$WORK/autoload-$m" php /var/www/htdocs 8.4 600
done
gatechain_fixture "$WORK/gatechain"
for v in 8.0 8.1 8.2 8.3; do scan "gatechain-$v" "$WORK/gatechain" php /var/www/htdocs "$v" 600; done
appgate_fixture "$WORK/appgate"
scan appgate "$WORK/appgate" php /var/www/htdocs 8.4 600
# The bootstrap check reads the files beside a failing one only until the deadline.
slowsib_fixture "$WORK/slowsib"
start=$SECONDS
scan slowsib "$WORK/slowsib" php /var/www/htdocs 8.4 3 -e COMPAT_BATCH_SIZE=1
echo $(( SECONDS - start )) > "$RES/slowsib.secs"
rm -rf "$WORK/slowsib"
oldstubs_fixture "$WORK/oldstubs"
for v in 8.0 8.1; do scan "oldstubs-$v" "$WORK/oldstubs" php /var/www/htdocs "$v" 600; done
declared_fixture "$WORK/declared"
scan declared "$WORK/declared" php /var/www/htdocs 8.0 600
inertedge_fixture "$WORK/inertedge"
scan inertedge "$WORK/inertedge" php /var/www/htdocs 8.2 600

# The lint runs each target's own PHP.
targetlint_fixture "$WORK/targetlint"
for v in 8.0 8.1 8.2 8.3; do scan "targetlint-$v" "$WORK/targetlint" php /var/www/htdocs "$v" 600; done
pkgtpl_fixture "$WORK/pkgtpl"
scan pkgtpl "$WORK/pkgtpl" php /var/www/htdocs 8.4 600
tplalias_fixture "$WORK/tplalias"
scan tplalias "$WORK/tplalias" php /var/www/htdocs 8.4 600
# The manifest check must catch the template's code-named hard link missing from checked.
docker run --rm -i --network none --read-only --user 33:33 --mount "type=bind,src=$(realpath "$WORK/tplalias"),dst=/var/www,readonly" \
	--mount "type=bind,src=$HERE/manifest-check.php,dst=/t/manifest-check.php,readonly" --entrypoint sh "$IMAGE" -c 'php -r "$0" | php /t/manifest-check.php php://stdin' \
	'$m = json_decode( stream_get_contents( STDIN ), true ); $m["checked"] = array_values( array_diff( $m["checked"], [ "/var/www/htdocs/x.php" ] ) );
	$m["information"] = array_values( array_unique( array_merge( $m["information"], [ "/var/www/htdocs/vendor/acme/pkg/templates/x.tpl" ] ) ) ); echo json_encode( $m );' \
	< "$RES/tplalias.manifest.json" > "$RES/tplalias.mcheck-drop" 2>&1 || true

# short_open_tag as EE reads it from the site (default off, as in EE's images).
shorttag_fixture "$WORK/shorttag"
scan shorttag "$WORK/shorttag" php /var/www/htdocs 8.4 600
scan shorttag-on "$WORK/shorttag" php /var/www/htdocs 8.4 600 -e COMPAT_SHORT_OPEN_TAG=1
# ... and as .user.ini files set it, unless the pool locks it.
shortini_fixture "$WORK/shortini"
scan shortini "$WORK/shortini" php /var/www/htdocs 8.0 600
scan shortini-locked "$WORK/shortini" php /var/www/htdocs 8.0 600 -e COMPAT_SHORT_OPEN_TAG_LOCKED=1
shortdeep_fixture "$WORK/shortdeep"
scan shortdeep "$WORK/shortdeep" php /var/www/htdocs 8.0 600
shortrootoff_fixture "$WORK/shortrootoff"
scan shortrootoff-on "$WORK/shortrootoff" php /var/www/htdocs 8.0 600 -e COMPAT_SHORT_OPEN_TAG=1
shortrootoff_fixture "$WORK/shortrootsub" sub
scan shortrootsub "$WORK/shortrootsub" php /var/www/htdocs 8.0 600
scan shortrootsub-on "$WORK/shortrootsub" php /var/www/htdocs 8.0 600 -e COMPAT_SHORT_OPEN_TAG=1
shortcase_fixture "$WORK/shortcase"
scan shortcase-on "$WORK/shortcase" php /var/www/htdocs 8.0 600 -e COMPAT_SHORT_OPEN_TAG=1
for d in app zz; do
	shortlink_fixture "$WORK/shortlink-$d" "$d" On
	scan "shortlink-$d" "$WORK/shortlink-$d" php /var/www/htdocs 8.0 600 -e COMPAT_SERVED=/var/www/htdocs/public
	shortshared_fixture "$WORK/shortshared-$d" "$d"
	scan "shortshared-$d" "$WORK/shortshared-$d" php /var/www/htdocs 8.0 600 -e COMPAT_SERVED=/var/www/htdocs/public
done
shortlink_fixture "$WORK/shortlinkoff" app Off
shortwplink_fixture "$WORK/shortwplink"
scan shortwplink "$WORK/shortwplink" wp /var/www/htdocs 8.0 600 -e COMPAT_WP_SUPPORTED=6.8
scan shortlinkoff-on "$WORK/shortlinkoff" php /var/www/htdocs 8.0 600 -e COMPAT_SERVED=/var/www/htdocs/public -e COMPAT_SHORT_OPEN_TAG=1
shortinilink_fixture "$WORK/shortinilink" On
scan shortinilink "$WORK/shortinilink" php /var/www/htdocs 8.0 600 -e COMPAT_SERVED=/var/www/htdocs/public
shortinilink_fixture "$WORK/shortinilinkoff" Off
scan shortinilinkoff-on "$WORK/shortinilinkoff" php /var/www/htdocs 8.0 600 -e COMPAT_SERVED=/var/www/htdocs/public -e COMPAT_SHORT_OPEN_TAG=1
for r in htdocs htdocs/public; do
	shortup_fixture "$WORK/shortup-${r##*/}" "$r"
	scan "shortup-${r##*/}" "$WORK/shortup-${r##*/}" php /var/www/htdocs 8.0 600 -e COMPAT_SERVED="/var/www/$r"
done
# A .user.ini include_path that may lead into a left-out old release, and ones that can't.
for row in 'prev:.:/var/www/htdocs/previous/lib' 'env:.:${INC}' 'usr:.:/usr/share/php' 'live:.:/var/www/htdocs/current/lib' 'rel:../lib'; do
	userinc_fixture "$WORK/userinc-${row%%:*}" "${row#*:}"
	scan "userinc-${row%%:*}" "$WORK/userinc-${row%%:*}" php /var/www/htdocs/current/public 8.0 600
done
scan userinc-prev-unsure "$WORK/userinc-prev" php /var/www/htdocs/current/public 8.0 600 -e COMPAT_SERVED=
# The same include_path in release 2's own .user.ini, above the doc root: applied only when public/ links to it.
for row in above: abovelink:ini aboveup:up; do
	userinc_fixture "$WORK/userinc-${row%%:*}" .:/var/www/htdocs/previous/lib . "${row#*:}"
	scan "userinc-${row%%:*}" "$WORK/userinc-${row%%:*}" php /var/www/htdocs/current/public 8.0 600
done
# A .user.ini in the live release linked into the left-out old release, and the same settings linked from shared/.
for row in on:On prepend:prepend on-shared:On:shared prepend-shared:prepend:shared; do
	IFS=: read -r name how shared <<< "$row"
	uiniold_fixture "$WORK/uiniold-$name" "$how" "$shared"
	scan "uiniold-$name" "$WORK/uiniold-$name" php /var/www/htdocs/current/public 8.0 600
done
for v in rels up project; do
	rellink_fixture "$WORK/rellink-$v" "$v"
	scan "rellink-$v" "$WORK/rellink-$v" php /var/www/htdocs/current/public 8.4 600
done
shorthide_fixture "$WORK/shorthide"
scan shorthide "$WORK/shorthide" php /var/www/htdocs 8.0 600
for v in flat release; do shortiniwp_fixture "$WORK/shortiniwp-$v" "$v"; done
scan shortiniwp-flat "$WORK/shortiniwp-flat" wp /var/www/htdocs 8.0 600 -e COMPAT_WP_SUPPORTED=6.8
scan shortiniwp-release "$WORK/shortiniwp-release" wp /var/www/htdocs/current 8.0 600 -e COMPAT_WP_SUPPORTED=6.8

# Quick runs one after another (a lint per file) stay within a small pids limit; a lint the deadline ends is a timeout.
burst_fixture "$WORK/burst"
scan burst "$WORK/burst" php /var/www/htdocs 8.4 600 --pids-limit 8
slowlint_fixture "$WORK/slowlint"
scan slowlint "$WORK/slowlint" php /var/www/htdocs 8.4 2 -e COMPAT_FILE_TIMEOUT=1
rm -f "$WORK/slowlint/htdocs/big.tpl"
# Many directory links and nothing a .user.ini set: the scan doesn't spend its time on the links.
dirlinks_fixture "$WORK/dirlinks"
scan dirlinks "$WORK/dirlinks" php /var/www/htdocs 8.4 10
rm -rf "$WORK/dirlinks"

# WordPress in a mount outside /var/www, wp-config.php in its dir or the one above.
for v in dir parent; do
	wpextra_fixture "$WORK/wpextra-$v" "$v"
	scan "wpextra-$v" "$WORK/wpextra-$v/app" wp /var/www/htdocs 8.4 600 \
		--mount "type=bind,src=$WORK/wpextra-$v/srv,dst=/srv/wp,readonly" -e COMPAT_EXTRA_ROOTS=/srv/wp
done
# A live wp-content linked into an old release; old releases told apart by name and the served index.php.
contentold_fixture "$WORK/contentold"
scan contentold "$WORK/contentold" wp /var/www/htdocs/current 8.4 600
for v in noindex stub; do
	relname_fixture "$WORK/relname-$v" "$v"
	scan "relname-$v" "$WORK/relname-$v" php /var/www/htdocs/current 8.4 600
done
# A core dir linked outside /var/www and the mounts isn't searched for .user.ini files.
coreout_fixture "$WORK/coreout"
scan coreout "$WORK/coreout/app" wp /var/www/htdocs 8.4 600 --mount "type=bind,src=$WORK/coreout/core,dst=/srv/core,readonly"
# A huge .user.ini or version.php is read only until the deadline.
for v in ini version; do
	sparse_fixture "$WORK/sparse-$v" "$v"
	start=$SECONDS
	scan "sparse-$v" "$WORK/sparse-$v" php /var/www/htdocs 8.4 3
	echo $(( SECONDS - start )) > "$RES/sparse-$v.secs"
done

# Malformed new env.
scan badargs-served "$WORK/wp" wp /var/www/htdocs 8.4 600 -e COMPAT_SERVED=/etc
scan badargs-supported "$WORK/wp" wp /var/www/htdocs 8.4 600 -e COMPAT_WP_SUPPORTED=6
scan badargs-roots "$WORK/wp" wp /var/www/htdocs 8.4 600 -e COMPAT_EXTRA_ROOTS=/var/www/x
scan badargs-short "$WORK/wp" wp /var/www/htdocs 8.4 600 -e COMPAT_SHORT_OPEN_TAG=on
scan badargs-locked "$WORK/wp" wp /var/www/htdocs 8.4 600 -e COMPAT_SHORT_OPEN_TAG_LOCKED=yes

# A version.php that resolves outside the roots gives no version.
wpverout_fixture "$WORK/wpverout"
scan wpverout "$WORK/wpverout/app" wp /var/www/htdocs 8.4 600 --mount "type=bind,src=$WORK/wpverout/outside,dst=/srv/outside,readonly"

# An estimate keeps time for calibration: throttled, the listing of 20,000 files can't finish in its share of 1 s.
estimate est-listing "$WORK/wide" wp /var/www/htdocs 8.4 -e COMPAT_ESTIMATE_TIMEOUT=1 --cpus 0.05

docker image inspect -f '{{json .Config.Entrypoint}}' "$IMAGE" > "$RES/entrypoint"

chmod -R a+rX "$RES"
docker run --rm --network none --read-only --user 33:33 \
	--mount "type=bind,src=$RES,dst=/r,readonly" \
	--mount "type=bind,src=$HERE/assert.php,dst=/t/assert.php,readonly" \
	--mount "type=bind,src=$HERE/guards.php,dst=/t/guards.php,readonly" \
	--mount "type=bind,src=$HERE/use-guards.php,dst=/t/use-guards.php,readonly" \
	--entrypoint php "$IMAGE" /t/assert.php /r
