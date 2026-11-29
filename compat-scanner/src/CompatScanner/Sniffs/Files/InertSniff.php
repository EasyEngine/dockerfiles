<?php
/**
 * Marks a file that runs nothing on the target: past its namespace, use and declare statements, only if blocks whose condition holds below it.
 * Symfony's polyfill stubs are such files (`if ( \PHP_VERSION_ID < 80200 ) { … }`); LinesReport drops their findings.
 */

namespace CompatScanner\Sniffs\Files;

use CompatScanner\Sniffs\Functions\NativeDeclaredSniff;
use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\BackCompat\Helper;

class InertSniff extends NativeDeclaredSniff {

	public function register() {
		return [ T_OPEN_TAG ];
	}

	public function process( File $phpcsFile, int $stackPtr ) {
		$target = (string) Helper::getConfigData( 'testVersion' );
		// Below 8.0 no lint checks how PHP parses the blocks, so their findings stay.
		if ( 0 !== $stackPtr || version_compare( $target, '8.0', '<' ) ) {
			return $phpcsFile->numTokens;
		}
		$tokens = $phpcsFile->getTokens();
		$below  = [ 'since' => $target, 'checks' => [], 'name' => '' ];
		$blocks = 0;
		for ( $i = $this->next( $phpcsFile, 0 ); false !== $i; $i = $this->next( $phpcsFile, $i ) ) {
			$code = $tokens[ $i ]['code'];
			if ( in_array( $code, [ T_NAMESPACE, T_USE, T_DECLARE ], true ) && ! isset( $tokens[ $i ]['scope_opener'] ) ) {
				$i = $phpcsFile->findNext( T_SEMICOLON, $i + 1 );
			} elseif ( T_IF === $code && isset( $tokens[ $i ]['scope_closer'] ) && $this->holds( $phpcsFile, $i, $below, false ) ) {
				$i = $tokens[ $i ]['scope_closer'];
				$blocks++;
			} elseif ( T_CLOSE_TAG !== $code ) {
				return $phpcsFile->numTokens;
			}
			if ( false === $i ) {
				return $phpcsFile->numTokens;
			}
		}
		if ( $blocks > 0 ) {
			$phpcsFile->addWarning( 'Runs nothing on PHP %s', 0, 'Found', [ $target ] );
		}
		return $phpcsFile->numTokens;
	}

	/** @return int|false The next token after $i that isn't whitespace or a comment. */
	private function next( File $phpcsFile, int $i ) {
		return $phpcsFile->findNext( Tokens::EMPTY_TOKENS, $i + 1, null, true );
	}
}
