<?php
/**
 * A global class, enum or interface named like one PHP has in the target, declared unguarded: fatal there ("Cannot declare class").
 * Guards are those of functions, and a file-scope `if` that holds where the native exists and returns before the declaration.
 */

namespace CompatScanner\Sniffs\Classes;

use CompatScanner\Sniffs\Functions\NativeDeclaredSniff as NativeFunctionSniff;
use PHP_CodeSniffer\Files\File;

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

	/** PHP declares a class when its declaration runs, so a return before it on the native's check is a guard. */
	protected function returnsBefore( File $phpcsFile, int $stackPtr, array $native ): bool {
		$tokens = $phpcsFile->getTokens();
		// In a function body it runs whenever the function is called, which other files can do.
		if ( array_intersect( $tokens[ $stackPtr ]['conditions'], [ T_FUNCTION, T_CLOSURE, T_FN ] ) ) {
			return false;
		}
		for ( $if = $phpcsFile->findNext( T_IF, 0, $stackPtr ); false !== $if; $if = $phpcsFile->findNext( T_IF, $if + 1, $stackPtr ) ) {
			if ( 0 === $tokens[ $if ]['level'] && $this->returns( $tokens, $if ) && $this->holds( $phpcsFile, $if, $native, true ) ) {
				return true;
			}
		}
		return false;
	}

	/** Whether the if's own block, not one nested in it, holds a return. */
	private function returns( array $tokens, int $if ): bool {
		if ( ! isset( $tokens[ $if ]['scope_opener'], $tokens[ $if ]['scope_closer'] ) ) {
			return false;
		}
		for ( $i = $tokens[ $if ]['scope_opener'] + 1; $i < $tokens[ $if ]['scope_closer']; $i++ ) {
			if ( T_RETURN === $tokens[ $i ]['code'] && $tokens[ $i ]['level'] === $tokens[ $if ]['level'] + 1 ) {
				return true;
			}
		}
		return false;
	}
}
