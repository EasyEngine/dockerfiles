<?php
// Guard shapes around a declaration of a name native in PHP 8.5, one file each: [ id, PHP 8.5.0 runs it, the scanner reports it, code ].
// Usage: php guards.php write <dir> | php guards.php truth (on php:8.5.0-cli: prints each row PHP disagrees with, then `checked`).

const F = 'function array_first( $a ) { return null; }';
const C = 'final class NoDiscard {}';

$rows = [
	// Functions, in an if or elseif that holds only where the function is missing.
	[ 'f-not', 'ok', 'quiet', "if ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-not-dq', 'ok', 'quiet', 'if ( ! function_exists( "array_first" ) ) { ' . F . ' }' ],
	[ 'f-not-fq', 'ok', 'quiet', "if ( ! \\function_exists( 'Array_First' ) ) { " . F . ' }' ],
	[ 'f-not-slash', 'ok', 'quiet', "if ( ! function_exists( '\\\\array_first' ) ) { " . F . ' }' ],
	[ 'f-tight', 'ok', 'quiet', "if(!function_exists('array_first')){" . F . '}' ],
	[ 'f-parens', 'ok', 'quiet', "if ( ( ! function_exists( 'array_first' ) ) ) { " . F . ' }' ],
	[ 'f-not-parens', 'ok', 'quiet', "if ( ! ( function_exists( 'array_first' ) ) ) { " . F . ' }' ],
	[ 'f-false-eq', 'ok', 'quiet', "if ( false === function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-eq-false', 'ok', 'quiet', "if ( function_exists( 'array_first' ) === false ) { " . F . ' }' ],
	[ 'f-and', 'ok', 'quiet', "if ( ! function_exists( 'array_first' ) && ! defined( 'P_X' ) ) { " . F . ' }' ],
	[ 'f-and-word', 'ok', 'quiet', "if ( ! defined( 'P_X' ) and ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-comment', 'ok', 'quiet', "if ( ! function_exists( /* polyfill */ 'array_first' ) ) { " . F . ' }' ],
	[ 'f-named', 'ok', 'quiet', "if ( ! function_exists( function: 'array_first' ) ) { " . F . ' }' ],
	[ 'f-ver', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 80500 ) { ' . F . ' }' ],
	[ 'f-ver-fq', 'ok', 'quiet', 'if ( \\PHP_VERSION_ID < 80500 ) { ' . F . ' }' ],
	[ 'f-ver-yoda', 'ok', 'quiet', 'if ( 80500 > PHP_VERSION_ID ) { ' . F . ' }' ],
	[ 'f-ver-le', 'ok', 'quiet', 'if ( PHP_VERSION_ID <= 80499 ) { ' . F . ' }' ],
	[ 'f-ver-yoda-ge', 'ok', 'quiet', 'if ( 80499 >= PHP_VERSION_ID ) { ' . F . ' }' ],
	[ 'f-ver-lower', 'ok', 'quiet', 'if ( PHP_VERSION_ID < 80400 ) { ' . F . ' }' ],
	[ 'f-ver-comment', 'ok', 'quiet', 'if ( PHP_VERSION_ID /* x */ < 80500 ) { ' . F . ' }' ],
	[ 'f-ver-and', 'ok', 'quiet', "if ( \\PHP_VERSION_ID < 80500 && extension_loaded( 'tokenizer' ) ) { " . F . ' }' ],
	[ 'f-vc', 'ok', 'quiet', "if ( version_compare( PHP_VERSION, '8.5', '<' ) ) { " . F . ' }' ],
	[ 'f-vc-lt', 'ok', 'quiet', "if ( version_compare( \\PHP_VERSION, '8.5.0', 'lt' ) ) { " . F . ' }' ],
	[ 'f-elseif', 'ok', 'quiet', "if ( false ) { } elseif ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-alt', 'ok', 'quiet', "if ( ! function_exists( 'array_first' ) ) : " . F . ' endif;' ],
	[ 'f-nested', 'ok', 'quiet', "if ( ! defined( 'P_X' ) ) { if ( ! function_exists( 'array_first' ) ) { " . F . ' } }' ],
	[ 'f-else', 'ok', 'quiet', "if ( function_exists( 'array_first' ) ) { } else { " . F . ' }' ],
	[ 'f-else-or', 'ok', 'quiet', "if ( function_exists( 'array_first' ) || ! defined( 'P_X' ) ) { } else { " . F . ' }' ],
	[ 'f-else-ver', 'ok', 'quiet', 'if ( PHP_VERSION_ID >= 80500 ) { } else { ' . F . ' }' ],
	[ 'f-sfboot', 'ok', 'quiet', "if ( \\PHP_VERSION_ID >= 80500 ) { return; }\nif ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-ns', 'ok', 'quiet', "namespace P;\n" . F ],
	[ 'f-method', 'ok', 'quiet', 'class P_M { function array_first( $a ) { return null; } }' ],
	[ 'f-anon', 'ok', 'quiet', '$o = new class { function array_first( $a ) { return null; } };' ],
	[ 'f-method-guarded', 'ok', 'quiet', "class P_L { static function load() { if ( ! function_exists( 'array_first' ) ) { " . F . " } } }\nP_L::load();" ],
	// Functions: shapes that don't guard.
	[ 'f-bare', 'fatal', 'reported', F ],
	[ 'f-or', 'fatal', 'reported', "if ( ! function_exists( 'array_first' ) || ! function_exists( 'p_x' ) ) { " . F . ' }' ],
	[ 'f-positive', 'fatal', 'reported', "if ( function_exists( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-other-name', 'fatal', 'reported', "if ( ! function_exists( 'p_helper' ) ) { " . F . ' }' ],
	[ 'f-true', 'fatal', 'reported', 'if ( true ) { ' . F . ' }' ],
	[ 'f-defined', 'fatal', 'reported', "if ( ! defined( 'P_X' ) ) { " . F . ' }' ],
	[ 'f-ver-not', 'fatal', 'reported', 'if ( ! ( PHP_VERSION_ID < 80500 ) ) { ' . F . ' }' ],
	[ 'f-ver-or', 'fatal', 'reported', "if ( PHP_VERSION_ID < 80500 || ! defined( 'P_X' ) ) { " . F . ' }' ],
	[ 'f-ver-sum', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 80500 + 100 ) { ' . F . ' }' ],
	[ 'f-bracket-array', 'fatal', 'reported', 'if ( [ true && \\PHP_VERSION_ID < 80500 && true ] ) { ' . F . ' }' ],
	[ 'f-bracket-index', 'fatal', 'reported', 'if ( [ 1, 1 ][ true && \\PHP_VERSION_ID < 80500 && true ] ) { ' . F . ' }' ],
	[ 'f-ver-high', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 80600 ) { ' . F . ' }' ],
	[ 'f-ver-le-high', 'fatal', 'reported', 'if ( PHP_VERSION_ID <= 80500 ) { ' . F . ' }' ],
	[ 'f-ver-yoda-high', 'fatal', 'reported', 'if ( 80500 >= PHP_VERSION_ID ) { ' . F . ' }' ],
	[ 'f-ver-sep', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 90_000 ) { ' . F . ' }' ],
	[ 'f-ver-hex', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 0x15000 ) { ' . F . ' }' ],
	[ 'f-ver-bin', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 0b10100000000000000 ) { ' . F . ' }' ],
	[ 'f-ver-oct', 'fatal', 'reported', 'if ( PHP_VERSION_ID < 0o250000 ) { ' . F . ' }' ],
	[ 'f-vc-high', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '8.5.1', '<' ) ) { " . F . ' }' ],
	[ 'f-vc-gt', 'fatal', 'reported', "if ( version_compare( PHP_VERSION, '8.5', '>' ) ) { " . F . ' }' ],
	[ 'f-else-not', 'fatal', 'reported', "if ( ! function_exists( 'array_first' ) ) { } else { " . F . ' }' ],
	[ 'f-else-and', 'fatal', 'reported', "if ( function_exists( 'array_first' ) && defined( 'P_X' ) ) { } else { " . F . ' }' ],
	// A top-level function is declared when PHP compiles the file, before an early return runs.
	[ 'f-return-ver', 'fatal', 'reported', "if ( PHP_VERSION_ID >= 80500 ) { return; }\n" . F ],
	[ 'f-return-exists', 'fatal', 'reported', "if ( function_exists( 'array_first' ) ) { return; }\n" . F ],
	[ 'f-in-function', 'fatal', 'reported', 'function p_boot() { ' . F . " }\np_boot();" ],
	[ 'f-in-method', 'fatal', 'reported', 'class P_H { static function load() { ' . F . " } }\nP_H::load();" ],
	[ 'f-in-closure', 'fatal', 'reported', 'class P_K { static function load() { $f = function () { ' . F . " }; \$f(); } }\nP_K::load();" ],
	// A guard around the function that declares it decides only whether that function exists.
	[ 'f-in-guarded-function', 'fatal', 'reported', "if ( ! function_exists( 'array_first' ) ) { function p_decl() { " . F . " } }\np_decl();" ],
	// goto can enter the guard's block.
	[ 'f-goto-into', 'fatal', 'reported', "goto p_g;\nif ( ! function_exists( 'array_first' ) ) {\np_g:\n" . F . "\n}" ],
	[ 'f-goto-before', 'ok', 'quiet', "goto p_g;\np_g:\nif ( ! function_exists( 'array_first' ) ) { " . F . ' }' ],
	// Strict: PHP runs these, but they aren't shapes the grammar accepts.
	[ 'f-ext', 'ok', 'reported', "if ( ! extension_loaded( 'mbstring' ) ) { function mb_str_pad() {} }" ],
	[ 'f-callable', 'ok', 'reported', "if ( ! is_callable( 'array_first' ) ) { " . F . ' }' ],
	[ 'f-ver-sep-ok', 'ok', 'reported', 'if ( PHP_VERSION_ID < 80_500 ) { ' . F . ' }' ],
	[ 'f-ver-octal', 'ok', 'reported', 'if ( PHP_VERSION_ID < 0235164 ) { ' . F . ' }' ],
	[ 'f-vc-named', 'ok', 'reported', "if ( version_compare( PHP_VERSION, '8.5', operator: '<' ) ) { " . F . ' }' ],
	// Classes: an enclosing check, the else of the reverse check, or an early return in the file.
	[ 'c-not', 'ok', 'quiet', "if ( ! class_exists( 'NoDiscard' ) ) { " . C . ' }' ],
	[ 'c-not-noload', 'ok', 'quiet', "if ( ! class_exists( 'NoDiscard', false ) ) { " . C . ' }' ],
	[ 'c-class-const', 'ok', 'quiet', 'if ( ! class_exists( NoDiscard::class ) ) { ' . C . ' }' ],
	[ 'c-class-const-fq', 'ok', 'quiet', 'if ( ! class_exists( \\NoDiscard::class ) ) { ' . C . ' }' ],
	[ 'c-ver', 'ok', 'quiet', 'if ( \\PHP_VERSION_ID < 80500 ) { ' . C . ' }' ],
	[ 'c-else', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) ) { } else { " . C . ' }' ],
	[ 'c-return', 'ok', 'quiet', "if ( class_exists( 'NoDiscard', false ) ) { return; }\n" . C ],
	[ 'c-return-ver', 'ok', 'quiet', "if ( \\PHP_VERSION_ID >= 80500 ) { return; }\n" . C ],
	[ 'c-return-yoda', 'ok', 'quiet', "if ( 80500 <= PHP_VERSION_ID ) { return; }\n" . C ],
	[ 'c-return-gt', 'ok', 'quiet', "if ( PHP_VERSION_ID > 80499 ) { return; }\n" . C ],
	[ 'c-return-vc', 'ok', 'quiet', "if ( version_compare( PHP_VERSION, '8.5', '>=' ) ) { return; }\n" . C ],
	[ 'c-return-or', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) || defined( 'P_X' ) ) { return; }\n" . C ],
	[ 'c-return-alt', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) ) :\n\treturn;\nendif;\n" . C ],
	[ 'c-interface', 'ok', 'quiet', "if ( ! interface_exists( 'UnitEnum' ) ) { interface UnitEnum {} }" ],
	[ 'c-ns', 'ok', 'quiet', "namespace P;\n" . C ],
	// Classes: shapes that don't guard.
	[ 'c-bare', 'fatal', 'reported', C ],
	[ 'c-or', 'fatal', 'reported', "if ( ! class_exists( 'NoDiscard' ) || true ) { " . C . ' }' ],
	[ 'c-wrong-check', 'fatal', 'reported', "if ( ! interface_exists( 'NoDiscard' ) ) { " . C . ' }' ],
	[ 'c-interface-wrong-check', 'fatal', 'reported', "if ( ! class_exists( 'UnitEnum' ) ) { interface UnitEnum {} }" ],
	[ 'c-return-and', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) && defined( 'P_X' ) ) { return; }\n" . C ],
	[ 'c-return-not', 'fatal', 'reported', "if ( ! class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-high', 'fatal', 'reported', "if ( PHP_VERSION_ID >= 80600 ) { return; }\n" . C ],
	[ 'c-no-return', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { \$x = 1; }\n" . C ],
	[ 'c-return-nested', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { if ( defined( 'P_X' ) ) { return; } }\n" . C ],
	[ 'c-return-after', 'fatal', 'reported', C . "\nif ( class_exists( 'NoDiscard' ) ) { return; }" ],
	// The return must be the guard block's only statement, the guard a statement of its own, and no goto may jump past it.
	[ 'c-return-braceless', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { if ( defined( 'P_X' ) ) return; }\n" . C ],
	[ 'c-return-foreach-in', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { foreach ( [] as \$p ) return; }\n" . C ],
	[ 'c-return-goto', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { goto p_l; return; }\np_l:\n" . C ],
	[ 'c-return-goto-before', 'fatal', 'reported', "goto p_l;\nif ( class_exists( 'NoDiscard' ) ) { return; }\np_l:\n" . C ],
	[ 'c-return-in-braceless-if', 'fatal', 'reported', "if ( false ) if ( class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-in-foreach', 'fatal', 'reported', "foreach ( [] as \$p ) if ( class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-else-if', 'fatal', 'reported', "if ( true ) { } else if ( class_exists( 'NoDiscard' ) ) { return; }\n" . C ],
	[ 'c-return-decl-first', 'fatal', 'reported', "if ( class_exists( 'NoDiscard' ) ) { " . C . ' return; }' ],
	[ 'c-return-value', 'ok', 'quiet', "if ( class_exists( 'NoDiscard' ) ) { return 1; }\n" . C ],
	[ 'c-return-two', 'ok', 'reported', "if ( class_exists( 'NoDiscard' ) ) { \$x = 1; return; }\n" . C ],
	// PHP declares the function at compile time, so other code can still call it and declare the class.
	[ 'c-return-in-function', 'ok', 'reported', "if ( class_exists( 'NoDiscard' ) ) { return; }\nfunction p_load() { " . C . ' }' ],
];

if ( 'write' === ( $argv[1] ?? '' ) ) {
	foreach ( $rows as list( $id, , , $code ) ) {
		file_put_contents( "$argv[2]/$id.php", "<?php\n$code\n" );
	}
} elseif ( 'truth' === ( $argv[1] ?? '' ) ) {
	foreach ( $rows as list( $id, $php, , $code ) ) {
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
			$got = 0 === $rc ? 'ok' : 'fatal';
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
