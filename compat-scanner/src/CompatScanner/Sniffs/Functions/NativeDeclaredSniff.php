<?php
/**
 * A global function named like one PHP has in the target, declared unguarded: fatal there ("Cannot redeclare function").
 * A guard is an enclosing if or elseif whose condition, or a top-level `&&` operand of it, holds only where the native is missing.
 * So is the else of an if whose condition, or a top-level `||` operand of it, holds only where the native exists.
 */

namespace CompatScanner\Sniffs\Functions;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\BackCompat\Helper;
use PHPCSUtils\Utils\Namespaces;
use PHPCSUtils\Utils\PassedParameters;

class NativeDeclaredSniff implements Sniff {

	/** @var string */
	protected $message = 'Function %s() is native since PHP %s; declaring it without a function_exists() check is fatal there';

	/** @var array<string,mixed>|null The native-name table, by lowercase name. */
	protected $table;

	public function register() {
		return [ T_FUNCTION ];
	}

	public function process( File $phpcsFile, int $stackPtr ) {
		$name   = (string) $phpcsFile->getDeclarationName( $stackPtr );
		$native = $this->native( strtolower( $name ) );
		if ( null === $native || version_compare( (string) Helper::getConfigData( 'testVersion' ), $native['since'], '<' ) ) {
			return;
		}
		// In a named namespace it is another one.
		if ( '' !== Namespaces::determineNamespace( $phpcsFile, $stackPtr ) ) {
			return;
		}
		$conditions = $phpcsFile->getTokens()[ $stackPtr ]['conditions'];
		// A method; a function declared in a method's body is global.
		if ( $conditions && isset( Tokens::OO_SCOPE_TOKENS[ end( $conditions ) ] ) ) {
			return;
		}
		$native['name'] = strtolower( $name );
		foreach ( array_keys( $conditions ) as $ptr ) {
			if ( $this->guards( $phpcsFile, $ptr, $native ) ) {
				return;
			}
		}
		if ( $this->returnsBefore( $phpcsFile, $stackPtr, $native ) ) {
			return;
		}
		$phpcsFile->addError( $this->message, $stackPtr, 'Found', [ $name, $native['since'] ] );
	}

	/** @return array{since:string,checks:string[]}|null The version that added the name, and the calls that check for it. */
	protected function native( string $lower ): ?array {
		$this->table = $this->table ?? require __DIR__ . '/../../../native-functions.php';
		return isset( $this->table[ $lower ] ) ? [ 'since' => $this->table[ $lower ], 'checks' => [ 'function_exists' ] ] : null;
	}

	/** An early return doesn't guard a function: PHP declares a top-level one when it compiles the file. */
	protected function returnsBefore( File $phpcsFile, int $stackPtr, array $native ): bool {
		return false;
	}

	/** Whether the block opened at $ptr runs only where the native is missing. */
	private function guards( File $phpcsFile, int $ptr, array $native ): bool {
		$tokens = $phpcsFile->getTokens();
		if ( T_ELSE === $tokens[ $ptr ]['code'] ) {
			// The closing brace before `else` belongs to the if or elseif it is the else of.
			$prev = $phpcsFile->findPrevious( Tokens::EMPTY_TOKENS, $ptr - 1, null, true );
			$if   = T_CLOSE_CURLY_BRACKET === $tokens[ $prev ]['code'] ? ( $tokens[ $prev ]['scope_condition'] ?? null ) : null;
			return null !== $if && $this->holds( $phpcsFile, $if, $native, true );
		}
		return in_array( $tokens[ $ptr ]['code'], [ T_IF, T_ELSEIF ], true ) && $this->holds( $phpcsFile, $ptr, $native, false );
	}

	/**
	 * Whether the condition of the if or elseif at $ptr, or a top-level operand of it, tests that the native exists or is missing.
	 * Operands are joined by `||` for exists, by `&&` for missing; any other top-level logical operator makes it no test.
	 */
	protected function holds( File $phpcsFile, int $ptr, array $native, bool $exists ): bool {
		$tokens = $phpcsFile->getTokens();
		if ( ! in_array( $tokens[ $ptr ]['code'], [ T_IF, T_ELSEIF ], true ) || ! isset( $tokens[ $ptr ]['parenthesis_closer'] ) ) {
			return false;
		}
		$open  = $tokens[ $ptr ]['parenthesis_opener'];
		$depth = count( $tokens[ $open ]['nested_parenthesis'] ?? [] ) + 1;
		$join  = $exists ? [ T_BOOLEAN_OR, T_LOGICAL_OR ] : [ T_BOOLEAN_AND, T_LOGICAL_AND ];
		$other = $exists ? [ T_BOOLEAN_AND, T_LOGICAL_AND ] : [ T_BOOLEAN_OR, T_LOGICAL_OR ];
		$other = array_merge( $other, [ T_LOGICAL_XOR, T_INLINE_THEN, T_COALESCE ] );

		$operands = [ [] ];
		for ( $i = $open + 1; $i < $tokens[ $ptr ]['parenthesis_closer']; $i++ ) {
			$code = $tokens[ $i ]['code'];
			if ( isset( Tokens::EMPTY_TOKENS[ $code ] ) ) {
				continue;
			}
			$top = count( $tokens[ $i ]['nested_parenthesis'] ?? [] ) === $depth;
			if ( $top && in_array( $code, $other, true ) ) {
				return false;
			}
			if ( $top && in_array( $code, $join, true ) ) {
				$operands[] = [];
				continue;
			}
			$operands[ count( $operands ) - 1 ][] = $i;
		}
		foreach ( $operands as $operand ) {
			if ( $this->tests( $phpcsFile, $this->unwrap( $tokens, $operand ), $native, $exists ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the operand is exactly a check on the name (negated for missing), a PHP_VERSION_ID bound or a version_compare().
	 * A bound is never above the version that added the name.
	 */
	private function tests( File $phpcsFile, array $op, array $native, bool $exists ): bool {
		$tokens = $phpcsFile->getTokens();
		$n      = count( $op );
		if ( $n > 1 && ! $exists && T_BOOLEAN_NOT === $tokens[ $op[0] ]['code'] ) {
			return $this->checks( $phpcsFile, $this->unwrap( $tokens, array_slice( $op, 1 ) ), $native );
		}
		if ( $n > 2 && ! $exists && T_IS_IDENTICAL === $tokens[ $op[1] ]['code'] && T_FALSE === $tokens[ $op[0] ]['code'] ) {
			return $this->checks( $phpcsFile, array_slice( $op, 2 ), $native );
		}
		if ( $n > 2 && ! $exists && T_IS_IDENTICAL === $tokens[ $op[ $n - 2 ] ]['code'] && T_FALSE === $tokens[ $op[ $n - 1 ] ]['code'] ) {
			return $this->checks( $phpcsFile, array_slice( $op, 0, $n - 2 ), $native );
		}
		if ( $exists && $this->checks( $phpcsFile, $op, $native ) ) {
			return true;
		}
		return 3 === $n ? $this->bound( $tokens, $op, $native['since'], $exists ) : $this->compares( $phpcsFile, $op, $native['since'], $exists );
	}

	/** Whether the tokens are exactly one call of the native's checks with its name as the first argument. */
	private function checks( File $phpcsFile, array $op, array $native ): bool {
		$tokens = $phpcsFile->getTokens();
		if ( ! $this->call( $tokens, $op, $native['checks'] ) ) {
			return false;
		}
		$arg = PassedParameters::getParameter( $phpcsFile, $op[0], 1, [ 'function', 'class', 'interface', 'enum' ] );
		// 'name', "name" or name::class, each with an optional leading `\`.
		$named = false !== $arg && preg_match( '/^(?:([\'"])\\\\{0,2}(\w+)\1|\\\\?(\w+)::class)$/i', $arg['clean'], $m );
		return $named && strtolower( $m[2] . ( $m[3] ?? '' ) ) === $native['name'];
	}

	/** Whether the tokens are exactly a call of one of $names, `\` allowed. */
	private function call( array $tokens, array $op, array $names ): bool {
		$fn = in_array( $tokens[ $op[0] ]['code'] ?? null, [ T_STRING, T_NAME_FULLY_QUALIFIED ], true );
		if ( ! $fn || ! in_array( strtolower( ltrim( $tokens[ $op[0] ]['content'], '\\' ) ), $names, true ) || count( $op ) < 3 ) {
			return false;
		}
		return T_OPEN_PARENTHESIS === $tokens[ $op[1] ]['code'] && $tokens[ $op[1] ]['parenthesis_closer'] === end( $op );
	}

	/** `PHP_VERSION_ID < N`, `<= N`, `N > …`, `N >= …` (the reverse for exists), N within the version that added the name. */
	private function bound( array $tokens, array $op, string $since, bool $exists ): bool {
		$id  = 'PHP_VERSION_ID';
		$ops = [ T_LESS_THAN => '<', T_IS_SMALLER_OR_EQUAL => '<=', T_GREATER_THAN => '>', T_IS_GREATER_OR_EQUAL => '>=' ];
		$op  = array_map(
			static function ( $ptr ) use ( $tokens, $ops ) {
				return $ops[ $tokens[ $ptr ]['code'] ] ?? ltrim( $tokens[ $ptr ]['content'], '\\' );
			},
			$op
		);
		// Turned around to `PHP_VERSION_ID <op> N`.
		$flip = [ '<' => '>', '<=' => '>=', '>' => '<', '>=' => '<=' ];
		if ( $id === $op[2] && isset( $flip[ $op[1] ] ) ) {
			$op = [ $op[2], $flip[ $op[1] ], $op[0] ];
		}
		if ( $id !== $op[0] || ! preg_match( '/^[1-9][0-9]*$/', $op[2] ) ) {
			return false;
		}
		list( $major, $minor ) = explode( '.', $since );
		$added = $major * 10000 + $minor * 100;
		// The lowest version ID the test holds below (missing) or from (exists).
		$from = [ '<' => (int) $op[2], '<=' => (int) $op[2] + 1, '>=' => (int) $op[2], '>' => (int) $op[2] + 1 ];
		$kind = $exists ? [ '>=', '>' ] : [ '<', '<=' ];
		return in_array( $op[1], $kind, true ) && $from[ $op[1] ] <= $added;
	}

	/** `version_compare( PHP_VERSION, 'X.Y[.Z]', '<' )` or `'lt'` (`'>='` or `'ge'` for exists), X.Y.Z within the version that added the name. */
	private function compares( File $phpcsFile, array $op, string $since, bool $exists ): bool {
		if ( ! $this->call( $phpcsFile->getTokens(), $op, [ 'version_compare' ] ) ) {
			return false;
		}
		$args = PassedParameters::getParameters( $phpcsFile, $op[0] );
		if ( 3 !== count( $args ) || ! in_array( ltrim( $args[1]['clean'], '\\' ), [ 'PHP_VERSION' ], true ) ) {
			return false;
		}
		$version = preg_match( '/^([\'"])(\d+(?:\.\d+){0,2})\1$/', $args[2]['clean'], $v );
		$cmp     = preg_match( '/^([\'"])(<|lt|>=|ge)\1$/', $args[3]['clean'], $c );
		if ( ! $version || ! $cmp || $exists !== in_array( $c[2], [ '>=', 'ge' ], true ) ) {
			return false;
		}
		return version_compare( $v[2], $since . '.0', '<=' );
	}

	/** The pointers without parentheses around all of them. */
	private function unwrap( array $tokens, array $op ): array {
		while ( count( $op ) > 2 && T_OPEN_PARENTHESIS === $tokens[ $op[0] ]['code'] && $tokens[ $op[0] ]['parenthesis_closer'] === end( $op ) ) {
			$op = array_slice( $op, 1, -1 );
		}
		return $op;
	}
}
