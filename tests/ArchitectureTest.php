<?php

/**
 * The dependency rule: Domain and Application know nothing of WordPress or of the outer layers.
 *
 * Every class they name must be PHP's own or belong to an allowed layer, and every function they call must be PHP's own.
 */

const ROOT_NAMESPACE = 'FastSiteSearch';

const ALLOWED_LAYERS = array(
	'Domain'      => array( 'Domain' ),
	'Application' => array( 'Domain', 'Application' ),
);

function is_native( string $name ): bool {
	if ( in_array( strtolower( $name ), get_defined_functions()['internal'], true ) ) {
		return true;
	}

	return ( class_exists( $name, false ) || interface_exists( $name, false ) ) && ( new ReflectionClass( $name ) )->isInternal();
}

/**
 * @return list<string> What a file of this layer uses and must not.
 */
function forbidden_uses( string $code, string $layer ): array {
	$tokens = array_values( array_filter( PhpToken::tokenize( $code ), fn ( PhpToken $token ) => ! $token->isIgnorable() ) );
	$layers = implode( '|', ALLOWED_LAYERS[ $layer ] );
	$names  = array();

	// Imports of global names. Those with a namespace are found below.
	preg_match_all( '/^use\s+(?:function\s+|const\s+)?(\w+)(?:\s+as\s+\w+)?\s*;/m', $code, $imports );

	foreach ( $imports[1] as $name ) {
		$names[] = $name;
	}

	foreach ( $tokens as $i => $token ) {
		$before = $tokens[ $i - 1 ] ?? null;
		$after  = $tokens[ $i + 1 ] ?? null;

		if ( $token->is( array( T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED ) ) && ! $before?->is( T_NAMESPACE ) ) {
			$names[] = ltrim( $token->text, '\\' );
		} elseif ( $token->is( T_GLOBAL ) || $token->text === '$GLOBALS' ) {
			$names[] = $token->text;
		} elseif (
			$token->is( T_STRING ) && $after?->text === '('
			&& ! $before?->is( array( T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_ATTRIBUTE ) )
		) {
			$names[] = $token->text;
		}
	}

	return array_values(
		array_filter(
			array_unique( $names ),
			fn ( string $name ) => ! is_native( $name ) && ! preg_match( '/^' . ROOT_NAMESPACE . '\\\\\w+\\\\(' . $layers . ')\\\\/', $name ),
		)
	);
}

it( 'keeps WordPress and the outer layers out of the inner ones', function () {
	$root  = dirname( __DIR__ );
	$found = array();

	foreach ( array_keys( ALLOWED_LAYERS ) as $layer ) {
		foreach ( glob( "$root/src/*/$layer", GLOB_ONLYDIR ) as $directory ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				foreach ( forbidden_uses( file_get_contents( $file->getPathname() ), $layer ) as $name ) {
					$found[] = substr( $file->getPathname(), strlen( "$root/" ) ) . " uses $name";
				}
			}
		}
	}

	expect( $found )->toBe( array() );
} );

it( 'notices what an inner layer must not use', function ( string $layer, string $code, array $expected ) {
	$code = "<?php\nnamespace " . ROOT_NAMESPACE . "\\Any\\$layer;\n" . str_replace( 'Root\\', ROOT_NAMESPACE . '\\', $code );

	expect( forbidden_uses( $code, $layer ) )->toBe( str_replace( 'Root\\', ROOT_NAMESPACE . '\\', $expected ) );
} )->with( array(
	'a WordPress function'         => array( 'Domain', 'get_post( 1 );', array( 'get_post' ) ),
	'a WordPress class by name'    => array( 'Domain', '$q = new \WP_Query();', array( 'WP_Query' ) ),
	'a WordPress class by import'  => array( 'Domain', "use WP_Query;\n", array( 'WP_Query' ) ),
	'the global $wpdb'             => array( 'Application', 'function f() { global $wpdb; }', array( 'global' ) ),
	'Infrastructure'               => array( 'Application', "use Root\\Any\\Infrastructure\\Table;\n", array( 'Root\\Any\\Infrastructure\\Table' ) ),
	'Application from Domain'      => array( 'Domain', "use Root\\Any\\Application\\Find;\n", array( 'Root\\Any\\Application\\Find' ) ),
	'nothing in clean Application' => array( 'Application', "use Closure;\nuse Root\\Other\\Domain\\Id;\nfinal class A { function f( Id \$id ) { return \\count( array( trim( \$id->text() ) ) ); } }", array() ),
) );

/**
 * What a context may use of another one: the language that all share, and what the other offers in its contracts. Its
 * module is the only file that may reach for another module.
 */
const OPEN_TO_ALL = '~^(Core/|Language/Domain/|\w+/Application/Contracts/)~';

/**
 * @return list<string> What a file uses of other contexts and must not, with / between the parts of a name.
 */
function crossed_borders( string $code, string $context, bool $is_module ): array {
	preg_match_all( '~' . ROOT_NAMESPACE . '/((\w+)/[\w/]+)~', strtr( $code, '\\', '/' ), $names, PREG_SET_ORDER );
	$found = array();

	foreach ( $names as [ , $name, $other ] ) {
		$is_open = preg_match( OPEN_TO_ALL, $name ) || ( $is_module && $name === "$other/{$other}Module" );

		if ( $other !== $context && ! $is_open ) {
			$found[] = $name;
		}
	}

	return array_values( array_unique( $found ) );
}

it( 'keeps contexts apart', function () {
	$root  = dirname( __DIR__ ) . '/src';
	$found = array();

	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		$path    = substr( $file->getPathname(), strlen( "$root/" ) );
		$context = strstr( $path, '/', true );

		// src/Plugin.php puts all contexts together.
		if ( $context ) {
			foreach ( crossed_borders( file_get_contents( $file->getPathname() ), $context, $path === "$context/{$context}Module.php" ) as $name ) {
				$found[] = "$path uses $name";
			}
		}
	}

	expect( $found )->toBe( array() );
} );

it( 'notices what a context must not use of another', function ( string $name, bool $is_module, bool $is_allowed ) {
	$code = strtr( 'use ' . ROOT_NAMESPACE . "/$name;", '/', '\\' );

	expect( crossed_borders( $code, 'Searching', $is_module ) )->toBe( $is_allowed ? array() : array( $name ) );
} )->with( array(
	'its tables'                       => array( 'Indexing/Infrastructure/Tables', false, false ),
	'its tables, in the module'        => array( 'Indexing/Infrastructure/Tables', true, false ),
	'its domain'                       => array( 'Indexing/Domain/Entry', false, false ),
	'its contracts'                    => array( 'Indexing/Application/Contracts/IndexReader', false, true ),
	'its module, outside the module'   => array( 'Indexing/IndexingModule', false, false ),
	'its module, in the module'        => array( 'Indexing/IndexingModule', true, true ),
	'the shared language'              => array( 'Language/Domain/Tokenizer', false, true ),
	'itself'                           => array( 'Searching/Domain/Plan', false, true ),
) );
