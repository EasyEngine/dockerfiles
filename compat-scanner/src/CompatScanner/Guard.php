<?php
/**
 * The strict guard grammar the scanner's sniffs and its report share: which if/elseif/else blocks run only where a name exists or is missing, or only on some PHP versions. Anything the grammar doesn't name is no guard.
 */

namespace CompatScanner;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\Utils\Namespaces;
use PHPCSUtils\Utils\PassedParameters;

final class Guard {

	/** The PHP_VERSION_ID above every version. */
	const TOP = PHP_INT_MAX;

	/**
	 * The PHP_VERSION_ID range [from, to) where a version test holds, from the text of its tokens (no whitespace or comments): `PHP_VERSION_ID <op> N` either way round with N a plain decimal, or `version_compare( PHP_VERSION, 'X.Y[.Z]', '<' | 'lt' | '>=' | 'ge' )`.
	 *
	 * @return int[]|null
	 */
	public static function range( array $words ): ?array {
		$w    = array_map( 'ltrim', $words, array_fill( 0, count( $words ), '\\' ) );
		$flip = [ '<' => '>', '<=' => '>=', '>' => '<', '>=' => '<=' ];
		if ( 3 === count( $w ) && 'PHP_VERSION_ID' === $w[2] && isset( $flip[ $w[1] ] ) ) {
			$w = [ $w[2], $flip[ $w[1] ], $w[0] ];
		}
		if ( 3 === count( $w ) && 'PHP_VERSION_ID' === $w[0] && isset( $flip[ $w[1] ] ) && preg_match( '/^[1-9][0-9]*$/', $w[2] ) ) {
			$n = (int) $w[2];
			return [ '<' => [ 0, $n ], '<=' => [ 0, $n + 1 ], '>' => [ $n + 1, self::TOP ], '>=' => [ $n, self::TOP ] ][ $w[1] ];
		}
		// Positional arguments only: a named one can reorder them.
		if ( 8 !== count( $w ) || 'version_compare' !== strtolower( $w[0] ) || [ '(', 'PHP_VERSION', ',', ',', ')' ] !== [ $w[1], $w[2], $w[3], $w[5], $w[7] ] ) {
			return null;
		}
		if ( ! preg_match( '/^([\'"])(\d+)(?:\.(\d+))?(?:\.(\d+))?\1$/', $w[4], $v ) || ! preg_match( '/^([\'"])(<|lt|>=|ge)\1$/', $w[6], $c ) ) {
			return null;
		}
		// PHP_VERSION_ID has two digits each for the minor and the patch version; '8.3.200' would read as 8.5.
		if ( (int) ( $v[3] ?? 0 ) > 99 || (int) ( $v[4] ?? 0 ) > 99 ) {
			return null;
		}
		$id = $v[2] * 10000 + (int) ( $v[3] ?? 0 ) * 100 + (int) ( $v[4] ?? 0 );
		return in_array( $c[2], [ '<', 'lt' ], true ) ? [ 0, $id ] : [ $id, self::TOP ];
	}

	/** The PHP_VERSION_ID range of a target `X.Y`: every X.Y.Z. */
	public static function target( string $version ): array {
		list( $major, $minor ) = explode( '.', $version );
		$id = $major * 10000 + $minor * 100;
		return [ $id, $id + 100 ];
	}

	/** Whether a block that runs where the range holds never runs on the target. */
	public static function misses( array $range, array $target ): bool {
		return $range[1] <= $target[0] || $range[0] >= $target[1];
	}

	/** Whether the range holds on every version of the target. */
	public static function covers( array $range, array $target ): bool {
		return $range[0] <= $target[0] && $range[1] >= $target[1];
	}

	/**
	 * Whether a block enclosing $ptr, within its innermost function or class and with no goto label in it, runs only where $inIf accepts an `&&` operand of its if or elseif, or is the else of an if with a `||` operand $inElse accepts.
	 */
	public static function encloses( File $file, int $ptr, callable $inIf, callable $inElse ): bool {
		$tokens = $file->getTokens();
		if ( ! $tokens[ $ptr ]['conditions'] ) {
			return false;
		}
		$scope = self::scope( $file, $ptr );
		foreach ( array_keys( $tokens[ $ptr ]['conditions'] ) as $block ) {
			// A guard around a function or class decides only whether it is declared; code outside the guard can call it.
			if ( $block < $scope || self::jumpedInto( $file, $block ) ) {
				continue;
			}
			if ( T_ELSE === $tokens[ $block ]['code'] ) {
				// The closing brace before `else` belongs to the if or elseif it is the else of.
				$prev = $file->findPrevious( Tokens::EMPTY_TOKENS, $block - 1, null, true );
				$if   = T_CLOSE_CURLY_BRACKET === $tokens[ $prev ]['code'] ? ( $tokens[ $prev ]['scope_condition'] ?? null ) : null;
				if ( null !== $if && self::any( $file, $if, true, $inElse ) ) {
					return true;
				}
			} elseif ( self::any( $file, $block, false, $inIf ) ) {
				return true;
			}
		}
		return false;
	}

	/** The innermost function, closure, arrow function or class around $ptr, or -1. */
	private static function scope( File $file, int $ptr ): int {
		$tokens = $file->getTokens();
		$scope  = -1;
		foreach ( $tokens[ $ptr ]['conditions'] as $block => $code ) {
			if ( T_FUNCTION === $code || T_CLOSURE === $code || isset( Tokens::OO_SCOPE_TOKENS[ $code ] ) ) {
				$scope = $block;
			}
		}
		// A parameter list belongs to its function, though it isn't one of the function's conditions.
		foreach ( $tokens[ $ptr ]['nested_parenthesis'] ?? [] as $open => $close ) {
			$owner = $tokens[ $open ]['parenthesis_owner'] ?? -1;
			if ( $owner > $scope && in_array( $tokens[ $owner ]['code'] ?? null, [ T_FUNCTION, T_CLOSURE, T_FN ], true ) ) {
				$scope = $owner;
			}
		}
		// Arrow functions aren't conditions; only one inside the outermost block matters.
		$from = max( $scope, array_key_first( $tokens[ $ptr ]['conditions'] ) );
		for ( $fn = $ptr; false !== ( $fn = $file->findPrevious( T_FN, $fn - 1, $from + 1 ) ); ) {
			if ( ( $tokens[ $fn ]['scope_closer'] ?? -1 ) >= $ptr ) {
				return $fn;
			}
		}
		return $scope;
	}

	/** Whether a goto can enter the block: a label inside it. */
	private static function jumpedInto( File $file, int $block ): bool {
		$tokens = $file->getTokens();
		return isset( $tokens[ $block ]['scope_closer'] ) && false !== $file->findNext( T_GOTO_LABEL, $block, $tokens[ $block ]['scope_closer'] );
	}

	/** Whether the operand is `check( 'name' )` with that polarity (false: negated), or a version test whose range $fits accepts. */
	public static function tests( File $file, array $op, array $checks, string $name, bool $polarity, callable $fits ): bool {
		$range = self::versions( $file, $op );
		return $polarity === self::checks( $file, $op, $checks, $name ) || ( null !== $range && $fits( $range ) );
	}

	/** Whether $test accepts an operand of the condition of the if or elseif at $ptr, split at its top-level `||` ($or) or `&&`. */
	public static function any( File $file, int $ptr, bool $or, callable $test ): bool {
		foreach ( (array) self::operands( $file, $ptr, $or ) as $op ) {
			if ( $test( $op ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The top-level operands of the condition of the if or elseif at $ptr, each without parentheses around it; null when it isn't one or another top-level logical operator joins them.
	 *
	 * @return array<int,int[]>|null
	 */
	public static function operands( File $file, int $ptr, bool $or ): ?array {
		$tokens = $file->getTokens();
		if ( ! in_array( $tokens[ $ptr ]['code'], [ T_IF, T_ELSEIF ], true ) || ! isset( $tokens[ $ptr ]['parenthesis_closer'] ) ) {
			return null;
		}
		$open  = $tokens[ $ptr ]['parenthesis_opener'];
		$depth = count( $tokens[ $open ]['nested_parenthesis'] ?? [] ) + 1;
		$join  = $or ? [ T_BOOLEAN_OR, T_LOGICAL_OR ] : [ T_BOOLEAN_AND, T_LOGICAL_AND ];
		$other = $or ? [ T_BOOLEAN_AND, T_LOGICAL_AND ] : [ T_BOOLEAN_OR, T_LOGICAL_OR ];
		// These bind looser than `&&` and `||` and take in the operators after them: `! $x = a && b` is `! ( $x = ( a && b ) )`.
		$looser = [ T_FN, T_PRINT, T_YIELD, T_YIELD_FROM, T_THROW, T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE ];
		$other  = array_merge( $other, [ T_LOGICAL_XOR, T_INLINE_THEN, T_COALESCE ], $looser, array_keys( Tokens::ASSIGNMENT_TOKENS ) );

		$operands = [ [] ];
		$inside   = -1;
		for ( $i = $open + 1; $i < $tokens[ $ptr ]['parenthesis_closer']; $i++ ) {
			$code = $tokens[ $i ]['code'];
			if ( isset( Tokens::EMPTY_TOKENS[ $code ] ) ) {
				continue;
			}
			// Operators in brackets or braces belong to what they hold: `[ a && b ]`, `$m[ a && b ]`, a closure's body.
			$top = $i > $inside && count( $tokens[ $i ]['nested_parenthesis'] ?? [] ) === $depth;
			if ( $top && ( $tokens[ $i ]['bracket_opener'] ?? null ) === $i ) {
				$inside = $tokens[ $i ]['bracket_closer'];
			}
			if ( $top && in_array( $code, $other, true ) ) {
				return null;
			}
			if ( $top && in_array( $code, $join, true ) ) {
				$operands[] = [];
				continue;
			}
			$operands[ count( $operands ) - 1 ][] = $i;
		}
		return array_map(
			static function ( $op ) use ( $tokens ) {
				return self::unwrap( $tokens, $op );
			},
			$operands
		);
	}

	/** The version range an operand tests, or null when it is no version test. */
	public static function versions( File $file, array $op ): ?array {
		$tokens = $file->getTokens();
		return self::range(
			array_map(
				static function ( $ptr ) use ( $tokens ) {
					return $tokens[ $ptr ]['content'];
				},
				$op
			)
		);
	}

	/**
	 * Whether an operand checks for the name with one of $checks: true for exactly `check( 'name' )`, false for its negation (`! check()`, `false === check()`, `check() === false`), null otherwise.
	 */
	private static function checks( File $file, array $op, array $checks, string $name ): ?bool {
		$tokens = $file->getTokens();
		$n      = count( $op );
		$inner  = null;
		if ( $n > 1 && T_BOOLEAN_NOT === $tokens[ $op[0] ]['code'] ) {
			$inner = self::unwrap( $tokens, array_slice( $op, 1 ) );
		} elseif ( $n > 2 && T_IS_IDENTICAL === $tokens[ $op[1] ]['code'] && T_FALSE === $tokens[ $op[0] ]['code'] ) {
			$inner = array_slice( $op, 2 );
		} elseif ( $n > 2 && T_IS_IDENTICAL === $tokens[ $op[ $n - 2 ] ]['code'] && T_FALSE === $tokens[ $op[ $n - 1 ] ]['code'] ) {
			$inner = array_slice( $op, 0, $n - 2 );
		}
		if ( null !== $inner ) {
			return self::named( $file, $inner, $checks, $name ) ? false : null;
		}
		return self::named( $file, $op, $checks, $name ) ? true : null;
	}

	/** Whether the tokens are exactly one call of $checks with the name as its first argument. */
	private static function named( File $file, array $op, array $checks, string $name ): bool {
		$tokens = $file->getTokens();
		if ( ! self::call( $tokens, $op, $checks ) ) {
			return false;
		}
		$arg = PassedParameters::getParameter( $file, $op[0], 1, [ 'function', 'class', 'interface', 'enum', 'constant_name' ] );
		if ( false === $arg ) {
			return false;
		}
		$given = self::nameOf( $file, $arg['start'], $arg['clean'] );
		// A constant's name is case-sensitive, and defined() takes no X::class.
		if ( [ 'defined' ] === $checks ) {
			return preg_match( '/^[\'"]/', $arg['clean'] ) && $given === ltrim( $name, '\\' );
		}
		return strtolower( (string) $given ) === strtolower( $name );
	}

	/**
	 * The full name an argument gives: 'name' or "name" (parts joined by `\` or `\\`, an optional leading one), or name::class resolved in its namespace (PHPCompatibility reports no new class whose short name a `use` statement imports); null for anything else.
	 */
	private static function nameOf( File $file, int $ptr, string $arg ): ?string {
		if ( preg_match( '/^([\'"])(\\\\{0,2}(?:\w+\\\\{1,2})*\w+)\1$/', $arg, $m ) ) {
			// In double quotes `\n`, `\r` and the like are escapes, not separators.
			$escape = '"' === $m[1] && preg_match( '/\\\\[nrtvef0-7xu]/', str_replace( '\\\\', '', $m[2] ) );
			return $escape ? null : ltrim( str_replace( '\\\\', '\\', $m[2] ), '\\' );
		}
		if ( ! preg_match( '/^(\\\\?)((?:\w+\\\\)*\w+)::class$/i', $arg, $m ) ) {
			return null;
		}
		if ( '' !== $m[1] ) {
			return $m[2];
		}
		$ns = Namespaces::determineNamespace( $file, $ptr );
		return '' === $ns ? $m[2] : "$ns\\$m[2]";
	}

	/** Whether the tokens are exactly a call of one of $names, `\` allowed. */
	private static function call( array $tokens, array $op, array $names ): bool {
		$fn = in_array( $tokens[ $op[0] ]['code'] ?? null, [ T_STRING, T_NAME_FULLY_QUALIFIED ], true );
		if ( ! $fn || ! in_array( strtolower( ltrim( $tokens[ $op[0] ]['content'], '\\' ) ), $names, true ) || count( $op ) < 3 ) {
			return false;
		}
		return T_OPEN_PARENTHESIS === $tokens[ $op[1] ]['code'] && $tokens[ $op[1] ]['parenthesis_closer'] === end( $op );
	}

	/** The pointers without parentheses around all of them. */
	private static function unwrap( array $tokens, array $op ): array {
		while ( count( $op ) > 2 && T_OPEN_PARENTHESIS === $tokens[ $op[0] ]['code'] && $tokens[ $op[0] ]['parenthesis_closer'] === end( $op ) ) {
			$op = array_slice( $op, 1, -1 );
		}
		return $op;
	}
}
