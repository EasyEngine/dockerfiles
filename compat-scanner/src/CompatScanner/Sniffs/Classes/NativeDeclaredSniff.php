<?php
/**
 * A global class, enum or interface whose name PHP itself has in the target version, declared without a check that only
 * passes below that version: fatal there ("Cannot declare class ..., because the name is already in use").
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

	/** Also `PHP_VERSION_ID < N` with N no higher than the native's version, as Symfony's polyfill stubs declare them. */
	protected function guardAt( File $phpcsFile, int $i, string $name, array $native ): bool {
		$tokens = $phpcsFile->getTokens();
		if ( 'PHP_VERSION_ID' !== ltrim( $tokens[ $i ]['content'], '\\' ) ) {
			return parent::guardAt( $phpcsFile, $i, $name, $native );
		}
		list( $major, $minor ) = explode( '.', $native['since'] );
		$op    = $phpcsFile->findNext( T_WHITESPACE, $i + 1, null, true );
		$bound = $phpcsFile->findNext( T_WHITESPACE, $op + 1, null, true );
		$below = T_LESS_THAN === $tokens[ $op ]['code'] && T_LNUMBER === $tokens[ $bound ]['code'];
		return $below && (int) $tokens[ $bound ]['content'] <= $major * 10000 + $minor * 100;
	}
}
