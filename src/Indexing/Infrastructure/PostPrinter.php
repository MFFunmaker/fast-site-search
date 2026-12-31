<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use Error;
use IkesFastSiteSearch\Shared\Infrastructure\RiskyWork;
use Throwable;
use WP_Block_Patterns_Registry;
use WP_Block_Type;
use WP_Block_Type_Registry;
use WP_Embed;
use WP_Hook;
use WP_Post;
use WP_Query;
use WP_User;

/**
 * Prints posts as somebody sees them who is not logged in.
 *
 * This runs other people's code, which was made for a page that is shown once and not for many posts in one process. So each
 * post is printed in a world of its own: whatever happens to the hooks, the variables or the output of WordPress is undone
 * afterwards. Nothing gets into the database or a lasting object cache either: some code puts away what it has made, and the
 * next visitors would get it without what the index leaves out. When a block or shortcode fails, only its own text is
 * missing. When it ends PHP, the next process knows in which post, and doesn't print that one.
 */
final class PostPrinter {

	/** Seconds of computing for one post. Then PHP ends the process. */
	private const int MOST_SECONDS = 20;

	/** A block or shortcode that has ended PHP in so many posts is printed in no other. */
	private const int MOST_DEATHS = 3;

	/** The names of what PHP knows about the sender of a request. Whether it came by https, for example, is not about them. */
	private const string SENDER = '~^(?:HTTP_(?!.*(?:HOST|HTTPS|PORT|PROTO|SCHEME|SSL|VISITOR))|(?:CONTENT|GEOIP|MM|PHP_AUTH|REMOTE)_)~';

	/** The statements that change something in the database, as WordPress itself tells them from the others. */
	private const string CHANGES = '/^\s*(?:alter|create|delete|drop|insert|replace|truncate|update)\s/i';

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

	/** They only make styles for blocks. That takes WordPress longer than the text, and it would keep those of all posts. */
	private const array STYLES = array(
		'wp_render_block_states_support',
		'wp_render_block_style_variation_support_styles',
		'wp_render_elements_support_styles',
		'wp_render_layout_support_flag',
	);

	/** The post that is printed at this moment, in whichever printer. */
	private static ?WP_Post $post = null;

	/** @var array<string, int> How often an error has come out of a pattern, by its ID or name. */
	private static array $unfinished = array();

	/** @var list<int> Posts that another process was printing when it was ended from outside. One of them may be the reason. */
	private static array $suspects = array();

	/** @var array<int, true> Posts that are not printed, by ID. */
	private array $given_up = array();

	/** Whether each post has a note of its own. */
	private bool $one_by_one = true;

	/** @var list<string> Names of blocks and shortcodes that are not printed any more. */
	private array $dangerous = array();

	/** @var list<string> The blocks and shortcodes that run at this moment, each inside of the one before it. */
	private array $running = array();

	/** @var array<int, true> Which of them, by position, have shown another post. */
	private array $listing = array();

	/** @var Closure(): void Leaves the world of the post that is being printed. */
	private Closure $leave;

	/** The object cache in that world. Null when only its own functions know it. */
	private ?object $cache = null;

	private readonly WP_Embed $no_embeds;

	/**
	 * @param list<string>    $types       The post types that the index has.
	 * @param RiskyWork       $work        Notes which posts are being printed.
	 * @param Closure(): void $after_death Is called when a post has ended PHP, as the last thing that this process does.
	 */
	public function __construct(
		private readonly PrintedNames $names,
		private readonly array $types,
		private readonly RiskyWork $work,
		private readonly Closure $after_death,
	) {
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
	 * Whether what happens at this moment is only done to print a post for the index.
	 */
	public static function is_printing(): bool {
		return self::$post !== null;
	}

	/**
	 * Makes this request one of nobody in particular. Some sites show more to those who come from their office, for example.
	 */
	public static function forget_sender(): void {
		// Much code reads these two without asking whether they are there. Nobody has this address.
		$_SERVER = array(
			'HTTP_USER_AGENT' => 'WordPress',
			'REMOTE_ADDR'     => '192.0.2.1',
		) + array_diff_key( $_SERVER, array_flip( preg_grep( self::SENDER, array_keys( $_SERVER ) ) ) );

		$_GET     = array();
		$_POST    = array();
		$_COOKIE  = array();
		$_REQUEST = array();
	}

	/**
	 * @param array<int, array{cause: string, reason: string}> $given_up Posts that have ended PHP, as RiskyWork has them.
	 *
	 * @return list<string> The names of blocks and shortcodes that are printed in no post any more.
	 */
	public static function dangerous( array $given_up ): array {
		$deaths = array_count_values( array_filter( array_column( $given_up, 'cause' ) ) );

		return array_map( strval( ... ), array_keys( array_filter( $deaths, fn ( int $times ) => $times >= self::MOST_DEATHS ) ) );
	}

	/**
	 * @param array<int, array{cause: string, reason: string}> $given_up Posts that have ended PHP, as RiskyWork has them.
	 *
	 * @return array<int, string> Why they are not printed, for the owner of the site.
	 */
	public static function reasons( array $given_up ): array {
		$dangerous = self::dangerous( $given_up );
		$further   = __( 'It did this in three posts, so it is left out of all others too. When it is repaired, save these three and rebuild the index.', 'ikes-fast-site-search' );

		return array_map( fn ( array $one ) => $one['reason'] . ( in_array( $one['cause'], $dangerous, true ) ? " $further" : '' ), $given_up );
	}

	/**
	 * Has to be called before some posts are printed, and finish() after that.
	 *
	 * @param non-empty-list<int> $post_ids
	 */
	public function prepare( array $post_ids ): void {
		$interrupted = $this->work->interrupted();

		if ( count( $interrupted ) === 1 ) {
			$this->work->give_up( $interrupted[0], __( 'WordPress got stuck or was stopped while it read this post.', 'ikes-fast-site-search' ) );
		} elseif ( $interrupted ) {
			self::$suspects = $interrupted;
		}

		$given_up        = $this->work->given_up();
		$this->given_up  = array_fill_keys( array_keys( $given_up ), true );
		$this->dangerous = self::dangerous( $given_up );

		// One note for all of them saves much time, but it doesn't tell the next process which one it was.
		$this->one_by_one = count( $post_ids ) === 1 || array_intersect( $post_ids, self::$suspects );

		if ( ! $this->one_by_one ) {
			$this->work->begin( $post_ids );
		}

		// A post of a page builder can have megabytes in its custom fields, and WordPress would keep those of all posts.
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}

		$cache       = $GLOBALS['wp_object_cache'] ?? null;
		$this->cache = $cache && wp_using_ext_object_cache() ? new ForgetfulCache( $cache ) : $cache;

		_prime_post_caches( $post_ids, false );
	}

	/**
	 * @param array<string, string> $fields HTML by field name.
	 *
	 * @return array<string, string>|null The same, printed. Null when that is not possible with this post.
	 */
	public function print( int $post_id, array $fields ): ?array {
		$post = isset( $this->given_up[ $post_id ] ) ? null : get_post( $post_id );

		if ( ! $post ) {
			return null;
		}

		if ( $this->one_by_one ) {
			$this->work->begin( array( $post_id ) );
		}

		$this->leave = $this->remember();

		try {
			$this->enter( $post );

			return array_map( fn ( string $html ) => (string) apply_filters( 'the_content', $html ), $fields ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		} catch ( Throwable $error ) {
			// Not one of its blocks or shortcodes, but what a plugin does with each of them.
			self::complain( 'A filter', $error );

			return null;
		} finally {
			( $this->leave )();
		}
	}

	/**
	 * Has to be called when somebody has worked with the text of a post, and PHP still runs.
	 */
	public function went_well(): void {
		if ( $this->one_by_one ) {
			$this->work->end();
		}
	}

	/**
	 * Has to be called after the last post, or when nobody wants the rest of them.
	 */
	public function finish(): void {
		$this->work->end();
	}

	/**
	 * @return Closure(): void Has everything as it is now, whatever happens until then.
	 */
	private function remember(): Closure {
		$world     = array_combine( self::WORLD, array_map( fn ( string $name ) => $GLOBALS[ $name ] ?? null, self::WORLD ) );
		$types     = WP_Block_Type_Registry::get_instance()->get_all_registered();
		$callbacks = array_map( fn ( WP_Block_Type $type ) => $type->render_callback, $types );
		$sites     = count( $GLOBALS['_wp_switched_stack'] ?? array() );
		$locale    = determine_locale();
		$timezone  = date_default_timezone_get();
		$encoding  = mb_internal_encoding();
		$region    = self::region();
		$handler   = self::error_handler();
		$buffers   = ob_get_level();
		$headers   = headers_list();
		$status    = http_response_code();
		$display   = (string) ini_get( 'display_errors' );
		$seconds   = (int) ini_get( 'max_execution_time' );

		return function () use ( $world, $types, $callbacks, $sites, $locale, $timezone, $encoding, $region, $handler, $buffers, $headers, $status, $display, $seconds ): void {
			// PHP itself comes first, because other plugins listen to what WordPress does after that.
			while ( ! in_array( self::error_handler(), array( $handler, null ), true ) ) {
				restore_error_handler();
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

			foreach ( $world as $name => $value ) {
				$GLOBALS[ $name ] = $value; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- It is what WordPress had there.
			}

			foreach ( $types as $name => $type ) {
				$type->render_callback = $callbacks[ $name ];
			}

			self::$post    = null;
			$this->running = array();
			$this->listing = array();

			for ( $i = count( $GLOBALS['_wp_switched_stack'] ?? array() ); $i > $sites; $i-- ) {
				restore_current_blog();
			}

			while ( determine_locale() !== $locale ) {
				if ( ! restore_previous_locale() ) {
					break;
				}
			}

			wp_set_current_user( 0 );
			self::decide_again();
		};
	}

	/**
	 * Makes this process look like the one that shows a post to a visitor.
	 */
	private function enter( WP_Post $post ): void {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- All of this is undone when the post is printed.
		self::$post = $post;
		$seconds    = (int) ini_get( 'max_execution_time' );
		// A warning of PHP is not text of the post.
		self::set_limits( '0', $seconds > 0 ? min( $seconds, self::MOST_SECONDS ) : self::MOST_SECONDS );
		ob_start();

		// The array has objects, so a hook that is added now would stay in them.
		$GLOBALS['wp_filter'] = array_map( fn ( mixed $hook ) => is_object( $hook ) ? clone $hook : $hook, $GLOBALS['wp_filter'] );
		// Nothing that a theme or a plugin adds to every post, such as sharing buttons.
		$GLOBALS['wp_filter']['the_content'] = new WP_Hook();
		add_filter( 'the_content', 'do_blocks', 9 );
		add_filter( 'the_content', 'do_shortcode', 11 );

		foreach ( array( 'pre_render_block', 'render_block_data', 'render_block' ) as $hook ) {
			array_map( fn ( string $name ) => remove_filter( $hook, $name ), self::STYLES );
		}

		add_filter( 'pre_do_shortcode_tag', $this->shortcode( ... ), PHP_INT_MAX, 4 );
		add_filter( 'render_block', $this->keep_fields( ... ), PHP_INT_MIN, 2 );
		add_action( 'the_post', $this->note_listing( ... ) );
		add_filter( 'the_title', $this->without_others( ... ), PHP_INT_MAX, 2 );
		add_filter( 'get_the_excerpt', $this->without_others( ... ), PHP_INT_MAX, 2 );
		add_action( 'shutdown', $this->ended( ... ), PHP_INT_MIN, 0 );

		// WordPress refuses an empty statement, and whoever has sent it hears that it failed.
		add_filter( 'query', fn ( mixed $sql ) => preg_match( self::CHANGES, (string) $sql ) ? '' : $sql, PHP_INT_MAX );
		$GLOBALS['wp_object_cache'] = $this->cache;

		// Some plugins hide nothing from WP-Cron.
		add_filter( 'wp_doing_cron', '__return_false', PHP_INT_MAX );
		add_filter( 'content_control/protection_is_disabled', '__return_false', PHP_INT_MAX );
		self::decide_again();

		foreach ( array( 'pre_wp_mail', 'pre_http_request', 'wp_redirect', 'wp_die_handler' ) as $hook ) {
			// Also nothing that another plugin does there, such as sending the mail in its own way.
			$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
			add_filter( $hook, fn ( mixed ...$given ) => $this->refuse( $hook, $given ), 10, 3 );
		}

		foreach ( WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $type ) {
			if ( $type->is_dynamic() ) {
				$type->render_callback = $this->guarded( (string) $name, $type->render_callback );
			}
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
	 * What a shortcode gives instead of what WordPress would make of it.
	 *
	 * @param mixed                $given False, unless another plugin has something to give already.
	 * @param array<string>|string $attributes
	 * @param array<int, string>   $found What WordPress's regular expression has found.
	 */
	private function shortcode( mixed $given, string $name, array|string $attributes, array $found ): mixed {
		if ( $given !== false ) {
			return $given;
		}

		$content = $found[5] ?? null;
		$run     = function () use ( $name, $attributes, $content, $found ): mixed {
			$output = $found[1] . call_user_func( $GLOBALS['shortcode_tags'][ $name ], $attributes, $content, $name ) . $found[6];

			/** This filter is documented in wp-includes/shortcodes.php */
			return apply_filters( 'do_shortcode_tag', $output, $name, $attributes, $found ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own.
		};

		// Its attributes are read as they are in posts that nothing has to be printed for.
		return ( $this->prints( $name, self::has_text( $content ) ) ? $this->run( $name, $run ) : null ) ?? ' ' . PostText::shown_attributes( $found[3] ) . ' ';
	}

	/**
	 * What a block is printed with instead of its own function.
	 *
	 * @return Closure(mixed=, mixed=, mixed=): string|null Null for a block that is shown as it is stored.
	 */
	private function guarded( string $name, callable $callback ): ?Closure {
		if ( PrintedNames::is_stored( $name ) && ! $this->prints( $name ) ) {
			return null;
		}

		return function ( mixed $attributes = array(), mixed $content = '', mixed $block = null ) use ( $name, $callback ): string {
			// The patterns of WooCommerce are about its cart, and it has them in WP-CLI but not in WP-Cron.
			$is_of_a_shop = str_starts_with( (string) ( $attributes['slug'] ?? '' ), 'woocommerce/' );
			$is_a_pattern = $name === 'core/block' || $name === 'core/pattern';
			$run          = fn () => $is_a_pattern ? self::pattern( $callback, $attributes, $content, $block ) : call_user_func( $callback, $attributes, $content, $block );
			$text         = ! $is_of_a_shop && $this->prints( $name, self::has_text( $content ) ) ? $this->run( $name, $run ) : null;

			return $text ?? PostText::fields_of( $name, (array) $attributes );
		};
	}

	/**
	 * WordPress notes which patterns it is in the middle of, so that none shows itself. When an error comes out of one, that note
	 * stays, and all later posts would be without this pattern. So from then on WordPress gets it by another name.
	 *
	 * @param callable             $callback   WordPress's function.
	 * @param array<string, mixed> $attributes Of the block that shows the pattern.
	 */
	private static function pattern( callable $callback, array $attributes, mixed $content, mixed $block ): mixed {
		$name  = (string) ( $attributes['ref'] ?? $attributes['slug'] ?? '' );
		$times = self::$unfinished[ $name ] ?? 0;

		if ( $times && isset( $attributes['ref'] ) ) {
			// To WordPress "12.1" is the post 12.
			$attributes['ref'] = "$name.$times";
		} elseif ( $times ) {
			$attributes['slug'] = "$name.$times";
			register_block_pattern( $attributes['slug'], (array) WP_Block_Patterns_Registry::get_instance()->get_registered( $name ) );
		}

		try {
			return $callback( $attributes, $content, $block );
		} catch ( Throwable $error ) {
			self::$unfinished[ $name ] = $times + 1;
			throw $error;
		}
	}

	/**
	 * A block of a plugin that is turned off is shown as it is stored.
	 *
	 * @param array<string, mixed> $block
	 */
	private function keep_fields( mixed $content, array $block ): mixed {
		$name = (string) $block['blockName'];

		return WP_Block_Type_Registry::get_instance()->is_registered( $name ) ? $content : PostText::fields_of( $name, (array) $block['attrs'] ) . $content;
	}

	private function prints( string $name, bool $encloses = false ): bool {
		return ! in_array( $name, $this->dangerous, true ) && $this->names->prints( $name, $encloses );
	}

	/**
	 * Runs the code of a block or shortcode.
	 *
	 * @param Closure(): mixed $code
	 *
	 * @return string|null What it prints, or null when it fails or only shows other posts.
	 */
	private function run( string $name, Closure $code ): ?string {
		$position                   = count( $this->running );
		$this->running[ $position ] = $name;
		$hooks                      = $GLOBALS['wp_current_filter'];
		$buffers                    = ob_get_level();
		$text                       = null;
		ob_start();

		try {
			$given = (string) $code();

			// It may have left some open.
			for ( $i = ob_get_level(); $i > $buffers + 1; $i-- ) {
				ob_end_flush();
			}

			$text = ( ob_get_level() > $buffers ? ob_get_contents() : '' ) . $given;
		} catch ( Throwable $error ) {
			self::complain( self::shown( $name ), $error );
		}

		self::back_to_buffer( $buffers );
		$is_listing                   = isset( $this->listing[ $position ] );
		$this->running                = array_slice( $this->running, 0, $position );
		$this->listing                = array_filter( $this->listing, fn ( int $at ) => $at < $position, ARRAY_FILTER_USE_KEY );
		$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress doesn't leave its filters when an error comes through them.

		return $is_listing && ! $this->names->prints_other_posts( $name ) ? null : $text;
	}

	/**
	 * A block or shortcode goes through some posts. The index has them on their own, so their text is not that of this one.
	 */
	private function note_listing( mixed $post ): void {
		if ( $this->running && $this->is_another( $post ) ) {
			$this->listing[ array_key_last( $this->running ) ] = true;
		}
	}

	/**
	 * The title or excerpt of another post may stand next to text of this one, as in the layouts of page builders.
	 */
	private function without_others( mixed $text, mixed $post = null ): mixed {
		// Not empty, because many then show something like "no title" instead.
		return $this->running && $post && $this->is_another( get_post( $post ) ) && ! $this->names->prints_other_posts( end( $this->running ) ) ? ' ' : $text;
	}

	/**
	 * Whether it is a post that the index has on its own.
	 */
	private function is_another( mixed $post ): bool {
		return $post instanceof WP_Post && $post->ID !== self::$post?->ID && in_array( $post->post_type, $this->types, true );
	}

	/**
	 * Something has ended PHP while a post was printed. This is the first thing that WordPress does then.
	 */
	private function ended(): void {
		$post_id = (int) self::$post?->ID;
		$name    = (string) end( $this->running );
		$reason  = rtrim( strtok( self::fatal_error() ?? __( 'It stopped WordPress.', 'ikes-fast-site-search' ), "\n" ), '.' ) . '.';
		( $this->leave )();

		$this->work->give_up( $post_id, $name === '' ? $reason : self::shown( $name ) . ": $reason", $name );
		( $this->after_death )();
	}

	/**
	 * Ends what wants to send a mail, to ask another server, to go to another page or to show nothing but a message.
	 *
	 * @param array<mixed> $given What the filter gets.
	 */
	private function refuse( string $hook, array $given ): mixed {
		// Now it is WordPress that shows a message. In WP-CLI nothing else happens after that.
		if ( self::fatal_error() !== null ) {
			$this->ended();

			return apply_filters( $hook, ...$given ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's own.
		}

		// Not an exception: code that is prepared for one could keep a wrong answer, and show it to visitors later.
		throw new Error( "$hook doesn't work while a post is printed for the index." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- It is one of four names.
	}

	/**
	 * @return string|null Its message, when one has ended PHP.
	 */
	private static function fatal_error(): ?string {
		$error = error_get_last();

		return $error && ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ? $error['message'] : null;
	}

	/**
	 * Tells developers, who have WP_DEBUG on, why a text is missing.
	 */
	private static function complain( string $what, Throwable $error ): void {
		try {
			wp_trigger_error( __CLASS__, sprintf( '%s in post %d: %s', $what, self::$post?->ID, $error->getMessage() ) );
		} catch ( Throwable ) {
			// Some code makes an error of each warning. The index has to go on nevertheless.
			return;
		}
	}

	private static function has_text( mixed $html ): bool {
		return trim( wp_strip_all_tags( (string) $html ) ) !== '';
	}

	/**
	 * The name as people know it.
	 */
	private static function shown( string $name ): string {
		return str_contains( $name, '/' ) ? $name : "[$name]";
	}

	private static function back_to_buffer( int $level ): void {
		for ( $i = ob_get_level(); $i > $level; $i-- ) {
			ob_end_clean();
		}

		for ( $i = ob_get_level(); $i < $level; $i++ ) {
			ob_start();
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

	private static function set_limits( string $display_errors, int $seconds ): void {
		ini_set( 'display_errors', $display_errors ); // phpcs:ignore WordPress.PHP.IniSet.display_errors_Disallowed, Squiz.PHP.DiscouragedFunctions.Discouraged, PluginCheck.CodeAnalysis.PHPErrorReporting.IniDirectiveDisplay_errors -- Only while a post is printed.

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( $seconds ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- The same.
		}
	}
}
