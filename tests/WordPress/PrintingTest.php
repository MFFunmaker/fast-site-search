<?php

/**
 * Blocks and shortcodes are other people's code. Whatever they do while a post is printed for the index, the index gets
 * ready, and the process that does the work is as it was before.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\OptionIndexStates;
use IkesFastSiteSearch\Indexing\Infrastructure\WpdbStorage;
use IkesFastSiteSearch\Indexing\WordPress\SharedTextWatcher;
use IkesFastSiteSearch\Indexing\WordPress\Worker;
use IkesFastSiteSearch\Language\Domain\EnglishStemmer;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach(
	function () {
		$GLOBALS['done'] = array();
		add_shortcode( 'opening_hours', fn () => 'Monday until noon' );
		empty_site();
	}
);

afterEach( fn () => array_map( remove_shortcode( ... ), array( 'opening_hours', 'bad' ) ) );

/**
 * What a shortcode could change for whatever this process does next.
 *
 * @return array<string, mixed>
 */
function state_of_process(): array {
	$handler = set_error_handler( null );
	restore_error_handler();

	return array_map( fn ( string $name ) => $GLOBALS[ $name ] ?? null, array_combine( $names = array( 'post', 'wp_query', 'wp_the_query', 'wp_embed', 'authordata', 'pages', 'shortcode_tags', 'wp_current_filter' ), $names ) ) + array(
		'user'     => get_current_user_id(),
		'site'     => get_current_blog_id(),
		'language' => determine_locale(),
		'timezone' => date_default_timezone_get(),
		'encoding' => mb_internal_encoding(),
		'region'   => setlocale( LC_ALL, '0' ),
		'handler'  => $handler,
		'buffers'  => ob_get_level(),
		'errors'   => ini_get( 'display_errors' ),
		'seconds'  => ini_get( 'max_execution_time' ),
		'blocks'   => array_map( fn ( WP_Block_Type $type ) => $type->render_callback, WP_Block_Type_Registry::get_instance()->get_all_registered() ),
		'filters'  => array_map( fn ( string $hook ) => ( $GLOBALS['wp_filter'][ $hook ] ?? null )?->callbacks, array( 'the_content', 'the_post', 'render_block', 'pre_do_shortcode_tag', 'pre_http_request', 'pre_wp_mail', 'wp_redirect', 'wp_die_handler' ) ),
	);
}

/**
 * The work in the background, when something in it goes wrong.
 *
 * @return list<string> What the plugin tells developers.
 */
function troubled_work(): array {
	$told = array();

	set_error_handler(
		function ( int $level, string $message ) use ( &$told ) {
			if ( $level === E_USER_NOTICE ) {
				$told[] = $message;
			}

			return true;
		}
	);

	try {
		background_work();
	} finally {
		restore_error_handler();
	}

	return $told;
}

it( 'goes on after a shortcode that misbehaves, and is as before', function ( Closure $bad, bool $prints = false ) {
	add_shortcode( 'bad', $bad );
	hourly_check();
	$mails = $requests = 0;
	$count = function () use ( &$mails, &$requests ): void { doing_action( 'http_api_debug' ) ? $requests++ : $mails++; };
	add_action( 'phpmailer_init', $count );
	add_action( 'http_api_debug', $count );

	// Other plugins do the same in their own way, such as sending the mail through another server.
	$by_plugin = function ( mixed $given ): mixed { $GLOBALS['done'][] = current_filter(); return $given; };
	$ways      = array( 'pre_wp_mail', 'pre_http_request', 'wp_redirect', 'wp_die_handler' );
	array_map( fn ( string $hook ) => add_filter( $hook, $by_plugin, PHP_INT_MIN ), $ways );

	$id    = a_post( 'Bench', '<p>Oak</p>[bad]' );
	$other = a_post( 'Stool', 'Москва: [opening_hours]' );
	$state = state_of_process();
	troubled_work();

	expect( state_of_process() )->toEqual( $state )
		->and( found( 'oak' ) )->toBe( array( $id ) )
		->and( found( 'noon' ) )->toBe( array( $other ) )
		->and( found( 'москва' ) )->toBe( array( $other ) )
		->and( found( 'walnut' ) )->toBe( $prints ? array( $id ) : array() )
		->and( index() )->toMatchArray( array( 'waiting' => 0, 'failures' => array(), 'unprinted' => array() ) )
		->and( array( $mails, $requests, $GLOBALS['done'] ) )->toBe( array( 0, 0, array() ) );

	remove_action( 'phpmailer_init', $count );
	remove_action( 'http_api_debug', $count );
	array_map( fn ( string $hook ) => remove_filter( $hook, $by_plugin, PHP_INT_MIN ), $ways );
} )->with( array(
	'it throws'                              => array( fn () => throw new RuntimeException( 'No such table' ) ),
	'it has a mistake'                       => array( fn () => no_such_function() ),
	'it gives something that is not text'    => array( fn () => array( 'Walnut' ) ),
	'it warns'                               => array( function () { trigger_error( 'Zebrawood is deprecated', E_USER_DEPRECATED ); return 'Walnut'; }, true ),
	'it changes the post and the query'      => array( function () { global $post, $wp_query, $wp_the_query, $pages; $post = $pages = null; query_posts( 'p=1' ); $wp_the_query = null; return 'Walnut'; }, true ),
	'it logs somebody in'                    => array( function () { wp_set_current_user( 1 ); return 'Walnut'; }, true ),
	'it changes the language'                => array( function () { switch_to_locale( 'de_DE' ); return 'Walnut'; }, true ),
	'it changes the time zone'               => array( function () { date_default_timezone_set( 'Asia/Tokyo' ); return 'Walnut'; }, true ),
	'it changes how PHP reads letters'       => array( function () { mb_internal_encoding( 'ISO-8859-1' ); return 'Walnut'; }, true ),
	'it changes the region'                  => array( function () { setlocale( LC_ALL, setlocale( LC_ALL, '0' ) === 'C.UTF-8' ? 'C' : 'C.UTF-8' ); return 'Walnut'; }, true ),
	'it makes errors of all warnings, and fails' => array( function () { set_error_handler( fn () => throw new ErrorException( 'Zebrawood' ) ); return no_such_function(); } ),
	'it leaves a buffer open'                => array( function () { ob_start(); echo 'Walnut'; }, true ),
	'it closes all buffers'                  => array( function () { while ( ob_get_level() > 0 && ob_end_clean() ); return 'Walnut'; }, true ),
	'it removes the shortcodes'              => array( function () { remove_all_shortcodes(); return 'Walnut'; }, true ),
	'it sends a mail'                        => array( function () { wp_mail( 'a@example.test', 'Oak', 'Somebody looks at it.' ); $GLOBALS['done'][] = 'mail'; return 'Walnut'; } ),
	'it asks another server'                 => array( function () { $answer = wp_remote_get( 'http://127.0.0.1:9/' ); $GLOBALS['done'][] = 'a failed answer is kept'; return 'Walnut'; } ),
	'it asks another server in a careful way' => array( function () { try { wp_remote_get( 'http://127.0.0.1:9/' ); $GLOBALS['done'][] = 'a failed answer is kept'; } catch ( Exception ) { $GLOBALS['done'][] = 'an error is kept'; } return 'Walnut'; } ),
	'it goes to another page'                => array( function () { wp_redirect( '/login/' ); exit; } ),
	'it gives up'                            => array( fn () => wp_die( 'Zebrawood' ) ),
) );

it( 'tells developers which shortcode has failed in which post', function () {
	add_shortcode( 'bad', fn () => throw new RuntimeException( 'No such table' ) );
	hourly_check();
	$id = a_post( 'Bench', '[bad]' );

	expect( troubled_work() )->toBe( array( "IkesFastSiteSearch\Indexing\Infrastructure\PostPrinter(): [bad] in post $id: No such table" ) );
} );

it( 'lets a shortcode put nothing away for later, because visitors would get it', function ( Closure $get, Closure $put, bool $has_lasting_cache = false ) {
	$stool = a_post( 'Stool' );
	$seen  = '';
	// Such as a list of posts that is made once a day. In the index the other posts have no title there.
	add_shortcode( 'bad', function () use ( $get, $put, $stool, &$seen ) { $seen = $get(); $put( 'Our ' . get_the_title( $stool ) ); return 'Walnut'; } );
	hourly_check();
	$id    = a_post( 'Bench', '[bad]' );
	$cache = $GLOBALS['wp_object_cache'];

	if ( $has_lasting_cache ) {
		// As with Redis, the next process finds what is in it.
		$GLOBALS['wp_object_cache'] = new class() extends WP_Object_Cache {
			public function flush() {
				return true;
			}
		};
	}

	$was_lasting = wp_using_ext_object_cache( $has_lasting_cache );
	$is_in_use   = $GLOBALS['wp_object_cache'];

	try {
		do_shortcode( '[bad]' );
		expect( $get() )->toBe( 'Our Stool' );
		background_work();
		wp_cache_flush();

		expect( $seen )->toBe( 'Our Stool' )
			->and( $get() )->toBe( 'Our Stool' )
			->and( $GLOBALS['wp_object_cache'] === $is_in_use )->toBeTrue()
			->and( found( 'walnut' ) )->toBe( array( $id ) );
	} finally {
		$GLOBALS['wp_object_cache'] = $cache;
		wp_using_ext_object_cache( (bool) $was_lasting );
		wp_cache_flush();
		delete_transient( 'bad' );
		delete_option( 'bad' );
		delete_user_meta( 1, 'bad' );
	}
} )->with( array(
	'a transient'                                => array( fn () => get_transient( 'bad' ), fn ( string $text ) => set_transient( 'bad', $text, 60 ) ),
	'a transient in a cache such as Redis'       => array( fn () => get_transient( 'bad' ), fn ( string $text ) => set_transient( 'bad', $text, 60 ), true ),
	'something of its own in such a cache'       => array( fn () => wp_cache_get( 'bad', 'team' ), fn ( string $text ) => wp_cache_set( 'bad', $text, 'team', 60 ), true ),
	'an option'                                  => array( fn () => get_option( 'bad' ), fn ( string $text ) => update_option( 'bad', $text ) ),
	'a custom field'                             => array( fn () => get_user_meta( 1, 'bad', true ), fn ( string $text ) => update_user_meta( 1, 'bad', $text ) ),
) );

it( 'refuses a shortcode only what changes the database', function ( string $statement, bool $is_refused ) {
	global $wpdb;
	$statement = str_replace( '<table>', $wpdb->links, $statement );
	add_shortcode( 'bad', fn () => $wpdb->query( $statement ) === false ? 'Walnut' : 'Cherry' );
	$id = a_post( 'Bench', '[bad]' );
	background_work();

	expect( found( $is_refused ? 'walnut' : 'cherry' ) )->toBe( array( $id ) )->and( $wpdb->last_error )->toBe( '' );
} )->with( array(
	// None of them would do any harm.
	'insert'   => array( 'insert into <table> select * from <table> where 1 = 0', true ),
	'replace'  => array( 'REPLACE INTO <table> SELECT * FROM <table> WHERE 1 = 0', true ),
	'update'   => array( "\n\t\tUPDATE <table> SET link_name = '' WHERE 1 = 0", true ),
	'delete'   => array( 'DELETE FROM <table> WHERE 1 = 0', true ),
	'create'   => array( 'CREATE TABLE IF NOT EXISTS <table> (id int)', true ),
	'alter'    => array( "ALTER TABLE <table> COMMENT ''", true ),
	'drop'     => array( 'DROP TABLE IF EXISTS <table>_2', true ),
	'truncate'         => array( 'TRUNCATE TABLE <table>', true ),
	'select'           => array( "SELECT 'delete from', COUNT(*) FROM <table>", false ),
	'show'             => array( 'SHOW COLUMNS FROM <table>', false ),
	'set'              => array( 'SET SESSION group_concat_max_len = 100000', true ),
	'leading comment'  => array( '/* note */ UPDATE <table> SET link_name = "" WHERE 1 = 0', true ),
	'exec comment'     => array( '/*!50000 DELETE FROM <table> WHERE 1 = 0 */', true ),
	'for update'       => array( 'SELECT COUNT(*) FROM <table> FOR UPDATE', true ),
	'release lock'     => array( "SELECT RELEASE_LOCK('ikes_fast_site_search_lock')", true ),
	'stacked query'    => array( 'SELECT 1; DELETE FROM <table> WHERE 1 = 0', true ),
) );

it( 'reads a post as it is stored when something outside of its blocks and shortcodes fails', function () {
	$fail = fn ( string $content, array $block ) => str_contains( $content, 'Elm' ) ? throw new RuntimeException( 'A faulty filter' ) : $content;

	with_filter(
		'render_block',
		$fail,
		function () {
			hourly_check();
			$id    = a_post( 'Bench', '<!-- wp:paragraph --><p>Oak Elm</p><!-- /wp:paragraph -->[opening_hours]' );
			$other = a_post( 'Stool', '<!-- wp:paragraph --><p>Oak</p><!-- /wp:paragraph -->[opening_hours]' );

			expect( troubled_work() )->toHaveCount( 1 )
				->and( found( 'oak' ) )->toEqualCanonicalizing( array( $id, $other ) )
				->and( found( 'noon' ) )->toBe( array( $other ) )
				->and( index()->waiting )->toBe( 0 );
		}
	);
} );

it( 'reads a pattern in all other posts after something in it has failed in one', function ( string $pattern ) {
	$woods = '<!-- wp:paragraph --><p>Walnut</p><!-- /wp:paragraph -->';
	register_block_pattern( 'acme/woods', array( 'title' => 'Woods', 'content' => $woods ) );
	$pattern = str_replace( '<id>', (string) a_post( 'Woods', $woods, array( 'post_type' => 'wp_block' ) ), $pattern );
	$fail    = fn ( string $content, array $block ) => get_post()->post_title === 'Bench' && $block['blockName'] === 'core/paragraph' ? throw new RuntimeException( 'A faulty filter' ) : $content;

	with_filter(
		'render_block',
		$fail,
		function () use ( $pattern ) {
			hourly_check();
			$bench  = a_post( 'Bench', "Oak $pattern" );
			$others = array( a_post( 'Stool', $pattern ), a_post( 'Chair', $pattern ) );

			expect( troubled_work() )->toHaveCount( 1 )
				->and( found( 'oak' ) )->toBe( array( $bench ) )
				->and( found( 'walnut' ) )->toEqualCanonicalizing( $others );
		}
	);

	unregister_block_pattern( 'acme/woods' );
} )->with( array(
	'a synced pattern'     => array( '<!-- wp:block {"ref":<id>} /-->' ),
	'a pattern of a theme' => array( '<!-- wp:pattern {"slug":"acme/woods"} /-->' ),
) );

it( 'prints only for nobody in particular', function ( Closure $enter, Closure $leave ) {
	$id = a_post( 'Bench', 'Oak [opening_hours]' );
	wp_clear_scheduled_hook( 'ikes_fast_site_search_work' );
	$enter();

	try {
		// The settings page goes on with the work, and whoever sees it is logged in.
		new_request();
		do_action( 'ikes_fast_site_search_work' );
	} finally {
		$leave();
	}

	expect( found( 'noon' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) )->and( index()->waiting )->toBe( 1 );

	background_work();
	expect( found( 'noon' ) )->toBe( array( $id ) );
} )->with( array(
	'somebody is logged in'  => array( fn () => wp_set_current_user( 1 ), fn () => wp_set_current_user( 0 ) ),
	'a visitor may have unlocked something' => array( function () { $_SERVER['HTTP_COOKIE'] = 'code=1234'; }, function () { unset( $_SERVER['HTTP_COOKIE'] ); } ),
	'it is a screen of the admin' => array( fn () => set_current_screen( 'dashboard' ), function () { unset( $GLOBALS['current_screen'] ); } ),
) );

it( 'prints a post as if a visitor opened its page, whoever starts the work and from wherever', function ( string $structure, string $address, string $query ) {
	$here    = $_SERVER;
	$office  = array( 'REMOTE_ADDR' => '10.0.0.7', 'HTTP_X_FORWARDED_FOR' => '10.0.0.7', 'HTTP_REFERER' => 'http://example.test/walnut/', 'HTTP_USER_AGENT' => 'Walnut', 'PHP_AUTH_USER' => 'walnut', 'GEOIP_CITY' => 'Walnut Grove' );
	$request = array(
		'_GET'     => array( 'a' => 'Walnut' ),
		'_POST'    => array( 'b' => 'Walnut' ),
		'_COOKIE'  => array( 'c' => 'Walnut' ),
		'_REQUEST' => array( 'd' => 'Walnut' ),
		'_SESSION' => array( 'e' => 'Walnut' ),
		'_SERVER'  => array( 'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/walnut/?walnut', 'QUERY_STRING' => 'walnut', 'HTTP_HOST' => 'walnut.test', 'SERVER_NAME' => 'walnut.test', 'HTTP_X_FORWARDED_HOST' => 'walnut.test', 'HTTP_X_FORWARDED_PROTO' => 'https' ) + $office + $here,
	);
	$seen    = array();
	add_shortcode( 'bad', function () use ( &$seen ) { $seen = $_GET + $_POST + $_COOKIE + $_REQUEST + $_SESSION + $_SERVER; return 'Cherry'; } );
	$id = a_post( 'Bench', '[bad]' );

	try {
		foreach ( $request as $name => $values ) {
			$GLOBALS[ $name ] = $values;
		}

		with_filter( 'pre_option_permalink_structure', fn () => $structure, background_work( ... ) );
		expect( array_intersect_key( $GLOBALS, $request ) )->toEqual( $request );
	} finally {
		$_GET    = $_POST = $_COOKIE = $_REQUEST = $_SESSION = array();
		$_SERVER = $here;
	}

	// Whether addresses end with a slash was decided when WordPress loaded.
	$seen['REQUEST_URI'] = rtrim( $seen['REQUEST_URI'], '/' );

	expect( found( 'cherry' ) )->toBe( array( $id ) )
		->and( preg_grep( '~walnut|10\.0~i', array_filter( $seen, is_string( ... ) ) ) )->toBe( array() )
		->and( $seen )->toMatchArray( str_replace( '<id>', (string) $id, array( 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $address, 'QUERY_STRING' => $query, 'HTTP_HOST' => 'example.test', 'HTTP_X_FORWARDED_PROTO' => 'https' ) ) )
		// Much code reads these without asking whether they are there.
		->and( $seen )->toHaveKeys( array( 'REMOTE_ADDR', 'HTTP_USER_AGENT' ) );
} )->with( array(
	'plain addresses'  => array( '', '/?p=<id>', 'p=<id>' ),
	'pretty addresses' => array( '/notes/%post_id%/', '/notes/<id>', '' ),
) );

it( 'does what waits for WP-Cron when the settings page asks for it, also where WordPress can not start WP-Cron', function ( bool $is_cron ) {
	$pattern = a_post( 'Woods', '<p>Walnut</p>', array( 'post_type' => 'wp_block' ) );
	$id      = a_post( 'Bench', "Oak <!-- wp:block {\"ref\":$pattern} /-->" );
	expect( index()->waiting )->toBe( 1 )->and( SharedTextWatcher::waiting() )->toBe( 1 );
	$raised = did_filter( 'cron_memory_limit' );
	// Without a limit, WordPress has nothing to raise.
	$limit = ini_set( 'memory_limit', '1G' );

	// It has taken its lock, and nothing came of it. Clean cookie-less cron trigger with signed token runs and prints.
	set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ) );
	$here                               = $_SERVER;
	$_SERVER                            = array( 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '10.0.0.7' ) + $here;
	$_GET['ikes_fast_site_search_work'] = Worker::cron_token();
	unset( $GLOBALS['current_user'] );

	try {
		with_filter(
			'wp_doing_cron',
			fn () => $is_cron,
			function () {
				new_request();
				do_action( 'wp_loaded' );
			}
		);

		expect( get_current_user_id() )->toBe( 0 )->and( $_SERVER['REMOTE_ADDR'] === '10.0.0.7' )->toBe( ! $is_cron );
	} finally {
		$_GET    = $_COOKIE = array();
		$_SERVER = $here;
		delete_transient( 'doing_cron' );
		wp_set_current_user( 0 );
		ini_set( 'memory_limit', $limit );
	}

	expect( found( 'walnut' ) )->toBe( $is_cron ? array( $id ) : array() )
		->and( index()->waiting + SharedTextWatcher::waiting() )->toBe( $is_cron ? 0 : 2 )
		->and( did_filter( 'cron_memory_limit' ) > $raised )->toBe( $is_cron );
} )->with( array(
	'by its address'     => true,
	'not on other pages' => false,
) );

it( 'does one thing for the settings page also where WordPress takes long to start, and leaves the rest as it is', function () {
	$patterns = array_map( fn () => a_post( 'Woods', '<p>Pine</p>', array( 'post_type' => 'wp_block' ) ), range( 1, 2 ) );
	$ids      = array_map( fn ( int $pattern ) => a_post( 'Bench', "<!-- wp:block {\"ref\":$pattern} /-->" ), $patterns );
	run_events();

	foreach ( array_combine( $patterns, array( 'Walnut', 'Cherry' ) ) as $pattern => $wood ) {
		wp_update_post( array( 'ID' => $pattern, 'post_content' => "<p>$wood</p>" ) );
	}

	end_request();

	$waiting = fn () => array_merge( ...array_values( array_map( fn ( array $hooks ) => array_column( $hooks[ Worker::FIND ] ?? array(), 'args' ), _get_cron_array() ) ) );
	$found   = fn () => array_merge( found( 'walnut' ), found( 'cherry' ) );
	$here    = $_SERVER;
	$limit   = ini_set( 'max_execution_time', '30' );
	expect( $waiting() )->toHaveCount( 2 )->and( $found() )->toBe( array() );
	[ , $second ] = $waiting();

	$_SERVER['REQUEST_TIME_FLOAT']      = microtime( true ) - 20;
	$_GET['ikes_fast_site_search_work'] = Worker::cron_token();

	try {
		with_filter(
			'wp_doing_cron',
			'__return_true',
			function () use ( $second, $waiting ) {
				new_request();
				do_action( 'wp_loaded' );

				expect( $waiting() )->toBe( array( $second ) )
					// WordPress goes on with these.
					->and( array_merge( ...array_values( array_map( array_keys( ... ), wp_get_ready_cron_jobs() ) ) ) )->not->toContain( Worker::FIND, Worker::WORK, Worker::COMPARE );
			}
		);
	} finally {
		$_GET    = array();
		$_SERVER = $here;
		ini_set( 'max_execution_time', $limit );
	}

	run_events();
	expect( $found() )->toEqualCanonicalizing( $ids );
} );

it( 'refuses unsigned cron nudges and refuses printing when cookies arrived at boot', function () {
	$pattern = a_post( 'Woods', '<p>Walnut</p>', array( 'post_type' => 'wp_block' ) );
	$id      = a_post( 'Bench', "Oak <!-- wp:block {\"ref\":$pattern} /-->" );
	$here    = $_SERVER;

	// Unsigned request is ignored completely.
	$_GET['ikes_fast_site_search_work'] = 'invalid-token';

	try {
		with_filter(
			'wp_doing_cron',
			'__return_true',
			function () {
				new_request();
				do_action( 'wp_loaded' );
			}
		);
	} finally {
		$_GET = array();
	}

	expect( found( 'walnut' ) )->toBe( array() )->and( SharedTextWatcher::waiting() )->toBe( 1 );

	// Signed request that arrived with admin cookies scrubs the sender and refuses to print blocks/shortcodes.
	$_SERVER                            = array( 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '10.0.0.7', 'HTTP_COOKIE' => 'wordpress_logged_in=1' ) + $here;
	$_GET['ikes_fast_site_search_work'] = Worker::cron_token();
	$_COOKIE[ LOGGED_IN_COOKIE ]        = wp_generate_auth_cookie( 1, time() + 60, 'logged_in' );
	unset( $GLOBALS['current_user'] );

	try {
		with_filter(
			'wp_doing_cron',
			'__return_true',
			function () {
				new_request();
				do_action( 'wp_loaded' );
			}
		);

		expect( get_current_user_id() )->toBe( 0 )->and( $_SERVER['REMOTE_ADDR'] )->toBe( '192.0.2.1' );
	} finally {
		$_GET    = $_COOKIE = array();
		$_SERVER = $here;
		wp_set_current_user( 0 );
	}

	expect( found( 'walnut' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );
} );

// WordPress has less for its plugins while it loads them than it has in the tests above, where it is there already.
it( 'does what waits when the address on the settings page is opened, and nothing without its token', function ( Closure $token, bool $is_done ) {
	$pattern = a_post( 'Woods', '<p>Walnut</p>', array( 'post_type' => 'wp_block' ) );
	$id      = a_post( 'Bench', "Oak <!-- wp:block {\"ref\":$pattern} /-->" );
	$code    = '$_SERVER = array( "HTTP_HOST" => "example.test", "REQUEST_METHOD" => "GET", "REQUEST_URI" => "/wp-cron.php" ) + $_SERVER;'
		. '$_GET = array( "ikes_fast_site_search_work" => ' . var_export( $token(), true ) . ' ); require getenv( "WP_TESTS_PATH" ) . "/wp-cron.php";';

	// A site without secrets in its wp-config.php gets them when one is needed, and this process may remember others.
	array_map( update_site_option( ... ), array( 'nonce_key', 'nonce_salt' ), str_split( wp_salt( 'nonce' ), 64 ) );

	// WordPress itself leaves its events alone then. Some of them would ask its server for updates.
	set_transient( 'doing_cron', sprintf( '%.22F', microtime( true ) ) );
	exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -d error_reporting=-1 -r ' . escapeshellarg( $code ) . ' 2>&1', $output, $exit );
	wp_cache_flush();
	delete_transient( 'doing_cron' );
	new_request();

	expect( implode( "\n", $output ) )->not->toContain( 'Fatal error' )->not->toContain( 'ikes-fast-site-search' )
		->and( $exit )->toBe( 0 )
		->and( found( 'walnut' ) )->toBe( $is_done ? array( $id ) : array() )
		->and( SharedTextWatcher::waiting() )->toBe( $is_done ? 0 : 1 );
} )->with( array(
	'with its token' => array( fn () => Worker::cron_token(), true ),
	'with another'   => array( fn () => 'invalid-token', false ),
	'with a list'    => array( fn () => array( Worker::cron_token() ), false ),
) );

it( 'makes no new index because a request of the admin has other shortcodes', function () {
	a_post( 'Bench', 'Oak' );
	$index = get_option( 'ikes_fast_site_search_index' );
	wp_set_current_user( 1 );
	remove_shortcode( 'opening_hours' );
	do_action( 'ikes_fast_site_search_work' );

	expect( get_option( 'ikes_fast_site_search_index' ) )->toBe( $index );
} );

it( 'makes no new index because a plugin has other shortcodes at some addresses', function ( array $asked, bool $is_new ) {
	a_post( 'Bench', 'Oak' );
	$index = get_option( 'ikes_fast_site_search_index' );
	$_GET  = $asked;

	try {
		new_request();
	} finally {
		$_GET = array();
	}

	add_shortcode( 'ring_sizes', fn () => 'From 50 to 60' );

	try {
		do_action( 'ikes_fast_site_search_work' );
	} finally {
		remove_shortcode( 'ring_sizes' );
	}

	expect( get_option( 'ikes_fast_site_search_index' ) !== $index )->toBe( $is_new )->and( found( 'oak' ) )->toHaveCount( 1 );
} )->with( array(
	'the usual address' => array( array(), true ),
	'from WordPress'    => array( array( 'doing_wp_cron' => '1767139200.123' ), true ),
	'from the host'     => array( array( 'doing_wp_cron' => '', 'server_triggered_cronjob' => '' ), true ),
	'from anybody'      => array( array( 'doing_wp_cron' => '', 'legacy-widget-preview' => '1' ), false ),
) );

it( 'knows the filters of WordPress also where a site has only links to it', function () {
	$names  = 'require getenv( "WP_TESTS_PATH" ) . "/wp-load.php"; echo "\n", json_encode( ( new IkesFastSiteSearch\Indexing\Infrastructure\PrintedNames() )->influences( array() ) );';
	$linked = sys_get_temp_dir() . '/ikes-linked-' . getmypid();
	$here   = (string) getenv( 'WP_TESTS_PATH' );
	$ask    = function ( string $site ) use ( $names ): string {
		$code = '$_SERVER["HTTP_HOST"] = "example.test"; define( "DISABLE_WP_CRON", true ); ' . $names;
		exec( 'WP_TESTS_PATH=' . escapeshellarg( $site ) . ' ' . escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>/dev/null', $output );
		return (string) end( $output );
	};

	mkdir( $linked );
	// WordPress looks for everything else next to this file.
	copy( "$here/wp-load.php", "$linked/wp-load.php" );
	$links = array( 'wp-admin', 'wp-config.php', 'wp-content', 'wp-includes', 'wp-settings.php' );

	try {
		foreach ( $links as $link ) {
			symlink( "$here/$link", "$linked/$link" );
		}

		expect( $ask( $linked ) )->toStartWith( '["content:cron:' )->toBe( $ask( $here ) )->not->toContain( ':hides' );
	} finally {
		array_map( fn ( string $link ) => unlink( "$linked/$link" ), array( ...$links, 'wp-load.php' ) );
		rmdir( $linked );
	}
} );

it( 'does not write to the database for each post that it prints', function () {
	global $wpdb;

	hourly_check();
	$ids   = array_map( fn ( int $i ) => a_post( 'Bench', '[opening_hours]' ), range( 1, 30 ) );
	$notes = array();
	$note  = function ( string $sql ) use ( &$notes ): string {
		if ( preg_match( '~^(?:UPDATE|INSERT|DELETE).*ikes_fast_site_search_printing~s', $sql ) ) {
			$notes[] = $sql;
		}

		return $sql;
	};

	$work = function () use ( $ids ): void {
		background_work();
		do_action( 'ikes_fast_site_search_reindex', $ids );
		end_request();
		background_work();
	};

	with_filter( 'query', $note, $work );

	expect( found( 'noon' ) )->toEqualCanonicalizing( $ids )
		->and( count( $notes ) )->toBeLessThan( 10 )
		->and( $wpdb->get_var( "SELECT option_value FROM $wpdb->options WHERE option_name = 'ikes_fast_site_search_printing'" ) )->toBeNull();
} );

it( 'reads only the first million bytes of what a post prints, and all that is stored in it', function ( string $row, bool $is_read ) {
	add_shortcode( 'bad', fn () => 'Walnut' . str_repeat( $row, 150_000 ) . ' Elm' );
	$id = a_post( 'Bench', 'Oak [bad] Ash' );
	background_work();

	expect( array_map( found( ... ), array( 'oak', 'walnut', 'ash' ) ) )->toBe( array_fill( 0, 3, array( $id ) ) )
		->and( found( 'elm' ) )->toBe( $is_read ? array( $id ) : array() );
} )->with( array(
	'much text'   => array( ' Cherry', false ),
	'much markup' => array( '<br class="wide"> Ivy', true ),
) );

it( 'reads only the first million bytes of a long post, and only in the background', function () {
	$id = a_post( 'Bench', 'Oak' . str_repeat( ' Cherry', 150_000 ) . ' Elm' );
	expect( found( 'bench' ) )->toBe( array( $id ) )->and( found( 'oak' ) )->toBe( array() );

	background_work();
	expect( found( 'oak' ) )->toBe( array( $id ) )->and( found( 'elm' ) )->toBe( array() )->and( index()->unprinted )->toBe( array() );
} );

it( 'has the first fifty thousand different words of a post', function () {
	$id = a_post( 'Bench', 'Oak ' . implode( ' ', array_map( fn ( int $i ) => "x$i", range( 1, 60_000 ) ) ) . ' Oak' );
	background_work();

	expect( found( 'bench' ) )->toBe( array( $id ) )
		->and( found( 'x49990' ) )->toBe( array( $id ) )
		->and( found( '"x59990"', array( 'sentence' => true ) ) )->toBe( array() );

	wp_delete_post( $id, true );
	end_request();
	expect( tables_with_word( 'x49990' ) )->toBe( array() );
} );

it( 'does not go on for ever with a shortcode that changes its own post', function ( Closure $change ) {
	add_shortcode( 'bad', function () use ( $change ) { $change( get_the_ID() ); return 'Walnut'; } );
	wp_insert_term( 'Seen', 'post_tag' );
	hourly_check();
	$id = a_post( 'Bench', '[bad]' );
	background_work();
	end_request();

	expect( found( 'walnut' ) )->toBe( array( $id ) )->and( index()->waiting )->toBe( 0 )->and( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->toBeFalse();
} )->with( array(
	'its excerpt'             => array( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Seen ' . wp_rand() ) ) ),
	// WordPress says that this has worked in any case.
	'its tags'                => array( fn ( int $id ) => wp_set_object_terms( $id, 'Seen', 'post_tag' ) ),
	'what another plugin has' => array( fn ( int $id ) => do_action( 'ikes_fast_site_search_reindex', $id ) ),
) );

it( 'gives no post more than twenty seconds', function ( int $of_php, string $seconds ) {
	add_shortcode( 'bad', fn () => 'Seconds' . ini_get( 'max_execution_time' ) );
	$id = a_post( 'Bench', '[bad]' );
	set_time_limit( $of_php );

	try {
		background_work();
		expect( (int) ini_get( 'max_execution_time' ) )->toBe( $of_php );
	} finally {
		set_time_limit( 0 );
	}

	expect( found( "seconds$seconds" ) )->toBe( array( $id ) );
} )->with( array(
	'PHP has no limit'        => array( 0, '20' ),
	'PHP has a longer limit'  => array( 300, '20' ),
	'PHP has a shorter limit' => array( 10, '10' ),
) );

it( 'has a note about what it prints for as long as somebody works with that', function () {
	global $wpdb;

	$db        = new Database( $wpdb );
	$documents = ( new WpdbStorage( $db, $wpdb, index_lock( $db ), fn () => new EnglishStemmer(), fn () => null ) )->documents( ( new OptionIndexStates( $db, $wpdb->options ) )->latest()->searchable() );
	$notes     = function ( array $ids ) use ( $documents, $wpdb ): array {
		foreach ( $documents->read( $ids ) as $document ) {
			$notes[ $document->post_id ] = (string) $wpdb->get_var( "SELECT option_value FROM $wpdb->options WHERE option_name = 'ikes_fast_site_search_printing'" );
		}

		return $notes;
	};

	[ $bench, $stool, $chair, $table ] = $ids = array_map( fn ( string $content ) => a_post( 'Oak', $content ), array( '[opening_hours]', 'Ash', '[opening_hours]', 'Ash' ) );
	expect( $notes( $ids ) )->toBe( array_fill_keys( $ids, "$bench,$chair" ) );

	// Now one of the two may have ended another process. None of them should get the blame for a post that comes after it.
	WpdbStorage::printing( $db, $wpdb )->begin( array( $bench, $chair ) );
	expect( $notes( $ids ) )->toBe( array( $bench => "$bench", $stool => '', $chair => "$chair", $table => '' ) );
} );

it( 'keeps the note of a process that has taken over from another one', function () {
	[ $stuck, $second, $third ] = array_map( fn () => WpdbStorage::printing( new Database( $GLOBALS['wpdb'] ), $GLOBALS['wpdb'] ), range( 1, 3 ) );
	$stuck->begin( array( 101, 102 ) );
	expect( $second->interrupted() )->toBe( array( 101, 102 ) );

	$second->begin( array( 101 ) );
	$stuck->end();
	expect( $second->interrupted() )->toBe( array() )->and( $third->interrupted() )->toBe( array( 101 ) );

	$third->end();
	expect( $stuck->interrupted() )->toBe( array() );
} );

describe( 'a shortcode that ends PHP', function () {
	/**
	 * The work in the background, in a process of its own.
	 *
	 * @param string $first  What it does before.
	 * @param string $before What it does even before WordPress is there.
	 *
	 * @return bool Whether it came to its end.
	 */
	function another_process( string $shortcode, string $first = '', string $before = '' ): bool {
		$code = $before . '$_SERVER["HTTP_HOST"] = "example.test"; define( "DISABLE_WP_CRON", true ); require getenv( "WP_TESTS_PATH" ) . "/wp-load.php";' . $first
			. "add_shortcode( 'opening_hours', fn () => 'Monday until noon' ); add_shortcode( 'bad', function ( \$attributes ) { $shortcode } );"
			. 'foreach ( array_merge( ...array_column( _get_cron_array(), "ikes_fast_site_search_find" ) ) as $event ) { wp_clear_scheduled_hook( "ikes_fast_site_search_find", $event["args"] ); do_action_ref_array( "ikes_fast_site_search_find", $event["args"] ); }'
			. 'wp_clear_scheduled_hook( "ikes_fast_site_search_work" ); do_action( "ikes_fast_site_search_work" ); echo "The end";';

		// Without a limit, a shortcode that wants too much would get all the memory of this computer.
		exec( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=128M -d display_errors=1 -r ' . escapeshellarg( $code ) . ' 2>&1', $output );
		wp_cache_flush();
		$output = implode( "\n", $output );

		// What goes wrong in the background is put off for a minute, with a warning.
		if ( str_contains( $output, 'WordPress\Worker()' ) ) {
			throw new RuntimeException( $output );
		}

		return str_ends_with( $output, 'The end' );
	}

	/** Time goes by, and the lock of a process that was killed expires. */
	function lock_expires(): void {
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name = 'ikes_fast_site_search_lock'" );
	}

	it( 'keeps no index from getting ready', function ( string $shortcode, string $reason, bool $is_killed = false, string $first = '' ) {
		$ids = array_map( fn ( string $content ) => a_post( 'Bench', "Oak $content" ), array( '[opening_hours]', '[bad]', '[opening_hours]' ) );

		// With another shortcode on the site, all posts are read again.
		expect( another_process( $shortcode, $first ) )->toBeFalse();

		if ( $is_killed ) {
			expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->toBeFalse()
				->and( wp_next_scheduled( 'ikes_fast_site_search_work', array( 'killed' ) ) )->toBeGreaterThan( time() + 120 );
			lock_expires();
			// Until then it could be any of the three posts.
			expect( another_process( $shortcode, $first ) )->toBeFalse();
			lock_expires();
		} else {
			// Another one goes on at once.
			expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse();
		}

		expect( another_process( $shortcode, $first ) )->toBeTrue()
			->and( index()->stage )->toBeNull()
			->and( index()->waiting )->toBe( 0 )
			->and( index()->failures )->toBe( array() )
			->and( found( 'oak' ) )->toEqualCanonicalizing( $ids )
			->and( found( 'noon' ) )->toEqualCanonicalizing( array( $ids[0], $ids[2] ) )
			->and( array_keys( index()->unprinted ) )->toBe( array( $ids[1] ) )
			->and( index()->unprinted[ $ids[1] ] )->toContain( $reason )
			->and( wp_next_scheduled( 'ikes_fast_site_search_work', array( 'killed' ) ) )->toBeFalse();

		// Also not a second time, until the post changes.
		do_action( 'ikes_fast_site_search_work' );
		delete_option( 'ikes_fast_site_search_index' );
		expect( another_process( $shortcode, $first ) )->toBeTrue()->and( found( 'oak' ) )->toHaveCount( 3 );
	} )->with( array(
		'exit'                => array( 'exit;', '[bad]' ),
		'an exit after a header' => array( 'header( "Location: /login/" ); exit( "Please log in" );', '[bad]' ),
		'too much memory'     => array( 'return str_repeat( "x", 1 << 40 );', 'memory' ),
		'an endless loop'     => array( 'set_time_limit( 1 ); while ( true );', 'execution time' ),
		'the operating system' => array( 'exec( "kill -9 " . getmypid() );', 'stopped', true ),
		'too many words'      => array( 'return str_repeat( "ab ", 300_000 );', 'stopped', true, 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 14_000_000 ) );' ),
	) );

	it( 'takes no events away that somebody else has asked WordPress for meanwhile', function () {
		a_post( 'Bench', '[bad]' );

		expect( another_process( 'remove_all_filters( "query" ); require_once "' . __DIR__ . '/helpers.php"; ask_elsewhere_for_event( $GLOBALS["wpdb"], "publish_future_post" ); exit;' ) )->toBeFalse()
			->and( wp_next_scheduled( 'publish_future_post' ) )->not->toBeFalse()
			->and( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse();
	} );

	it( 'is not printed again when PHP has ended because of all its words', function () {
		add_shortcode( 'bad', fn () => '' );
		hourly_check();
		$ids = array( a_post( 'Bench', 'Oak [bad]' ), a_post( 'Stool', 'Oak [opening_hours]' ) );

		for ( $processes = 1; ! another_process( 'return implode( " ", range( 1_000_000, 1_080_000 ) );', 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 36_000_000 ) );' ); $processes++ ) {
			lock_expires();
			expect( $processes )->toBeLessThan( 4 );
		}

		expect( array_keys( index()->unprinted ) )->toBe( array( $ids[0] ) )
			->and( index()->waiting )->toBe( 0 )
			->and( found( 'oak' ) )->toEqualCanonicalizing( $ids )
			->and( found( 'noon' ) )->toBe( array( $ids[1] ) );
	} );

	it( 'is found by its title when its text has ended PHP and is not printed', function ( string $more, int $most ) {
		$words = implode( ' ', array_map( fn ( int $i ) => "x$i", range( 1_000_000, 1_060_000 ) ) );
		$id    = a_post( 'Bench', "Oak $words $more" );
		$other = a_post( 'Stool', 'Ash' );
		delete_option( 'ikes_fast_site_search_index' );

		for ( $processes = 1; ! another_process( 'return "";', 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 14_000_000 ) );' ); $processes++ ) {
			lock_expires();
			expect( $processes )->toBeLessThan( $most );
		}

		expect( $processes )->toBeGreaterThan( 1 )
			->and( found( 'bench' ) )->toBe( array( $id ) )
			->and( found( 'oak' ) )->toBe( array() )
			->and( found( 'ash' ) )->toBe( array( $other ) )
			->and( index()->unprinted[ $id ] )->toContain( 'only its title' );

		// Until somebody makes it shorter.
		wp_update_post( array( 'ID' => $id, 'post_content' => 'Oak' ) );
		end_request();
		expect( found( 'oak' ) )->toBe( array( $id ) )->and( index()->unprinted )->toBe( array() );
	} )->with( array(
		'only words'           => array( '', 3 ),
		'words and shortcodes' => array( '[bad]', 4 ),
	) );

	it( 'is not blamed when the server has ended PHP once while several posts were printed', function () {
		$file = wp_tempnam();
		$ids  = array_map( fn () => a_post( 'Bench', 'Oak [bad]' ), range( 1, 3 ) );
		$once = "if ( file_exists( '$file' ) ) { wp_delete_file( '$file' ); exec( 'kill -9 ' . getmypid() ); } return 'Walnut';";

		expect( another_process( $once ) )->toBeFalse();
		lock_expires();
		expect( another_process( $once ) )->toBeTrue()
			->and( index()->unprinted )->toBe( array() )
			->and( found( 'walnut' ) )->toEqualCanonicalizing( $ids );
	} );

	it( 'has another process go on also when nothing happens after a fatal error but its message', function () {
		$id = a_post( 'Bench', 'Oak [bad]' );
		// As in WP-CLI.
		another_process( 'return str_repeat( "x", 1 << 40 );', 'add_filter( "wp_die_handler", fn () => function () { exit( 1 ); } );' );

		expect( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->not->toBeFalse()
			->and( (int) get_option( 'ikes_fast_site_search_lock' ) )->toBe( 0 )
			->and( another_process( 'return "Walnut";' ) )->toBeTrue()
			->and( found( 'oak' ) )->toBe( array( $id ) )
			->and( index()->unprinted[ $id ] )->toContain( 'memory' );
	} );

	it( 'is tried again when it may be repaired', function ( Closure $change ) {
		$id = a_post( 'Bench', 'Oak [bad]' );
		expect( another_process( 'exit;' ) )->toBeFalse();
		expect( another_process( 'return "Walnut";' ) )->toBeTrue()->and( found( 'walnut' ) )->toBe( array() )->and( index()->unprinted )->toHaveCount( 1 );

		$change( $id );
		end_request();
		expect( another_process( 'return "Walnut";' ) )->toBeTrue()->and( found( 'walnut' ) )->toBe( array( $id ) )->and( index()->unprinted )->toBe( array() );
	} )->with( array(
		'the post has changed'     => array( fn ( int $id ) => rename_post( $id, 'Table' ) ),
		'a plugin asks for it'     => array( fn ( int $id ) => do_action( 'ikes_fast_site_search_reindex', $id ) ),
		'a plugin was updated'     => array(
			function () {
				// WordPress would ask its server for more updates.
				remove_all_actions( 'upgrader_process_complete' );
				new_request();
				do_action( 'upgrader_process_complete', null, array() );
			},
		),
		'a plugin was turned on'   => array( fn () => do_action( 'activated_plugin', 'extra/extra.php', false ) ),
		'there is another theme'   => array( fn () => do_action( 'switch_theme', 'Extra', wp_get_theme(), wp_get_theme() ) ),
	) );

	it( 'is forgotten with its post', function () {
		$id = a_post( 'Bench', 'Oak [bad]' );
		another_process( 'exit;' );
		expect( another_process( 'exit;' ) )->toBeTrue()->and( index()->unprinted )->toHaveCount( 1 );

		wp_delete_post( $id, true );
		end_request();
		expect( index()->unprinted )->toBe( array() );
	} );

	it( 'is not blamed when its post has changed before another process found out', function ( Closure $change ) {
		$ids = array( a_post( 'Bench', 'Oak [bad]' ), a_post( 'Stool', 'Oak [opening_hours]' ) );
		another_process( 'exec( "kill -9 " . getmypid() );' );
		lock_expires();
		$change( $ids[0] );
		end_request();

		expect( another_process( 'return "Walnut";' ) )->toBeTrue()
			->and( index()->unprinted )->toBe( array() )
			->and( found( 'noon' ) )->toBe( array( $ids[1] ) )
			->and( found( 'walnut' ) )->toBe( get_post( $ids[0] ) ? array( $ids[0] ) : array() );
	} )->with( array(
		'it is saved'   => array( fn ( int $id ) => rename_post( $id, 'Table' ) ),
		'it is deleted' => array( fn ( int $id ) => wp_delete_post( $id, true ) ),
	) );

	it( 'does not take a warning of PHP for text of the post', function () {
		$id = a_post( 'Bench', 'Oak [bad]' );

		expect( another_process( 'echo $zebrawood; return "Walnut";' ) )->toBeTrue()
			->and( found( 'walnut' ) )->toBe( array( $id ) )
			->and( found( 'zebrawood' ) )->toBe( array() );
	} );

	it( 'is printed nowhere any more after it did that three times', function () {
		// Such as one that declares a function each time, which PHP allows once in a process.
		$shortcode = 'if ( ! empty( $GLOBALS["printed"] ) ) { exit; } $GLOBALS["printed"] = true; return "Walnut";';
		$ids       = array_map( fn ( int $i ) => a_post( 'Bench', "Oak [bad] [opening_hours]" ), range( 1, 12 ) );

		for ( $processes = 1; ! another_process( $shortcode ); $processes++ ) {
			expect( $processes )->toBeLessThan( 5 );
		}

		expect( $processes )->toBe( 4 )
			->and( index()->unprinted )->toHaveCount( 3 )
			->and( array_values( index()->unprinted )[0] )->toContain( 'three posts' )
			->and( found( 'oak' ) )->toEqualCanonicalizing( $ids )
			->and( found( 'noon' ) )->toHaveCount( 9 )
			->and( count( found( 'walnut' ) ) )->toBeLessThan( 9 );
	} );

	it( 'does not when it only leaves some memory behind with each post', function ( bool $is_new, int $bytes, string $memory, bool $is_enough ) {
		global $wpdb;

		if ( ! $is_new ) {
			add_shortcode( 'bad', fn () => '' );
			hourly_check();
		}

		// One by one WordPress would need seconds for that.
		$wpdb->query( "INSERT INTO $wpdb->posts (post_content, post_title, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ', ', array_fill( 0, 200, "('[bad]', 'Bench', '', '', '', '')" ) ) );
		do_action( 'ikes_fast_site_search_reindex', $wpdb->get_col( "SELECT ID FROM $wpdb->posts" ) );
		end_request();

		for ( $processes = 0; $processes === 0 || index()->waiting || index()->stage; $processes++ ) {
			expect( another_process( "static \$kept = array(); \$kept[] = str_repeat( 'x', $bytes ); return 'Walnut';", $memory ) )->toBeTrue()
				->and( $processes )->toBeLessThan( 7 );
		}

		expect( found( 'walnut', array( 'posts_per_page' => -1 ) ) )->toHaveCount( 200 )
			->and( index()->unprinted )->toBe( array() )
			->and( $processes === 1 )->toBe( $is_enough );
	} )->with( array(
		'there is not enough for all changed posts'  => array( false, 300_000, 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 48_000_000 ) );', false ),
		'there is not enough for all of a new index' => array( true, 1_000_000, 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 150_000_000 ) );', false ),
		'there is little for a new index'            => array( true, 300_000, 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 48_000_000 ) );', false ),
		'PHP has no limit'                           => array( true, 300_000, 'ini_set( "memory_limit", "-1" );', true ),
		'most of it is in use from the start'        => array( false, 10, 'ini_set( "memory_limit", "-1" ); $GLOBALS["full"] = str_repeat( "x", 120_000_000 ); ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 40_000_000 ) );', true ),
	) );

	it( 'is not to blame when many long posts are read with little memory', function () {
		global $wpdb;

		// Three thousand words in each of 300 posts.
		$text = fn ( int $post ): string => implode( ' ', array_map( fn ( int $word ) => 'w' . base_convert( (string) ( 1000 + ( $word * 7919 + $post * 104729 ) % 60000 ), 10, 26 ), range( 1, 3000 ) ) );

		foreach ( array_chunk( range( 1, 300 ), 50 ) as $posts ) {
			$wpdb->query( "INSERT INTO $wpdb->posts (post_content, post_title, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ', ', array_map( fn ( int $post ) => "('{$text( $post )}', 'Bench', '', '', '', '')", $posts ) ) );
		}

		for ( $processes = 0; $processes === 0 || index()->stage; $processes++ ) {
			expect( another_process( 'return "";', 'ini_set( "memory_limit", (string) ( memory_get_usage( true ) + 32_000_000 ) );' ) )->toBeTrue()
				->and( $processes )->toBeLessThan( 7 );
		}

		expect( found( 'bench', array( 'posts_per_page' => -1 ) ) )->toHaveCount( 300 );
	} );

	it( 'is printed everywhere again when it may be repaired', function ( string $name, Closure $content ) {
		add_shortcode( 'bad', fn () => 'Walnut' );
		register_block_type( 'acme/bad', array( 'render_callback' => fn () => 'Walnut' ) );
		array_map( fn ( int $id ) => give_up_on( $id, $name ), array( 9_000_001, 9_000_002, 9_000_003 ) );
		hourly_check();
		$id = a_post( 'Bench', $content() );
		run_events();
		run_events();
		expect( found( 'walnut' ) )->toBe( array() )->and( index()->waiting )->toBe( 0 );

		do_action( 'activated_plugin', 'extra/extra.php', false );
		run_events();
		run_events();
		unregister_block_type( 'acme/bad' );
		expect( found( 'walnut' ) )->toBe( array( $id ) );
	} )->with( array(
		'a shortcode'              => array( 'bad', fn () => '[bad]' ),
		'a block'                  => array( 'acme/bad', fn () => '<!-- wp:acme/bad /-->' ),
		'the block of WordPress for patterns' => array( 'core/block', fn () => '<!-- wp:block {"ref":' . a_post( 'Woods', '<p>Walnut</p>', array( 'post_type' => 'wp_block' ) ) . '} /-->' ),
	) );

	it( 'leaves whatever else WordPress does at the end of the process alone', function () {
		a_post( 'Bench', 'Oak [bad]' );
		another_process( 'remove_all_shortcodes(); add_action( "shutdown", function () { update_option( "at_the_end", array( shortcode_exists( "bad" ), wp_mail( "a@example.test", "Oak", "Oak" ) !== null, has_filter( "the_content", "wpautop" ) ) ); } ); exit;' );

		expect( get_option( 'at_the_end' ) )->toBe( array( true, true, 10 ) );
		delete_option( 'at_the_end' );
	} );
} );

it( 'prints posts also when only the functions of a cache know where it is', function () {
	$id    = a_post( 'Bench', '[opening_hours]' );
	$cache = strtr(
		substr( (string) file_get_contents( ABSPATH . WPINC . '/cache.php' ), 5 ),
		array(
			'ABSPATH . WPINC'              => var_export( ABSPATH . WPINC, true ),
			'global $wp_object_cache;'     => '$wp_object_cache = $GLOBALS["its_cache"];',
			"\$GLOBALS['wp_object_cache']" => '$GLOBALS["its_cache"]',
		)
	);

	expect( another_process( '', '', "\$_wp_using_ext_object_cache = true; $cache" ) )->toBeTrue()
		->and( index()->failures )->toBe( array() )
		->and( found( 'noon' ) )->toBe( array( $id ) );
} );

it( 'leaves nothing for WordPress to do again when the settings page has it work', function () {
	global $wpdb;
	// More than one process can do, because each has to stop after its first step.
	$wpdb->query( "INSERT INTO $wpdb->posts (post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ', ', array_fill( 0, 120, "('Bench', '', '', '', '', '')" ) ) );
	do_action( 'ikes_fast_site_search_reindex', $wpdb->get_col( "SELECT ID FROM $wpdb->posts" ) );
	wp_schedule_single_event( time() - 5, 'ikes_fast_site_search_work' );
	$_GET['ikes_fast_site_search_work'] = Worker::cron_token();
	$here                               = $_SERVER;
	$time                               = ini_set( 'max_execution_time', '1' );

	try {
		with_filter(
			'ikes_fast_site_search_batch_fields',
			function ( array $fields ) {
				usleep( 600_000 );
				return $fields;
			},
			fn () => with_filter(
				'wp_doing_cron',
				'__return_true',
				function () {
					new_request();
					do_action( 'wp_loaded' );
				}
			)
		);
	} finally {
		ini_set( 'max_execution_time', $time );
		$_GET    = array();
		$_SERVER = $here;
	}

	$ready = array_filter( wp_get_ready_cron_jobs(), fn ( array $events ) => isset( $events['ikes_fast_site_search_work'] ) );
	expect( index()->waiting )->toBeGreaterThan( 0 )
		->and( $ready )->toBe( array() )
		// Another process goes on soon.
		->and( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->toBeLessThan( time() + 10 );
} );

it( 'leaves WordPress none of its other events either when the settings page has it work', function () {
	a_post( 'Bench' );
	end_request();
	$texts = array( '<!-- wp:pattern ' );
	wp_schedule_single_event( time() - 5, Worker::COMPARE, array( 0 ) );
	$time_of_find = time() - 4;
	wp_schedule_single_event( $time_of_find, Worker::FIND, array( $texts ) );
	$_GET['ikes_fast_site_search_work'] = Worker::cron_token();
	$here                               = $_SERVER;
	$time                               = ini_set( 'max_execution_time', '1' );
	$_SERVER['REQUEST_TIME_FLOAT']      = microtime( true );

	try {
		with_filter(
			'ikes_fast_site_search_members_only',
			function ( array $members_only ) {
				usleep( 600_000 );
				return $members_only;
			},
			fn () => with_filter(
				'wp_doing_cron',
				'__return_true',
				function () {
					new_request();
					do_action( 'wp_loaded' );
				}
			)
		);
	} finally {
		ini_set( 'max_execution_time', $time );
		$_GET    = array();
		$_SERVER = $here;
	}

	$ready = array_filter( wp_get_ready_cron_jobs(), fn ( array $events ) => (bool) array_intersect_key( $events, array_flip( array( Worker::WORK, Worker::COMPARE, Worker::FIND ) ) ) );
	expect( $ready )->toBe( array() )
		// The next process has it on its list.
		->and( wp_next_scheduled( Worker::FIND, array( $texts ) ) )->toBe( $time_of_find );
} );

it( 'gives all events of one request together only so much time', function () {
	global $wpdb;
	$wpdb->query( "INSERT INTO $wpdb->posts (post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ', ', array_fill( 0, 120, "('Bench', '', '', '', '', '')" ) ) );
	do_action( 'ikes_fast_site_search_reindex', $wpdb->get_col( "SELECT ID FROM $wpdb->posts" ) );
	$here  = $_SERVER;
	$time  = ini_set( 'max_execution_time', '30' );
	$steps = 0;
	$work  = function () use ( &$steps ) {
		with_filter(
			'ikes_fast_site_search_batch_fields',
			function ( array $fields ) use ( &$steps ) {
				++$steps;
				return $fields;
			},
			fn () => with_filter( 'wp_doing_cron', '__return_true', fn () => do_action( Worker::WORK ) )
		);
	};

	try {
		// Events of other plugins have taken 20 seconds already.
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 20;
		$work();
		expect( $steps )->toBe( 1 )->and( index()->waiting )->toBeGreaterThan( 0 );

		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true );
		$work();
		expect( $steps )->toBeGreaterThan( 2 )->and( index()->waiting )->toBe( 0 );
	} finally {
		ini_set( 'max_execution_time', $time );
		$_SERVER = $here;
	}
} );

it( 'gives no hour more when somebody sets the clock back by one', function () {
	global $wpdb;
	$wpdb->query( "INSERT INTO $wpdb->posts (post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered) VALUES " . implode( ', ', array_fill( 0, 120, "('Bench', '', '', '', '', '')" ) ) );
	do_action( 'ikes_fast_site_search_reindex', $wpdb->get_col( "SELECT ID FROM $wpdb->posts" ) );
	$here                          = $_SERVER;
	$time                          = ini_set( 'max_execution_time', '1' );
	$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) + HOUR_IN_SECONDS;
	$slowly                        = function ( array $fields ) {
		usleep( 300_000 );
		return $fields;
	};

	try {
		with_filter( 'ikes_fast_site_search_batch_fields', $slowly, fn () => with_filter( 'wp_doing_cron', '__return_true', fn () => do_action( Worker::WORK ) ) );
	} finally {
		ini_set( 'max_execution_time', $time );
		$_SERVER = $here;
	}

	expect( index()->waiting )->toBeGreaterThan( 0 );
} );

it( 'looks once more for the posts with a pattern when the first process was killed', function () {
	$pattern = a_post( 'Woods', '<p>Walnut</p>', array( 'post_type' => 'wp_block' ) );
	$id      = a_post( 'Bench', "Oak <!-- wp:block {\"ref\": $pattern} /-->" );
	run_events();
	expect( found( 'walnut' ) )->toBe( array( $id ) );
	wp_update_post( array( 'ID' => $pattern, 'post_content' => '<p>Zebrawood</p>' ) );
	end_request();

	$kill = fn ( string $sql ) => str_contains( $sql, 'post_content LIKE' ) ? throw new Error( 'Killed' ) : $sql;

	expect( fn () => with_filter( 'query', $kill, fn () => run_events() ) )->toThrow( Error::class, 'Killed' );
	$events = array_merge( ...array_values( array_column( _get_cron_array(), Worker::FIND ) ) );
	expect( $events )->toHaveCount( 1 )->and( found( 'zebrawood' ) )->toBe( array() );

	// Two minutes later.
	_set_cron_array( array() );
	do_action_ref_array( Worker::FIND, array_values( $events )[0]['args'] );
	expect( found( 'zebrawood' ) )->toBe( array( $id ) )->and( SharedTextWatcher::waiting() )->toBe( 0 );
} );

it( 'finds the other posts with a shortcode that ended PHP also when the database fails at first', function () {
	add_shortcode( 'bad', fn () => 'Walnut' );
	$ids = array_map( fn ( int $i ) => a_post( "Bench $i", 'Oak [bad]' ), range( 1, 4 ) );
	run_events();
	// After three of them it is printed nowhere.
	array_map( fn ( int $id ) => give_up_on( $id, 'bad' ), array_slice( $ids, 0, 3 ) );
	_set_cron_array( array() );

	SharedTextWatcher::retry_unprinted_later();
	$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}ikes_fast_site_search_" . json_decode( get_option( 'ikes_fast_site_search_index' ) )->live->number . '_changes' );
	while_failing( '/post_content LIKE/', fn () => run_events() );

	$texts = array_column( array_merge( ...array_values( array_column( _get_cron_array(), Worker::FIND ) ) ), 'args' );
	expect( $texts )->toHaveCount( 1 )->and( $texts[0][1] )->toContain( '[bad' );
} );

it( 'prints posts again also when a process has ended while it noted which', function ( string $statement, int $time, bool $is_killed ) {
	add_shortcode( 'bad', fn () => 'Walnut' );
	$others = array_map( fn ( int $i ) => a_post( "Stool $i" ), range( 1, 3 ) );
	array_map( fn ( int $id ) => give_up_on( $id, 'bad' ), $others );
	$id = a_post( 'Bench', 'Oak [bad]' );
	run_events();
	expect( found( 'walnut' ) )->toBe( array() );
	_set_cron_array( array() );

	SharedTextWatcher::retry_unprinted_later();
	$errors = $GLOBALS['wpdb']->suppress_errors();
	$end    = function ( string $sql ) use ( $statement, $is_killed, &$time ) {
		if ( ! preg_match( $statement, $sql ) || --$time !== 0 ) {
			return $sql;
		}

		return $is_killed ? throw new Error( 'Killed' ) : 'SELECT nothing FROM no_such_table';
	};

	try {
		with_filter( 'query', $end, fn () => warnings_of( fn () => run_events() ) );
	} catch ( Error $error ) {
		expect( $error->getMessage() )->toBe( 'Killed' );
	} finally {
		$GLOBALS['wpdb']->suppress_errors( $errors );
	}

	expect( $time )->toBeLessThan( 1 );

	// A minute later, or two after it was killed.
	$events = array_merge( ...array_values( array_column( _get_cron_array(), Worker::FIND ) ) );
	_set_cron_array( array() );
	expect( $events )->toHaveCount( 1 );
	do_action_ref_array( Worker::FIND, array_values( $events )[0]['args'] );
	run_events();
	expect( found( 'walnut' ) )->toBe( array( $id ) )->and( index()->unprinted )->toBe( array() );
} )->with( array(
	'because the database failed before'     => array( '/^\s*INSERT INTO \S+_changes\W/', 1, false ),
	'because the database failed after that' => array( '/^\s*SELECT .* OR option_name LIKE/s', 2, false ),
	'because the server has killed it'       => array( '/^\s*INSERT INTO \S+_changes\W/', 1, true ),
) );

it( 'reads the custom fields of a post only for a block that asks for them', function () {
	$ids = array( a_post( 'Bench', 'Oak [opening_hours]' ), a_post( 'Stool', 'Oak [opening_hours]' ) );
	array_map( fn ( int $id ) => add_post_meta( $id, '_builder_data', str_repeat( 'x', 1000 ) ), $ids );
	do_action( 'ikes_fast_site_search_reindex', $ids );
	wp_cache_flush();

	$statements = array();
	with_filter(
		'query',
		function ( string $sql ) use ( &$statements ) {
			$statements[] = $sql;
			return $sql;
		},
		fn () => background_work()
	);

	expect( found( 'noon' ) )->toEqualCanonicalizing( $ids )
		->and( preg_grep( '/SELECT post_id, meta_key, meta_value FROM/', $statements ) )->toBe( array() );
} );

it( 'reads only a few posts at once when they have long excerpts or custom fields', function ( int $posts, array $post, ?string $field ) {
	$ids = array();

	for ( $i = 0; $i < $posts; $i++ ) {
		$ids[] = a_post( "Bench $i", 'Oak', $post );

		if ( $field ) {
			add_post_meta( end( $ids ), $field, str_repeat( 'walnut ', 100_000 ) );
		}
	}

	$groups = array();
	with_filter(
		'ikes_fast_site_search_batch_fields',
		function ( array $fields, array $post_ids ) use ( &$groups ) {
			$groups[] = count( $post_ids );
			return $fields;
		},
		function () {
			delete_option( 'ikes_fast_site_search_index' );
			hourly_check();
		}
	);

	expect( array_sum( $groups ) )->toBe( $posts )->and( count( $groups ) )->toBeGreaterThan( 1 )
		->and( found( 'oak' ) )->toHaveCount( $posts )
		->and( found( 'walnut' ) )->toHaveCount( $posts );
} )->with( array(
	'excerpts'      => array( 40, array( 'post_excerpt' => str_repeat( 'walnut ', 9000 ) ), null ),
	'custom fields' => array( 5, array(), '_sku' ),
) );

it( 'reads a post with a long custom field on its own in a new index, also when it is the only one', function () {
	$id = a_post( 'Bench', 'Oak' );
	add_post_meta( $id, '_sku', str_repeat( 'walnut ', 100_000 ) );
	$is_first = null;

	with_filter(
		'ikes_fast_site_search_batch_fields',
		function ( array $fields ) use ( &$is_first ) {
			$is_first ??= json_decode( get_option( 'ikes_fast_site_search_index' ) )->next->stage ?? null;
			return $fields;
		},
		function () {
			delete_option( 'ikes_fast_site_search_index' );
			hourly_check();
		}
	);

	expect( $is_first )->toBe( 'catching up' )->and( found( 'walnut' ) )->toBe( array( $id ) );
} );
