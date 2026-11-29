<?php
/**
 * A global function whose name PHP itself has in the target version, declared outside a function_exists() check on that
 * name or a PHP_VERSION_ID check below that version: fatal there ("Cannot redeclare function"), even after an early return,
 * since PHP binds a top-level function when it compiles the file.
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
		foreach ( $phpcsFile->getTokens()[ $stackPtr ]['conditions'] as $ptr => $code ) {
			if ( isset( Tokens::OO_SCOPE_TOKENS[ $code ] ) || $this->guards( $phpcsFile, $ptr, $name, $native ) ) {
				return;
			}
		}
		$phpcsFile->addError( $this->message, $stackPtr, 'Found', [ $name, $native['since'] ] );
	}

	/** @return array{since:string,checks:string[]}|null The version that added the name, and the calls that check for it. */
	protected function native( string $lower ): ?array {
		$this->table = $this->table ?? require __DIR__ . '/../../../native-functions.php';
		return isset( $this->table[ $lower ] ) ? [ 'since' => $this->table[ $lower ], 'checks' => [ 'function_exists' ] ] : null;
	}

	/** Whether the condition is an if or elseif that checks for the native. */
	protected function guards( File $phpcsFile, int $ptr, string $name, array $native ): bool {
		$tokens = $phpcsFile->getTokens();
		if ( ! in_array( $tokens[ $ptr ]['code'], [ T_IF, T_ELSEIF ], true ) || ! isset( $tokens[ $ptr ]['parenthesis_closer'] ) ) {
			return false;
		}
		for ( $i = $tokens[ $ptr ]['parenthesis_opener']; $i < $tokens[ $ptr ]['parenthesis_closer']; $i++ ) {
			if ( $this->guardAt( $phpcsFile, $i, $name, $native ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the condition's token at $i is a call of one of the native's checks on this name, or `PHP_VERSION_ID < N`
	 * with N no higher than the version that added it, as Symfony's polyfill stubs declare classes.
	 */
	protected function guardAt( File $phpcsFile, int $i, string $name, array $native ): bool {
		$token = $phpcsFile->getTokens()[ $i ];
		if ( 'PHP_VERSION_ID' === ltrim( $token['content'], '\\' ) ) {
			return $this->belowSince( $phpcsFile, $i, $native['since'] );
		}
		$call  = in_array( $token['code'], [ T_STRING, T_NAME_FULLY_QUALIFIED ], true );
		if ( ! $call || ! in_array( strtolower( ltrim( $token['content'], '\\' ) ), $native['checks'], true ) ) {
			return false;
		}
		$arg = PassedParameters::getParameter( $phpcsFile, $i, 1 );
		return false !== $arg && strtolower( ltrim( TextStrings::stripQuotes( $arg['clean'] ), '\\' ) ) === strtolower( $name );
	}

	/** Whether PHP_VERSION_ID at $i is compared `< N` with N no higher than $since. */
	private function belowSince( File $phpcsFile, int $i, string $since ): bool {
		$tokens = $phpcsFile->getTokens();
		list( $major, $minor ) = explode( '.', $since );
		$op    = $phpcsFile->findNext( T_WHITESPACE, $i + 1, null, true );
		$bound = $phpcsFile->findNext( T_WHITESPACE, $op + 1, null, true );
		$below = T_LESS_THAN === $tokens[ $op ]['code'] && T_LNUMBER === $tokens[ $bound ]['code'];
		return $below && (int) $tokens[ $bound ]['content'] <= $major * 10000 + $minor * 100;
	}
}
