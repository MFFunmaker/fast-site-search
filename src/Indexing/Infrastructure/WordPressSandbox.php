<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use WP_Block_Type;
use WP_Block_Type_Registry;
use WP_Embed;
use WP_Hook;
use WP_Post;
use WP_Query;
use WP_User;

/**
 * Isolates WordPress globals, hooks, object cache, SQL writes, outbound HTTP/mail, locales, buffers, and headers
 * while a single post is rendered for the search index, restoring every piece of host state afterward.
 */
final class WordPressSandbox {

	/** Seconds of computing for one post. Then PHP ends the process. */
	private const int MOST_SECONDS = 20;

	/** Strictly allowed server/protocol metadata kept when scrubbing a request's sender identity. */
	private const array SERVER_ALLOWLIST = array(
		'DOCUMENT_ROOT'                   => true,
		'HTTPS'                           => true,
		'HTTP_ACCEPT_ENCODING'            => true,
		'HTTP_CF_VISITOR'                 => true,
		'HTTP_CLOUDFRONT_FORWARDED_PROTO' => true,
		'HTTP_FRONT_END_HTTPS'            => true,
		'HTTP_X_ARR_SSL'                  => true,
		'HTTP_X_FORWARDED_PORT'           => true,
		'HTTP_X_FORWARDED_PROTO'          => true,
		'HTTP_X_FORWARDED_SCHEME'         => true,
		'HTTP_X_FORWARDED_SSL'            => true,
		'HTTP_X_HTTPS'                    => true,
		'HTTP_X_URL_SCHEME'               => true,
		'PHP_SELF'                        => true,
		'QUERY_STRING'                    => true,
		'REQUEST_METHOD'                  => true,
		'REQUEST_SCHEME'                  => true,
		'REQUEST_TIME'                    => true,
		'REQUEST_TIME_FLOAT'              => true,
		'REQUEST_URI'                     => true,
		'SCRIPT_FILENAME'                 => true,
		'SCRIPT_NAME'                     => true,
		'SERVER_ADDR'                     => true,
		'SERVER_PORT'                     => true,
		'SERVER_PROTOCOL'                 => true,
		'SERVER_SOFTWARE'                 => true,
	);

	/** Allowed read-only leading SQL statements while printing a post. */
	private const string READ_ONLY = '/^(?:(?:SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b|\(\s*SELECT\b)/i';

	/** What locks rows, takes a lock, writes a file, reads server files, stalls, mutates sequences/session vars, or executes ANALYZE. */
	private const string FORBIDDEN_READ_CLAUSES = '/(?:\b(?:INTO\s+(?:OUTFILE|DUMPFILE|@)|FOR\s+(?:UPDATE|SHARE)|LOCK\s+IN\s+SHARE\s+MODE|\w*_LOCKS?\s*\(|SLEEP\s*\(|BENCHMARK\s*\(|LOAD_FILE\s*\(|(?:NEXT|SET|LAST)VAL\s*\(|(?:NEXT|PREVIOUS)\s+VALUE\s+FOR\b|EXPLAIN\s+ANALYZE|DESC(?:RIBE)?\s+ANALYZE)|:=)/i';

	/**
	 * What may look like SQL and isn't: texts and names in quotation marks, and comments. They are found in one go, because
	 * each of them can have the beginning of another inside. What the database carries out in spite of it being in a comment,
	 * which begins with an exclamation mark, or in MariaDB with M!, is none. Double-quoted tokens before "(" (even with
	 * intervening whitespace or comments) are captured separately so ANSI_QUOTES function calls such as "GET_LOCK"() are checked.
	 */
	private const string NO_SQL = <<<'REGEX'
		~'(?:[^'\\]++|\\.|'')*+'|("(?:[^"\\]++|\\.|"")*+")(?=(?:\s|/\*(?!M?!).*?\*/|--(?=[\x00-\x20\x7f]|\z)[^\n]*+|\#[^\n]*+)*\()|"(?:[^"\\]++|\\.|"")*+"|`(?:[^`]++|``)*+`|/\*(?!M?!).*?\*/|--(?=[\x00-\x20\x7f]|\z)[^\n]*+|\#[^\n]*+~sx
		REGEX;

	/** Where PHP has the request, and WordPress its hooks, its cache and the page that it shows. */
	private const array WORLD = array(
		'_SERVER',
		'_GET',
		'_POST',
		'_COOKIE',
		'_REQUEST',
		'_SESSION',
		'wp_filter',
		'wp_current_filter',
		'wp_object_cache',
		'wp_styles',
		'wp_scripts',
		'shortcode_tags',
		'wp_query',
		'wp_the_query',
		'wp_embed',
		'post',
		'id',
		'authordata',
		'currentday',
		'currentmonth',
		'page',
		'pages',
		'multipage',
		'more',
		'numpages',
	);

	/** What setlocale() sets: all of it, and then the parts that every server has. */
	private const array REGION = array( LC_ALL, LC_COLLATE, LC_CTYPE, LC_MONETARY, LC_NUMERIC, LC_TIME );

	/** They only make styles or CSS classes for blocks. That takes WordPress longer than the text, and would retain styles of all posts. */
	private const array STYLES = array(
		'_wp_add_block_level_preset_styles',
		'_wp_add_block_level_presets_class',
		'wp_add_parent_layout_to_parsed_block',
		'wp_render_background_support',
		'wp_render_block_states_support',
		'wp_render_block_style_variation_class_name',
		'wp_render_block_style_variation_support_styles',
		'wp_render_custom_css_class_name',
		'wp_render_custom_css_support_styles',
		'wp_render_dimensions_support',
		'wp_render_elements_class_name',
		'wp_render_elements_support_styles',
		'wp_render_layout_support_flag',
		'wp_render_position_support',
	);

	/** All WordPress side-effect and die-handler filter hooks intercepted while printing. */
	private const array REFUSED_HOOKS = array(
		'pre_wp_mail',
		'pre_http_request',
		'wp_redirect',
		'wp_die_handler',
		'wp_die_ajax_handler',
		'wp_die_json_handler',
		'wp_die_jsonp_handler',
		'wp_die_xmlrpc_handler',
		'wp_die_xml_handler',
	);

	private readonly WP_Embed $no_embeds;

	public function __construct() {
		// WordPress would ask another server what to show for a link.
		$this->no_embeds = new class() extends WP_Embed {

			// phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- WordPress's own adds hooks.
			public function __construct() {}

			public function run_shortcode( $content ) {
				return $content;
			}

			public function autoembed( $content ) {
				return $content;
			}

			public function shortcode( $attr, $url = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WordPress's own needs them.
				return '';
			}
		};
	}

	/**
	 * Makes this request one of nobody in particular. Some sites show more to those who come from their office, for example.
	 */
	public static function forget_sender(): void {
		$home = (array) wp_parse_url( home_url() );
		$host = (string) ( $home['host'] ?? '' );

		// Much code reads the first two without asking whether they are there. Nobody has this address. And whoever sends a
		// request can also choose the name that it asks for, so here it is the site's own.
		$_SERVER = array(
			'HTTP_USER_AGENT' => 'WordPress',
			'REMOTE_ADDR'     => '192.0.2.1',
			'HTTP_HOST'       => $host . ( isset( $home['port'] ) ? ":{$home['port']}" : '' ),
			'SERVER_NAME'     => $host,
		) + array_intersect_key( $_SERVER, self::SERVER_ALLOWLIST );

		$_GET     = array();
		$_POST    = array();
		$_COOKIE  = array();
		$_REQUEST = array();
		$_SESSION = array();

		// Before that WordPress hasn't asked yet who it is, and will find nobody. Other plugins don't expect an answer so early.
		if ( did_action( 'init' ) || isset( $GLOBALS['current_user'] ) ) {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Frees cached posts, post meta, and terms without wiping alloptions/notoptions when no external object cache is active.
	 */
	public static function flush_post_runtime_cache(): void {
		if ( ! function_exists( 'wp_cache_supports' ) || ! wp_cache_supports( 'flush_runtime' ) ) {
			return;
		}

		if ( wp_using_ext_object_cache() ) {
			wp_cache_flush_runtime();
			return;
		}

		if ( function_exists( 'wp_cache_flush_group' ) && wp_cache_supports( 'flush_group' ) ) {
			$groups = array( 'posts', 'post_meta', 'terms', 'term_meta' );

			foreach ( get_taxonomies() as $taxonomy ) {
				$groups[] = "{$taxonomy}_relationships";
			}

			foreach ( $groups as $group ) {
				wp_cache_flush_group( $group );
			}

			return;
		}

		wp_cache_flush_runtime();
	}

	/**
	 * Whether a statement only reads, as far as one can tell by looking at it. It keeps shortcodes that write something down when
	 * they are shown from doing so here. It doesn't know what functions in the database do, so it is no protection against somebody
	 * who can choose the statement.
	 */
	public static function is_read_only_sql( string $sql ): bool {
		$left = preg_replace_callback(
			self::NO_SQL,
			// A function can have its name in backticks, or in double quotes under ANSI_QUOTES.
			static fn ( array $found ) => $found[0][0] === '`' || ( isset( $found[1] ) && $found[1] !== '' )
				? ' ' . preg_replace( '/\W/', '_', substr( $found[0], 1, -1 ) ) . ' '
				: ' ',
			$sql
		);

		if ( $left === null ) {
			return false;
		}

		$left = trim( $left, " \t\r\n;" );

		// What is left of a quotation mark or a comment has no end, or the database carries it out.
		return strpbrk( $left, ";'\"`" ) === false
			&& ! str_contains( $left, '/*' )
			&& preg_match( self::READ_ONLY, $left ) === 1
			&& preg_match( self::FORBIDDEN_READ_CLAUSES, $left ) === 0;
	}

	/**
	 * Captures the complete host process state and returns a closure that restores it.
	 *
	 * @param Closure(): void $after_restore Called after globals and block callbacks are restored.
	 *
	 * @return Closure(): void
	 */
	public function remember( Closure $after_restore ): Closure {
		$world      = array_combine( self::WORLD, array_map( fn ( string $name ) => $GLOBALS[ $name ] ?? null, self::WORLD ) );
		$types      = WP_Block_Type_Registry::get_instance()->get_all_registered();
		$callbacks  = array_map( fn ( WP_Block_Type $type ) => $type->render_callback, $types );
		$sites      = count( $GLOBALS['_wp_switched_stack'] ?? array() );
		$user       = get_current_user_id();
		$locale     = determine_locale();
		$timezone   = date_default_timezone_get();
		$encoding   = mb_internal_encoding();
		$region     = self::region();
		$handler    = self::error_handler();
		$ex_handler = self::exception_handler();
		$err_level  = error_reporting(); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall -- Restored on exit.
		$cwd        = getcwd();
		$buffers    = ob_get_level();
		$headers    = headers_list();
		$status     = http_response_code();
		$display    = (string) ini_get( 'display_errors' );
		$seconds    = (int) ini_get( 'max_execution_time' );
		$had_rules  = array();

		if ( class_exists( 'WP_Style_Engine_CSS_Rules_Store', false ) ) {
			foreach ( \WP_Style_Engine_CSS_Rules_Store::get_stores() as $store_name => $store ) {
				$had_rules[ $store_name ] = array_flip( array_keys( $store->get_all_rules() ) );
			}
		}

		return static function () use ( $world, $types, $callbacks, $sites, $user, $locale, $timezone, $encoding, $region, $handler, $ex_handler, $err_level, $cwd, $buffers, $headers, $status, $display, $seconds, $had_rules, $after_restore ): void {
			// PHP itself comes first, because other plugins listen to what WordPress does after that.
			while ( ! in_array( self::error_handler(), array( $handler, null ), true ) ) {
				restore_error_handler();
			}

			while ( ! in_array( self::exception_handler(), array( $ex_handler, null ), true ) ) {
				restore_exception_handler();
			}

			error_reporting( $err_level ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting, PluginCheck.CodeAnalysis.PHPErrorReporting.DirectErrorReportingCall -- Restoring caller's level.

			if ( is_string( $cwd ) && getcwd() !== $cwd && is_dir( $cwd ) ) {
				chdir( $cwd ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chdir -- Restoring caller's working directory.
			}

			if ( self::region() !== $region ) {
				foreach ( array_combine( self::REGION, $region ) as $part => $name ) {
					// PHP takes no longer names. That can only be the one for all, where the parts differ, and they come after it.
					if ( strlen( $name ) < 255 ) {
						setlocale( $part, $name );
					}
				}
			}

			// With another encoding the index would read no letters but those from a to z.
			mb_internal_encoding( $encoding );
			date_default_timezone_set( $timezone ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.timezone_change_date_default_timezone_set -- To what WordPress had.
			self::back_to_buffer( $buffers );
			self::set_limits( $display, $seconds );

			if ( ! headers_sent() && array( headers_list(), http_response_code() ) !== array( $headers, $status ) ) {
				// Unlike http_response_code() this also takes back what status_header() has set.
				header( 'X-Status: ', true, (int) $status );
				header_remove();
				array_map( fn ( string $header ) => header( $header, false ), $headers );
			}

			if ( class_exists( 'WP_Style_Engine_CSS_Rules_Store', false ) ) {
				if ( ! $had_rules ) {
					\WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
				} else {
					foreach ( \WP_Style_Engine_CSS_Rules_Store::get_stores() as $store_name => $store ) {
						$before = $had_rules[ $store_name ] ?? array();

						foreach ( array_keys( $store->get_all_rules() ) as $selector ) {
							if ( ! isset( $before[ $selector ] ) ) {
								$store->remove_rule( $selector );
							}
						}
					}
				}
			}

			foreach ( $world as $name => $value ) {
				$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- It is what WordPress had there.
			}

			foreach ( $types as $name => $type ) {
				$type->render_callback = $callbacks[ $name ];
			}

			$after_restore();

			for ( $i = count( $GLOBALS['_wp_switched_stack'] ?? array() ); $i > $sites; $i-- ) {
				restore_current_blog();
			}

			while ( determine_locale() !== $locale ) {
				if ( ! restore_previous_locale() ) {
					break;
				}
			}

			wp_set_current_user( $user );
			self::decide_again();
		};
	}

	/**
	 * Configures the isolated visitor rendering environment for one post.
	 *
	 * @param Closure(string, array<mixed>): mixed $on_refuse
	 */
	public function enter( WP_Post $post, Closure $on_refuse ): void {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- All of this is undone when the post is printed.
		error_clear_last();
		$seconds = (int) ini_get( 'max_execution_time' );
		// A warning of PHP is not text of the post.
		self::set_limits( '0', $seconds > 0 ? min( $seconds, self::MOST_SECONDS ) : self::MOST_SECONDS );
		ob_start();

		// The array has objects, so a hook that is added now would stay in them.
		$GLOBALS['wp_filter'] = array_map( fn ( mixed $hook ) => is_object( $hook ) ? clone $hook : $hook, $GLOBALS['wp_filter'] );
		// Isolate enqueued styles/scripts so blocks cannot leak handles or inline CSS into the host process.
		if ( isset( $GLOBALS['wp_styles'] ) && is_object( $GLOBALS['wp_styles'] ) ) {
			$GLOBALS['wp_styles'] = clone $GLOBALS['wp_styles'];
		}
		if ( isset( $GLOBALS['wp_scripts'] ) && is_object( $GLOBALS['wp_scripts'] ) ) {
			$GLOBALS['wp_scripts'] = clone $GLOBALS['wp_scripts'];
		}

		// Nothing that a theme or a plugin adds to every post, such as sharing buttons.
		$GLOBALS['wp_filter']['the_content'] = new WP_Hook();
		add_filter( 'the_content', 'do_blocks', 9 );
		add_filter( 'the_content', 'do_shortcode', 11 );

		$style_callbacks = array( ...self::STYLES, array( 'WP_Duotone', 'render_duotone_support' ) );

		foreach ( array( 'pre_render_block', 'render_block_data', 'render_block' ) as $hook ) {
			foreach ( $style_callbacks as $callback ) {
				$priority = has_filter( $hook, $callback );

				if ( $priority !== false ) {
					remove_filter( $hook, $callback, (int) $priority );
				}
			}
		}

		// WordPress refuses an empty statement, and whoever has sent it hears that it failed.
		add_filter( 'query', fn ( mixed $sql ) => self::is_read_only_sql( (string) $sql ) ? $sql : '', PHP_INT_MAX );

		// Fresh ForgetfulCache per post isolates both external caches (Redis/Memcached) and WP's in-memory cache.
		$cache = $GLOBALS['wp_object_cache'] ?? null;
		if ( is_object( $cache ) ) {
			$GLOBALS['wp_object_cache'] = new ForgetfulCache( $cache );
		}

		// Some plugins hide nothing from WP-Cron.
		add_filter( 'wp_doing_cron', '__return_false', PHP_INT_MAX );
		add_filter( 'content_control/protection_is_disabled', '__return_false', PHP_INT_MAX );
		self::decide_again();

		foreach ( self::REFUSED_HOOKS as $hook ) {
			// Also nothing that another plugin does there, such as sending the mail in its own way.
			$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
			add_filter( $hook, fn ( mixed ...$given ) => $on_refuse( $hook, $given ), 10, 3 );
		}

		$query                    = new WP_Query();
		$query->query             = array( 'p' => $post->ID );
		$query->query_vars        = $query->fill_query_vars( $query->query );
		$query->posts             = array( $post );
		$query->post              = $post;
		$query->post_count        = 1;
		$query->found_posts       = 1;
		$query->current_post      = 0;
		$query->in_the_loop       = true;
		$query->queried_object    = $post;
		$query->queried_object_id = $post->ID;
		$query->is_singular       = true;
		$query->is_page           = $post->post_type === 'page';
		$query->is_single         = ! $query->is_page;

		// Some blocks are only shown at some addresses of the site.
		$address = wp_make_link_relative( (string) get_permalink( $post ) );
		self::forget_sender();
		$_SERVER = array(
			'REQUEST_METHOD' => 'GET',
			'REQUEST_URI'    => $address,
			'QUERY_STRING'   => (string) wp_parse_url( $address, PHP_URL_QUERY ),
		) + $_SERVER;
		// A plugin that was loaded before this one may have opened the session of the sender.
		$_SESSION = array();

		$GLOBALS['wp_embed']     = $this->no_embeds;
		$GLOBALS['wp_query']     = $query;
		$GLOBALS['wp_the_query'] = $query;
		$GLOBALS['post']         = $post;
		$query->setup_postdata( $post );
		// phpcs:enable
	}

	public static function back_to_buffer( int $level ): void {
		for ( $i = ob_get_level(); $i > $level; $i-- ) {
			ob_end_clean();
		}

		for ( $i = ob_get_level(); $i < $level; $i++ ) {
			ob_start();
		}
	}

	/**
	 * Content Control keeps its decision whether it hides anything until the user is another one.
	 */
	private static function decide_again(): void {
		if ( function_exists( 'ContentControl\protection_is_disabled' ) ) {
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Only while it decides.
			$user                        = wp_get_current_user();
			$GLOBALS['current_user']     = new WP_User();
			$GLOBALS['current_user']->ID = -1;
			\ContentControl\protection_is_disabled();
			$GLOBALS['current_user'] = $user;
			// phpcs:enable
		}
	}

	/**
	 * @return list<string> What setlocale() has set.
	 */
	private static function region(): array {
		return array_map( fn ( int $part ) => (string) setlocale( $part, '0' ), self::REGION );
	}

	/**
	 * @return callable|null Who gets the warnings of PHP at this moment, if anybody.
	 */
	private static function error_handler(): ?callable {
		$handler = set_error_handler( null ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Only this tells which one it is.
		restore_error_handler();

		return $handler;
	}

	/**
	 * @return callable|null Who gets uncaught exceptions at this moment, if anybody.
	 */
	private static function exception_handler(): ?callable {
		$handler = set_exception_handler( null );
		restore_exception_handler();

		return $handler;
	}

	private static function set_limits( string $display_errors, int $seconds ): void {
		ini_set( 'display_errors', $display_errors ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed, Squiz.PHP.DiscouragedFunctions.Discouraged, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors -- Only while a post is printed.

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( $seconds ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- The same.
		}
	}
}
