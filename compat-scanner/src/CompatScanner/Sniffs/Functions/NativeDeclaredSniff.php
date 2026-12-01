<?php
/**
 * A global function named like one PHP has in the target, declared unguarded: fatal there ("Cannot redeclare function").
 * A guard is an enclosing if or elseif whose condition, or a top-level `&&` operand of it, holds only where the native is missing or not on the target.
 * So is the else of an if whose condition, or a top-level `||` operand of it, holds wherever the native exists or on all of the target.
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
		$native['name']   = $name;
		$native['target'] = Guard::target( (string) Helper::getConfigData( 'testVersion' ) );
		$missing          = function ( $op ) use ( $phpcsFile, $native ) {
			return $this->missing( $phpcsFile, $op, $native );
		};
		$exists           = function ( $op ) use ( $phpcsFile, $native ) {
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

	/** Whether a block the operand holds for never declares the native on the target: under `! check( 'name' )`, or a version test that misses the target. */
	private function missing( File $phpcsFile, array $op, array $native ): bool {
		return Guard::tests( $phpcsFile, $op, $native['checks'], $native['name'], false, static fn ( $r ) => Guard::misses( $r, $native['target'] ) );
	}

	/** Whether an else of the operand never declares the native on the target: of `check( 'name' )`, or a version test that covers the target. */
	protected function exists( File $phpcsFile, array $op, array $native ): bool {
		return Guard::tests( $phpcsFile, $op, $native['checks'], $native['name'], true, static fn ( $r ) => Guard::covers( $r, $native['target'] ) );
	}
}
