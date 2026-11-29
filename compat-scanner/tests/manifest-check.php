<?php
// Checks a scan's manifest.json against its tree: each code file, by the manifest's rules, is checked, not_checked or
// information, unless in a core judged by version or an old release. Usage: php manifest-check.php <manifest.json>

$m        = json_decode( (string) file_get_contents( $argv[1] ), true );
$problems = [];
$out      = static function () use ( &$problems, &$m, &$codeFiles ) {
	echo json_encode(
		[
			'checked'     => count( $m['checked'] ?? [] ),
			'not_checked' => count( $m['not_checked'] ?? [] ),
			'code_files'  => $codeFiles ?? 0,
			'problems'    => array_slice( $problems, 0, 50 ),
		],
		JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
	), "\n";
};
$keys = [
	'v', 'code_extensions', 'extensions_case_insensitive', 'phar_regex', 'sniff', 'roots', 'excluded', 'old_releases', 'core',
	'checked', 'not_checked', 'information',
];
if ( ! is_array( $m ) || array_keys( $m ) !== $keys ) {
	$problems[] = 'manifest keys: ' . json_encode( is_array( $m ) ? array_keys( $m ) : null );
	$out();
	exit;
}

// A path that isn't UTF-8 is listed as `b64:` + base64 of its bytes, in the lists and in the head fields.
$decode = static function ( $p ) {
	return is_string( $p ) && 0 === strpos( $p, 'b64:' ) ? base64_decode( substr( $p, 4 ), true ) : $p;
};
foreach ( [ 'checked', 'not_checked', 'information', 'roots', 'excluded', 'old_releases' ] as $list ) {
	$m[ $list ] = array_map( $decode, $m[ $list ] );
}
$m['sniff']['skipped_dirs'] = array_map( $decode, $m['sniff']['skipped_dirs'] );
$m['core']['roots']         = array_map( $decode, $m['core']['roots'] );

// uid 33 (gid 33, no other groups) may read the file: by mode bits, with search permission on every directory above it.
$root      = 0 === posix_geteuid();
$allows    = static function ( string $p, int $bit ): bool {
	$st = @stat( $p );
	if ( false === $st ) {
		return false;
	}
	$shift = 33 === $st['uid'] ? 6 : ( 33 === $st['gid'] ? 3 : 0 );
	return 0 !== ( $st['mode'] & ( $bit << $shift ) );
};
$readable = static function ( string $path ) use ( $root, $allows ): bool {
	if ( ! $root ) {
		return is_readable( $path );
	}
	for ( $d = dirname( $path ); strlen( $d ) > 1; $d = dirname( $d ) ) {
		if ( ! $allows( $d, 1 ) ) {
			return false;
		}
	}
	return $allows( $path, 4 );
};

$under = static function ( string $path, array $dirs ): bool {
	foreach ( $dirs as $d ) {
		if ( 0 === strpos( $path, $d ) ) {
			return true;
		}
	}
	return false;
};

// checked: unique real paths of regular files under /var/www.
$inodes = [];
if ( count( $m['checked'] ) !== count( array_unique( $m['checked'] ) ) ) {
	$problems[] = 'checked has duplicates';
}
foreach ( $m['checked'] as $p ) {
	$st = @lstat( $p );
	if ( ! $under( $p, $m['roots'] ) || false === $st || 0100000 !== ( $st['mode'] & 0170000 ) || realpath( $p ) !== $p ) {
		$problems[] = "checked entry not a real regular file: $p";
		continue;
	}
	$inodes[ $st['dev'] . ':' . $st['ino'] ] = true;
}
// Only phars (by the name walked or the target's) and generator templates in Composer packages are information.
$template = static function ( string $p ): bool {
	if ( ! preg_match( '#/vendor/[^/]+/[^/]+/(?:[^/]+/)*(?:stubs|templates)/(?:[^/]+/)*[^/]+\.(?:stub|tpl)\z#i', $p ) ) {
		return false;
	}
	// Any vendor dir above it may be Composer's, as the scanner tries them all.
	// The lookahead leaves the slash, so a vendor dir right inside a package (vendor/a/b/vendor/) matches too.
	preg_match_all( '#/vendor/[^/]+/[^/]+(?=/)#', $p, $hits, PREG_OFFSET_CAPTURE );
	foreach ( $hits[0] as list( , $at ) ) {
		$vendor = substr( $p, 0, $at ) . '/vendor';
		if ( is_file( "$vendor/composer/installed.json" ) || is_file( "$vendor/autoload.php" ) ) {
			return true;
		}
	}
	return false;
};
foreach ( $m['information'] as $p ) {
	if ( ! is_file( $p ) || ! ( preg_match( $m['phar_regex'], $p ) || preg_match( $m['phar_regex'], (string) realpath( $p ) ) || $template( $p ) ) ) {
		$problems[] = "information entry not a phar or package template: $p";
	}
}
$ncDirs  = [];
$ncFiles = [];
foreach ( [ 'not_checked', 'information' ] as $list ) {
	foreach ( $m[ $list ] as $p ) {
		if ( '/' === substr( $p, -1 ) ) {
			$ncDirs[] = $p;
			continue;
		}
		$ncFiles[ $p ] = true;
		$st = @stat( $p );
		// Another name of a not_checked file or a phar is left out with it; the scanner reads another name of a template as code.
		if ( false !== $st && ( 'not_checked' === $list || ! $template( $p ) ) ) {
			$ncFiles[ $st['dev'] . ':' . $st['ino'] ] = true;
		}
	}
}
foreach ( $m['checked'] as $p ) {
	if ( isset( $ncFiles[ $p ] ) ) {
		$problems[] = "both checked and not_checked: $p";
	}
}

$codeRe  = '/\.(?:' . implode( '|', array_map( 'preg_quote', $m['code_extensions'] ) ) . ')\z/' . ( $m['extensions_case_insensitive'] ? 'i' : '' );
$sniff   = $m['sniff'];
$cores   = $m['core']['roots'];
$skipped = $m['old_releases'];

$isCode = static function ( string $path, string $name ) use ( $codeRe, $m, $sniff, $under, $readable ): bool {
	if ( preg_match( $codeRe, $name ) || preg_match( $m['phar_regex'], $name ) ) {
		return true;
	}
	if ( 'except_skipped_dirs' !== $sniff['scope'] || $under( $path, $sniff['skipped_dirs'] ) ) {
		return false;
	}
	if ( in_array( strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) ), $sniff['exclude_extensions'], true ) ) {
		return false;
	}
	$fh = $readable( $path ) ? @fopen( $path, 'rb' ) : false;
	if ( false === $fh ) {
		return false; // uid 33 can't read it, so PHP-FPM can't run it.
	}
	$head = (string) fread( $fh, $sniff['bytes'] );
	fclose( $fh );
	return 1 === preg_match( $sniff['regex'], $head );
};

$codeFiles = 0;
$stack     = $m['roots'];
while ( $stack ) {
	$dir = array_pop( $stack );
	if ( $under( $dir, $skipped ) ) {
		continue;
	}
	$h = @opendir( $dir );
	if ( false === $h ) {
		if ( ! $under( $dir, $ncDirs ) ) {
			$problems[] = "unlistable dir not in not_checked: $dir";
		}
		continue;
	}
	while ( false !== ( $name = readdir( $h ) ) ) {
		if ( '.' === $name || '..' === $name ) {
			continue;
		}
		$path = $dir . $name;
		$st   = @lstat( $path );
		if ( false === $st ) {
			continue;
		}
		$type = $st['mode'] & 0170000;
		if ( 0040000 === $type ) {
			$stack[] = $path . '/';
			continue;
		}
		if ( 0100000 !== $type || $under( $path, $skipped ) || ! $isCode( $path, $name ) ) {
			continue;
		}
		$codeFiles++;
		foreach ( $cores as $core ) {
			$coreFile = dirname( $path ) . '/' === $core && in_array( $name, $m['core']['files'], true );
			if ( $coreFile || $under( $path, [ $core . 'wp-admin/', $core . 'wp-includes/' ] ) ) {
				continue 2; // An install's core judged by version: exempt by shape.
			}
		}
		$ino = $st['dev'] . ':' . $st['ino'];
		if ( ! isset( $inodes[ $ino ] ) && ! isset( $ncFiles[ $path ] ) && ! isset( $ncFiles[ $ino ] ) && ! $under( $path, $ncDirs ) ) {
			$problems[] = "code file neither checked nor not_checked: $path";
		}
	}
	closedir( $h );
}
$out();
