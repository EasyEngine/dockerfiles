<?php
/**
 * A global function whose name PHP itself has in the target version, declared without a function_exists() check on that
 * name: fatal there ("Cannot redeclare function"), even after an early return, since PHP binds a top-level function when
 * it compiles the file.
 */

namespace CompatScanner\Sniffs\Functions;

use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\BackCompat\Helper;
use PHPCSUtils\Utils\Namespaces;
use PHPCSUtils\Utils\PassedParameters;
use PHPCSUtils\Utils\TextStrings;

class NativeDeclaredSniff implements Sniff {

	/** @var array<string,string>|null */
	private $since;

	public function register() {
		return [ T_FUNCTION ];
	}

	public function process( File $phpcsFile, int $stackPtr ) {
		$this->since = $this->since ?? require __DIR__ . '/../../../native-functions.php';
		$name        = (string) $phpcsFile->getDeclarationName( $stackPtr );
		$since       = $this->since[ strtolower( $name ) ] ?? null;
		if ( null === $since || version_compare( (string) Helper::getConfigData( 'testVersion' ), $since, '<' ) ) {
			return;
		}
		// In a named namespace it is another function.
		if ( '' !== Namespaces::determineNamespace( $phpcsFile, $stackPtr ) ) {
			return;
		}
		foreach ( $phpcsFile->getTokens()[ $stackPtr ]['conditions'] as $ptr => $code ) {
			if ( isset( Tokens::OO_SCOPE_TOKENS[ $code ] ) || $this->checksExists( $phpcsFile, $ptr, $name ) ) {
				return;
			}
		}
		$message = 'Function %s() is native since PHP %s; declaring it without a function_exists() check is fatal there';
		$phpcsFile->addError( $message, $stackPtr, 'Found', [ $name, $since ] );
	}

	/** Whether the condition is an if or elseif calling function_exists() on this name. */
	private function checksExists( File $phpcsFile, int $ptr, string $name ): bool {
		$tokens = $phpcsFile->getTokens();
		if ( ! in_array( $tokens[ $ptr ]['code'], [ T_IF, T_ELSEIF ], true ) || ! isset( $tokens[ $ptr ]['parenthesis_closer'] ) ) {
			return false;
		}
		for ( $i = $tokens[ $ptr ]['parenthesis_opener']; $i < $tokens[ $ptr ]['parenthesis_closer']; $i++ ) {
			$call = in_array( $tokens[ $i ]['code'], [ T_STRING, T_NAME_FULLY_QUALIFIED ], true );
			if ( ! $call || 'function_exists' !== strtolower( ltrim( $tokens[ $i ]['content'], '\\' ) ) ) {
				continue;
			}
			$arg = PassedParameters::getParameter( $phpcsFile, $i, 1, 'function' );
			if ( false !== $arg && strtolower( ltrim( TextStrings::stripQuotes( $arg['clean'] ), '\\' ) ) === strtolower( $name ) ) {
				return true;
			}
		}
		return false;
	}
}
