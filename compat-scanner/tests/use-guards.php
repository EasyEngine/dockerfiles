<?php
// Guard shapes around a use of a name PHPCompatibility flags, one file each: [ id, target, PHP <target> runs it (ok, deprecated or fatal), the scanner reports it, code(, every source reported) ].
// Usage: php use-guards.php write <dir> <target> | php use-guards.php truth <target> (on php:<target>-cli: prints each row PHP disagrees with, then `checked`).

const E = 'each( $a );';
const L = 'array_is_list( [] );';
const N = 'new Fiber( function () {} );';
const I = 'INTL_IDNA_VARIANT_2003';

$rows = [
	// each() is gone from 8.0: a use that runs only where it exists, or only below 8.0.
	[ 'e-bare', '8.0', 'fatal', 'reported', E ],
	[ 'e-exists', '8.0', 'ok', 'quiet', "if ( function_exists( 'each' ) ) { " . E . ' }' ],
	[ 'e-exists-fq', '8.0', 'ok', 'quiet', "if ( \\function_exists( 'EACH' ) ) { " . E . ' }' ],
	[ 'e-exists-and', '8.0', 'ok', 'quiet', "if ( defined( 'PHP_EOL' ) && function_exists( 'each' ) ) { " . E . ' }' ],
	[ 'e-nested', '8.0', 'ok', 'quiet', "if ( function_exists( 'each' ) ) { if ( true ) { " . E . ' } }' ],
	[ 'e-else', '8.0', 'ok', 'quiet', "if ( ! function_exists( 'each' ) ) { } else { " . E . ' }' ],
	[ 'e-else-or', '8.0', 'ok', 'quiet', "if ( ! function_exists( 'each' ) || false ) { } else { " . E . ' }' ],
	[ 'e-ver', '8.0', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 80000 ) { ' . E . ' }' ],
	[ 'e-ver-yoda', '8.0', 'ok', 'quiet', 'if ( 80000 > \\PHP_VERSION_ID ) { ' . E . ' }' ],
	[ 'e-vc', '8.0', 'ok', 'quiet', "if ( version_compare( PHP_VERSION, '8.0', '<' ) ) { " . E . ' }' ],
	[ 'e-else-ver', '8.0', 'ok', 'quiet', 'if ( PHP_VERSION_ID >= 80000 ) { } else { ' . E . ' }' ],
	[ 'e-mysql', '8.0', 'ok', 'quiet', "if ( function_exists( 'mysql_query' ) ) { mysql_query( 'SELECT 1' ); }" ],
	[ 'e-in-guarded-function', '8.0', 'ok', 'quiet', "function p_g( \$a ) { if ( function_exists( 'each' ) ) { " . E . " } }\np_g( \$a );" ],
	[ 'e-goto-before', '8.0', 'ok', 'quiet', "goto g;\ng:\nif ( function_exists( 'each' ) ) { " . E . ' }' ],
	// Shapes that don't guard it.
	[ 'e-or', '8.0', 'fatal', 'reported', "if ( function_exists( 'each' ) || true ) { " . E . ' }' ],
	[ 'e-missing', '8.0', 'fatal', 'reported', "if ( ! function_exists( 'each' ) ) { " . E . ' }' ],
	[ 'e-other-name', '8.0', 'fatal', 'reported', "if ( function_exists( 'strlen' ) ) { " . E . ' }' ],
	[ 'e-ver-high', '8.0', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 80100 ) { ' . E . ' }' ],
	// PHP_VERSION_ID can't hold a minor or patch version over 99.
	[ 'e-vc-minor-big', '8.0', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '7.200', '>=' ) ) { " . E . ' }' ],
	[ 'e-vc-patch-big', '8.0', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '7.4.9700', '>=' ) ) { " . E . ' }' ],
	[ 'e-vc-patch-99', '8.0', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '7.4.99', '>=' ) ) { " . E . ' }' ],
	[ 'e-else-exists', '8.0', 'fatal', 'reported', "if ( function_exists( 'each' ) ) { } else { " . E . ' }' ],
	[ 'e-after', '8.0', 'fatal', 'reported', "if ( function_exists( 'each' ) ) { }\n" . E ],
	// `&&` inside brackets, or after an operator that binds looser, doesn't join the condition's operands.
	[ 'e-bracket-array', '8.0', 'fatal', 'reported', 'if ( [ true && \\PHP_VERSION_ID < 80000 && true ] ) { ' . E . ' }' ],
	[ 'e-bracket-index', '8.0', 'fatal', 'reported', 'if ( [ 1, 1 ][ true && \\PHP_VERSION_ID < 80000 && true ] ) { ' . E . ' }' ],
	[ 'e-arrow-fn', '8.0', 'fatal', 'reported', 'if ( fn() => true && \\PHP_VERSION_ID < 80000 && true ) { ' . E . ' }' ],
	[ 'e-not-assign', '8.0', 'fatal', 'reported', 'if ( ! $x = true && \\PHP_VERSION_ID < 80000 ) { ' . E . ' }' ],
	[ 'e-print', '8.0', 'fatal', 'reported', "if ( print '' && \\PHP_VERSION_ID < 80000 ) { " . E . ' }' ],
	[ 'e-ver-and-index', '8.0', 'ok', 'quiet', 'if ( \\PHP_VERSION_ID < 80000 && $a[0] ) { ' . E . ' }' ],
	// A guard around a function, class or closure decides only whether it exists; the call outside runs it.
	[ 'e-wrapper', '8.0', 'fatal', 'reported', "if ( function_exists( 'each' ) ) { function p_w( \$a ) { " . E . " } }\np_w( \$a );" ],
	[ 'e-wrapper-class', '8.0', 'fatal', 'reported', "if ( function_exists( 'each' ) ) { class P_W { static function m( \$a ) { " . E . " } } }\nP_W::m( \$a );" ],
	[ 'e-wrapper-ver', '8.0', 'fatal', 'reported', "if ( PHP_VERSION_ID < 80000 ) { function p_v( \$a ) { " . E . " } }\np_v( \$a );" ],
	[ 'e-wrapper-closure', '8.0', 'fatal', 'reported', "\$f = null;\nif ( function_exists( 'each' ) ) { \$f = function ( \$a ) { " . E . " }; }\n\$f( \$a );" ],
	[ 'e-wrapper-arrow', '8.0', 'fatal', 'reported', "\$f = null;\nif ( function_exists( 'each' ) ) { \$f = fn( \$a ) => each( \$a ); }\n\$f( \$a );" ],
	// goto can enter the block past its guard.
	[ 'e-goto-into', '8.0', 'fatal', 'reported', "goto g;\nif ( function_exists( 'each' ) ) {\ng:\n" . E . "\n}" ],
	// Not guards by design: extension_loaded(), defined() for a function, alternative-syntax else, while.
	[ 'e-ext', '8.0', 'ok', 'reported', "if ( extension_loaded( 'mcrypt' ) ) { mcrypt_create_iv( 16 ); }" ],
	[ 'e-defined-fn', '8.0', 'ok', 'reported', "if ( defined( 'MCRYPT_DEV_URANDOM' ) ) { mcrypt_create_iv( 16 ); }" ],
	[ 'e-alt-else', '8.0', 'ok', 'reported', "if ( ! function_exists( 'each' ) ) : else : " . E . ' endif;' ],
	[ 'e-while', '8.0', 'ok', 'reported', "while ( function_exists( 'each' ) ) { " . E . ' break; }' ],
	// Strict: PHP runs these, but they aren't shapes the grammar accepts.
	[ 'e-in-condition', '8.0', 'ok', 'reported', "if ( function_exists( 'each' ) && each( \$a ) ) { }" ],
	[ 'e-ternary', '8.0', 'ok', 'reported', "\$x = function_exists( 'each' ) ? each( \$a ) : null;" ],
	[ 'e-vc-named', '8.0', 'ok', 'reported', "if ( version_compare( PHP_VERSION, '8.0', operator: '<' ) ) { " . E . ' }' ],
	[ 'e-in-function', '8.0', 'ok', 'reported', "if ( function_exists( 'each' ) ) { function p_e( \$a ) { " . E . " } }" ],
	// Not in PHP 8.0: array_is_list() and Fiber.
	[ 'l-bare', '8.0', 'fatal', 'reported', L ],
	[ 'l-exists', '8.0', 'ok', 'quiet', "if ( function_exists( 'array_is_list' ) ) { " . L . ' }' ],
	[ 'l-ver', '8.0', 'ok', 'quiet', 'if ( PHP_VERSION_ID >= 80100 ) { ' . L . ' }' ],
	[ 'l-ver-low', '8.0', 'fatal', 'reported', 'if ( PHP_VERSION_ID >= 80000 ) { ' . L . ' }' ],
	[ 'n-bare', '8.0', 'fatal', 'reported', N ],
	[ 'n-exists', '8.0', 'ok', 'quiet', "if ( class_exists( 'Fiber' ) ) { " . N . ' }' ],
	[ 'n-ver', '8.0', 'ok', 'quiet', 'if ( \\PHP_VERSION_ID >= 80100 ) { new \\Fiber( function () {} ); }' ],
	[ 'n-wrong-check', '8.0', 'ok', 'reported', "if ( function_exists( 'Fiber' ) ) { " . N . ' }' ],
	// PHPCompatibility flags `Fiber::class` in the condition itself, outside the block.
	[ 'n-exists-class', '8.0', 'ok', 'reported', 'if ( class_exists( \\Fiber::class ) ) { ' . N . ' }' ],
	[ 'n-declared-here', '8.0', 'fatal', 'reported', 'function p_f() { class Fiber {} }' . "\n" . N ],
	// Random\Randomizer is new in 8.2: the guard names it in full.
	[ 'r-exists', '8.0', 'ok', 'quiet', "if ( class_exists( 'Random\\Randomizer' ) ) { new \\Random\\Randomizer(); }" ],
	[ 'r-exists-dq', '8.0', 'ok', 'quiet', 'if ( class_exists( "\\\\Random\\\\Randomizer" ) ) { new \\Random\\Randomizer(); }' ],
	// PHPCompatibility flags Randomizer::class in the condition itself; the use in the block is dropped.
	[ 'r-ns', '8.0', 'ok', 'reported', "namespace Random;\nif ( class_exists( Randomizer::class ) ) { new Randomizer(); }" ],
	[ 'r-mangled', '8.0', 'fatal', 'reported', "class Random_Randomizer {}\nif ( class_exists( 'Random_Randomizer' ) ) { new \\Random\\Randomizer(); }" ],
	// Not in PHP 7.4: Stringable.
	[ 's-bare', '7.4', 'fatal', 'reported', "class P_S implements Stringable { public function __toString() { return ''; } }" ],
	[ 's-exists', '7.4', 'ok', 'quiet', "if ( interface_exists( 'Stringable' ) ) { class P_T implements Stringable { public function __toString() { return ''; } } }" ],
	// WeakMap is new in 8.0; X::class names the class of its namespace.
	[ 'w-ns', '7.4', 'fatal', 'reported', "namespace P;\nclass WeakMap {}\nif ( class_exists( WeakMap::class ) ) { new \\WeakMap(); }" ],
	// A site's trait or interface of a new class's name doesn't stand in for it.
	[ 'v-trait', '7.4', 'fatal', 'reported', "trait ValueError {}\nthrow new ValueError();" ],
	[ 'v-interface', '7.4', 'fatal', 'reported', "interface UnhandledMatchError {}\nthrow new UnhandledMatchError();" ],
	// INTL_IDNA_VARIANT_2003 is gone from 8.0: defined() on exactly that name guards it, as a version test does.
	[ 'k-defined', '8.0', 'ok', 'quiet', "if ( defined( '" . I . "' ) ) { \$v = " . I . '; }' ],
	[ 'k-defined-elseif', '8.0', 'ok', 'quiet', "if ( false ) { } elseif ( defined( '" . I . "' ) ) { \$v = " . I . '; }' ],
	[ 'k-defined-else', '8.0', 'ok', 'quiet', "if ( ! defined( '" . I . "' ) ) { } else { \$v = " . I . '; }' ],
	[ 'k-defined-and', '8.0', 'ok', 'quiet', "if ( defined( '" . I . "' ) && \$a ) { \$v = " . I . '; }' ],
	[ 'k-defined-fq', '8.0', 'ok', 'quiet', "if ( \\defined( '\\" . I . "' ) ) { \$v = \\" . I . '; }' ],
	[ 'k-ver', '8.0', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 80000 ) { $v = ' . I . '; }' ],
	[ 'k-new', '8.0', 'ok', 'quiet', "if ( defined( 'FILTER_FLAG_GLOBAL_RANGE' ) ) { \$v = FILTER_FLAG_GLOBAL_RANGE; }" ],
	[ 'k-other', '8.0', 'fatal', 'reported', "define( 'P_K', 1 );\nif ( defined( 'P_K' ) ) { \$v = " . I . '; }' ],
	[ 'k-case', '8.0', 'fatal', 'reported', "define( '" . strtolower( I ) . "', 1 );\nif ( defined( '" . strtolower( I ) . "' ) ) { \$v = " . I . '; }' ],
	[ 'k-or', '8.0', 'fatal', 'reported', "if ( defined( '" . I . "' ) || true ) { \$v = " . I . '; }' ],
	[ 'k-else-defined', '8.0', 'fatal', 'reported', "if ( defined( '" . I . "' ) ) { } else { \$v = " . I . '; }' ],
	[ 'k-ver-high', '8.0', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 80100 ) { $v = ' . I . '; }' ],
	[ 'k-goto', '8.0', 'fatal', 'reported', "goto g;\nif ( defined( '" . I . "' ) ) {\ng:\n\$v = " . I . ";\n}" ],
	[ 'k-exists', '8.0', 'ok', 'reported', "if ( function_exists( 'mcrypt_create_iv' ) ) { \$v = MCRYPT_DEV_URANDOM; }" ],
	[ 'k-fn-body', '8.0', 'fatal', 'reported', "if ( defined( '" . I . "' ) ) { function p_kb() { return " . I . "; } }\np_kb();" ],
	[ 'k-fn-default', '8.0', 'fatal', 'reported', "if ( defined( '" . I . "' ) ) { function p_kd( \$v = " . I . " ) { return \$v; } }\np_kd();" ],
	// A default of a function declared only below the target runs only in a call that can't happen there.
	[ 'k-default-ver', '8.0', 'ok', 'quiet', "if ( PHP_VERSION_ID < 70400 ) { function p_ka( \$v = " . I . ' ) { return $v; } }' ],
	[ 'k-default-ver-high', '8.0', 'fatal', 'reported', "if ( PHP_VERSION_ID < 80100 ) { function p_kh( \$v = " . I . " ) { return \$v; } }\np_kh();" ],
	[ 'k-body-ver', '8.0', 'ok', 'reported', 'if ( PHP_VERSION_ID < 70400 ) { function p_kc() { return ' . I . '; } }' ],
	[ 'k-default-method', '8.0', 'ok', 'reported', "if ( PHP_VERSION_ID < 70400 ) { class P_KM { function m( \$v = " . I . ' ) {} } }' ],
	[ 'k-default-closure', '8.0', 'ok', 'reported', "if ( PHP_VERSION_ID < 70400 ) { \$f = function ( \$v = " . I . ' ) {}; }' ],
	// mcrypt_create_iv() stays reported; only the constant defined() names is guarded.
	[
		'k-mcrypt', '8.0', 'ok', 'reported', "if ( defined( 'MCRYPT_DEV_URANDOM' ) ) { mcrypt_create_iv( 16, MCRYPT_DEV_URANDOM ); }",
		[
			'PHPCompatibility.Extensions.RemovedExtensions.mcryptDeprecatedRemoved',
			'PHPCompatibility.FunctionUse.RemovedFunctions.mcrypt_create_ivDeprecatedRemoved',
		],
	],
	// Only deprecated in 7.4: it exists, so defined() doesn't keep its warning away.
	[ 'k-deprecated', '7.4', 'ok', 'reported', "if ( defined( '" . I . "' ) ) { \$v = " . I . '; }' ],
	// get_magic_quotes_gpc() is deprecated in 7.4: it exists, so only a version test keeps the deprecation away.
	[ 'q-exists', '7.4', 'deprecated', 'reported', "if ( function_exists( 'get_magic_quotes_gpc' ) ) { get_magic_quotes_gpc(); }" ],
	[ 'q-ver', '7.4', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 70400 ) { get_magic_quotes_gpc(); }' ],
];

// A namespace declaration stays first.
$source = static function ( $code ) {
	return "<?php\n" . preg_replace( '/^(namespace \w+;\n)?/', "\$1\$a = [ 1 ];\n", $code, 1 ) . "\n";
};
if ( 'write' === ( $argv[1] ?? '' ) ) {
	foreach ( $rows as list( $id, $target, , , $code ) ) {
		if ( $target === $argv[3] ) {
			file_put_contents( "$argv[2]/$id.php", $source( $code ) );
		}
	}
} elseif ( 'truth' === ( $argv[1] ?? '' ) ) {
	// The error each fatal row must stop with, by id, else by the id's first part: a parse error or an unrelated fatal fails the row.
	$fatal = [
		'e'                 => 'Call to undefined function each\(\)',
		'l'                 => 'Call to undefined function array_is_list\(\)',
		'n'                 => 'Class "Fiber" not found',
		'r'                 => 'Class "Random\\\\Randomizer" not found',
		's'                 => "Interface 'Stringable' not found",
		'w'                 => "Class 'WeakMap' not found",
		'v-trait'           => 'Cannot instantiate trait ValueError',
		'v-interface'       => 'Cannot instantiate interface UnhandledMatchError',
		'k'                 => 'Undefined constant "INTL_IDNA_VARIANT_2003"',
		// The guard skips the wrapper's declaration, so the call to the wrapper fails first.
		'e-wrapper'         => 'Call to undefined function p_w\(\)',
		'e-wrapper-class'   => 'Class "P_W" not found',
		'e-wrapper-ver'     => 'Call to undefined function p_v\(\)',
		'e-wrapper-closure' => 'Value of type null is not callable',
		'e-wrapper-arrow'   => 'Value of type null is not callable',
		'k-fn-body'         => 'Call to undefined function p_kb\(\)',
		'k-fn-default'      => 'Call to undefined function p_kd\(\)',
	];
	foreach ( $rows as list( $id, $target, $php, , $code ) ) {
		if ( $target !== $argv[2] ) {
			continue;
		}
		// A file per row, checked before PHP runs it: a failed write must not run another row's fixture.
		$tmp = tempnam( sys_get_temp_dir(), 'use' );
		if ( false === $tmp ) {
			echo "$id: no temporary file\n";
			continue;
		}
		try {
			if ( false === file_put_contents( $tmp, $source( $code ) ) ) {
				echo "$id: the fixture was not written\n";
				continue;
			}
			exec( 'php -d error_reporting=-1 -d display_errors=1 ' . escapeshellarg( $tmp ) . ' 2>&1', $out, $rc );
			$got = preg_grep( '/^(PHP )?Deprecated: /', $out ) ? 'deprecated' : 'ok';
			$why = $fatal[ $id ] ?? $fatal[ strtok( $id, '-' ) ] ?? null;
			if ( 0 !== $rc ) {
				$got = null !== $why && preg_grep( "/Fatal error: .*$why/", $out ) ? 'fatal' : 'fatal with ' . implode( ' ', preg_grep( '/\S/', $out ) );
			}
			if ( $got !== $php ) {
				echo "$id: PHP " . PHP_VERSION . " says $got, the table $php\n";
			}
			$out = [];
		} finally {
			unlink( $tmp );
		}
	}
	echo "checked\n";
}
return $rows;
