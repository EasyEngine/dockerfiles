<?php
/**
 * A global function named like one PHP has in the target, declared unguarded: fatal there ("Cannot redeclare function").
 * A guard is an enclosing if or elseif whose condition, or a top-level `&&` operand of it, holds only where the native is missing.
 * So is the else of an if whose condition, or a top-level `||` operand of it, holds only where the native exists.
 */

namespace CompatScanner\Sniffs\Functions;

use CompatScanner\Guard;
use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Sniffs\Sniff;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\BackCompat\Helper;
use PHPCSUtils\Utils\Namespaces;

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
		// Symfony's old polyfills ship unguarded stubs that only a classmap autoloader loads, where the native is missing.
		if ( preg_match( '#/symfony/polyfill-[^/]+/Resources/stubs/#', $phpcsFile->getFilename() ) ) {
			return;
		}
		$native['name']  = $name;
		$native['added'] = Guard::target( $native['since'] )[0];
		$missing         = function ( $op ) use ( $phpcsFile, $native ) {
			return $this->missing( $phpcsFile, $op, $native );
		};
		$exists          = function ( $op ) use ( $phpcsFile, $native ) {
			return $this->exists( $phpcsFile, $op, $native );
		};
		if ( Guard::encloses( $phpcsFile, $stackPtr, $missing, $exists ) || $this->returnsBefore( $phpcsFile, $stackPtr, $native ) ) {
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

	/** Whether the operand holds only where the native is missing: `! check( 'name' )`, or a version test below the version that added it. */
	private function missing( File $phpcsFile, array $op, array $native ): bool {
		$range = Guard::versions( $phpcsFile, $op );
		return false === Guard::checks( $phpcsFile, $op, $native['checks'], $native['name'] ) || ( null !== $range && $range[1] <= $native['added'] );
	}

	/** Whether the operand holds wherever the native exists: `check( 'name' )`, or a version test from the version that added it on. */
	protected function exists( File $phpcsFile, array $op, array $native ): bool {
		$range = Guard::versions( $phpcsFile, $op );
		return true === Guard::checks( $phpcsFile, $op, $native['checks'], $native['name'] ) || ( null !== $range && $range[0] <= $native['added'] && Guard::TOP === $range[1] );
	}
}
