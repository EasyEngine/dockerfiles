<?php
// Guard shapes around a declaration of a name native in the target, one file each: [ id, target, PHP <target> runs it, the scanner reports it, code ].
// Usage: php guards.php write <dir> <target> | php guards.php truth <target> (on php:<target>-cli, 8.5.0 for 8.5: prints each row PHP disagrees with, then `checked`).

const F = 'function array_first( $a ) { return null; }';
const C = 'final class NoDiscard {}';
const J = 'function json_validate( $j ) { return true; }';

$rows = [
	// Functions, in an if or elseif that holds only where the function is missing.
	[ 'f-not', '8.5', 'ok', 'quiet', "if ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-not-dq', '8.5', 'ok', 'quiet', 'if ( ! function_exists( "array_first" ) ) { ' . F . ' }' ],
	[ 'f-not-fq', '8.5', 'ok', 'quiet', "if ( ! \\function_exists( 'Array_First' ) ) { " . F . ' }' ],
	[ 'f-not-slash', '8.5', 'ok', 'quiet', "if ( ! function_exists( '\\\\array_first' ) ) { " . F . ' }' ],
	[ 'f-tight', '8.5', 'ok', 'quiet', "if(!function_exists('array_first')){" . F . '}' ],
	[ 'f-parens', '8.5', 'ok', 'quiet', "if ( ( ! function_exists( 'array_first' ) ) ) { " . F . ' }' ],
	[ 'f-not-parens', '8.5', 'ok', 'quiet', "if ( ! ( function_exists( 'array_first' ) ) ) { " . F . ' }' ],
	[ 'f-false-eq', '8.5', 'ok', 'quiet', "if ( false === function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-eq-false', '8.5', 'ok', 'quiet', "if ( function_exists( 'array_first' ) === false ) { " . F . ' }' ],
	[ 'f-and', '8.5', 'ok', 'quiet', "if ( ! function_exists( 'array_first' ) && ! defined( 'P_X' ) ) { " . F . ' }' ],
	[ 'f-and-word', '8.5', 'ok', 'quiet', "if ( ! defined( 'P_X' ) and ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-comment', '8.5', 'ok', 'quiet', "if ( ! function_exists( /* polyfill */ 'array_first' ) ) { " . F . ' }' ],
	[ 'f-named', '8.5', 'ok', 'quiet', "if ( ! function_exists( function: 'array_first' ) ) { " . F . ' }' ],
	[ 'f-ver', '8.5', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 80500 ) { ' . F . ' }' ],
	[ 'f-ver-fq', '8.5', 'ok', 'quiet', 'if ( \\PHP_VERSION_ID < 80500 ) { ' . F . ' }' ],
	[ 'f-ver-yoda', '8.5', 'ok', 'quiet', 'if ( 80500 > PHP_VERSION_ID ) { ' . F . ' }' ],
	[ 'f-ver-le', '8.5', 'ok', 'quiet', 'if ( PHP_VERSION_ID <= 80499 ) { ' . F . ' }' ],
	[ 'f-ver-yoda-ge', '8.5', 'ok', 'quiet', 'if ( 80499 >= PHP_VERSION_ID ) { ' . F . ' }' ],
	[ 'f-ver-lower', '8.5', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 80400 ) { ' . F . ' }' ],
	[ 'f-ver-comment', '8.5', 'ok', 'quiet', 'if ( PHP_VERSION_ID /* x */ < 80500 ) { ' . F . ' }' ],
	[ 'f-ver-and', '8.5', 'ok', 'quiet', "if ( \\PHP_VERSION_ID < 80500 && extension_loaded( 'tokenizer' ) ) { " . F . ' }' ],
	[ 'f-vc', '8.5', 'ok', 'quiet', "if ( version_compare( PHP_VERSION, '8.5', '<' ) ) { " . F . ' }' ],
	[ 'f-vc-lt', '8.5', 'ok', 'quiet', "if ( version_compare( \\PHP_VERSION, '8.5.0', 'lt' ) ) { " . F . ' }' ],
	[ 'f-elseif', '8.5', 'ok', 'quiet', "if ( false ) { } elseif ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-alt', '8.5', 'ok', 'quiet', "if ( ! function_exists( 'array_first' ) ) : " . F . ' endif;' ],
	[ 'f-nested', '8.5', 'ok', 'quiet', "if ( ! defined( 'P_X' ) ) { if ( ! function_exists( 'array_first' ) ) { " . F . ' } }' ],
	[ 'f-else', '8.5', 'ok', 'quiet', "if ( function_exists( 'array_first' ) ) { } else { " . F . ' }' ],
	[ 'f-else-or', '8.5', 'ok', 'quiet', "if ( function_exists( 'array_first' ) || ! defined( 'P_X' ) ) { } else { " . F . ' }' ],
	[ 'f-else-ver', '8.5', 'ok', 'quiet', 'if ( PHP_VERSION_ID >= 80500 ) { } else { ' . F . ' }' ],
	[ 'f-sfboot', '8.5', 'ok', 'quiet', "if ( \\PHP_VERSION_ID >= 80500 ) { return; }\nif ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-ns', '8.5', 'ok', 'quiet', "namespace P;\n" . F ],
	[ 'f-method', '8.5', 'ok', 'quiet', 'class P_M { function array_first( $a ) { return null; } }' ],
	[ 'f-anon', '8.5', 'ok', 'quiet', '$o = new class { function array_first( $a ) { return null; } };' ],
	[ 'f-method-guarded', '8.5', 'ok', 'quiet', "class P_L { static function load() { if ( ! function_exists( 'array_first' ) ) { " . F . " } } }\nP_L::load();" ],
	// Functions: shapes that don't guard.
	[ 'f-bare', '8.5', 'fatal', 'reported', F ],
	[ 'f-or', '8.5', 'fatal', 'reported', "if ( ! function_exists( 'array_first' ) || ! function_exists( 'p_x' ) ) { " . F . ' }' ],
	[ 'f-positive', '8.5', 'fatal', 'reported', "if ( function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-other-name', '8.5', 'fatal', 'reported', "if ( ! function_exists( 'p_helper' ) ) { " . F . ' }' ],
	[ 'f-true', '8.5', 'fatal', 'reported', 'if ( true ) { ' . F . ' }' ],
	[ 'f-defined', '8.5', 'fatal', 'reported', "if ( ! defined( 'P_X' ) ) { " . F . ' }' ],
	[ 'f-ver-not', '8.5', 'fatal', 'reported', 'if ( ! ( PHP_VERSION_ID < 80500 ) ) { ' . F . ' }' ],
	[ 'f-ver-or', '8.5', 'fatal', 'reported', "if ( PHP_VERSION_ID < 80500 || ! defined( 'P_X' ) ) { " . F . ' }' ],
	[ 'f-ver-sum', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 80500 + 100 ) { ' . F . ' }' ],
	[ 'f-bracket-array', '8.5', 'fatal', 'reported', 'if ( [ true && \\PHP_VERSION_ID < 80500 && true ] ) { ' . F . ' }' ],
	[ 'f-bracket-index', '8.5', 'fatal', 'reported', 'if ( [ 1, 1 ][ true && \\PHP_VERSION_ID < 80500 && true ] ) { ' . F . ' }' ],
	[ 'f-ver-high', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 80600 ) { ' . F . ' }' ],
	[ 'f-ver-le-high', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID <= 80500 ) { ' . F . ' }' ],
	[ 'f-ver-yoda-high', '8.5', 'fatal', 'reported', 'if ( 80500 >= PHP_VERSION_ID ) { ' . F . ' }' ],
	[ 'f-ver-sep', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 90_000 ) { ' . F . ' }' ],
	[ 'f-ver-hex', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 0x15000 ) { ' . F . ' }' ],
	[ 'f-ver-bin', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 0b10100000000000000 ) { ' . F . ' }' ],
	[ 'f-ver-oct', '8.5', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 0o250000 ) { ' . F . ' }' ],
	[ 'f-vc-high', '8.5', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '8.5.1', '<' ) ) { " . F . ' }' ],
	[ 'f-vc-gt', '8.5', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '8.5', '>' ) ) { " . F . ' }' ],
	[ 'f-vc-big', '8.5', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '8.4.200', '>=' ) ) { " . F . ' }' ],
	[ 'f-else-not', '8.5', 'fatal', 'reported', "if ( ! function_exists( 'array_first' ) ) { } else { " . F . ' }' ],
	[ 'f-else-and', '8.5', 'fatal', 'reported', "if ( function_exists( 'array_first' ) && defined( 'P_X' ) ) { } else { " . F . ' }' ],
	// A top-level function is declared when PHP compiles the file, before an early return runs.
	[ 'f-return-ver', '8.5', 'fatal', 'reported', "if ( PHP_VERSION_ID >= 80500 ) { return; }\n" . F ],
	[ 'f-return-exists', '8.5', 'fatal', 'reported', "if ( function_exists( 'array_first' ) ) { return; }\n" . F ],
	[ 'f-in-function', '8.5', 'fatal', 'reported', 'function p_boot() { ' . F . " }\np_boot();" ],
	[ 'f-in-method', '8.5', 'fatal', 'reported', 'class P_H { static function load() { ' . F . " } }\nP_H::load();" ],
	[ 'f-in-closure', '8.5', 'fatal', 'reported', 'class P_K { static function load() { $f = function () { ' . F . " }; \$f(); } }\nP_K::load();" ],
	// A guard around the function that declares it decides only whether that function exists.
	[ 'f-in-guarded-function', '8.5', 'fatal', 'reported', "if ( ! function_exists( 'array_first' ) ) { function p_decl() { " . F . " } }\np_decl();" ],
	// goto can enter the guard's block.
	[ 'f-goto-into', '8.5', 'fatal', 'reported', "goto p_g;\nif ( ! function_exists( 'array_first' ) ) {\np_g:\n" . F . "\n}" ],
	[ 'f-goto-before', '8.5', 'ok', 'quiet', "goto p_g;\np_g:\nif ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	// Strict: PHP runs these, but they aren't shapes the grammar accepts.
	[ 'f-ext', '8.5', 'ok', 'reported', "if ( ! extension_loaded( 'mbstring' ) ) { function mb_str_pad() {} }" ],
	[ 'f-callable', '8.5', 'ok', 'reported', "if ( ! is_callable( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-ver-sep-ok', '8.5', 'ok', 'reported', 'if ( PHP_VERSION_ID < 80_500 ) { ' . F . ' }' ],
	[ 'f-ver-octal', '8.5', 'ok', 'reported', 'if ( PHP_VERSION_ID < 0235164 ) { ' . F . ' }' ],
	[ 'f-vc-named', '8.5', 'ok', 'reported', "if ( version_compare( PHP_VERSION, '8.5', operator: '<' ) ) { " . F . ' }' ],
	// Classes: an enclosing check, the else of the reverse check, or an early return in the file.
	[ 'c-not', '8.5', 'ok', 'quiet', "if ( ! class_exists( 'NoDiscard' ) ) { " . C . ' }' ],
	[ 'c-not-noload', '8.5', 'ok', 'quiet', "if ( ! class_exists( 'NoDiscard', false ) ) { " . C . ' }' ],
	[ 'c-class-const', '8.5', 'ok', 'quiet', 'if ( ! class_exists( NoDiscard::class ) ) { ' . C . ' }' ],
	[ 'c-class-const-fq', '8.5', 'ok', 'quiet', 'if ( ! class_exists( \\NoDiscard::class ) ) { ' . C . ' }' ],
	[ 'c-ver', '8.5', 'ok', 'quiet', 'if ( \\PHP_VERSION_ID < 80500 ) { ' . C . ' }' ],
	[ 'c-else', '8.5', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) ) { } else { " . C . ' }' ],
	[ 'c-return', '8.5', 'ok', 'quiet', "if ( class_exists( 'NoDiscard', false ) ) { return; }\n" . C ],
	[ 'c-return-ver', '8.5', 'ok', 'quiet', "if ( \\PHP_VERSION_ID >= 80500 ) { return; }\n" . C ],
	[ 'c-return-yoda', '8.5', 'ok', 'quiet', "if ( 80500 <= PHP_VERSION_ID ) { return; }\n" . C ],
	[ 'c-return-gt', '8.5', 'ok', 'quiet', "if ( PHP_VERSION_ID > 80499 ) { return; }\n" . C ],
	[ 'c-return-vc', '8.5', 'ok', 'quiet', "if ( version_compare( PHP_VERSION, '8.5', '>=' ) ) { return; }\n" . C ],
	[ 'c-return-or', '8.5', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) || defined( 'P_X' ) ) { return; }\n" . C ],
	[ 'c-return-alt', '8.5', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) ) :\n\treturn;\nendif;\n" . C ],
	[ 'c-interface', '8.5', 'ok', 'quiet', "if ( ! interface_exists( 'UnitEnum' ) ) { interface UnitEnum {} }" ],
	[ 'c-ns', '8.5', 'ok', 'quiet', "namespace P;\n" . C ],
	// Classes: shapes that don't guard.
	[ 'c-bare', '8.5', 'fatal', 'reported', C ],
	[ 'c-or', '8.5', 'fatal', 'reported', "if ( ! class_exists( 'NoDiscard' ) || true ) { " . C . ' }' ],
	[ 'c-wrong-check', '8.5', 'fatal', 'reported', "if ( ! interface_exists( 'NoDiscard' ) ) { " . C . ' }' ],
	[ 'c-interface-wrong-check', '8.5', 'fatal', 'reported', "if ( ! class_exists( 'UnitEnum' ) ) { interface UnitEnum {} }" ],
	[ 'c-return-and', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) && defined( 'P_X' ) ) { return; }\n" . C ],
	[ 'c-return-not', '8.5', 'fatal', 'reported', "if ( ! class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-high', '8.5', 'fatal', 'reported', "if ( PHP_VERSION_ID >= 80600 ) { return; }\n" . C ],
	[ 'c-no-return', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { \$x = 1; }\n" . C ],
	[ 'c-return-nested', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { if ( defined( 'P_X' ) ) { return; } }\n" . C ],
	[ 'c-return-after', '8.5', 'fatal', 'reported', C . "\nif ( class_exists( 'NoDiscard' ) ) { return; }" ],
	// The return must be the guard block's only statement, the guard a statement of its own, and no goto may jump past it.
	[ 'c-return-braceless', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { if ( defined( 'P_X' ) ) return; }\n" . C ],
	[ 'c-return-foreach-in', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { foreach ( [] as \$p ) return; }\n" . C ],
	[ 'c-return-goto', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { goto p_l; return; }\np_l:\n" . C ],
	[ 'c-return-goto-before', '8.5', 'fatal', 'reported', "goto p_l;\nif ( class_exists( 'NoDiscard' ) ) { return; }\np_l:\n" . C ],
	[ 'c-return-in-braceless-if', '8.5', 'fatal', 'reported', "if ( false ) if ( class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-in-foreach', '8.5', 'fatal', 'reported', "foreach ( [] as \$p ) if ( class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-else-if', '8.5', 'fatal', 'reported', "if ( true ) { } else if ( class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-decl-first', '8.5', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { " . C . ' return; }' ],
	[ 'c-return-value', '8.5', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) ) { return 1; }\n" . C ],
	[ 'c-return-two', '8.5', 'ok', 'reported', "if ( class_exists( 'NoDiscard' ) ) { \$x = 1; return; }\n" . C ],
	// PHP declares the function at compile time, so other code can still call it and declare the class.
	[ 'c-return-in-function', '8.5', 'ok', 'reported', "if ( class_exists( 'NoDiscard' ) ) { return; }\nfunction p_load() { " . C . ' }' ],
];

// A version guard counts on each target where its block never declares the name: json_validate() is native from 8.3, NoDiscard from 8.5. Per shape, the targets where PHP fails and the scanner reports it.
$versioned = [
	'j-else-85'   => [ 'if ( PHP_VERSION_ID >= 80500 ) { } else { ' . J . ' }', [ '8.3', '8.4' ] ],
	'j-below-85'  => [ 'if ( PHP_VERSION_ID < 80500 ) { ' . J . ' }', [ '8.3', '8.4' ] ],
	'j-else-86'   => [ 'if ( PHP_VERSION_ID >= 80600 ) { } else { ' . J . ' }', [ '8.3', '8.4', '8.5' ] ],
	'j-from-86'   => [ 'if ( PHP_VERSION_ID >= 80600 ) { ' . J . ' }', [ '8.6' ] ],
	'c-else-86'   => [ 'if ( PHP_VERSION_ID >= 80600 ) { } else { ' . C . ' }', [ '8.5' ] ],
	'c-return-86' => [ "if ( PHP_VERSION_ID >= 80600 ) { return; }\n" . C, [ '8.5' ] ],
];
foreach ( $versioned as $id => list( $code, $fatal ) ) {
	foreach ( [ '8.2', '8.3', '8.4', '8.5', '8.6' ] as $v ) {
		list( $php, $scanner ) = in_array( $v, $fatal, true ) ? [ 'fatal', 'reported' ] : [ 'ok', 'quiet' ];
		$rows[] = [ "$id-$v", $v, $php, $scanner, $code ];
	}
}

if ( 'write' === ( $argv[1] ?? '' ) ) {
	foreach ( $rows as list( $id, $target, , , $code ) ) {
		if ( $target === $argv[3] ) {
			file_put_contents( "$argv[2]/$id.php", "<?php\n$code\n" );
		}
	}
} elseif ( 'truth' === ( $argv[1] ?? '' ) ) {
	// The error each fatal row must stop with, by id, else by the id's first part: a parse error or an unrelated fatal fails the row.
	$fatal = [
		'f'                       => 'Cannot redeclare function array_first\(\)',
		'c'                       => 'Cannot redeclare class NoDiscard',
		'c-interface-wrong-check' => 'Cannot redeclare interface UnitEnum',
		'j'                       => 'Cannot redeclare (function )?json_validate\(\)',
		// The guard skips the wrapper's declaration, so the call to the wrapper fails first.
		'f-in-guarded-function'   => 'Call to undefined function p_decl\(\)',
	];
	foreach ( $rows as list( $id, $target, $php, , $code ) ) {
		if ( $target !== $argv[2] ) {
			continue;
		}
		// A file per row, checked before PHP runs it: a failed write must not run another row's fixture.
		$tmp = tempnam( sys_get_temp_dir(), 'guard' );
		if ( false === $tmp ) {
			echo "$id: no temporary file\n";
			continue;
		}
		try {
			if ( false === file_put_contents( $tmp, "<?php\n$code\n" ) ) {
				echo "$id: the fixture was not written\n";
				continue;
			}
			exec( 'php ' . escapeshellarg( $tmp ) . ' 2>&1', $out, $rc );
			$why = $fatal[ $id ] ?? $fatal[ strtok( $id, '-' ) ] ?? null;
			$got = 'ok';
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
