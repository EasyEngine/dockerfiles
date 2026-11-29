<?php
/**
 * A global class, enum or interface named like one PHP has in the target, declared unguarded: fatal there ("Cannot declare class").
 * Guards are those of functions, and a file-scope `if` that holds where the native exists, or on all of the target, and returns before the declaration.
 */

namespace CompatScanner\Sniffs\Classes;

use CompatScanner\Sniffs\Functions\NativeDeclaredSniff as NativeFunctionSniff;
use CompatScanner\Guard;
use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Util\Tokens;

class NativeDeclaredSniff extends NativeFunctionSniff {

	/** The checks that see a native of each kind: class_exists() is false for an interface. */
	private const CHECKS = [
		'class'     => [ 'class_exists' ],
		'enum'      => [ 'class_exists', 'enum_exists' ],
		'interface' => [ 'interface_exists' ],
	];

	/** @var string */
	protected $message = 'Class %s is native since PHP %s; declaring it without a class_exists() or interface_exists() check is fatal there';

	public function register() {
		return [ T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ];
	}

	protected function native( string $lower ): ?array {
		$this->table = $this->table ?? require __DIR__ . '/../../../native-classes.php';
		if ( ! isset( $this->table[ $lower ] ) ) {
			return null;
		}
		list( $since, $kind ) = $this->table[ $lower ];
		return [ 'since' => $since, 'checks' => self::CHECKS[ $kind ] ];
	}

	/**
	 * PHP declares a class when its declaration runs, so a file-scope statement `if ( <exists> ) { return; }` before it is a guard: the if a statement of its own, its block nothing but the return, and no goto in the file to jump past it.
	 */
	protected function returnsBefore( File $phpcsFile, int $stackPtr, array $native ): bool {
		$tokens = $phpcsFile->getTokens();
		// In a function body it runs whenever the function is called, which other files can do.
		if ( array_intersect( $tokens[ $stackPtr ]['conditions'], [ T_FUNCTION, T_CLOSURE, T_FN ] ) || false !== $phpcsFile->findNext( T_GOTO, 0 ) ) {
			return false;
		}
		$exists = function ( $op ) use ( $phpcsFile, $native ) {
			return $this->exists( $phpcsFile, $op, $native );
		};
		for ( $if = $phpcsFile->findNext( T_IF, 0, $stackPtr ); false !== $if; $if = $phpcsFile->findNext( T_IF, $if + 1, $stackPtr ) ) {
			if ( $this->onlyReturns( $phpcsFile, $if ) && $tokens[ $if ]['scope_closer'] < $stackPtr && Guard::any( $phpcsFile, $if, true, $exists ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether the if is a file-scope statement (not an else's, nor the body of a braceless one) whose block is one return. */
	private function onlyReturns( File $phpcsFile, int $if ): bool {
		$tokens = $phpcsFile->getTokens();
		$prev   = $phpcsFile->findPrevious( Tokens::EMPTY_TOKENS, $if - 1, null, true );
		$after  = in_array( $tokens[ $prev ]['code'], [ T_OPEN_TAG, T_SEMICOLON, T_CLOSE_CURLY_BRACKET ], true );
		if ( 0 !== $tokens[ $if ]['level'] || ! $after || ! isset( $tokens[ $if ]['scope_opener'], $tokens[ $if ]['scope_closer'] ) ) {
			return false;
		}
		$return = $phpcsFile->findNext( Tokens::EMPTY_TOKENS, $tokens[ $if ]['scope_opener'] + 1, null, true );
		if ( T_RETURN !== $tokens[ $return ]['code'] ) {
			return false;
		}
		$end = $phpcsFile->findEndOfStatement( $return );
		return $phpcsFile->findNext( Tokens::EMPTY_TOKENS, $end + 1, null, true ) === $tokens[ $if ]['scope_closer'];
	}
}
