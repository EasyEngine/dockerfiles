<?php
// Checks the outputs run.sh collected in <dir>. Runs inside the scanner image.

$dir   = $argv[1];
$fails = 0;
$count = 0;

function check( bool $ok, string $what ) {
	global $fails, $count;
	$count++;
	if ( ! $ok ) {
		$fails++;
	}
	echo( $ok ? 'ok   ' : 'FAIL ' ), $what, "\n";
}

function out( string $name ): array {
	global $dir;
	$raw = (string) @file_get_contents( "$dir/$name.stdout" );
	check( 1 === substr_count( $raw, "\n" ) && "\n" === substr( $raw, -1 ), "$name: stdout is one line" );
	$doc = json_decode( $raw, true );
	check( is_array( $doc ), "$name: stdout is a JSON object" );
	return is_array( $doc ) ? $doc : [];
}

function report( string $name ): array {
	global $dir;
	$doc = json_decode( (string) @file_get_contents( "$dir/$name.report.json" ), true );
	check( is_array( $doc ), "$name: report.json is a JSON object" );
	return is_array( $doc ) ? $doc : [];
}

function rc( string $name ): int {
	global $dir;
	return (int) trim( (string) @file_get_contents( "$dir/$name.rc" ) );
}

function eq( $actual, $expected, string $what ) {
	$ok = $actual === $expected;
	check( $ok, $what . ( $ok ? '' : ' (got ' . json_encode( $actual ) . ', want ' . json_encode( $expected ) . ')' ) );
}

function comp_rows( array $report ): array {
	$rows = [];
	foreach ( $report['components'] ?? [] as $c ) {
		$rows[] = [ $c['type'], $c['slug'], $c['branch'], $c['name'], $c['version'], $c['files'], $c['errors'], $c['warnings'] ];
	}
	return $rows;
}

/** The value, or 'missing' when the key is absent (?? can't tell null from absent). */
function field( array $doc, string $key ) {
	return array_key_exists( $key, $doc ) ? $doc[ $key ] : 'missing';
}

/** The component with this type, slug and branch, or []. */
function comp_of( array $report, string $type, string $slug, ?string $branch = null ): array {
	foreach ( $report['components'] ?? [] as $c ) {
		if ( $c['type'] === $type && $c['slug'] === $slug && $c['branch'] === $branch ) {
			return $c;
		}
	}
	return [];
}

function raw( string $name ): string {
	global $dir;
	return (string) @file_get_contents( "$dir/$name" );
}

/** A tool_error run: one JSON line, the detail, the exit code, and report.json equal to stdout. */
function tool_error( string $name, string $detail_prefix, int $code, bool $report = true ): array {
	$doc = out( $name );
	eq( rc( $name ), $code, "$name: exit $code" );
	eq( [ $doc['status'] ?? null, field( $doc, 'safe_to_upgrade' ) ], [ 'tool_error', null ], "$name: tool_error, no verdict" );
	check( 0 === strpos( $doc['detail'] ?? '', $detail_prefix ), "$name: detail starts with '$detail_prefix' (" . ( $doc['detail'] ?? '' ) . ')' );
	if ( $report ) {
		eq( report( $name ), $doc, "$name: report.json equals stdout" );
		eq( trim( raw( "$name.outdir" ) ), './report.json', "$name: /out holds only report.json" );
	}
	return $doc;
}

function summary_of( array $report ): array {
	unset( $report['components'], $report['not_checked'], $report['wordpress_installs'], $report['excluded_old_releases'], $report['phars'], $report['phar_named_by'] );
	return $report;
}

function without_duration( array $doc ): array {
	unset( $doc['duration_s'] );
	return $doc;
}

// ----------------------------------------------------------------- full tree

$full = out( 'full' );
$rep  = report( 'full' );
eq( rc( 'full' ), 0, 'full: exit 0' );
eq( $full['status'] ?? null, 'ok', 'full: status ok' );
eq( field( $full, 'safe_to_upgrade' ), false, 'full: safe_to_upgrade false' );
eq( array_keys( $full ), [ 'v', 'status', 'site', 'target', 'safe_to_upgrade', 'errors', 'warnings', 'files_checked', 'files_not_checked', 'php_bytes', 'components_checked', 'components_with_errors', 'duration_s', 'tool' ], 'full: summary keys and order' );
eq( [ $full['v'], $full['site'], $full['target'] ], [ 1, 'fixture.test', '8.4' ], 'full: v, site, target' );
eq( [ $full['errors'], $full['warnings'], $full['files_checked'], $full['files_not_checked'], $full['components_checked'], $full['components_with_errors'] ], [ 1133, 3, 49, 4, 23, 19 ], 'full: counts' );
check( $full['php_bytes'] > 0 && is_int( $full['duration_s'] ), 'full: php_bytes and duration_s' );
eq( array_keys( $full['tool'] ), [ 'phpcs', 'phpcompatibility', 'phpcompatibility_wp', 'image' ], 'full: tool keys' );
check( 0 === strpos( $full['tool']['phpcs'], '4.0.' ) && '10.0.0-alpha3' === $full['tool']['phpcompatibility'] && '3.0.0-alpha3' === $full['tool']['phpcompatibility_wp'], 'full: tool versions' );
eq( summary_of( $rep ), $full, 'full: report summary equals stdout' );

eq(
	comp_rows( $rep ),
	[
		[ 'plugin', 'many', null, 'Many', null, 1, 1100, 0 ],
		[ 'other', '', null, null, null, 9, 6, 0 ],
		[ 'plugin', 'annotated', null, 'Annotated', null, 5, 5, 0 ],
		[ 'plugin', 'order', null, 'Order', null, 3, 3, 0 ],
		[ 'plugin', 'cachey', null, 'Cachey', null, 4, 2, 0 ],
		[ 'plugin', 'clean', null, 'Clean Plugin', null, 3, 2, 0 ],
		[ 'plugin', 'hello.php', null, 'Hello Single', '0.9', 1, 2, 0 ],
		[ 'plugin', 'legacy', null, 'Legacy Plugin', '1.2.3', 2, 2, 0 ],
		[ 'plugin', 'broken', null, 'Broken', null, 1, 1, 0 ],
		[ 'plugin', 'bundled', null, 'Bundled', null, 2, 1, 0 ],
		[ 'plugin', 'ctl', null, "Ctl\u{FFFD}evil\u{FFFD}2J\u{FFFD}", null, 2, 1, 0 ],
		[ 'plugin', 'hardlink', null, 'Hardlink', null, 1, 1, 0 ],
		[ 'plugin', 'incl', null, 'Incl', null, 2, 1, 0 ],
		[ 'plugin', 'utf', null, 'Utf', null, 2, 1, 0 ],
		[ 'plugin', 'branchy', 'main', 'Branchy', '0.1', 1, 1, 0 ],
		[ 'theme', 'demo', null, 'Demo Theme', '2.1', 1, 1, 0 ],
		[ 'directory', 'htdocs', null, null, null, 1, 1, 0 ],
		[ 'other', 'wp-config.php', null, null, null, 1, 1, 0 ],
		[ 'other', '', 'main', null, null, 2, 1, 0 ],
		[ 'plugin', 'warnonly', null, 'Warn Only', '3.0', 1, 0, 2 ],
		[ 'mu-plugin', 'mu-plugins', null, null, null, 2, 0, 1 ],
		[ 'plugin', 'loop', null, 'Loop', null, 1, 0, 0 ],
		[ 'theme', 'fifo', null, 'fifo', null, 1, 0, 0 ],
	],
	'full: components, grouping, names, versions, branches, order'
);

$total = 0;
$files = [];
foreach ( $rep['components'] ?? [] as $c ) {
	$n = count( $c['findings'] );
	$total += $n;
	check( $n === $c['errors'] + $c['warnings'], "full: {$c['slug']}/{$c['branch']} lists every finding ($n)" );
	$sorted = $c['findings'];
	usort(
		$sorted,
		static function ( $a, $b ) {
			return [ 'ERROR' === $a['type'] ? 0 : 1, $a['file'], $a['line'] ] <=> [ 'ERROR' === $b['type'] ? 0 : 1, $b['file'], $b['line'] ];
		}
	);
	check( array_map( 'json_encode', $sorted ) === array_map( 'json_encode', $c['findings'] ), "full: {$c['slug']}/{$c['branch']} findings ordered" );
	if ( $c['findings'] ) {
		eq( array_keys( $c['findings'][0] ), [ 'file', 'line', 'type', 'source', 'message' ], 'full: finding keys' );
	}
	foreach ( $c['findings'] as $f ) {
		$files[ $c['type'] . ':' . $c['slug'] . ':' . $c['branch'] . ':' . $f['file'] ] = true;
	}
}
eq( $total, 1136, 'full: report has every finding (>1,000, uncapped)' );
eq( count( $rep['components'][0]['findings'] ?? [] ), 1100, 'full: 1,100 findings of one component all listed' );

ksort( $files );
$expect_files = [
	'other:::cache/c.php',
	'other:::languages/de_DE.l10n.php',
	'other:::lib/helper.php',
	'other:::node_modules/n.php',
	'other:::upgrade/u.php',
	'other:::uploads/evil.php',
	'other::main:uploads/evil.php',
	'plugin:clean::.git/hooks/y.php',
	'plugin:clean::node_modules/pkg/x.php',
	'other:wp-config.php::htdocs/wp-config.php',
	'directory:htdocs::wp-content/plugins/outside/outside.php',
	'plugin:annotated::annotated.php',
	'plugin:annotated::disable.php',
	'plugin:annotated::inline.php',
	'plugin:annotated::late.php',
	'plugin:annotated::whole.php',
	'plugin:hardlink::h1.php',
	'plugin:incl::link.php',
	"plugin:order::a\u{FFFD}b.php",
	'plugin:order::b.php',
	'plugin:order::c.php',
	"plugin:ctl::x\u{FFFD}gpj\u{FFFD}[31m.php",
	'plugin:branchy:main:branchy.php',
	'plugin:broken::broken.php',
	'plugin:bundled::vendor/acme/lib/Old.php',
	'plugin:cachey::cache/c.php',
	'plugin:cachey::plugins/p.php',
	'plugin:hello.php::hello.php',
	'plugin:legacy::legacy.php',
	'plugin:many::many.php',
	"plugin:utf::bad\u{FFFD}\u{FFFD}name.php",
	'plugin:warnonly::warnonly.php',
	'mu-plugin:mu-plugins::sub/x.php',
	'theme:demo::functions.php',
];
sort( $expect_files );
eq( array_keys( $files ), $expect_files, 'full: findings per file (paths relative to the component; core and links to core/ancestors absent; code beside the WordPress root present; code files in skipped dirs, languages/ and a branch\'s uploads/ checked; invalid UTF-8 and control characters substituted)' );

$legacy = comp_of( $rep, 'plugin', 'legacy' )['findings'] ?? [];
eq(
	array_map( static function ( $f ) { return $f['line'] . ' ' . $f['source']; }, $legacy ),
	[ '6 PHPCompatibility.FunctionUse.RemovedFunctions.create_functionDeprecatedRemoved', '7 PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved' ],
	'full: legacy findings'
);
eq( array_intersect_key( comp_of( $rep, 'plugin', 'broken' )['findings'][0] ?? [], [ 'line' => 0, 'source' => 0 ] ), [ 'line' => 3, 'source' => 'CompatScanner.Syntax.ParseError' ], 'full: a syntax error is the lint\'s finding, on its line' );
eq( [ $rep['wordpress_installs'] ?? null, $rep['excluded_old_releases'] ?? null, $rep['phars'] ?? null, field( $rep, 'phar_named_by' ) ], [ [ [ 'dir' => '/var/www/htdocs/releases/1', 'version' => '', 'live' => true ] ], [], [], null ], 'full: the live root (no version.php: unknown version), no old release, no phar' );
eq( array_column( comp_of( $rep, 'plugin', 'annotated' )['findings'] ?? [], 'file' ), [ 'annotated.php', 'disable.php', 'inline.php', 'late.php', 'whole.php' ], 'full: annotations ignored (targeted phpcs:ignore, phpcs:ignoreFile on line 1 and line 6, blanket phpcs:disable, bare phpcs:ignore)' );
eq( array_column( comp_of( $rep, 'plugin', 'order' )['findings'] ?? [], 'file' ), [ "a\u{FFFD}b.php", 'b.php', 'c.php' ], 'full: findings in file order with a STDIN file first' );
eq( array_column( comp_of( $rep, 'plugin', 'incl' )['findings'] ?? [], 'file' ), [ 'link.php' ], 'full: .php link to a .inc file checked under the link name' );
eq( comp_of( $rep, 'plugin', 'hardlink' )['files'] ?? null, 1, 'full: hard-linked file counted once' );
eq( [ comp_of( $rep, 'plugin', 'index.php' ), comp_of( $rep, 'other', '' )['files'] ?? null ], [ [], 9 ], 'full: header-less plugins/index.php is in other, not a plugin' );
$raw = raw( 'full.report.json' );
check( false === strpos( $raw, "\u{202E}" ) && false === strpos( $raw, "\u{9B}" ) && false === strpos( $raw, "\x7f" ) && false === strpos( $raw, '\\u001b' ), 'full: no bidi, C1, DEL or escape characters in report.json' );

eq(
	$rep['not_checked'] ?? null,
	[
		[ 'type' => 'plugin', 'slug' => 'dangling', 'branch' => null, 'file' => 'dangling', 'reason' => 'unreadable' ],
		[ 'type' => 'plugin', 'slug' => 'locked', 'branch' => null, 'file' => './', 'reason' => 'unreadable' ],
		[ 'type' => 'other', 'slug' => '', 'branch' => 'main', 'file' => 'cache', 'reason' => 'unreadable' ],
		[ 'type' => 'other', 'slug' => '', 'branch' => 'main', 'file' => 'upgrade', 'reason' => 'unreadable' ],
	],
	'full: not_checked has the dangling link, the unlistable dir, and bad links in a branch (skipped names are no skip there)'
);
eq( trim( (string) file_get_contents( "$dir/full.outdir" ) ), "./manifest.json\n./report.json", 'full: /out holds only manifest.json and report.json' );

// ---------------------------------------------------------- verdict variants

$clean = out( 'clean' );
eq( [ $clean['status'] ?? null, field( $clean, 'safe_to_upgrade' ), $clean['errors'] ?? null, $clean['warnings'] ?? null, $clean['files_not_checked'] ?? null ], [ 'ok', true, 0, 3, 0 ], 'clean: true with warnings only' );
eq( report( 'clean' )['not_checked'] ?? null, [], 'clean: not_checked empty (skipped dirs without code are silent)' );

$null = out( 'null' );
eq( [ $null['status'] ?? null, field( $null, 'safe_to_upgrade' ), $null['errors'] ?? null, $null['files_not_checked'] ?? null ], [ 'ok', null, 0, 2 ], 'null: null when only unreadable entries' );

// ------------------------------------------------------------------ retries

foreach ( [ 'batchmem' => 'single-file step', 'filemem' => 'higher-memory retry' ] as $name => $what ) {
	$doc = out( $name );
	$r   = report( $name );
	eq( without_duration( $doc ), without_duration( $full ), "$name: summary equals the normal run ($what)" );
	eq( $r['components'] ?? null, $rep['components'] ?? [], "$name: findings equal the normal run" );
	eq( $r['not_checked'] ?? null, $rep['not_checked'] ?? [], "$name: not_checked equals the normal run" );
}

$all = out( 'allmem' );
$r   = report( 'allmem' );
eq( [ field( $all, 'safe_to_upgrade' ), $all['errors'] ?? null, $all['files_checked'] ?? null, $all['files_not_checked'] ?? null ], [ false, 1, 1, 52 ], 'allmem: only the lint\'s finding checked' );
$reasons = array_count_values( array_column( $r['not_checked'] ?? [], 'reason' ) );
eq( $reasons, [ 'unreadable' => 4, 'memory' => 48 ], 'allmem: every other file in not_checked with reason memory' );

$oom = out( 'oom' );
eq( field( $oom, 'safe_to_upgrade' ), null, 'oom: verdict null' );
eq( report( 'oom' )['not_checked'] ?? null, [ [ 'type' => 'plugin', 'slug' => 'big', 'branch' => null, 'file' => 'big.php', 'reason' => 'memory' ] ], 'oom: a kernel OOM kill is reason memory (' . trim( preg_replace( '/\s+/', ' ', raw( 'oom.stderr' ) ) ) . ')' );

// ------------------------------------------------------------------ timeout

$t = out( 'timeout' );
eq( rc( 'timeout' ), 1, 'timeout: exit 1' );
eq( array_keys( $t ), [ 'v', 'status', 'site', 'target', 'safe_to_upgrade', 'detail' ], 'timeout: reduced keys only, no counts' );
eq( [ $t['status'] ?? null, field( $t, 'safe_to_upgrade' ) ], [ 'tool_error', null ], 'timeout: tool_error, no verdict' );
$detail = $t['detail'] ?? '';
$where  = preg_match( '#^timed out after 1 s at htdocs/\S+\.php, with \d+ of \d+ files checked$#', $detail );
check( 1 === $where, "timeout: detail names the file and how far the scan got, and leaves the hint to EE ($detail)" );
eq( report( 'timeout' ), $t, 'timeout: report.json equals stdout, no not_checked' );

// ------------------------------------------------------- memory and size bounds

$flood = out( 'flood' );
eq( [ $flood['status'] ?? null, $flood['errors'] ?? null ], [ 'ok', 20000 ], 'flood: 20,000 findings with a 12M entrypoint' );
eq( count( comp_of( report( 'flood' ), 'plugin', 'flood' )['findings'] ?? [] ), 20000, 'flood: every finding in the report' );

$wide = out( 'wide-est' );
eq( [ $wide['status'] ?? null, $wide['php_files'] ?? null ], [ 'ok', 20000 ], 'wide-est: 20,000 files listed with an 8M entrypoint' );

$fatal = tool_error( 'fatal', 'internal error: Allowed memory size', 1 );
tool_error( 'flood-cap', 'report larger than 1024 bytes', 1 );
// SIGXFSZ is 25, or 153 with the core flag a piped core_pattern sets; EFBIG (exit 255) if SIGXFSZ is ignored.
$fc_err = raw( 'flood-cap.stderr' );
$fc_rc  = preg_match( '/\] batch \d+ files rc=(\d+)/', $fc_err, $m ) ? (int) $m[1] : null;
check( null !== $fc_rc && ( 25 === ( $fc_rc & 0x7f ) || ( 255 === $fc_rc && false !== strpos( $fc_err, 'errno=27 File too large' ) ) ), "flood-cap: PHPCS stopped at the file size limit (rc=$fc_rc)" );
check( false !== strpos( raw( 'flood-cap.stderr' ), 'core limit 0' ), 'flood-cap: core dumps disabled' );
tool_error( 'full-cap', 'report larger than 100000 bytes', 1 );
$wc = out( 'wide-cap' );
eq( [ $wc['status'] ?? null, $wc['files_checked'] ?? null ], [ 'ok', 20000 ], 'wide-cap: no cap on the file list, only on findings' );
tool_error( 'fullout', 'could not write', 1, false );

// ------------------------------------------------------------- wp-config.php

foreach ( [ 'wpcfg-dir' => [ 'htdocs/wp-config.php', 'PHPCompatibility.FunctionUse.RemovedFunctions.create_functionDeprecatedRemoved' ], 'wpcfg-parent' => [ 'wp-config.php', 'PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved' ] ] as $name => list( $file, $source ) ) {
	$doc = out( $name );
	$c   = comp_of( report( $name ), 'other', 'wp-config.php' );
	eq( [ $doc['errors'] ?? null, $doc['files_checked'] ?? null ], 'wpcfg-dir' === $name ? [ 2, 3 ] : [ 1, 2 ], "$name: every wp-config.php in /var/www is scanned" );
	eq( [ $c['files'] ?? null, array_column( $c['findings'] ?? [], 'file' ), array_column( $c['findings'] ?? [], 'source' ) ], [ 1, [ $file ], [ $source ] ], "$name: component other/wp-config.php, file $file" );
}

// ------------------------------------------------------------ php releases

$pr = out( 'php-rel' );
eq( [ $pr['errors'] ?? null, $pr['files_checked'] ?? null ], [ 2, 5 ], 'php-rel: only the live release (and shared/, releases/ files) scanned' );
eq(
	comp_rows( report( 'php-rel' ) ),
	[
		[ 'directory', 'current', null, null, null, 2, 1, 0 ],
		[ 'directory', 'shared', null, null, null, 1, 1, 0 ],
		[ 'directory', 'releases', null, null, null, 1, 0, 0 ],
		[ 'other', '', null, null, null, 1, 0, 0 ],
	],
	'php-rel: components (old release 1 absent)'
);
$e = out( 'est-php-rel' );
eq( [ $e['php_files'] ?? null, $e['php_bytes'] ?? null, $e['components'] ?? null ], [ $pr['files_checked'] + $pr['files_not_checked'], $pr['php_bytes'] ?? null, $pr['components_checked'] ?? null ], 'est-php-rel: counts equal the scan' );
eq( [ out( 'php-rel-link' )['errors'] ?? null ], [ 3 ], 'php-rel-link: symlinked releases/ is not the layout, every release scanned' );
$rs = report( 'relshared' );
$rs_want = [ [ 'ok', false, 2, 3, 0 ], [ '/var/www/htdocs/releases/4' ] ];
eq( [ counts( 'relshared' ), $rs['excluded_old_releases'] ?? null ], $rs_want, 'relshared: only a dir holding the served index.php file is old' );
$rs_files = [ 'directory:releases::3/lib.php', 'directory:releases::shared/lib.php' ];
eq( finding_files( $rs ), $rs_files, 'relshared: shared/ and a release without the served file are scanned' );

// --------------------------------------------------------------- php site

$php = out( 'php' );
$r   = report( 'php' );
eq( [ $php['status'] ?? null, field( $php, 'safe_to_upgrade' ), $php['errors'] ?? null, $php['warnings'] ?? null, $php['files_checked'] ?? null ], [ 'ok', false, 5, 1, 9 ], 'php: verdict and counts (root is htdocs, WordPress skips not applied; code in node_modules/ and .git/ checked)' );
eq(
	comp_rows( $r ),
	[
		[ 'other', '', null, null, null, 3, 2, 0 ],
		[ 'directory', 'app', null, null, null, 2, 1, 1 ],
		[ 'directory', 'uploads', null, null, null, 1, 1, 0 ],
		[ 'directory', 'vendor', null, null, null, 1, 1, 0 ],
		[ 'directory', 'cache', null, null, null, 1, 0, 0 ],
		[ 'directory', 'public', null, null, null, 1, 0, 0 ],
	],
	'php: directory components'
);
eq( array_column( comp_of( $r, 'other', '' )['findings'] ?? [], 'file' ), [ '.git/y.php', 'node_modules/x.php' ], 'php: code files in node_modules/ and .git/ are checked' );
eq( $r['not_checked'] ?? null, [], 'php: not_checked empty (assets/node_modules/ without code is silent)' );

// ------------------------------------------------------------ other statuses

$nc = out( 'nocode' );
eq( $nc, [ 'v' => 1, 'status' => 'no_code_found', 'site' => 'fixture.test', 'target' => '8.4', 'safe_to_upgrade' => null ], 'nocode: no_code_found document' );
eq( report( 'nocode' ), $nc, 'nocode: report.json equals stdout' );

$bad = out( 'badargs' );
eq( rc( 'badargs' ), 2, 'badargs: exit 2' );
check( 'tool_error' === ( $bad['status'] ?? '' ) && 0 === strpos( $bad['detail'] ?? '', 'bad arguments: ' ), 'badargs: tool_error with detail' );

// ----------------------------------------------------------------- estimate

foreach ( [ 'est' => [ $full, 'full' ], 'est-php' => [ $php, 'php' ] ] as $name => list( $scan, $of ) ) {
	$e = out( $name );
	eq( array_keys( $e ), [ 'v', 'status', 'estimate', 'site', 'target', 'php_files', 'php_bytes', 'components', 'estimated_seconds', 'estimated_seconds_low', 'estimated_seconds_high', 'inputs' ], "$name: keys" );
	eq( [ $e['status'] ?? null, $e['estimate'] ?? null ], [ 'ok', true ], "$name: status ok" );
	eq(
		[ $e['php_files'] ?? null, $e['php_bytes'] ?? null, $e['components'] ?? null ],
		[ $scan['files_checked'] + $scan['files_not_checked'], $scan['php_bytes'], $scan['components_checked'] ],
		"$name: counts equal the $of scan"
	);
	$lo = $e['estimated_seconds_low'] ?? 0;
	$mid = $e['estimated_seconds'] ?? 0;
	$hi = $e['estimated_seconds_high'] ?? 0;
	check( $lo > 0 && $lo <= $mid && $mid <= $hi, "$name: times positive and ordered ($lo <= $mid <= $hi)" );
	$in = $e['inputs'] ?? [];
	check( ( $in['calibration_bytes'] ?? 0 ) > 500000 && ( $in['bytes_per_second'] ?? 0 ) > 0 && ( $in['cpus'] ?? 0 ) == 1 && isset( $in['load_average_1m'], $in['batches'], $in['seconds_per_batch'], $in['low_factor'], $in['high_factor'] ), "$name: inputs" );
}
$lint80 = out( 'est-80' )['inputs']['lint_seconds'] ?? 0;
eq( [ $lint80 > 0, (float) ( out( 'est' )['inputs']['lint_seconds'] ?? -1 ) ], [ true, 0.0 ], 'est-80: below 8.3 each file\'s own lint run is counted; from 8.3 the lint is one run a batch' );
tool_error( 'est-timeout', 'timed out after 1 s', 1, false );
tool_error( 'badver', 'bad arguments: version must look like 8.4', 2, false );
eq( out( 'est-nocode' ), [ 'v' => 1, 'status' => 'no_code_found', 'estimate' => true, 'site' => 'fixture.test', 'target' => '8.4', 'safe_to_upgrade' => null ], 'est-nocode: no_code_found' );
// ------------------------------------------------- changes, access, limits

foreach ( [ 'switch', 'changed' ] as $name ) {
	eq( trim( raw( "$name.sync" ) ), 'ok', "$name: the change lands after the listing, before the next file" );
}
tool_error( 'switch', 'the site code changed during the scan', 1 );
$ch = out( 'changed' );
eq( [ $ch['status'] ?? null, field( $ch, 'safe_to_upgrade' ), $ch['errors'] ?? null, $ch['files_checked'] ?? null, $ch['files_not_checked'] ?? null ], [ 'ok', false, 1, 2, 0 ], 'changed: a file that grew since the listing is checked as it is now' );
eq( [ $ch['php_bytes'] ?? null, array_column( comp_of( report( 'changed' ), 'plugin', 'p' )['findings'] ?? [], 'file' ) ], [ (int) trim( raw( 'changed.bytes' ) ), [ 'z.php' ] ], 'changed: its new size and content count' );

$rl = out( 'rootlock' );
eq( [ $rl['status'] ?? null, field( $rl, 'safe_to_upgrade' ), $rl['files_not_checked'] ?? null ], [ 'ok', null, 1 ], 'rootlock: an unreachable root is not no_code_found' );
eq( report( 'rootlock' )['not_checked'] ?? null, [ [ 'type' => 'other', 'slug' => '', 'branch' => null, 'file' => './', 'reason' => 'unreadable' ] ], 'rootlock: the root is unreadable' );
$e = out( 'est-rootlock' );
eq( [ $e['status'] ?? null, $e['php_files'] ?? null ], [ 'ok', 1 ], 'est-rootlock: counted like the scan' );

tool_error( 'reportdir', 'could not write the report', 1, false );
eq( trim( raw( 'reportdir.outdir' ) ), './report.json', 'reportdir: no report.json.tmp left behind' );

$bm  = out( 'bigmsg' );
$msg = '';
foreach ( comp_of( report( 'bigmsg' ), 'plugin', 'p' )['findings'] ?? [] as $f ) {
	if ( 'PHPCompatibility.Variables.ForbiddenGlobalVariableVariable.Found' === $f['source'] ) {
		$msg = $f['message'];
	}
}
eq( [ $bm['status'] ?? null, field( $bm, 'safe_to_upgrade' ), $bm['files_not_checked'] ?? null ], [ 'ok', false, 0 ], 'bigmsg: a finding quoting more than 1 MiB of code is reported' );
check( 0 === strpos( $msg, 'Global with variable variables' ) && 65539 === strlen( $msg ) && '…' === substr( $msg, -3 ), 'bigmsg: message cut to 64 KiB (' . strlen( $msg ) . ' bytes)' );

tool_error( 'est-inf', 'bad arguments: COMPAT_SECONDS_PER_BATCH must be a finite', 2, false );
tool_error( 'est-factors', 'bad arguments: COMPAT_LOW_FACTOR must be at most 1', 2, false );

// ------------------------------------------------------------------ scope

$ws = out( 'wpscope' );
$wr = report( 'wpscope' );
eq( [ $ws['status'] ?? null, field( $ws, 'safe_to_upgrade' ), $ws['errors'] ?? null, $ws['files_checked'] ?? null, $ws['files_not_checked'] ?? null ], [ 'ok', false, 13, 13, 3 ], 'wpscope: everything but core checked (the root\'s own index.php too)' );
eq(
	comp_rows( $wr ),
	[
		[ 'directory', 'htdocs', null, null, null, 2, 2, 0 ],
		[ 'directory', 'htdocs/forum', null, null, null, 2, 2, 0 ],
		[ 'other', '', 'htdocs/content', null, null, 2, 2, 0 ],
		[ 'plugin', 'plug-in', null, 'Plug In', null, 1, 1, 0 ],
		[ 'plugin', 'plug-v', null, 'Plug V', null, 1, 1, 0 ],
		[ 'plugin', 'moved', 'htdocs/content', 'Moved', null, 1, 1, 0 ],
		[ 'theme', 'theme-in', null, 'Theme In', null, 1, 1, 0 ],
		[ 'mu-plugin', 'mu-plugins', null, null, null, 1, 1, 0 ],
		[ 'directory', 'htdocs/shared', null, null, null, 1, 1, 0 ],
		[ 'directory', 'htdocs/wp', null, null, null, 1, 1, 0 ],
	],
	'wpscope: links into the WordPress dir keep their component; a content dir beside wp-content is a branch; the rest are directories; core never'
);
eq( $wr['not_checked'] ?? null, [ nc( 'other', '', null, 'core-version.php', 'unreadable' ), nc( 'other', '', null, 'inc/', 'unreadable' ), [ 'type' => 'directory', 'slug' => 'htdocs/wp', 'branch' => null, 'file' => './', 'reason' => 'nested_wordpress' ] ], 'wpscope: links into the root\'s core are entries; the subdirectory install\'s core is reported, not skipped silently' );
$ff = [];
foreach ( $wr['components'] ?? [] as $c ) {
	foreach ( $c['findings'] as $f ) {
		$ff[] = $c['slug'] . ':' . $f['file'];
	}
}
sort( $ff );
eq( $ff, [ ':object-cache.php', ':uploads/up.php', 'htdocs/forum:inc/version.php', 'htdocs/forum:index.php', 'htdocs/shared:loose.php', 'htdocs/wp:wp-content/plugins/stock/stock.php', 'htdocs:custom-api.php', 'htdocs:index.php', 'moved:moved.php', 'mu-plugins:mu-link.php', 'plug-in:plug-in.php', 'plug-v:plug-v.php', 'theme-in:functions.php' ], 'wpscope: finding files (core and links to core or into it absent; the moved content dir\'s uploads/ checked; a version.php outside core checked)' );
$e = out( 'est-wpscope' );
eq( [ $e['php_files'] ?? null, $e['php_bytes'] ?? null, $e['components'] ?? null ], [ 16, $ws['php_bytes'] ?? null, 10 ], 'est-wpscope: counts equal the scan' );

$wm = out( 'wpmoved' );
eq( [ $wm['status'] ?? null, field( $wm, 'safe_to_upgrade' ), $wm['errors'] ?? null, $wm['files_checked'] ?? null ], [ 'ok', false, 1, 2 ], 'wpmoved: no wp-content, a moved content dir is still checked' );
eq( comp_rows( report( 'wpmoved' ) ), [ [ 'plugin', 'p', 'htdocs/app', 'P', null, 1, 1, 0 ], [ 'other', 'wp-config.php', null, null, null, 1, 0, 0 ] ], 'wpmoved: plugin of branch htdocs/app, and wp-config.php' );

foreach ( [ 'wplink-dangling', 'wplink-out', 'phplink-dangling' ] as $name ) {
	$d = out( $name );
	eq( [ $d['status'] ?? null, field( $d, 'safe_to_upgrade' ), $d['files_checked'] ?? null, $d['files_not_checked'] ?? null ], [ 'ok', null, 0, 1 ], "$name: a root behind a bad link is not no_code_found" );
	eq( report( $name )['not_checked'] ?? null, [ [ 'type' => 'other', 'slug' => '', 'branch' => null, 'file' => './', 'reason' => 'unreadable' ] ], "$name: the root is unreadable" );
}

$nh_files = [ 'directory:../lib::old.php', 'directory:/mnt/lib::y.php' ];
$nh_nc    = [ nc( 'other', '', null, '/usr/local/x.php', 'unreadable' ) ];
$nh_want = [ 'nohtdocs' => [ [ 'ok', false, 2, 2, 1 ], $nh_files, $nh_nc ] ];
$nh_nc   = array_merge( [ nc( 'other', '', null, './', 'unreadable' ) ], $nh_nc );
$nh_want['badhtdocs'] = [ [ 'ok', false, 2, 2, 2 ], $nh_files, $nh_nc ];
foreach ( $nh_want as $name => $want ) {
	$r = report( $name );
	eq( [ counts( $name ), finding_files( $r ), $r['not_checked'] ?? null ], $want, "$name: without a usable htdocs, the rest is checked" );
}

$pb = out( 'phpbeside' );
eq( [ $pb['status'] ?? null, field( $pb, 'safe_to_upgrade' ), $pb['errors'] ?? null, $pb['files_checked'] ?? null, $pb['files_not_checked'] ?? null ], [ 'ok', false, 4, 5, 0 ], 'phpbeside: code beside htdocs checked, and the code-named files of the home dirs' );
eq( report( 'phpbeside' )['not_checked'] ?? null, [], 'phpbeside: home dirs holding code are no entries' );
eq( finding_files( report( 'phpbeside' ) ), [ 'directory:../app::src/boot.php', 'directory:..::.composer/vendor/x/y.php', 'directory:..::.wp-cli/packages/z.php', 'directory:..::lib.php' ], 'phpbeside: findings in the home dirs count' );
eq(
	comp_rows( report( 'phpbeside' ) ),
	[
		[ 'directory', '..', null, null, null, 3, 3, 0 ],
		[ 'directory', '../app', null, null, null, 1, 1, 0 ],
		[ 'other', '', null, null, null, 1, 0, 0 ],
	],
	'phpbeside: components (htdocs -> app/public listed once, as htdocs)'
);
eq( array_column( comp_of( report( 'phpbeside' ), 'directory', '../app' )['findings'] ?? [], 'file' ), [ 'src/boot.php' ], 'phpbeside: ../app finding path' );
$pd = out( 'phpdeep' );
eq( [ $pd['status'] ?? null, field( $pd, 'safe_to_upgrade' ), $pd['errors'] ?? null, $pd['files_checked'] ?? null ], [ 'ok', false, 2, 3 ], 'phpdeep: code two levels above the public dir checked' );
eq( array_column( comp_of( report( 'phpdeep' ), 'directory', '../project' )['findings'] ?? [], 'file' ), [ 'app/src/boot.php', 'lib/x.php' ], 'phpdeep: ../project findings (public listed once, as htdocs)' );
$e = out( 'est-phpbeside' );
eq( [ $e['php_files'] ?? null, $e['components'] ?? null ], [ 5, 3 ], 'est-phpbeside: counts equal the scan' );

$bd = out( 'bedrock' );
$bf = [];
foreach ( report( 'bedrock' )['components'] ?? [] as $c ) {
	foreach ( $c['findings'] as $f ) {
		$bf[] = $c['type'] . ':' . $c['slug'] . ':' . $f['file'];
	}
}
sort( $bf );
eq( [ $bd['status'] ?? null, field( $bd, 'safe_to_upgrade' ), $bd['errors'] ?? null ], [ 'ok', false, 5 ], 'bedrock: verdict and errors (web/app is inside a directory component, so its uploads/ is walked)' );
eq( $bf, [ 'directory:htdocs/config:application.php', 'directory:htdocs/vendor:acme/lib/Lib.php', 'directory:htdocs/web:app/mu-plugins/m.php', 'directory:htdocs/web:app/plugins/p/p.php', 'directory:htdocs/web:app/uploads/u.php' ], 'bedrock: config/, vendor/ and web/app checked, web/wp core not' );
eq( report( 'bedrock' )['not_checked'] ?? null, [ [ 'type' => 'directory', 'slug' => 'htdocs/web/wp', 'branch' => null, 'file' => './', 'reason' => 'nested_wordpress' ] ], 'bedrock: web/wp is not the scanned WordPress root, so its core is reported' );

eq( trim( (string) file_get_contents( "$dir/tree" ) ), 'unchanged', 'fixture tree unchanged by scans and estimates' );
eq( trim( (string) file_get_contents( "$dir/mount-rw" ) ), 'writable', 'mount probe: uid 33 can write the probe dir through a writable mount' );
eq( trim( (string) file_get_contents( "$dir/mount-ro" ) ), 'readonly', 'code mount is read-only inside the container' );

// ------------------------------------------------------ code file extensions

$ext = out( 'ext' );
$r   = report( 'ext' );
eq( [ $ext['status'] ?? null, field( $ext, 'safe_to_upgrade' ), $ext['errors'] ?? null, $ext['warnings'] ?? null, $ext['files_checked'] ?? null, $ext['files_not_checked'] ?? null, $ext['components_checked'] ?? null, $ext['components_with_errors'] ?? null ], [ 'ok', false, 15, 0, 19, 4, 4, 3 ], 'ext: verdict and counts' );
eq(
	comp_rows( $r ),
	[
		[ 'plugin', 'ext', null, 'Ext', null, 12, 11, 0 ],
		[ 'plugin', 'dedup', null, 'Dedup', null, 3, 2, 0 ],
		[ 'other', '', null, null, null, 2, 2, 0 ],
		[ 'plugin', 'hdr', null, 'hdr', null, 2, 0, 0 ],
	],
	'ext: components (no single-file plugin from legacy.inc or Loose.PHP; hdr has no lowercase .php header file)'
);
eq(
	array_column( comp_of( $r, 'plugin', 'ext' )['findings'] ?? [], 'file' ),
	[ 'Mixed.Inc', 'UPPER.PHP', 'x.engine', 'x.inc', 'x.install', 'x.module', 'x.php5', 'x.php7', 'x.phps', 'x.phtml', 'x.theme' ],
	'ext: one finding per code extension, in any case, under the real name; x.phps starts with <?php, so it is PHP too; readme.txt and x.js are never sniffed'
);
eq( array_unique( array_column( comp_of( $r, 'plugin', 'ext' )['findings'] ?? [], 'source' ) ), [ 'PHPCompatibility.FunctionUse.RemovedFunctions.eachDeprecatedRemoved' ], 'ext: canaries are the each() error' );
eq( array_column( comp_of( $r, 'other', '' )['findings'] ?? [], 'file' ), [ 'plugins/Loose.PHP', 'plugins/legacy.inc' ], 'ext: loose non-.php code files in plugins/ belong to other' );
eq( array_column( comp_of( $r, 'plugin', 'dedup' )['findings'] ?? [], 'file' ), [ 'a.inc', 'b.inc' ], 'ext: z.php -> a.inc checked once as a.inc; b.inc -> data.txt checked under the link name' );
eq(
	$r['not_checked'] ?? null,
	[
		[ 'type' => 'plugin', 'slug' => 'ext', 'branch' => null, 'file' => 'gone.inc', 'reason' => 'unreadable' ],
		[ 'type' => 'plugin', 'slug' => 'ext', 'branch' => null, 'file' => 'gone.old', 'reason' => 'unreadable' ],
		[ 'type' => 'other', 'slug' => '', 'branch' => null, 'file' => 'plugins/gone.inc', 'reason' => 'unreadable' ],
		[ 'type' => 'other', 'slug' => '', 'branch' => null, 'file' => 'themes/gone.inc', 'reason' => 'unreadable' ],
	],
	'ext: dangling code-named links, and one with a backup name, are unreadable, in plugins/ and themes/ under other'
);
$err = raw( 'ext.stderr' );
preg_match_all( '/\] single (\S+) at /', $err, $m );
$singles = $m[1];
sort( $singles );
check( 1 === preg_match_all( '/\] batch 13 files rc=/', $err ), 'ext: one batch of 13 files (lowercase extensions)' );
eq(
	$singles,
	array_map(
		static function ( $f ) { return "/var/www/htdocs/wp-content/plugins/$f"; },
		[ 'Loose.PHP', 'dedup/b.inc', 'ext/Mixed.Inc', 'ext/UPPER.PHP', 'ext/x.phps', 'hdr/MAIN.PHP' ]
	),
	'ext: names PHPCS filters by extension go through STDIN, once each'
);
$e = out( 'est-ext' );
eq( [ $e['php_files'] ?? null, $e['php_bytes'] ?? null, $e['components'] ?? null ], [ $ext['files_checked'] + $ext['files_not_checked'], $ext['php_bytes'] ?? null, $ext['components_checked'] ?? null ], 'est-ext: counts equal the scan' );

$ep = out( 'ext-php' );
$r  = report( 'ext-php' );
eq( [ $ep['status'] ?? null, field( $ep, 'safe_to_upgrade' ), $ep['errors'] ?? null, $ep['files_checked'] ?? null, $ep['files_not_checked'] ?? null ], [ 'ok', false, 2, 2, 1 ], 'ext-php: code only in non-.php names is not no_code_found' );
eq(
	comp_rows( $r ),
	[
		[ 'directory', 'app', null, null, null, 1, 1, 0 ],
		[ 'other', '', null, null, null, 1, 1, 0 ],
	],
	'ext-php: components'
);
eq( [ array_column( comp_of( $r, 'directory', 'app' )['findings'] ?? [], 'file' ), array_column( comp_of( $r, 'other', '' )['findings'] ?? [], 'file' ) ], [ [ 'Y.PHTML' ], [ 'x.inc' ] ], 'ext-php: findings by file (readme.txt is never sniffed)' );
eq( $r['not_checked'] ?? null, [ [ 'type' => 'other', 'slug' => '', 'branch' => null, 'file' => 'gone.inc', 'reason' => 'unreadable' ] ], 'ext-php: a dangling .inc link in the root is other, not a directory' );
$e = out( 'est-ext-php' );
eq( [ $e['php_files'] ?? null, $e['php_bytes'] ?? null, $e['components'] ?? null ], [ $ep['files_checked'] + $ep['files_not_checked'], $ep['php_bytes'] ?? null, $ep['components_checked'] ?? null ], 'est-ext-php: counts equal the scan' );

// ---------------------------------------------------------- more edge cases

eq( trim( raw( 'changed-gone.sync' ) ), 'ok', 'changed-gone: the change lands after the listing, before the next file' );
$cg = out( 'changed-gone' );
eq( [ $cg['status'] ?? null, field( $cg, 'safe_to_upgrade' ), $cg['files_checked'] ?? null ], [ 'ok', true, 1 ], 'changed-gone: the remaining file checked' );
eq( report( 'changed-gone' )['not_checked'] ?? null, [], 'changed-gone: a file deleted since the listing can\'t run, so it is dropped' );

$sl = out( 'slashes' );
$r  = report( 'slashes' );
eq( without_duration( $sl ), without_duration( $full ), 'slashes: a path with repeated slashes scans like the plain one' );
eq( [ $r['components'] ?? null, $r['not_checked'] ?? null ], [ $rep['components'] ?? [], $rep['not_checked'] ?? [] ], 'slashes: same findings and not_checked' );
$prs = out( 'php-rel-slashes' );
eq( [ without_duration( $prs ), report( 'php-rel-slashes' )['components'] ?? null ], [ without_duration( $pr ), report( 'php-rel' )['components'] ?? [] ], 'php-rel-slashes: the release layout is found through repeated slashes' );
$es = out( 'est-slashes' );
$e  = out( 'est' );
eq( [ $es['status'] ?? null, $es['php_files'] ?? null, $es['php_bytes'] ?? null, $es['components'] ?? null ], [ 'ok', $e['php_files'] ?? 0, $e['php_bytes'] ?? 0, $e['components'] ?? 0 ], 'est-slashes: counts equal the plain path' );
tool_error( 'badargs-dotdot', 'bad arguments: path must be', 2, false );
tool_error( 'badargs-slashdot', 'bad arguments: path must be', 2, false );

$tb = out( 'tempbackup' );
eq( [ $tb['status'] ?? null, field( $tb, 'safe_to_upgrade' ), $tb['errors'] ?? null, $tb['files_checked'] ?? null ], [ 'ok', false, 2, 3 ], "tempbackup: WordPress' rollback copies in upgrade-temp-backup/ are checked (not walked as plugins)" );
eq( comp_rows( report( 'tempbackup' ) ), [ [ 'other', '', null, null, null, 2, 2, 0 ], [ 'plugin', 'p', null, 'P', null, 1, 0, 0 ] ], 'tempbackup: the copies belong to other' );
eq( report( 'tempbackup' )['not_checked'] ?? null, [], 'tempbackup: not_checked empty' );

// ------------------------------------------------------ nothing skipped silently

function nc( string $type, string $slug, ?string $branch, string $file, string $reason ): array {
	return [ 'type' => $type, 'slug' => $slug, 'branch' => $branch, 'file' => $file, 'reason' => $reason ];
}

/** "type:slug:branch:file" of every finding. */
function finding_files( array $report ): array {
	$out = [];
	foreach ( $report['components'] ?? [] as $c ) {
		foreach ( $c['findings'] as $f ) {
			$out[] = $c['type'] . ':' . $c['slug'] . ':' . $c['branch'] . ':' . $f['file'];
		}
	}
	sort( $out );
	return $out;
}

$wf = out( 'wordfence' );
eq( [ $wf['status'] ?? null, field( $wf, 'safe_to_upgrade' ), $wf['errors'] ?? null, $wf['files_checked'] ?? null, $wf['files_not_checked'] ?? null ], [ 'ok', true, 0, 17, 0 ], 'wordfence: Wordfence\'s wflogs/*.php (exit; __halt_compiler(); data, and a compiled rules.php) are checked and clean, in uploads/ and in wp-content' );
eq( report( 'wordfence' )['not_checked'] ?? null, [], 'wordfence: not_checked empty' );

$sd = out( 'skipdirs' );
eq( [ $sd['status'] ?? null, field( $sd, 'safe_to_upgrade' ), $sd['errors'] ?? null, $sd['files_checked'] ?? null, $sd['files_not_checked'] ?? null ], [ 'ok', false, 7, 17, 1 ], 'skipdirs: code files in skipped dirs are checked' );
eq(
	finding_files( report( 'skipdirs' ) ),
	[ 'directory:htdocs::node_modules/x.php', 'other:::.git/hooks/h.php', 'other:::cache/object/c.php', 'other:::node_modules/n.php', 'other:::uploads/2026/11/deep/shell.PHP', 'plugin:p::.git/y.php', 'plugin:p::node_modules/pkg/x.php' ],
	'skipdirs: findings in uploads/ (any case, any depth), cache/, node_modules/ and .git/ at every level (not in non-code names there)'
);
eq( comp_of( report( 'skipdirs' ), 'other', '' )['files'] ?? null, 13, 'skipdirs: other has wflogs (8), upgrade-temp-backup, uploads, cache, node_modules and .git files' );
eq(
	report( 'skipdirs' )['not_checked'] ?? null,
	[ nc( 'directory', 'htdocs', null, '.git/', 'unreadable' ) ],
	'skipdirs: a dangling skipped name is unreadable'
);
eq( report( 'skipdirs' )['phars'] ?? null, [ '/var/www/htdocs/wp-content/upgrade/pkg.phar' ], 'skipdirs: a phar in a skipped dir is found' );
$e = out( 'est-skipdirs' );
eq( [ $e['php_files'] ?? null, $e['php_bytes'] ?? null, $e['components'] ?? null ], [ 18, $sd['php_bytes'] ?? null, 3 ], 'est-skipdirs: counts equal the scan' );
$sp = out( 'skipdirs-php' );
eq( [ $sp['status'] ?? null, field( $sp, 'safe_to_upgrade' ), $sp['errors'] ?? null, $sp['files_checked'] ?? null, $sp['files_not_checked'] ?? null ], [ 'ok', false, 7, 17, 2 ], 'skipdirs-php: a php site walks uploads/ and cache/ whole (a .txt is never sniffed); node_modules/ and .git/ code files checked' );
eq( report( 'skipdirs-php' )['not_checked'] ?? null, [ nc( 'other', '', null, '.git/', 'unreadable' ), nc( 'directory', 'htdocs', null, './', 'nested_wordpress' ) ], 'skipdirs-php: not_checked; the WordPress core in htdocs is judged as an install, not scanned' );

$cl = out( 'contentlike' );
eq( [ $cl['status'] ?? null, field( $cl, 'safe_to_upgrade' ), $cl['errors'] ?? null, $cl['files_checked'] ?? null, $cl['files_not_checked'] ?? null ], [ 'ok', false, 2, 3, 0 ], 'contentlike: verdict and counts' );
eq( finding_files( report( 'contentlike' ) ), [ 'other::htdocs/tools:cache/shell.php', 'other::main:uploads/u.php' ], 'contentlike: cache/ and uploads/ of a content root other than wp-content are checked' );

$pn = out( 'pluginnm' );
eq( [ $pn['status'] ?? null, field( $pn, 'safe_to_upgrade' ), $pn['errors'] ?? null, $pn['files_checked'] ?? null ], [ 'ok', false, 3, 3 ], 'pluginnm: verdict and counts' );
eq(
	comp_rows( report( 'pluginnm' ) ),
	[
		[ 'plugin', '.git', null, '.git', null, 1, 1, 0 ],
		[ 'plugin', 'node_modules', null, 'Evil', null, 1, 1, 0 ],
		[ 'theme', 'node_modules', null, 'NM', null, 1, 1, 0 ],
	],
	'pluginnm: plugin and theme dirs named node_modules or .git are scanned'
);

$ln = out( 'l10n' );
eq( [ $ln['status'] ?? null, field( $ln, 'safe_to_upgrade' ), $ln['errors'] ?? null, $ln['files_checked'] ?? null, $ln['files_not_checked'] ?? null ], [ 'ok', false, 1, 2, 0 ], 'l10n: languages/ is checked' );
eq( finding_files( report( 'l10n' ) ), [ 'other:::languages/plugins/x-de_DE.l10n.php' ], 'l10n: a .l10n.php file is checked, as part of other (languages/ is not a content root)' );

$sn = out( 'sniff' );
$r  = report( 'sniff' );
eq( [ $sn['status'] ?? null, field( $sn, 'safe_to_upgrade' ), $sn['errors'] ?? null, $sn['files_checked'] ?? null, $sn['files_not_checked'] ?? null ], [ 'ok', false, 4, 7, 2 ], 'sniff: verdict and counts (README.md, notes.txt, app.js, app.ts, style.css, data.json, big.txt and logo.png are not sniffed or not PHP)' );
eq( array_column( array_filter( comp_of( $r, 'plugin', 'p' )['findings'] ?? [], static function ( $f ) { return 'WARNING' === $f['type']; } ), 'file' ), [ 'views/warn.html' ], 'sniff: a later tag with warnings only is checked and its warnings kept' );
eq( finding_files( $r ), [ 'plugin:p::a-tpl.txt', 'plugin:p::bin/tool', 'plugin:p::views/admin.tpl', 'plugin:p::views/bom.html', 'plugin:p::views/warn.html' ], 'sniff: files starting with <?php or <?= (after a #! line or a BOM) are PHP; so is a link to a .php file (checked under the link name); warn.html has a warning' );
eq(
	$r['not_checked'] ?? null,
	[
		nc( 'plugin', 'p', null, 'gone.phar', 'unreadable' ),
		nc( 'plugin', 'p', null, 'views/page.html', 'php_tag' ),
	],
	'sniff: a dangling .phar link, and text with a later PHP tag that has errors'
);
eq( [ $r['phars'] ?? null, field( $r, 'phar_named_by' ) ], [ [ '/var/www/htdocs/wp-content/plugins/p/a-lib.php', '/var/www/htdocs/wp-content/plugins/p/lib.phar.tar.gz' ], null ], 'sniff: phars no code names are information: one first reached through a .php link (listed once, as the link), a .phar.tar.gz' );
check( in_array( '/var/www/htdocs/wp-content/plugins/p/big-mixed.tpl', json_decode( raw( 'sniff.manifest.json' ), true )['checked'] ?? [], true ), 'sniff: a mixed file over 1 MiB is scanned' );
$e = out( 'est-sniff' );
eq( [ $e['php_files'] ?? null, $e['components'] ?? null, $e['inputs']['stdin_files'] ?? null ], [ 9, 1, 6 ], 'est-sniff: counts equal the scan; 6 files go through STDIN' );
$sp = out( 'sniff-php' );
eq( [ $sp['status'] ?? null, field( $sp, 'safe_to_upgrade' ), $sp['errors'] ?? null, $sp['files_checked'] ?? null, $sp['files_not_checked'] ?? null ], [ 'ok', false, 4, 7, 2 ], 'sniff-php: the same on a php site' );
eq( array_column( report( 'sniff-php' )['not_checked'] ?? [], 'reason' ), [ 'unreadable', 'php_tag' ], 'sniff-php: same not_checked reasons' );

$ne = out( 'nested' );
$r  = report( 'nested' );
eq( [ $ne['status'] ?? null, field( $ne, 'safe_to_upgrade' ), $ne['errors'] ?? null, $ne['files_checked'] ?? null, $ne['files_not_checked'] ?? null ], [ 'ok', false, 6, 6, 2 ], 'nested: verdict and counts' );
eq( finding_files( $r ), [ 'directory:htdocs/old::custom.php', 'directory:htdocs/old::index.php', 'directory:htdocs/old::wp-content/plugins/q/q.php', 'directory:htdocs::index.php', 'directory:htdocs::wp-custom.php', 'plugin:fakecore::index.php' ], 'nested: non-core files, also in another install\'s wp-content, and every index.php are checked; core is not' );
eq(
	$r['not_checked'] ?? null,
	[
		nc( 'directory', 'htdocs/old', null, './', 'nested_wordpress' ),
		nc( 'directory', 'htdocs/wp-content/plugins/fakecore', null, './', 'nested_wordpress' ),
	],
	'nested: another install\'s core (also inside a plugin, also behind a link) is reported once per install'
);
$e = out( 'est-nested' );
eq( [ $e['php_files'] ?? null, $e['components'] ?? null ], [ 8, 3 ], 'est-nested: counts equal the scan' );

$hg = out( 'hang' );
$r  = report( 'hang' );
eq( [ $hg['status'] ?? null, field( $hg, 'safe_to_upgrade' ) ], [ 'ok', null ], 'hang: sniffed files that outrun their cap don\'t stop the scan' );
check( in_array( nc( 'plugin', 'p', null, 'views/slow.tpl', 'timeout' ), $r['not_checked'] ?? [], true ), 'hang: slow.tpl is a timeout entry after COMPAT_SNIFFED_TIMEOUT' );
// hang.tpl hangs this PHPCompatibility; a release that fixes that may check it or make it php_tag instead.
$others = array_values( array_filter( $r['not_checked'] ?? [], static function ( $n ) { return 'views/slow.tpl' !== $n['file']; } ) );
check( [] === $others || ( 1 === count( $others ) && 'views/hang.tpl' === $others[0]['file'] && in_array( $others[0]['reason'], [ 'timeout', 'php_tag' ], true ) ), 'hang: hang.tpl is timeout, php_tag or checked (' . json_encode( $others ) . ')' );
check( ( $hg['duration_s'] ?? 99 ) < 30, 'hang: the scan ends soon after the caps (' . ( $hg['duration_s'] ?? '?' ) . ' s)' );

foreach ( [ 'cache' => 2506, 'cache50k' => 50006 ] as $name => $n ) {
	$ca = out( $name );
	eq( [ $ca['status'] ?? null, field( $ca, 'safe_to_upgrade' ), $ca['errors'] ?? null, $ca['files_checked'] ?? null, $ca['files_not_checked'] ?? null ], [ 'ok', false, 1, $n, 0 ], "$name: W3TC, WP Super Cache and Wordfence-style data files, a 9 MB one too, are checked without PHPCS; Docket Cache code is scanned" );
	eq( finding_files( report( $name ) ), [ 'other:::cache/object/tail.php' ], "$name: a data header followed by another open tag is scanned" );
	check( ( $ca['duration_s'] ?? 999 ) < 120, "$name: done in " . ( $ca['duration_s'] ?? '?' ) . ' s' );
}
$what = 'cache: one PHPCS batch, of p.php, the Docket Cache file, tail.php and huge.php, too large to read as data (data-only files take no run)';
check( 1 === preg_match_all( '/\] batch 4 files rc=/', raw( 'cache.stderr' ) ), $what );
$e = out( 'est-cache' );
eq( [ $e['php_files'] ?? null, $e['components'] ?? null ], [ 2506, 2 ], 'est-cache: counts equal the scan' );

$el = tool_error( 'est-listing', 'too large to estimate in 1 s: ', 1, false );
eq( array_keys( $el ), [ 'v', 'status', 'estimate', 'site', 'target', 'safe_to_upgrade', 'detail' ], 'est-listing: reduced keys' );
check( 1 === preg_match( '/^too large to estimate in 1 s: (\d+) PHP files listed before the time ran out; run the check itself, without --estimate\z/', $el['detail'] ?? '', $m ) && (int) $m[1] < 20000, 'est-listing: detail counts the files listed so far (' . ( $el['detail'] ?? '' ) . ')' );

// STDIN: a first line starting `phpcs_input_file:` is checked at its own line numbers (LF, CRLF, CR), also in a name
// with a newline and in a sniffed file; names that differ only in control characters stay two entries.
$sd = out( 'stdin' );
$r  = report( 'stdin' );
eq( [ $sd['status'] ?? null, field( $sd, 'safe_to_upgrade' ), $sd['errors'] ?? null, $sd['files_checked'] ?? null, $sd['files_not_checked'] ?? null ], [ 'ok', false, 8, 6, 3 ], 'stdin: verdict and counts' );
$rows = [];
foreach ( comp_of( $r, 'plugin', 's' )['findings'] ?? [] as $f ) {
	$rows[] = $f['file'] . ':' . $f['line'] . ':' . substr( strrchr( $f['source'], '.' ), 1 );
}
eq(
	$rows,
	[
		'X.PHP:1:create_functionDeprecatedRemoved', 'X.PHP:2:eachDeprecatedRemoved',
		'cr.PHP:1:create_functionDeprecatedRemoved', 'cr.PHP:2:eachDeprecatedRemoved',
		'crlf.PHP:1:create_functionDeprecatedRemoved', 'crlf.PHP:2:eachDeprecatedRemoved',
		"new\u{FFFD}line.php:1:create_functionDeprecatedRemoved", "new\u{FFFD}line.php:2:eachDeprecatedRemoved",
	],
	'stdin: findings on line 1 and 2 of each file read through STDIN'
);
eq( $r['not_checked'] ?? null, [ nc( 'plugin', 's', null, 'bin/tool', 'php_tag' ), nc( 'plugin', 's', null, "t\u{FFFD}.tpl", 'php_tag' ), nc( 'plugin', 's', null, "t\u{FFFD}.tpl", 'php_tag' ) ], 'stdin: the sniffed file with code on its first line is php_tag; the twins are two entries' );
$m = json_decode( raw( 'stdin.manifest.json' ), true );
$p = '/var/www/htdocs/wp-content/plugins/';
eq( $m['not_checked'] ?? null, [ $p . 's/bin/tool', $p . "s/t\x01.tpl", $p . "s/t\x02.tpl" ], 'stdin: manifest not_checked by real path, control characters kept' );
check( in_array( 'b64:' . base64_encode( $p . "\xff/node_modules/" ), $m['sniff']['skipped_dirs'] ?? [], true ), 'stdin: a skipped dir under a non-UTF-8 name is b64: in sniff.skipped_dirs' );

// Php sites: dot dirs of /var/www (the www-data home) are one entry when they hold code; one holding the public dir is walked.
$pd = out( 'phpdot' );
eq( [ $pd['status'] ?? null, field( $pd, 'safe_to_upgrade' ), $pd['errors'] ?? null, $pd['files_checked'] ?? null, $pd['files_not_checked'] ?? null ], [ 'ok', false, 3, 4, 0 ], 'phpdot: verdict and counts' );
eq( finding_files( report( 'phpdot' ) ), [ 'directory:../.release::lib/helper.php', 'directory:..::.user.php', 'directory:..::.wp-cli/packages/vendor/v/v.php' ], 'phpdot: code beside the public dir in .release, a dot file and a code file in the home are checked; the home\'s extension-less script isn\'t sniffed' );
$home = [ '/var/www/.cache/', '/var/www/.composer/', '/var/www/.npm/', '/var/www/.wp-cli/' ];
$m    = json_decode( raw( 'phpdot.manifest.json' ), true );
eq( [ $m['sniff']['skipped_dirs'] ?? null, $m['not_checked'] ?? null ], [ $home, [] ], 'phpdot: the home dirs are searched by name only' );
$pr = out( 'phpdot-root' );
eq( [ $pr['status'] ?? null, field( $pr, 'safe_to_upgrade' ), $pr['files_checked'] ?? null, $pr['files_not_checked'] ?? null ], [ 'ok', true, 1, 0 ], 'phpdot-root: htdocs -> .release is scanned as the root; tool caches give no entry' );
eq( json_decode( raw( 'phpdot-root.manifest.json' ), true )['sniff']['skipped_dirs'] ?? null, $home, 'phpdot-root: the home dirs are searched by name only' );

// A directory uid 33 can list but not search is one entry, also inside a skipped dir.
$ut = out( 'untrav' );
eq( [ $ut['status'] ?? null, field( $ut, 'safe_to_upgrade' ), $ut['files_checked'] ?? null, $ut['files_not_checked'] ?? null ], [ 'ok', null, 1, 2 ], 'untrav: verdict and counts' );
eq( report( 'untrav' )['not_checked'] ?? null, [ nc( 'plugin', 'lk', null, 'locked/', 'unreadable' ), nc( 'other', '', null, 'uploads/locked/', 'unreadable' ) ], 'untrav: unsearchable dirs are directory entries' );
eq( json_decode( raw( 'untrav.manifest.json' ), true )['not_checked'] ?? null, [ '/var/www/htdocs/wp-content/plugins/lk/locked/', '/var/www/htdocs/wp-content/uploads/locked/' ], 'untrav: manifest directory entries end with /' );

// 20,000 not_checked entries in 10M of entrypoint memory: the manifest keeps no set of them.
$pf = out( 'pharflood' );
eq( [ $pf['status'] ?? null, $pf['files_not_checked'] ?? null ], [ 'ok', 20000 ], 'pharflood: many not_checked entries in little memory' );
$pi = out( 'pharflood-info' );
eq( [ $pi['status'] ?? null, field( $pi, 'safe_to_upgrade' ), $pi['files_not_checked'] ?? null, count( report( 'pharflood-info' )['phars'] ?? [] ) ], [ 'ok', true, 0, 20000 ], 'pharflood-info: many phars kept as information in little memory' );

// ----------------------------------------------------------- file manifest

$bk = out( 'bak' );
eq( [ $bk['status'] ?? null, field( $bk, 'safe_to_upgrade' ), $bk['errors'] ?? null, $bk['files_checked'] ?? null, $bk['files_not_checked'] ?? null ], [ 'ok', true, 0, 2, 0 ], 'bak: backup-named files (bak, orig, SAVE, sql) aren\'t read, also one wp-config.php requires' );
eq( json_decode( raw( 'bak.manifest.json' ), true )['checked'] ?? null, [ '/var/www/htdocs/wp-config.php', '/var/www/htdocs/wp-content/themes/t/functions.php' ], 'bak: only the code files checked' );
eq( [ out( 'nomanifest' )['status'] ?? null, trim( raw( 'nomanifest.outdir' ) ) ], [ 'ok', './report.json' ], 'nomanifest: without COMPAT_MANIFEST, /out holds only report.json' );

// A link into an old release or the root's core is an entry by the link's own path (a release pointer beside
// current, and a non-code file link, aren't); php home dot dirs; the per-file cap; the STDIN copy cap.
$ol = out( 'oldlink' );
eq( [ $ol['status'] ?? null, field( $ol, 'safe_to_upgrade' ), $ol['files_checked'] ?? null, $ol['files_not_checked'] ?? null ], [ 'ok', null, 1, 5 ], 'oldlink: links into an old release give no verdict' );
eq( report( 'oldlink' )['not_checked'] ?? null, [ nc( 'directory', 'current', null, 'h.php', 'unreadable' ), nc( 'directory', 'current', null, 'lib/', 'unreadable' ), nc( 'directory', 'current', null, 'vendor/', 'unreadable' ), nc( 'directory', 'shared', null, 'vendor/', 'unreadable' ), nc( 'other', '', null, 'vend/', 'unreadable' ) ], 'oldlink: a file, a relative and an absolute dir link, shared/ and a top-level link into the old release; not previous or notes.txt' );
eq( json_decode( raw( 'oldlink.manifest.json' ), true )['not_checked'] ?? null, [ '/var/www/htdocs/releases/2/h.php', '/var/www/htdocs/releases/2/lib/', '/var/www/htdocs/releases/2/vendor/', '/var/www/htdocs/shared/vendor/', '/var/www/htdocs/vend/' ], 'oldlink: manifest names each link where it is, not its target' );
$cl = out( 'corelink' );
eq( [ $cl['status'] ?? null, field( $cl, 'safe_to_upgrade' ), $cl['files_checked'] ?? null, $cl['files_not_checked'] ?? null ], [ 'ok', null, 2, 11 ], 'corelink: links into core and out of /var/www give no verdict' );
eq( report( 'corelink' )['not_checked'] ?? null, [ nc( 'other', '', null, 'mu-plugins/', 'unreadable' ), nc( 'plugin', 'clean', null, 'boot.php', 'unreadable' ), nc( 'plugin', 'clean', null, 'inc/', 'unreadable' ), nc( 'other', '', null, 'plugins/coreplug/', 'unreadable' ), nc( 'plugin', 'lnk', null, 'lib.d', 'unreadable' ), nc( 'plugin', 'lnk', null, 'part', 'unreadable' ), nc( 'plugin', 'lnk', null, 'shm', 'unreadable' ), nc( 'other', '', null, 'themes/t/', 'unreadable' ), nc( 'other', '', null, 'cache/', 'unreadable' ), nc( 'other', '', null, 'uploads/d/', 'unreadable' ), nc( 'other', '', null, 'uploads/x.php', 'unreadable' ) ], 'corelink: core links (file, dir, plugin dir, theme dir, mu-plugins, a skipped name, links in uploads/) and lib.d/part/shm leaving the mount; not v.txt, out.log, readme.txt, or links to exactly /dev/null, /dev/stdout, /dev/stderr (debug.log, error_log, access, trace)' );
eq( json_decode( raw( 'corelink.manifest.json' ), true )['not_checked'] ?? null, [ '/var/www/htdocs/wp-content/mu-plugins/', '/var/www/htdocs/wp-content/plugins/clean/boot.php', '/var/www/htdocs/wp-content/plugins/clean/inc/', '/var/www/htdocs/wp-content/plugins/coreplug/', '/var/www/htdocs/wp-content/plugins/lnk/lib.d', '/var/www/htdocs/wp-content/plugins/lnk/part', '/var/www/htdocs/wp-content/plugins/lnk/shm', '/var/www/htdocs/wp-content/themes/t/', '/var/www/htdocs/wp-content/cache/', '/var/www/htdocs/wp-content/uploads/d/', '/var/www/htdocs/wp-content/uploads/x.php' ], 'corelink: manifest by link path, never a core path' );
$ph = out( 'phphome' );
eq( [ $ph['status'] ?? null, field( $ph, 'safe_to_upgrade' ), $ph['files_checked'] ?? null, $ph['files_not_checked'] ?? null ], [ 'ok', null, 2, 6 ], 'phphome: verdict and counts' );
eq(
	report( 'phphome' )['not_checked'] ?? null,
	[
		nc( 'directory', '..', null, '.config/chromium/SingletonLock', 'unreadable' ),
		nc( 'directory', '../.emptylocked', null, './', 'unreadable' ),
		nc( 'directory', '../.locked2', null, './', 'unreadable' ),
		nc( 'directory', '../.venv', null, 'bin/python', 'unreadable' ),
		nc( 'directory', '../.bashrc', null, './', 'unreadable' ),
		nc( 'directory', '..', null, '.x.php', 'unreadable' ),
	],
	'phphome: dangling links follow the rules of uploads/ in a home dir and of any dir elsewhere; dirs uid 33 can\'t open are unreadable; a dot link to a walked dir gives nothing'
);
eq( json_decode( raw( 'phphome.manifest.json' ), true )['checked'] ?? null, [ '/var/www/htdocs/index.php', '/var/www/lib/l.php' ], 'phphome: the dot link\'s target is checked by its own name' );
$sc = out( 'slowcode' );
eq( [ $sc['status'] ?? null, field( $sc, 'safe_to_upgrade' ), $sc['errors'] ?? null, $sc['files_checked'] ?? null, $sc['files_not_checked'] ?? null ], [ 'ok', false, 2, 3, 1 ], 'slowcode: a code-named file past COMPAT_FILE_TIMEOUT doesn\'t stop the scan' );
eq( report( 'slowcode' )['not_checked'] ?? null, [ nc( 'plugin', 'p', null, 'slow.php', 'timeout' ) ], 'slowcode: the slow file alone is timeout; its batch neighbours are checked' );
check( false !== strpos( raw( 'slowcode.stderr' ), ' capped' ), 'slowcode: the batch run was capped' );
check( ( $sc['duration_s'] ?? 99 ) < 60, 'slowcode: the scan ends soon after the caps (' . ( $sc['duration_s'] ?? '?' ) . ' s)' );
$bs = out( 'bigstdin' );
eq( [ $bs['status'] ?? null, field( $bs, 'safe_to_upgrade' ), $bs['errors'] ?? null, $bs['files_checked'] ?? null, $bs['files_not_checked'] ?? null ], [ 'ok', false, 1, 2, 1 ], 'bigstdin: verdict and counts' );
$r = report( 'bigstdin' );
eq( array_map( static function ( $f ) { return [ $f['file'], $f['line'] ]; }, comp_of( $r, 'plugin', 'p' )['findings'] ?? [] ), [ [ 'BIG.PHP', 40002 ] ], 'bigstdin: a 1 MiB STDIN file is read to its last line' );
eq( $r['not_checked'] ?? null, [ nc( 'plugin', 'p', null, 'HUGE.PHP', 'memory' ) ], 'bigstdin: a STDIN file over 16 MiB isn\'t copied: memory' );
$e = out( 'est-bigstdin' );
eq( [ $e['php_files'] ?? null, $e['inputs']['stdin_files'] ?? null ], [ 3, 1 ], 'est-bigstdin: the file over the STDIN cap is no PHPCS run' );

$e = out( 'est-datacap' );
eq( [ $e['php_files'] ?? null, $e['inputs']['batches'] ?? null ], [ 1, 1 ], 'est-datacap: a data-only candidate over 8 MiB is listed as code' );

// Every ok scan writes manifest.json; its checked/not_checked match the counts, and every code file of the tree, by the
// manifest's own rules, is covered (tests/manifest-check.php ran against the scanned tree).
$manifests = 0;
foreach ( glob( "$dir/*.stdout" ) as $f ) {
	$name = basename( $f, '.stdout' );
	$doc  = json_decode( (string) file_get_contents( $f ), true );
	if ( ! is_array( $doc ) || 'ok' !== ( $doc['status'] ?? null ) || ! empty( $doc['estimate'] ) || 'nomanifest' === $name ) {
		check( ! is_file( "$dir/$name.manifest.json" ), "$name: no manifest unless the scan is ok" );
		continue;
	}
	$manifests++;
	foreach ( [ 'mcheck' => 'uid 33', 'mcheck-root' => 'root' ] as $ext => $who ) {
		$mc = json_decode( raw( "$name.$ext" ), true );
		check( is_array( $mc ), "$name: manifest checked as $who (" . trim( substr( raw( "$name.$ext" ), 0, 300 ) ) . ')' );
		eq( $mc['problems'] ?? null, [], "$name: every code file is checked or under not_checked, or exempt (walked as $who)" );
	}
	eq( [ $mc['checked'] ?? null, $mc['not_checked'] ?? null ], [ $doc['files_checked'], $doc['files_not_checked'] ], "$name: manifest counts equal files_checked and files_not_checked" );
	$m = json_decode( raw( "$name.manifest.json" ), true );
	eq( $m['excluded'] ?? null, [], "$name: manifest excluded is empty" );
}
check( $manifests >= 40, "manifests checked: $manifests" );
$m = json_decode( raw( 'sniff.manifest.json' ), true );
eq( array_slice( array_keys( (array) $m ), 0, 9 ), [ 'v', 'code_extensions', 'extensions_case_insensitive', 'phar_regex', 'sniff', 'roots', 'excluded', 'old_releases', 'core' ], 'manifest: keys' );
eq( [ $m['sniff']['bytes'] ?? null, $m['sniff']['scope'] ?? null ], [ 8192, 'except_skipped_dirs' ], 'manifest: sniff window and scope' );
sort( $m['checked'] );
eq(
	$m['checked'],
	array_map(
		static function ( $f ) {
			return "/var/www/htdocs/wp-content/plugins/p/$f";
		},
		[ 'big-mixed.tpl', 'bin/tool', 'p.php', 'tpl.php', 'views/admin.tpl', 'views/bom.html', 'views/warn.html' ]
	),
	'manifest: sniff checked (the link a-tpl.txt as its target tpl.php)'
);
eq( json_decode( raw( 'wpcfg-parent.manifest.json' ), true )['checked'] ?? null, [ '/var/www/wp-config.php', '/var/www/htdocs/wp-content/plugins/p/p.php' ], 'manifest: the parent wp-config.php WordPress loads is checked' );
$m = json_decode( raw( 'php-rel.manifest.json' ), true );
eq( [ $m['old_releases'] ?? null, $m['roots'] ?? null ], [ [ '/var/www/htdocs/releases/1/' ], [ '/var/www/' ] ], 'manifest: php old releases and root' );
eq( report( 'php-rel' )['excluded_old_releases'] ?? null, [ '/var/www/htdocs/releases/1' ], 'php-rel: the old release in the report' );
$keys = [ 'v', 'status', 'site', 'target', 'safe_to_upgrade', 'errors', 'warnings', 'files_checked', 'files_not_checked', 'php_bytes' ];
$keys = array_merge( $keys, [ 'components_checked', 'components_with_errors', 'duration_s', 'tool', 'components', 'not_checked' ] );
$keys = array_merge( $keys, [ 'wordpress_installs', 'excluded_old_releases', 'phars', 'phar_named_by' ] );
eq( array_keys( report( 'php-rel' ) ), $keys, 'php-rel: report key order with COMPAT_SERVED set' );
$m = json_decode( raw( 'full.manifest.json' ), true );
eq( $m['core']['roots'] ?? null, [ '/var/www/htdocs/releases/1/' ], 'manifest: core root is the resolved WordPress root' );
check( ! preg_grep( '#/releases/1/(wp-includes/|wp-settings\.php$)#', $m['checked'] ?? [] ), 'manifest: root core is never checked' );
check( in_array( '/var/www/htdocs/releases/1/wp-content/plugins/hardlink/h1.php', $m['checked'] ?? [], true ) xor in_array( '/var/www/htdocs/releases/1/wp-content/plugins/hardlink/h2.php', $m['checked'] ?? [], true ), 'manifest: a hard-linked file is listed once' );
$m = json_decode( raw( 'nested.manifest.json' ), true );
eq( $m['not_checked'] ?? null, [ '/var/www/htdocs/old/', '/var/www/htdocs/wp-content/plugins/fakecore/' ], 'manifest: nested installs are directory entries' );

// The whole of /var/www, and every install judged by its version.

/** The report's installs as "dir version live". */
function installs( string $name ): array {
	$all = report( $name )['wordpress_installs'] ?? null;
	if ( ! is_array( $all ) ) {
		return [ 'missing' ];
	}
	return array_map(
		static function ( $i ) {
			return $i['dir'] . ' ' . $i['version'] . ( $i['live'] ? ' live' : '' );
		},
		$all
	);
}

/** [ status, verdict, errors, files_checked, files_not_checked ] of a run. */
function counts( string $name ): array {
	$d = out( $name );
	return [ $d['status'] ?? null, field( $d, 'safe_to_upgrade' ), $d['errors'] ?? null, $d['files_checked'] ?? null, $d['files_not_checked'] ?? null ];
}

$wa = report( 'wpapp' );
eq( counts( 'wpapp' ), [ 'ok', false, 5, 7, 1 ], 'wpapp: everything in /var/www beside the WordPress root is scanned' );
eq( finding_files( $wa ), [ 'directory:::.wp-cli/packages/vendor/x/legacy.php', 'directory:::adminer.php', 'directory:htdocs-backup::wp-content/plugins/q/q.php', 'directory:vendor::autoload.php', 'other:::uploads/u.php' ], 'wpapp: vendor/, adminer.php, the copy\'s plugin, a WP-CLI package; uploads/ by name only' );
eq( $wa['not_checked'] ?? null, [ nc( 'directory', 'htdocs-backup', null, './', 'nested_wordpress' ) ], 'wpapp: the copy\'s 6.1 core isn\'t supported: nested_wordpress' );
eq( installs( 'wpapp' ), [ '/var/www/htdocs 6.8.3 live', '/var/www/htdocs-backup 6.1.1' ], 'wpapp: both installs with their versions, the live one first' );
eq( [ counts( 'wpapp-supported' ), report( 'wpapp-supported' )['not_checked'] ?? null ], [ [ 'ok', false, 5, 7, 0 ], [] ], 'wpapp-supported: a supported branch\'s core is left out silently' );
eq( out( 'est-wpapp' )['php_files'] ?? null, 8, 'est-wpapp: counts equal the scan' );
$old = report( 'oldcall' );
eq( [ counts( 'oldcall' ), array_key_exists( 'phars', $old ) || array_key_exists( 'excluded_old_releases', $old ), installs( 'oldcall' ) ], [ [ 'ok', false, 5, 7, 1 ], false, [ '/var/www/htdocs 6.8.3 live', '/var/www/htdocs-backup 6.1.1' ] ], 'oldcall: a v3.11.1 call: no supported branches, no phar or release keys' );
eq( counts( 'nolive' ), [ 'ok', false, 2, 2, 0 ], 'nolive: the scan path isn\'t an install: no live root, so uploads/ is sniffed; the install below it is supported' );
eq( installs( 'nolive' ), [ '/var/www/htdocs/wp 6.8.1' ], 'nolive: no live install' );
eq( [ counts( 'phpwpcore' ), installs( 'phpwpcore' ) ], [ [ 'ok', true, 0, 2, 0 ], [ '/var/www/htdocs/blog 6.8.3' ] ], 'phpwpcore: WordPress inside a php site: its core judged by version, not scanned' );
eq( [ counts( 'phpwpcore-old' ), report( 'phpwpcore-old' )['not_checked'] ?? null ], [ [ 'ok', null, 0, 2, 1 ], [ nc( 'directory', 'htdocs/blog', null, './', 'nested_wordpress' ) ] ], 'phpwpcore-old: without a supported branch, nested_wordpress' );
eq( [ counts( 'oldcall-php' ), array_key_exists( 'phars', report( 'oldcall-php' ) ) ], [ [ 'ok', null, 0, 2, 1 ], false ], 'oldcall-php: a v3.11.1 call on a php site' );
eq( [ counts( 'mountcore' ), installs( 'mountcore' ) ], [ [ 'ok', true, 0, 1, 0 ], [ '/var/www/htdocs 6.1.1 live' ] ], 'mountcore: the version is read where PHP reads it, through a mount over wp-includes' );
$max            = '6.8.' . str_repeat( 'a', 60 );
$quote_installs = [ '/var/www/htdocs 6.8.3 live', '/var/www/brace ', '/var/www/dollar ', '/var/www/long ', "/var/www/max $max" ];
$quote_installs[] = '/var/www/single 6.9.1';
eq( installs( 'wpquotes' ), $quote_installs, 'wpquotes: either quote style; a value with $ or {, or over 64 characters, unknown' );
$unknown_cores = [
	nc( 'directory', 'brace', null, './', 'nested_wordpress' ),
	nc( 'directory', 'dollar', null, './', 'nested_wordpress' ),
	nc( 'directory', 'long', null, './', 'nested_wordpress' ),
];
eq( report( 'wpquotes' )['not_checked'] ?? null, $unknown_cores, 'wpquotes: an unknown version is never a supported branch' );

eq( [ counts( 'wpold-served' ), report( 'wpold-served' )['excluded_old_releases'] ?? null ], [ [ 'ok', true, 0, 2, 0 ], [ '/var/www/htdocs/releases/1', '/var/www/htdocs/releases/2' ] ], 'wpold-served: nginx serves current: the old releases are left out' );
foreach ( [ 'wpold-noserved', 'wpold-above', 'wpold-oldcall' ] as $name ) {
	eq( [ counts( $name ), finding_files( report( $name ) ) ], [ [ 'ok', false, 2, 6, 0 ], [ 'directory:htdocs::releases/1/wp-content/plugins/old/old.php', 'directory:htdocs::releases/2/x.php' ] ], "$name: not sure, above current, or a v3.11.1 call: every release scanned" );
}
eq( report( 'wpold-noserved' )['excluded_old_releases'] ?? null, [], 'wpold-noserved: none left out' );
eq( [ counts( 'wpold-hint' ), report( 'wpold-hint' )['excluded_old_releases'] ?? null ], [ [ 'ok', false, 1, 4, 0 ], [ '/var/www/htdocs/releases/2' ] ], 'wpold-hint: a scan path in an old release keeps that release scanned' );
eq( out( 'phpold-noserved' )['errors'] ?? null, 3, 'phpold-noserved: an empty COMPAT_SERVED leaves no release out on php sites either' );

$er = report( 'extraroot' );
eq( counts( 'extraroot' ), [ 'ok', false, 2, 3, 0 ], 'extraroot: uploads linked into a mounted dir is followed; the other mount is searched by name' );
eq( finding_files( $er ), [ 'directory:/srv/shared::lib/y.inc', 'other:::uploads/2026/x.php' ], 'extraroot: findings by the link\'s path, and by the mount\'s' );
eq( json_decode( raw( 'extraroot.manifest.json' ), true )['roots'] ?? null, [ '/var/www/', '/mnt/media/', '/srv/shared/' ], 'extraroot: manifest roots' );
eq( [ counts( 'extraroot-none' ), report( 'extraroot-none' )['not_checked'] ?? null ], [ [ 'ok', null, 0, 1, 1 ], [ nc( 'other', '', null, 'uploads/', 'unreadable' ) ] ], 'extraroot-none: without the mount the link dangles: unreadable' );

eq( counts( 'secretroot' ), [ 'ok', false, 1, 1, 1 ], 'secretroot: wp-config.php linked into a mount is checked' );
eq( finding_files( report( 'secretroot' ) ), [ 'other:wp-config.php::htdocs/wp-config.php' ], 'secretroot: by the link\'s path' );
$file_root = nc( 'directory', '/srv/one.php', null, './', 'unreadable' );
eq( report( 'secretroot' )['not_checked'] ?? null, [ $file_root ], 'secretroot: a root that is a file is unreadable' );

$content_out = [
	'shared' => [ 'directory:htdocs::shared/lib.php', 'directory:htdocs::shared/vendor/acme/x.php' ],
	'away'   => [ 'directory:content::lib/x.php' ],
	'app'    => [ 'directory:htdocs/app::bootstrap.php', 'directory:htdocs/app::vendor/x.php' ],
	'mount'  => [ 'directory:/mnt/shared::lib/x.php' ],
];
foreach ( $content_out as $v => $want ) {
	$r = report( "contentout-$v" );
	$what = "contentout-$v: code beside a wp-content outside the WordPress directory is checked";
	eq( [ finding_files( $r ), $r['not_checked'] ?? null ], [ $want, [] ], $what );
}

eq( counts( 'require' ), [ 'ok', null, 0, 1, 7 ], 'require: prepend and append targets the scan didn\'t read give no verdict' );
eq(
	array_column( report( 'require' )['not_checked'] ?? [], 'file' ),
	[ '/usr/local/etc/php/xhprof.php', '/var/www/htdocs/wp-includes/version.php', '/var/www/htdocs/wp-cli.phar', '/var/www/htdocs/notes.txt', 'rel.php', 'waf.php', '/opt/append.php' ],
	'require: outside the site, in core, a phar, not code, relative; from .user.ini files too, also in uploads/ (the scanned wordfence-waf.php and `none` give nothing)'
);

eq( counts( 'longline' ), [ 'ok', null, 0, 1, 4 ], 'longline: a line too long to read, or many long ones, is no tool_error' );
$bd = [ counts( 'bigdecl' ), finding_files( report( 'bigdecl' ) ) ];
eq( $bd, [ [ 'ok', false, 1, 2, 0 ], [ 'other:::index.php' ] ], 'bigdecl: a declared-class list too long for a line is no tool_error' );
$long_nc = [
	nc( 'other', '', null, '/var/www/htdocs/.user.ini', 'unreadable' ),
	nc( 'other', '', null, '/var/www/htdocs/edge/.user.ini', 'unreadable' ),
	nc( 'directory', 'htdocs/blog', null, './', 'nested_wordpress' ),
	nc( 'directory', 'htdocs/many', null, './', 'nested_wordpress' ),
];
eq( report( 'longline' )['not_checked'] ?? null, $long_nc, 'longline: a .user.ini with such a line is an entry, also one ending at the buffer end' );
$what = 'longline: a version.php line too long to read, or more than one version line, is an unknown version';
eq( installs( 'longline' ), [ '/var/www/htdocs/blog ', '/var/www/htdocs/many ' ], $what );

$styles = [ 'bom', 'cr', 'crlf', 'plain', 'section' ];
$pre    = array_map( static function ( $d ) { return "/var/www/htdocs/$d/pre.txt"; }, $styles );
eq( counts( 'userini' ), [ 'ok', null, 0, 1, 6 ], 'userini: every prepend target is unread' );
$ui = report( 'userini' )['not_checked'] ?? [];
$sjis = nc( 'other', '', null, '/var/www/htdocs/sjis/.user.ini', 'unreadable' );
eq( $ui[0] ?? null, $sjis, 'userini: a source encoding set is an entry; switched off, none' );
eq( array_column( array_slice( $ui, 1 ), 'file' ), $pre, 'userini: a BOM, a bare CR, CRLF and `[section] key=` read as by PHP' );

$ci = [
	'/var/www/htdocs/releases/2/wp-includes/.user.ini',
	'/var/www/htdocs/releases/2/blog/wp-admin/.user.ini',
	'/var/www/htdocs/current/wp-admin/waf.php',
	'/var/www/htdocs/current/blog/wp-includes/boot.php',
];
eq( counts( 'coreini' ), [ 'ok', null, 0, 1, 4 ], 'coreini: prepend targets in core, and .user.ini links that can\'t be followed, give no verdict' );
eq( array_column( report( 'coreini' )['not_checked'] ?? [], 'file' ), $ci, 'coreini: .user.ini files in core are read, not the old release\'s' );
$ia = [ counts( 'inialias' ), array_column( report( 'inialias' )['not_checked'] ?? [], 'file' ) ];
$ia_want = [ [ 'ok', null, 0, 2, 1 ], [ '/var/www/htdocs/alias/pre.txt' ] ];
eq( $ia, $ia_want, 'inialias: a .user.ini is read though a code-named link to it was listed first' );

foreach ( [ 'phar-info' => null, 'phar-named' => 'boot.php', 'phar-upper' => 'boot.php', 'phar-split' => 'boot.php', 'phar-pharmacy' => null ] as $name => $by ) {
	$r     = report( $name );
	$phars = [ '/var/www/htdocs/wp-content/plugins/p/lib.phar', '/var/www/htdocs/wp-cli.phar' ];
	$named = null === $by ? null : "/var/www/htdocs/wp-content/plugins/p/$by";
	$nc    = null === $by ? [] : [ nc( 'plugin', 'p', null, 'lib.phar', 'phar' ), nc( 'directory', 'htdocs', null, 'wp-cli.phar', 'phar' ) ];
	eq( [ $r['phars'] ?? null, field( $r, 'phar_named_by' ), $r['not_checked'] ?? null ], [ null === $by ? $phars : [], $named, $nc ], "$name: phars are information unless scanned code names one" );
	eq( field( out( $name ), 'safe_to_upgrade' ), null === $by ? true : null, "$name: verdict" );
}
tool_error( 'pharslow', 'timed out after 3 s at htdocs/wp-content/plugins/p/big.php', 1 );
$secs = trim( raw( 'pharslow.secs' ) );
check( '' !== $secs && (int) $secs <= 30, "pharslow: the search for a phar reference stops at the deadline ($secs s)" );
$r = report( 'phar-oldcall' );
eq( [ array_key_exists( 'phars', $r ), array_column( $r['not_checked'] ?? [], 'reason' ) ], [ false, [ 'phar', 'phar' ] ], 'phar-oldcall: a v3.11.1 call keeps phar entries' );

$li = report( 'lint' );
eq( counts( 'lint' ), [ 'ok', false, 3, 7, 3 ], 'lint: verdict and counts' );
eq(
	array_map( static function ( $f ) { return $f['file'] . ':' . $f['line'] . ':' . $f['source']; }, comp_of( $li, 'plugin', 'p' )['findings'] ?? [] ),
	[ 'attr.php:3:CompatScanner.Syntax.ParseError', 'pipe.php:2:CompatScanner.Syntax.ParseError', 'unclosed.php:3:CompatScanner.Syntax.ParseError' ],
	'lint: `#[` before code, the pipe operator and an unclosed comment fail on 8.4; an <?xml template and two files declaring one function don\'t'
);
$templates = [
	nc( 'plugin', 'p', null, 'views/attr.tpl', 'php_tag' ),
	nc( 'plugin', 'p', null, 'views/broken.tpl', 'php_tag' ),
	nc( 'plugin', 'p', null, 'views/unclosed.tpl', 'php_tag' ),
];
eq( $li['not_checked'] ?? null, $templates, 'lint: a template with text before its tag that fails the lint can\'t be confirmed' );
// A function PHP adds is fatal to declare from that version on: the target's own lint says so where PHP binds it at compile time, the sniff elsewhere.
$lint     = 'CompatScanner.Syntax.ParseError';
$sniff    = 'CompatScanner.Functions.NativeDeclared.Found';
$always   = [ "poly.php:$lint", "polytwice.php:$lint", "strlen.php:$lint", "twice.php:$lint" ];
$csniff   = 'CompatScanner.Classes.NativeDeclared.Found';
$class83  = [ "override.php:$csniff", "stublate.php:$csniff", "unitenum.php:$csniff" ];
// A file whose only code is a block the target skips runs nothing there: stublate.php from 8.4, verhigh.php at 8.6.
$class84  = [ "override.php:$csniff", "unitenum.php:$csniff" ];
$class85  = array_merge( $class84, [ "nodiscard.php:$csniff" ] );
$no_guard = [ "defined.php:$sniff", "iftrue.php:$sniff", "nested.php:$sniff", "nsbrace.php:$lint", "other.php:$sniff", "try.php:$sniff" ];
// A top-level function is bound when PHP compiles the file, so an early return on the version comes too late.
$no_guard = array_merge( $no_guard, [ "earlyver.php:$lint", "verhigh.php:$sniff" ] );
$by_ver   = [
	'8.3' => array_merge( $always, $class83 ),
	'8.4' => array_merge( [ "find.php:$lint", "legacy.php:$lint" ], $always, $class84 ),
	'8.5' => array_merge( [ "find.php:$lint", "first.php:$lint", "legacy.php:$lint" ], $always, $no_guard, $class85 ),
	'8.6' => array_merge( [ "clamp.php:$lint", "find.php:$lint", "first.php:$lint", "legacy.php:$lint" ], $always, array_diff( $no_guard, [ "verhigh.php:$sniff" ] ), $class85 ),
];
foreach ( $by_ver as $v => $want ) {
	sort( $want );
	$r   = report( "native-$v" );
	$got = array_map( static function ( $f ) { return $f['file'] . ':' . $f['source']; }, comp_of( $r, 'plugin', 'p' )['findings'] ?? [] );
	sort( $got );
	$what = "native-$v: functions native in the target only; guarded by function_exists() on the name, namespaced and methods aren't";
	eq( [ $got, $r['not_checked'] ?? null ], [ $want, [] ], $what );
}

foreach ( [ 'history', 'history-83' ] as $name ) {
	$quoted = [ counts( $name ), report( $name )['not_checked'] ?? null ];
	eq( $quoted, [ [ 'ok', true, 0, 3, 0 ], [] ], "$name: a shell history and a script quoting <?php are no entry" );
}
$l85  = report( 'lint-85' );
$got  = [ counts( 'lint-85' ), finding_files( $l85 ), $l85['not_checked'] ?? null ];
$what = 'lint-85: PHP 8.5 lints at 8.5, where the pipe operator parses';
eq( $got, [ [ 'ok', false, 2, 7, 3 ], [ 'plugin:p::attr.php', 'plugin:p::unclosed.php' ], $templates ], $what );
$l74 = report( 'lint-74' );
$l74sources = array_column( comp_of( $l74, 'plugin', 'p' )['findings'] ?? [], 'source' );
eq( [ in_array( 'CompatScanner.Syntax.ParseError', $l74sources, true ), array_column( $l74['not_checked'] ?? [], 'file' ) ], [ false, [ 'views/broken.tpl' ] ], 'lint-74: targets before 8.0 aren\'t linted (broken.tpl is PHPCS\'s own unparseable)' );

// Files not named as code, and templates under any name PHP apps include, can't prove a break; nor names 8.0 still takes.
$ln_tags = [ nc( 'directory', 'vendor', null, 'phpunit/templates/method.tpl', 'php_tag' ), nc( 'directory', 'vendor', null, 'x/stubs/class.stub', 'php_tag' ) ];
foreach ( [ 'php3', 'php4', 'php6', 'php8', 'phps', 'pht', 'thtml', 'view', 'xhtml' ] as $e ) {
	$ln_tags[] = nc( 'directory', 'views', null, "header.$e", 'php_tag' );
}
// PHP 8.4 reserves `readonly` and `never` as names; PHP 8.0 doesn't.
$ln_reserved = [ 'other:::nv.php', 'other:::nw.php', 'other:::ro.php' ];
foreach ( [ 'lintnames' => $ln_reserved, 'lintnames-80' => [] ] as $name => $reserved ) {
	$r   = report( $name );
	$got = [ finding_files( $r ), array_values( array_filter( $r['not_checked'] ?? [], static function ( $e ) { return 'php_tag' === $e['reason']; } ) ) ];
	eq( $got, [ array_merge( [ 'other:::broken.php' ], $reserved, [ 'other:::tw.php' ] ), $ln_tags ], "$name: lint failures of non-code names are php_tag" );
}
$tw = comp_of( report( 'lintnames' ), 'other', '' )['findings'] ?? [];
eq( end( $tw )['message'] ?? null, 'Fatal error: Cannot redeclare function p_tw() (previously declared in /var/www/htdocs/tw.php:2)', 'lintnames: the lint message keeps the earlier declaration\'s place' );

// Each guard shape per target: reported exactly as the table says, never quiet where PHP fails, and PHP agrees.
$guards = require '/t/guards.php';
foreach ( [ '8.2', '8.3', '8.4', '8.5', '8.6' ] as $v ) {
	$reported = [];
	foreach ( comp_of( report( "guards-$v" ), 'directory', 'g' )['findings'] ?? [] as $f ) {
		if ( preg_match( '/^CompatScanner\.(?:(?:Functions|Classes)\.NativeDeclared\.|Syntax\.ParseError\z)/', $f['source'] ) ) {
			$reported[ basename( $f['file'], '.php' ) ] = true;
		}
	}
	$wrong = [];
	foreach ( $guards as list( $id, $target, $php, $scanner ) ) {
		$bad = ( 'reported' === $scanner ) !== isset( $reported[ $id ] ) || ( 'fatal' === $php && 'quiet' === $scanner );
		if ( $target === $v && $bad ) {
			$wrong[] = $id;
		}
	}
	eq( [ $wrong, report( "guards-$v" )['not_checked'] ?? null ], [ [], [] ], "guards-$v: each shape reported exactly as tests/guards.php says" );
	eq( trim( raw( "guards-$v.truth" ) ), 'checked', "guards-$v: PHP $v runs exactly the shapes tests/guards.php says it runs" );
}

// PHP 8.0's names from 8.0 on, the date extension's 8.3 classes from 8.3.
$nt80 = [ 'other:::attribute.php', 'other:::contains.php', 'other:::starts.php', 'other:::stringable.php', 'other:::valueerror.php' ];
foreach ( [ '7.4' => [], '8.0' => $nt80, '8.3' => array_merge( [ 'other:::attribute.php', 'other:::contains.php', 'other:::dateerror.php' ], array_slice( $nt80, 2 ) ) ] as $v => $want ) {
	eq( finding_files( report( "nativetables-$v" ) ), $want, "nativetables-$v: names native in the target, declared unguarded" );
}

// symfony/polyfill's stubs, bootstrap85.php, polyfill-php84's Resources/*.php and polyfill-php83's bootstrap81.php, which PHP never runs or loads on the target, give no error there; look-alikes do.
$parse  = 'CompatScanner.Syntax.ParseError';
$names  = 'PHPCompatibility.Namespaces.ReservedNames.';
$always = [
	"acme/always/bootstrap85.php:$parse",
	"acme/autoloaded/bootstrap85.php:$parse",
	"acme/bigsib/bootstrap85.php:$parse",
	"acme/gatetxt/broken.php:$parse",
	"acme/quoted/bootstrap85.php:$parse",
	"acme/unreadsib/bootstrap85.php:$parse",
];
$pf     = [
	'8.0' => $always,
	'8.1' => $always,
	// A gate 8.4.1 passes loads it on 8.4; a sibling too big or unreadable to check may load it too.
	'8.2' => [
		"acme/always/bootstrap85.php:$parse",
		"acme/autoloaded/bootstrap85.php:$parse",
		"acme/bigsib/bootstrap85.php:$parse",
		"acme/gatetxt/broken.php:$parse",
		"acme/quoted/bootstrap85.php:$parse",
		"acme/random/Engine.php:{$names}randomFound",
		"acme/unreadsib/bootstrap85.php:$parse",
	],
	'8.4' => [
		"acme/always/bootstrap85.php:$parse",
		"acme/autoloaded/bootstrap85.php:$parse",
		"acme/bigsib/bootstrap85.php:$parse",
		"acme/from84/bootstrap85.php:$parse",
		"acme/gate841/bootstrap85.php:$parse",
		"acme/gatetxt/broken.php:$parse",
		"acme/pdo/Mysql.php:{$names}pdoFound",
		"acme/quoted/bootstrap85.php:$parse",
		"acme/random/Engine.php:{$names}randomFound",
		"acme/unreadsib/bootstrap85.php:$parse",
	],
	'8.5' => [ "acme/random/Engine.php:{$names}randomFound" ],
];
foreach ( $pf as $v => $want ) {
	$got = [];
	foreach ( comp_of( report( "polyfill-$v" ), 'directory', 'vendor' )['findings'] ?? [] as $f ) {
		if ( 'ERROR' === $f['type'] ) {
			$got[] = $f['file'] . ':' . $f['source'];
		}
	}
	sort( $got );
	eq( $got, $want, "polyfill-$v: errors only where PHP would load or run the file" );
}
// PHP 8.5 parses bootstrap85.php: only the unreadable sibling is an entry.
foreach ( [ '8.0', '8.1', '8.2', '8.4', '8.5' ] as $v ) {
	$pf  = report( "polyfill-$v" );
	$got = [ array_column( $pf['not_checked'] ?? [], 'file' ), raw( "polyfill-$v.stderr" ) ];
	eq( $got, [ [ 'acme/unreadsib/load.php' ], '' ], "polyfill-$v: no other entry, nothing on stderr" );
}
// An autoload list too big or unreadable to check may load the gated file on every version.
foreach ( [ 'big', 'unread' ] as $m ) {
	$want = [ 'directory:vendor::acme/boot/bootstrap85.php' ];
	eq( finding_files( report( "autoload-$m" ) ), $want, "autoload-$m: the gated file an unknown autoload list may load keeps its error" );
}
// A package file loaded only from the next minors on, through an if/elseif chain, is out of the verdict, PHPCS findings and classes included; other loads keep it in.
$kept = [];
foreach ( [ 'array', 'arraysub', 'deep', 'dir2', 'dirdir', 'dotdot', 'elseonly', 'low', 'nonver', 'unread', 'unreadsub' ] as $d ) {
	$kept[] = "directory:vendor::acme/$d/x.php";
}
$at81 = [ 'directory:vendor::acme/b81/b81.php', 'directory:vendor::acme/decl/fiber.php', 'directory:vendor::acme/own/x.php', 'directory:vendor::acme/php84/x.php' ];
$gc   = [
	'8.0' => array_merge( [ 'directory:app::x.php' ], $kept, [ 'other:::fiber.php' ] ),
	'8.1' => array_merge( [ 'directory:app::x.php' ], $kept, $at81 ),
	'8.2' => array_merge( [ 'directory:app::x.php' ], $kept, array_slice( $at81, 1 ) ),
	'8.3' => array_merge( [ 'directory:app::x.php' ], $kept, array_slice( $at81, 1 ) ),
];
foreach ( $gc as $v => $want ) {
	sort( $want );
	eq( array_values( array_unique( finding_files( report( "gatechain-$v" ) ) ) ), $want, "gatechain-$v: a package file is left out only where its package loads it above the target alone" );
}
tool_error( 'slowsib', 'timed out after 3 s at htdocs/vendor/acme/slow/a.php', 1 );
$secs = trim( raw( 'slowsib.secs' ) );
check( '' !== $secs && (int) $secs <= 9, "slowsib: the files beside a failing one are read only until the deadline ($secs s)" );
eq( finding_files( report( 'appgate' ) ), [ 'directory:lib::bootstrap85.php' ], 'appgate: app code outside a Composer package keeps its lint error, whatever its siblings gate' );

// Uses of a name in a block that runs only where it exists, or not on the target, give no finding; PHP agrees on each row.
$useGuards = require '/t/use-guards.php';
foreach ( [ '7.4', '8.0' ] as $v ) {
	$reported = [];
	foreach ( comp_of( report( "useguards-$v" ), 'directory', 'u' )['findings'] ?? [] as $f ) {
		$reported[ basename( $f['file'], '.php' ) ][] = $f['source'];
	}
	$wrong = [];
	foreach ( $useGuards as $row ) {
		list( $id, $target, $php, $scanner ) = $row;
		$sources = $reported[ $id ] ?? [];
		sort( $sources );
		$exact = ! isset( $row[5] ) || $row[5] === $sources;
		$bad   = ( 'reported' === $scanner ) !== isset( $reported[ $id ] ) || ( 'ok' !== $php && 'quiet' === $scanner ) || ! $exact;
		if ( $target === $v && $bad ) {
			$wrong[] = $id;
		}
	}
	eq( [ $wrong, report( "useguards-$v" )['not_checked'] ?? null ], [ [], [] ], "useguards-$v: each use reported exactly as tests/use-guards.php says" );
	eq( trim( raw( "useguards-$v.truth" ) ), 'checked', "useguards-$v: PHP $v runs exactly the uses tests/use-guards.php says it runs" );
}

// Old polyfill stubs only a classmap loads, and the guarded current one, are quiet; a site's own Attribute isn't.
foreach ( [ '8.0', '8.1' ] as $v ) {
	eq( finding_files( report( "oldstubs-$v" ) ), [ 'directory:app::Attribute.php' ], "oldstubs-$v: only the unguarded Attribute outside the polyfill's stubs" );
}
eq( finding_files( report( 'declared' ) ), [ 'directory:app::fiber.php', 'directory:app::random.php' ], 'declared: a new class the site declares where that runs on the target is no finding' );
eq( finding_files( report( 'inertedge' ) ), [ 'other:::closetag.php', 'other:::left.php' ], 'inertedge: code before the version test, or past a close tag, still runs' );
$tl = [
	'8.0' => [],
	'8.1' => [ 'other:::globals.php', 'other:::inert.php', 'other:::readonly.php' ],
	'8.2' => [ 'other:::globals.php', 'other:::inert.php', 'other:::newro.php', 'other:::readonly.php' ],
	'8.3' => [ 'other:::globals.php', 'other:::inert.php', 'other:::newro.php', 'other:::readonly.php', 'other:::statics.php' ],
];
foreach ( $tl as $v => $want ) {
	eq( finding_files( report( "targetlint-$v" ) ), $want, "targetlint-$v: the lint fails exactly where PHP $v does" );
}
$pt = [ nc( 'directory', 'lib', null, 'stubs/model.stub', 'php_tag' ), nc( 'directory', 'vendor', null, 'acme/x/views/page.tpl', 'php_tag' ) ];
eq( [ counts( 'pkgtpl' ), report( 'pkgtpl' )['not_checked'] ?? null ], [ [ 'ok', null, 0, 1, 2 ], $pt ], 'pkgtpl: generator templates in a package\'s stubs/ or templates/ aren\'t checked; the same names elsewhere are' );
$pt_info = json_decode( raw( 'pkgtpl.manifest.json' ), true )['information'] ?? [];
$nested  = '/var/www/htdocs/lib/vendor/acme/pkg/vendor/local/tool/templates/y.tpl';
check( in_array( $nested, $pt_info, true ), 'pkgtpl: a template below a Composer vendor dir right inside a package is one' );
eq( counts( 'tplalias' ), [ 'ok', true, 0, 1, 0 ], 'tplalias: a template below a nested vendor dir is one; its code-named hard link is checked' );
$drop = json_decode( raw( 'tplalias.mcheck-drop' ), true );
$lost = 'code file neither checked nor not_checked: /var/www/htdocs/x.php';
eq( $drop['problems'] ?? null, [ $lost ], 'tplalias: the manifest check catches a template\'s hard link left out of checked' );

// A .user.ini may turn short tags on, so files with a bare `<?` are checked either way.
eq( [ counts( 'shorttag' ), finding_files( report( 'shorttag' ) ) ], [ [ 'ok', true, 0, 5, 0 ], [] ], 'shorttag: with short tags off, `<?` blocks are text, and a file with no code gives nothing' );
$want = [ [ 'ok', false, 3, 5, 0 ], [ 'directory:views::short.tpl', 'directory:views::xmlcall.tpl', 'other:::short.php' ] ];
eq( [ counts( 'shorttag-on' ), finding_files( report( 'shorttag-on' ) ) ], $want, 'shorttag-on: with short tags on, `<?` blocks are code, in any file, also `<?xmlwriter_open_memory();`; an XML file isn\'t' );
$want = [ 'directory:../lib::beside.php', 'directory:off::quiet.php', 'other:::on.php' ];
eq( finding_files( report( 'shortini' ) ), $want, 'shortini: short tags on where a .user.ini from the doc root down turns them on, and beside the doc root' );
$want = [ 'directory:sub::off/below.php', 'directory:sub::on.php', 'other:::top.php' ];
eq( finding_files( report( 'shortdeep' ) ), $want, 'shortdeep: a .user.ini that turns short tags on anywhere below the doc root counts for every file' );
eq( finding_files( report( 'shortrootoff-on' ) ), [ 'directory:sub::on.php', 'other:::top.php' ], "shortrootoff-on: a .user.ini Off never holds over EE's On, since PHP-FPM may skip the doc root's .user.ini" );
foreach ( [ 'shortrootsub', 'shortrootsub-on' ] as $name ) {
	eq( finding_files( report( $name ) ), [ 'directory:sub::on.php', 'other:::top.php' ], "$name: a deeper On counts over the doc root's Off" );
}
eq( [ finding_files( report( 'shortcase-on' ) ), report( 'shortcase-on' )['not_checked'] ?? null ], [ [ 'other:::top.php' ], [] ], 'shortcase-on: PHP ignores a mis-cased .user.ini key, so the default On holds and nothing is prepended' );
foreach ( [ 'app' => 'directory:app::public/view.php', 'zz' => 'directory:public::view.php' ] as $d => $file ) {
	eq( finding_files( report( "shortlink-$d" ) ), [ $file ], "shortlink-$d: the On of a linked doc root's .user.ini counts whichever name the walk reaches first" );
}
foreach ( [ 'app' => 'directory:app::view.php', 'zz' => 'directory:public::shared/view.php' ] as $d => $file ) {
	eq( finding_files( report( "shortshared-$d" ) ), [ $file ], "shortshared-$d: a .user.ini On in a directory linked in below the doc root counts" );
}
eq( finding_files( report( 'shortwplink' ) ), [ 'plugin:p::view.php' ], 'shortwplink: a .user.ini On in a plugin linked in from outside the doc root counts' );
eq( finding_files( report( 'shortlinkoff-on' ) ), [ 'directory:app::public/view.php' ], "shortlinkoff-on: a linked doc root's .user.ini Off doesn't hold over EE's On" );
eq( finding_files( report( 'shortinilink' ) ), [ 'directory:public::view.php' ], "shortinilink: a .user.ini linked into the doc root counts there, whichever name the walk reads first" );
eq( finding_files( report( 'shortinilinkoff-on' ) ), [ 'directory:public::view.php' ], "shortinilinkoff-on: a .user.ini Off linked into the doc root doesn't hold over EE's On" );
foreach ( [ 'htdocs' => 'directory:../app::view.php', 'public' => 'directory:app::view.php' ] as $r => $file ) {
	eq( finding_files( report( "shortup-$r" ) ), [ $file ], "shortup-$r: a .user.ini On reached through a link below the doc root to its parent counts" );
}
$ui = [ nc( 'other', '', null, '/var/www/htdocs/current/public/.user.ini', 'unreadable' ) ];
foreach ( [ 'prev' => $ui, 'env' => $ui, 'usr' => [], 'live' => [], 'rel' => [] ] as $row => $want ) {
	eq( report( "userinc-$row" )['not_checked'] ?? null, $want, "userinc-$row: a .user.ini include_path is an unreadable entry only when it may lead into a left-out old release" );
}
eq( [ counts( 'userinc-prev-unsure' ), finding_files( report( 'userinc-prev-unsure' ) ) ], [ [ 'ok', false, 1, 3, 0 ], [ 'directory:previous::lib/x.php' ] ], 'userinc-prev-unsure: with nothing left out, the old release is checked and the include_path gives no entry' );
$ui = [ nc( 'other', '', null, '/var/www/htdocs/current/.user.ini', 'unreadable' ) ];
foreach ( [ 'above' => [], 'abovelink' => $ui, 'aboveup' => $ui ] as $row => $want ) {
	eq( report( "userinc-$row" )['not_checked'] ?? null, $want, "userinc-$row: a .user.ini above the doc root is an unreadable entry only when public/ links to it" );
}
$ui = [ nc( 'directory', 'current', null, 'public/.user.ini', 'unreadable' ) ];
$pp = [ nc( 'other', '', null, '/var/www/htdocs/releases/1/prepend.php', 'unreadable' ) ];
$uo = [
	'on'             => [ null, [], $ui ],
	'prepend'        => [ null, [], $ui ],
	'on-shared'      => [ false, [ 'directory:current::public/view.php' ], [] ],
	'prepend-shared' => [ null, [], $pp ],
];
foreach ( $uo as $row => $want ) {
	$r   = report( "uiniold-$row" );
	$got = [ field( $r, 'safe_to_upgrade' ), finding_files( $r ), $r['not_checked'] ?? null ];
	eq( $got, $want, "uiniold-$row: a live .user.ini linked into a left-out old release is unreadable; linked from shared/, it is read" );
}
foreach ( [ 'rels' => [ 'rels/', '/var/www/htdocs' ], 'up' => [ 'up/', '/var/www/htdocs' ], 'project' => [ null, '/var/www/project' ] ] as $v => list( $file, $site ) ) {
	$want = [ $file ? [ nc( 'directory', 'shared', null, $file, 'unreadable' ) ] : [], [ "$site/releases/1" ] ];
	$r    = report( "rellink-$v" );
	eq( [ $r['not_checked'] ?? null, $r['excluded_old_releases'] ?? null ], $want, "rellink-$v: a link to releases/ or an ancestor of it is an unreadable entry, unless nginx serves through it" );
}
// A documented limit: short tags on for the whole scan check page.php without the block they hide.
eq( counts( 'shorthide' ), [ 'ok', true, 0, 1, 0 ], 'shorthide: a `<?` block that hides a `<?php` block with short tags on goes unreported (known limit)' );
foreach ( [ 'shortiniwp-flat', 'shortiniwp-release' ] as $name ) {
	eq( finding_files( report( $name ) ), [ 'plugin:p::view.php' ], "$name: a WordPress root's .user.ini turns short tags on for its plugins" );
}
eq( finding_files( report( 'shortini-locked' ) ), [], 'shortini-locked: a pool that locks the setting overrides every .user.ini' );

eq( counts( 'burst' ), [ 'ok', false, 2, 402, 0 ], 'burst: a lint per file, one after another, stays within a pids limit of 8' );
tool_error( 'slowlint', 'timed out after 2 s at htdocs/big.tpl', 1 );
eq( counts( 'dirlinks' ), [ 'ok', true, 0, 1, 0 ], 'dirlinks: 12,000 directory links with no .user.ini setting to test finish within 10 s' );

foreach ( [ 'wpextra-dir', 'wpextra-parent' ] as $name ) {
	$cfg = comp_of( report( $name ), 'other', 'wp-config.php' )['findings'][0] ?? [];
	eq( [ counts( $name )[1], $cfg['file'] ?? null ], [ false, 'wp-config.php' ], "$name: wp-config.php of WordPress in an extra root is checked" );
}
$co = report( 'contentold' );
eq( [ comp_of( $co, 'plugin', 'p' )['errors'] ?? null, $co['excluded_old_releases'] ?? null ], [ 1, [] ], 'contentold: a release the live wp-content links into is live code' );
foreach ( [ 'relname-noindex' => [], 'relname-stub' => [ '/var/www/htdocs/releases/1' ] ] as $name => $old ) {
	$r = report( $name );
	eq( [ counts( $name )[1], finding_files( $r ), $r['excluded_old_releases'] ?? null ], [ false, [ 'directory:releases::shared/config.php' ], $old ], "$name: shared/ is scanned; only a release-named dir with the served index.php is old" );
}
eq( report( 'coreout' )['not_checked'] ?? null, [ nc( 'directory', 'htdocs/wp-admin', null, './', 'unreadable' ) ], 'coreout: a core dir linked out of /var/www isn\'t searched for .user.ini files' );
foreach ( [ 'sparse-ini', 'sparse-version' ] as $name ) {
	tool_error( $name, 'timed out after 3 s while listing files', 1 );
	$secs = trim( raw( "$name.secs" ) );
	check( '' !== $secs && (int) $secs <= 10, "$name: a huge file is read only until the deadline ($secs s)" );
}

$entry = json_decode( raw( 'entrypoint' ), true );
eq( $entry[2] ?? null, 'memory_limit=1G', 'image: the entrypoint\'s memory limit plus a child\'s 896M is below EE\'s 2g container limit' );

tool_error( 'badargs-served', 'bad arguments: COMPAT_SERVED must be', 2, false );
tool_error( 'badargs-supported', 'bad arguments: COMPAT_WP_SUPPORTED must be', 2, false );
tool_error( 'badargs-roots', 'bad arguments: COMPAT_EXTRA_ROOTS must be', 2, false );
tool_error( 'badargs-short', 'bad arguments: COMPAT_SHORT_OPEN_TAG must be', 2, false );
tool_error( 'badargs-locked', 'bad arguments: COMPAT_SHORT_OPEN_TAG_LOCKED must be', 2, false );
eq( report( 'wpverout' )['wordpress_installs'] ?? null, [ [ 'dir' => '/var/www/htdocs', 'version' => '', 'live' => true ] ], 'wpverout: a version.php outside the roots gives no version' );

echo "\n", $count - $fails, '/', $count, " checks passed\n";
exit( $fails ? 1 : 0 );
