<?php
/**
 * Marks a file that runs nothing on the target: past its namespace, use and declare statements, only if blocks whose
 * condition starts with a version test that holds only below it. Symfony's polyfill stubs are such files
 * (`if ( \PHP_VERSION_ID < 80200 ) { … }`); LinesReport drops their findings.
 */

namespace CompatScanner\Sniffs\Files;

use CompatScanner\Guard;
use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\BackCompat\Helper;

class InertSniff implements Sniff {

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
		$blocks = 0;
		for ( $i = $this->next( $phpcsFile, 0 ); false !== $i; $i = $this->next( $phpcsFile, $i ) ) {
			$code = $tokens[ $i ]['code'];
			if ( in_array( $code, [ T_NAMESPACE, T_USE, T_DECLARE ], true ) && ! isset( $tokens[ $i ]['scope_opener'] ) ) {
				// A close tag ends the statement too; what follows it is checked as usual.
				$i = $phpcsFile->findNext( [ T_SEMICOLON, T_CLOSE_TAG ], $i + 1 );
			} elseif ( T_IF === $code && isset( $tokens[ $i ]['scope_closer'] ) && $this->below( $phpcsFile, $i, $target ) ) {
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

	/** Whether the if's first `&&` operand holds only below the target: operands after it never run there, those before it do. */
	private function below( File $phpcsFile, int $if, string $target ): bool {
		$ops   = Guard::operands( $phpcsFile, $if, false );
		$range = null === $ops ? null : Guard::versions( $phpcsFile, $ops[0] );
		return null !== $range && $range[1] <= Guard::target( $target )[0];
	}

	/** @return int|false The next token after $i that isn't whitespace or a comment. */
	private function next( File $phpcsFile, int $i ) {
		return $phpcsFile->findNext( Tokens::EMPTY_TOKENS, $i + 1, null, true );
	}
}
