<?php

/**
 * Who may know whom. Of its own context a layer knows only those further in, and the domain and the use cases know
 * nothing of WordPress. Of other contexts there are two open doors: the language that all share, and the contracts that
 * another context offers.
 */

use Tests\Fakes\UsedNames;

const ROOT = 'IkesFastSiteSearch\\';

/** What each layer may know of its own context. */
const LAYERS = array(
	'Domain'         => array( 'Domain' ),
	'Application'    => array( 'Domain', 'Application' ),
	'Infrastructure' => array( 'Domain', 'Application', 'Infrastructure' ),
	'WordPress'      => array( 'Domain', 'Application', 'Infrastructure', 'WordPress' ),
);

/** Which upstream contexts each context may depend on (the context map is a DAG). */
const CONTEXTS = array(
	'Shared'         => array(),
	'Language'       => array(),
	'Indexing'       => array( 'Language', 'Shared' ),
	'Searching'      => array( 'Language', 'Shared', 'Indexing' ),
	'Administration' => array( 'Language', 'Shared', 'Indexing', 'Searching' ),
);

/**
 * @param string $path Of the file below src, such as Searching/Domain/Engine.php.
 *
 * @return list<string> What it uses and must not.
 */
function forbidden_uses( string $path, string $code ): array {
	$parts       = explode( '/', $path );
	$context     = count( $parts ) > 1 ? $parts[0] : null;
	$layer       = count( $parts ) > 2 ? $parts[1] : null;
	$is_inner    = $layer === 'Domain' || $layer === 'Application';
	$is_contract = $layer === 'Application' && ( $parts[2] ?? '' ) === 'Contracts';

	return array_values(
		array_filter(
			UsedNames::in( $code ),
			function ( string $name ) use ( $context, $layer, $is_inner, $is_contract ) {
				if ( ! str_starts_with( $name, ROOT ) ) {
					return $is_inner && ! UsedNames::is_native( $name );
				}

				[ $other, $other_layer, $rest ] = array_pad( explode( '\\', substr( $name, strlen( ROOT ) ), 3 ), 3, '' );

				$is_upstream = $context !== null && in_array( $other, CONTEXTS[ $context ] ?? array(), true );

				// src/Plugin.php puts the modules together, and a module puts its context together.
				// Published Contracts must not leak internal Domain or non-Contract Application types.
				$is_allowed = match ( true ) {
					$context === null                                                    => $other_layer === "{$other}Module",
					$other === $context && $is_contract                                  => str_starts_with( "$other_layer\\$rest", 'Application\\Contracts\\' ),
					$other === $context                                                  => $layer === null || in_array( $other_layer, LAYERS[ $layer ] ?? array(), true ),
					! $is_upstream                                                       => false,
					$other === 'Language' && $other_layer === 'Domain'                   => true,
					$other === 'Shared'                                                  => ! $is_inner,
					str_starts_with( "$other_layer\\$rest", 'Application\\Contracts\\' ) => ! $is_inner,
					default                                                              => $layer === null && $other_layer === "{$other}Module",
				};

				return ! $is_allowed;
			}
		)
	);
}

it( 'keeps layers and contexts apart', function () {
	$root  = dirname( __DIR__ ) . '/src/';
	$found = array();
	$files = 0;

	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		if ( $file->getExtension() !== 'php' ) {
			continue;
		}

		$path = substr( $file->getPathname(), strlen( $root ) );
		++$files;

		foreach ( $path === 'autoload.php' ? array() : forbidden_uses( $path, file_get_contents( $file->getPathname() ) ) as $name ) {
			$found[] = "$path uses $name";
		}
	}

	expect( $found )->toBe( array() )->and( $files )->toBeGreaterThan( 50 );
} );

it( 'notices what an inner layer must not use', function ( string $code, string $name ) {
	$code = "<?php\nnamespace IkesFastSiteSearch\\Searching\\Domain;\n$code";

	expect( forbidden_uses( 'Searching/Domain/Any.php', $code ) )->toBe( array( $name ) );
} )->with( array(
	'a function of WordPress'             => array( 'class A { function f() { return get_post( 1 ); } }', 'get_post' ),
	'the same, with a namespace'          => array( '\get_post( 1 );', 'get_post' ),
	'the same, imported'                  => array( 'use function get_post;', 'get_post' ),
	'the same, by another name'           => array( 'use function get_post as post; post( 1 );', 'get_post' ),
	'the same, as a callable'             => array( '$f = get_post( ... );', 'get_post' ),
	'the same, as text'                   => array( 'array_map( \'get_post\', $ids );', 'get_post' ),
	'the same, through leading backslash' => array( '\array_map( \'get_post\', $ids );', 'get_post' ),
	'the same, through an aliased caller' => array( "use function array_map as m;\nm( 'get_post', \$ids );", 'get_post' ),
	'a function via Closure::fromCallable' => array( "use Closure;\nClosure::fromCallable( 'get_post' );", 'get_post' ),
	'a class via Closure::fromCallable'   => array( "use Closure;\nClosure::fromCallable( array( 'WP_Query', 'x' ) );", 'WP_Query' ),
	'a class in an array callable'        => array( 'call_user_func( array( \'WP_Query\', \'x\' ) );', 'WP_Query' ),
	'a WordPress translation function'    => array( '__( \'Oak\', \'ikes-fast-site-search\' );', '__' ),
	'asking whether it exists'            => array( 'if ( function_exists( "get_post" ) ) {}', 'get_post' ),
	'a class'                             => array( '$q = new \WP_Query();', 'WP_Query' ),
	'a class, imported'                   => array( "use WP_Query;\n", 'WP_Query' ),
	'a class, by another name'            => array( "use WP_Query as Query;\n\$q = new Query();", 'WP_Query' ),
	'a class, in a type'                  => array( 'function f( \WP_Query $q ) {}', 'WP_Query' ),
	'a constant'                          => array( '$path = ABSPATH;', 'ABSPATH' ),
	'a constant, imported'                => array( 'use const ABSPATH;', 'ABSPATH' ),
	'a global variable'                   => array( 'function f() { global $wpdb; }', 'global' ),
	'all global variables'                => array( '$db = $GLOBALS["wpdb"];', '$GLOBALS' ),
	'the request'                         => array( '$s = $_GET["s"];', '$_GET' ),
	'another file'                        => array( 'require "x.php";', 'require' ),
	'a use case'                          => array( "use IkesFastSiteSearch\\Searching\\Application\\SearchPosts;\n", 'IkesFastSiteSearch\Searching\Application\SearchPosts' ),
	'a use case, in a group'              => array( "use IkesFastSiteSearch\\Searching\\{Domain\\Engine, Application\\SearchPosts};\n", 'IkesFastSiteSearch\Searching\Application\SearchPosts' ),
	'a use case, by part of its name'     => array( "use IkesFastSiteSearch\\Searching\\Domain;\nnew \\IkesFastSiteSearch\\Searching\\Application\\SearchPosts();", 'IkesFastSiteSearch\Searching\Application\SearchPosts' ),
	'the database'                        => array( "use IkesFastSiteSearch\\Shared\\Infrastructure\\Database;\n", 'IkesFastSiteSearch\Shared\Infrastructure\Database' ),
	'what another context offers'         => array( "use IkesFastSiteSearch\\Indexing\\Application\\Contracts\\IndexReader;\n", 'IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader' ),
) );

it( 'accepts what an inner layer may use', function () {
	$code = <<<'PHP'
		<?php
		namespace IkesFastSiteSearch\Searching\Application;

		use Closure;
		use IkesFastSiteSearch\Language\Domain\{Stemmer, Word as Written};
		use IkesFastSiteSearch\Searching\Domain\Engine;

		final readonly class A {
			private const int MOST = 3;

			/** get_post() and WP_Query are only words here. */
			public function f( Engine $engine, Neighbour $other, Closure $make ): ?Written {
				$x = array_map( 'trim', array( 'get_post' ) );
				usort( $x, fn ( string $a, string $b ): int => strlen( $a ) <=> PHP_INT_MAX );
				$other->get_post( count: self::MOST );
				return $make( ... )( Engine::get_post(), T_STRING, INF, __CLASS__ );
			}
		}
		PHP;

	expect( forbidden_uses( 'Searching/Application/A.php', $code ) )->toBe( array() );
} );

it( 'notices when a context goes past the doors of another', function ( string $path, string $name, bool $is_allowed ) {
	$code = "<?php\nnamespace IkesFastSiteSearch\\Any;\nuse " . ROOT . "$name;";

	expect( forbidden_uses( $path, $code ) )->toBe( $is_allowed ? array() : array( ROOT . $name ) );
} )->with( array(
	'its tables'                         => array( 'Searching/Infrastructure/A.php', 'Indexing\Infrastructure\Tables', false ),
	'its tables, in the module'          => array( 'Searching/SearchingModule.php', 'Indexing\Infrastructure\Tables', false ),
	'its domain'                         => array( 'Searching/Infrastructure/A.php', 'Indexing\Domain\Entry', false ),
	'its contracts'                      => array( 'Searching/Infrastructure/A.php', 'Indexing\Application\Contracts\IndexReader', true ),
	'its other use cases'                => array( 'Searching/WordPress/A.php', 'Indexing\Application\IndexChanges', false ),
	'its module, outside the module'     => array( 'Searching/WordPress/A.php', 'Indexing\IndexingModule', false ),
	'its module, in the module'          => array( 'Searching/SearchingModule.php', 'Indexing\IndexingModule', true ),
	'the shared language'                => array( 'Searching/Domain/A.php', 'Language\Domain\Tokenizer', true ),
	'more than the shared language'      => array( 'Searching/Infrastructure/A.php', 'Language\Infrastructure\WordPressAccentFolder', false ),
	'the database'                       => array( 'Searching/Infrastructure/A.php', 'Shared\Infrastructure\Database', true ),
	'WordPress, from the database'       => array( 'Searching/Infrastructure/A.php', 'Searching\WordPress\SiteSearch', false ),
	'a context, from what all share'     => array( 'Shared/Infrastructure/A.php', 'Indexing\Domain\Entry', false ),
	'a contract, from what all share'    => array( 'Shared/Infrastructure/A.php', 'Indexing\Application\Contracts\IndexReader', false ),
	'downstream contract, from upstream' => array( 'Indexing/Infrastructure/A.php', 'Searching\Application\Contracts\SearchTuning', false ),
	'downstream module, from upstream'   => array( 'Indexing/IndexingModule.php', 'Searching\SearchingModule', false ),
	'a module, from the plugin'          => array( 'Plugin.php', 'Indexing\IndexingModule', true ),
	'more than a module, from the plugin' => array( 'Plugin.php', 'Indexing\Infrastructure\Tables', false ),
	'internal domain, from a contract'   => array( 'Indexing/Application/Contracts/Bad.php', 'Indexing\Domain\Entry', false ),
	'sibling contract, from a contract'  => array( 'Indexing/Application/Contracts/Good.php', 'Indexing\Application\Contracts\Field', true ),
) );

it( 'keeps module public return types on contracts, shared language, or builtins', function () {
	$modules = array(
		IkesFastSiteSearch\Language\LanguageModule::class,
		IkesFastSiteSearch\Indexing\IndexingModule::class,
		IkesFastSiteSearch\Searching\SearchingModule::class,
		IkesFastSiteSearch\Administration\AdministrationModule::class,
	);
	$leaks   = array();

	foreach ( $modules as $class ) {
		foreach ( ( new ReflectionClass( $class ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			if ( $method->isConstructor() ) {
				continue;
			}

			$return = $method->getReturnType();
			$types  = $return instanceof ReflectionUnionType || $return instanceof ReflectionIntersectionType
				? $return->getTypes()
				: ( $return instanceof ReflectionNamedType ? array( $return ) : array() );

			foreach ( $types as $type ) {
				if ( ! $type instanceof ReflectionNamedType || $type->isBuiltin() ) {
					continue;
				}

				$name    = $type->getName();
				$allowed = str_starts_with( $name, ROOT . 'Language\\Domain\\' )
					|| ( str_starts_with( $name, ROOT ) && str_contains( $name, '\\Application\\Contracts\\' ) );

				if ( ! $allowed ) {
					$leaks[] = "$class::{$method->getName()}() returns $name";
				}
			}
		}
	}

	expect( $leaks )->toBe( array() );
} );

it( 'starts no script from tests or benchmark in a browser', function () {
	$scripts = array_filter(
		array( ...glob( dirname( __DIR__ ) . '/benchmark/*.php' ), ...glob( __DIR__ . '/plugins/*.php' ), ...glob( __DIR__ . '/WordPress/*.php' ) ),
		// The others only have functions or tests, or are a page for one of these scripts.
		fn ( string $file ) => ! preg_match( '~(?:Test|/helpers|/template)\.php$~', $file )
	);

	expect( $scripts )->not->toBeEmpty();

	foreach ( $scripts as $script ) {
		expect( file_get_contents( $script ) )->toContain( "\nPHP_SAPI === 'cli' || exit;\n" );
	}
} );

it( 'releases with nothing that could be other code tomorrow', function () {
	foreach ( glob( dirname( __DIR__ ) . '/.github/workflows/*.yml' ) as $file ) {
		$yaml = file_get_contents( $file );
		preg_match_all( '~^\s*(?:- )?uses: (.*)$~m', $yaml, $actions );
		expect( $actions[1] )->not->toBeEmpty()->each->toMatch( '~^[\w./-]+@[0-9a-f]{40} # [\d.]+$~' );

		$checkouts = substr_count( $yaml, 'uses: actions/checkout@' );
		expect( substr_count( $yaml, 'persist-credentials: false' ) )->toBe( $checkouts );
	}

	$workflow = file_get_contents( dirname( __DIR__ ) . '/.github/workflows/release.yml' );
	expect( $workflow )->toContain( "tags: ['[0-9]*.[0-9]*.[0-9]*']" );

	// The job that has the password runs nobody's packages.
	[ , $release ] = explode( "\n  release:\n", $workflow );
	expect( $release )->toContain( 'secrets.SVN_PASSWORD' )->not->toContain( 'composer' )->not->toContain( 'setup-' );

	$build = file_get_contents( dirname( __DIR__ ) . '/bin/build' );
	expect( $build )->not->toContain( 'npm ' )->not->toContain( 'composer ' );
} );
