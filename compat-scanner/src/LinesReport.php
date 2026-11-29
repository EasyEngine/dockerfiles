<?php
/**
 * PHPCS report: per file a header {"f":<base64 name>,"n":<messages>,"u":<1 when PHPCS couldn't process it>,"d":[<"class <name>" or "interface <name>" it declares on the target>]}, then one line per message, [line, column, type, source, message(, "class <name>" or "interface <name>" of a new one)], so the entrypoint streams it without holding a file's findings. Clean files get a header too, so it knows which files PHPCS finished.
 */

namespace EasyEngine\CompatScanner;

use CompatScanner\Guard;
use PHP_CodeSniffer\Files\File;
use PHP_CodeSniffer\Reports\Report;
use PHP_CodeSniffer\Util\Tokens;
use PHPCSUtils\BackCompat\Helper;
use PHPCSUtils\Utils\Namespaces;

class LinesReport implements Report {

	const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

	// Messages can quote code of any length; the entrypoint reads lines of at most 1 MiB (LINE_MAX),
	// and 64 KiB stays below that even when every byte is escaped as \u00XX.
	const MESSAGE_MAX = 65536;

	/** The longest line the entrypoint reads: its LINE_MAX less the `\n`. */
	const LINE_MAX = 1048575;

	/** PHPCompatibility findings on a name, by source prefix: dropped in a block that runs only where the name exists or not on the target. */
	const GUARDED = [
		'PHPCompatibility.FunctionUse.NewFunctions.'      => 'function_exists',
		'PHPCompatibility.FunctionUse.RemovedFunctions.'  => 'function_exists',
		'PHPCompatibility.Extensions.RemovedExtensions.'  => 'function_exists',
		'PHPCompatibility.Classes.NewClasses.'            => 'class_exists',
		'PHPCompatibility.Classes.RemovedClasses.'        => 'class_exists',
		'PHPCompatibility.Interfaces.NewInterfaces.'      => 'interface_exists',
		'PHPCompatibility.Constants.NewConstants.'        => 'defined',
		'PHPCompatibility.Constants.RemovedConstants.'    => 'defined',
	];

	/** @var int[] The target's PHP_VERSION_ID range. */
	private $target;

	public function generateFileReport( array $report, File $phpcsFile, bool $showSources = false, int $width = 80 ) {
		$this->target = Guard::target( (string) Helper::getConfigData( 'testVersion' ) );
		$at           = null;
		$count        = 0;
		$unparseable  = 0;
		$inert        = false;
		$kept         = [];
		foreach ( $report['messages'] as $line => $columns ) {
			foreach ( $columns as $column => $list ) {
				foreach ( $list as $message ) {
					if ( 0 === strpos( $message['source'], 'Internal.Tokenizer.Exception' ) || 0 === strpos( $message['source'], 'Internal.Exception' ) ) {
						$unparseable = 1;
					}
					$inert = $inert || 0 === strpos( $message['source'], 'CompatScanner.Files.Inert.' );
					list( $check, $name ) = $this->named( $message['source'] );
					if ( null !== $check ) {
						$at  = $at ?? $this->positions( $phpcsFile );
						$ptr = $at[ "$line:$column" ] ?? null;
						// The message names a namespaced class in full; the source mangles its `\`.
						if ( preg_match( '/\.New(Class|Interface)e?s\./', $message['source'], $kind ) ) {
							if ( preg_match( '/^The built-in (?:class|interface) \\\\?(\S+) is /', $message['message'], $c ) ) {
								$name = strtolower( $c[1] );
							}
							$message['class'] = strtolower( $kind[1] ) . " $name";
						}
						// An extension's finding names its prefix; the function or constant is the token it is on.
						$name = $name ?? ( null === $ptr ? '' : ltrim( $phpcsFile->getTokens()[ $ptr ]['content'], '\\' ) );
						// A deprecated name still exists on the target, so only a version test keeps its warning from firing.
						$checks = preg_match( '/Deprecated\z/', $message['source'] ) ? [] : [ $check ];
						$decl   = 'defined' === $check && null !== $ptr ? $this->declaredWith( $phpcsFile, $ptr ) : null;
						// A parameter default runs only in calls, and the function exists only where its version test holds.
						if ( null !== $decl && $this->guarded( $phpcsFile, $decl, [], $name ) ) {
							continue;
						}
						if ( null !== $ptr && $this->guarded( $phpcsFile, $ptr, $checks, $name ) ) {
							continue;
						}
					}
					$count++;
					$kept[] = [ (int) $line, (int) $column, $message ];
				}
			}
		}
		// A file that runs nothing on the target (CompatScanner.Files.Inert) breaks nothing there.
		if ( $inert && ! $unparseable ) {
			$count = 0;
			$kept  = [];
		}

		$declared = $unparseable ? [] : $this->declared( $phpcsFile );
		echo $this->header( [ 'f' => base64_encode( $report['filename'] ), 'n' => $count, 'u' => $unparseable, 'd' => $declared ] ), "\n";
		foreach ( $kept as list( $line, $column, $message ) ) {
			$text = $message['message'];
			if ( strlen( $text ) > self::MESSAGE_MAX ) {
				$text = substr( $text, 0, self::MESSAGE_MAX ) . '…';
			}
			$row = [ $line, $column, $message['type'], $message['source'], $text ];
			if ( isset( $message['class'] ) ) {
				$row[] = $message['class'];
			}
			echo json_encode( $row, self::FLAGS ), "\n";
		}

		return true;
	}

	/** The header line; without the declared classes when the list is longer than the entrypoint reads. */
	private function header( array $header ): string {
		$line = json_encode( $header, self::FLAGS );
		// Without the list the site's classes keep their new-class findings: stricter, never a lost scan.
		if ( strlen( $line ) > self::LINE_MAX ) {
			$header['d'] = [];
			$line        = json_encode( $header, self::FLAGS );
		}
		return $line;
	}

	public function generate( string $cachedData, int $totalFiles, int $totalErrors, int $totalWarnings, int $totalFixable, bool $showSources = false, int $width = 80, bool $interactive = false, bool $toScreen = true ) {
		echo $cachedData;
	}

	/**
	 * The check that sees the name a finding of this source is about, and the name from the source (lowercase; null for an extension or a constant, whose case counts); [ null, null ] when it isn't one GUARDED names.
	 */
	private function named( string $source ): array {
		foreach ( self::GUARDED as $prefix => $check ) {
			if ( 0 === strpos( $source, $prefix ) ) {
				$name = (string) preg_replace( '/(?:Found|Deprecated|Removed)+\z/', '', substr( $source, strlen( $prefix ) ) );
				return [ $check, false !== strpos( $prefix, '.Extensions.' ) || 'defined' === $check ? null : $name ];
			}
		}
		return [ null, null ];
	}

	/** @return array<string,int> Token pointers by "line:column", where PHPCS anchors a finding. */
	private function positions( File $phpcsFile ): array {
		$at = [];
		foreach ( $phpcsFile->getTokens() as $ptr => $token ) {
			$at[ $token['line'] . ':' . $token['column'] ] = $at[ $token['line'] . ':' . $token['column'] ] ?? $ptr;
		}
		return $at;
	}

	/** Whether the name at $ptr is used only in a block that runs where one of $checks finds it, or not on the target. */
	private function guarded( File $phpcsFile, int $ptr, array $checks, string $name ): bool {
		$target = $this->target;
		$inIf   = static function ( $op ) use ( $phpcsFile, $checks, $name, $target ) {
			return Guard::tests( $phpcsFile, $op, $checks, $name, true, static fn ( $r ) => $r[1] <= $target[0] || $r[0] >= $target[1] );
		};
		$inElse = static function ( $op ) use ( $phpcsFile, $checks, $name, $target ) {
			return Guard::tests( $phpcsFile, $op, $checks, $name, false, static fn ( $r ) => $r[0] <= $target[0] && $r[1] >= $target[1] );
		};
		return Guard::encloses( $phpcsFile, $ptr, $inIf, $inElse );
	}

	/** The named function (no method, closure or arrow function) whose parameter list holds $ptr, or null. */
	private function declaredWith( File $phpcsFile, int $ptr ): ?int {
		$tokens = $phpcsFile->getTokens();
		foreach ( $tokens[ $ptr ]['nested_parenthesis'] ?? [] as $open => $close ) {
			$fn = $tokens[ $open ]['parenthesis_owner'] ?? null;
			if ( null !== $fn && T_FUNCTION === $tokens[ $fn ]['code'] && ! isset( Tokens::OO_SCOPE_TOKENS[ end( $tokens[ $fn ]['conditions'] ) ] ) ) {
				return $fn;
			}
		}
		return null;
	}

	/**
	 * The classes (enums too) and interfaces the file declares where the declaration runs on the target, as "class <lowercase full name>" or "interface <…>": at file scope, or only in if blocks each of whose `&&` operands holds there (a version test, or a negated class_exists() or interface_exists() on that name).
	 *
	 * @return string[]
	 */
	private function declared( File $phpcsFile ): array {
		$tokens = $phpcsFile->getTokens();
		$names  = [];
		foreach ( $tokens as $ptr => $token ) {
			// A trait can't stand in for a new class: `new` or `extends` on it is fatal.
			if ( ! in_array( $token['code'], [ T_CLASS, T_INTERFACE, T_ENUM ], true ) ) {
				continue;
			}
			$name = (string) $phpcsFile->getDeclarationName( $ptr );
			$ns   = Namespaces::determineNamespace( $phpcsFile, $ptr );
			$full = '' === $ns ? $name : "$ns\\$name";
			$runs = '' !== $name;
			foreach ( array_keys( $token['conditions'] ) as $block ) {
				$runs = $runs && ( T_NAMESPACE === $tokens[ $block ]['code'] || $this->holds( $phpcsFile, $block, $full ) );
			}
			if ( $runs ) {
				$names[] = ( T_INTERFACE === $token['code'] ? 'interface ' : 'class ' ) . strtolower( $full );
			}
		}
		return $names;
	}

	/** Whether the if at $ptr holds on the target, by every `&&` operand of its condition. */
	private function holds( File $phpcsFile, int $ptr, string $name ): bool {
		$ops    = T_IF === $phpcsFile->getTokens()[ $ptr ]['code'] ? Guard::operands( $phpcsFile, $ptr, false ) : null;
		$target = $this->target;
		$covers = static fn ( $r ) => $r[0] <= $target[0] && $r[1] >= $target[1];
		foreach ( (array) $ops as $op ) {
			if ( ! Guard::tests( $phpcsFile, $op, [ 'class_exists', 'interface_exists' ], $name, false, $covers ) ) {
				return false;
			}
		}
		return null !== $ops;
	}
}
