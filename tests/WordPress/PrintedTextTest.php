<?php

/**
 * The index has the words that a visitor who is not logged in sees in a post's own content. So also those that only its
 * blocks and shortcodes print, and none that they hide.
 */

use IkesFastSiteSearch\Indexing\Infrastructure\PrintedNames;
use IkesFastSiteSearch\Indexing\WordPress\SharedTextWatcher;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

beforeEach(
	function () {
		$only_members = fn ( mixed $attributes, ?string $content ) => is_user_logged_in() ? do_shortcode( (string) $content ) : '<p>Please join</p>';

		add_shortcode( 'opening_hours', fn () => '<p>Monday until <b>noon</b></p>' );
		add_shortcode( 'vip', $only_members );
		add_shortcode( 'login_offer', $only_members );
		add_shortcode( 'box', fn ( array $attributes, ?string $content ) => '<h3>' . ( $attributes['title'] ?? '' ) . '</h3>' . do_shortcode( (string) $content ) );
		add_shortcode( 'latest_woods', fn () => '<p>Zebrawood</p>' );
		add_shortcode( 'loud', function (): void { echo '<p>Walnut</p>'; } );
		add_shortcode(
			'our_woods',
			function (): string {
				$woods = new WP_Query( array( 'post_type' => 'post', 'title' => 'Zebrawood' ) );
				$list  = '';

				while ( $woods->have_posts() ) {
					$woods->the_post();
					$list .= get_the_title() . get_the_content();
				}

				wp_reset_postdata();

				return "<p>Our woods $list</p>";
			}
		);

		register_block_type( 'acme/hours', array( 'render_callback' => fn ( array $attributes ) => '<p>Monday until ' . ( $attributes['until'] ?? 'noon' ) . '</p>' ) );
		register_block_type( 'acme/vip', array( 'render_callback' => $only_members ) );
		register_block_type( 'acme/login-offer', array( 'render_callback' => $only_members ) );
		register_block_type( 'acme/latest-woods', array( 'render_callback' => fn () => '<p>Zebrawood</p>' ) );
		register_block_type( 'acme/static', array() );
		register_block_type( 'acme/frame', array( 'render_callback' => fn ( array $attributes, string $content ) => $content ) );
		register_block_pattern( 'acme/hero', array( 'title' => 'Hero', 'content' => '<!-- wp:paragraph --><p>Walnut</p><!-- /wp:paragraph -->' ) );
		register_block_pattern( 'woocommerce/cart-empty-message', array( 'title' => 'Empty cart', 'content' => '<p>Zebrawood</p>' ) );
		register_post_meta( 'post', 'wood', array( 'show_in_rest' => true, 'single' => true, 'type' => 'string' ) );

		empty_site();
	}
);

afterEach(
	function () {
		array_map( remove_shortcode( ... ), array( 'opening_hours', 'vip', 'login_offer', 'box', 'latest_woods', 'loud', 'our_woods', 'extra' ) );
		array_map( unregister_block_type( ... ), array( 'acme/hours', 'acme/vip', 'acme/login-offer', 'acme/latest-woods', 'acme/static', 'acme/frame' ) );
		array_map( unregister_block_pattern( ... ), array( 'acme/hero', 'woocommerce/cart-empty-message' ) );
		unregister_post_meta( 'post', 'wood' );
	}
);

if ( ! function_exists( 'ContentControl\\protection_is_disabled' ) ) {
	require __DIR__ . '/../Fakes/content-control.php';
}

/**
 * A post, after its blocks and shortcodes were printed in the background.
 */
function a_printed_post( string $content, array $more = array() ): int {
	$id = a_post( 'Bench', $content, $more );

	if ( wp_next_scheduled( 'ikes_fast_site_search_work' ) ) {
		background_work();
	}

	expect( index()->waiting )->toBe( 0 );

	return $id;
}

function a_pattern( string $content, array $more = array() ): int {
	return a_post( 'Some pattern', $content, $more + array( 'post_type' => 'wp_block' ) );
}

/**
 * The block that shows a synced pattern.
 */
function shown( int $pattern, string $more = '' ): string {
	return "<!-- wp:block {\"ref\":$pattern$more} /-->";
}

/**
 * A search is content with some of its words when only a few posts have all of them.
 *
 * @return list<int> The posts that have every one of these words.
 */
function found_by_each( string $words ): array {
	return array_values( array_intersect( ...array_map( found( ... ), explode( ' ', $words ) ) ) );
}

/**
 * What the index has of a post, in short: the same for two posts with the same words, as often and in the same places.
 */
function entry_of( int $post_id ): string {
	global $wpdb;
	$number = json_decode( (string) get_option( 'ikes_fast_site_search_index' ), true )['live']['number'];

	return bin2hex( (string) $wpdb->get_var( "SELECT fingerprint FROM {$wpdb->prefix}ikes_fast_site_search_{$number}_posts WHERE post_id = $post_id" ) );
}

it( 'finds a post by what its blocks and shortcodes print', function ( Closure $content, string $found, ?string $not_found = null, array $more = array() ) {
	$id = a_printed_post( $content(), $more );

	expect( found_by_each( $found ) )->toBe( array( $id ) );

	if ( $not_found ) {
		expect( found( $not_found ) )->toBe( array() );
	}
} )->with( array(
	'a synced pattern'                   => array( fn () => '<p>Oak</p>' . shown( a_pattern( '<!-- wp:paragraph --><p>Walnut</p><!-- /wp:paragraph -->' ) ), 'oak walnut' ),
	'a pattern in a pattern'             => array( fn () => shown( a_pattern( '<p>Walnut</p>' . shown( a_pattern( '<p>Cherry</p>' ) ) ) ), 'walnut cherry' ),
	'a pattern of the theme'             => array( fn () => '<!-- wp:pattern {"slug":"acme/hero"} /-->', 'walnut' ),
	'footnotes'                          => array( fn () => '<p>Oak<sup data-fn="a1" class="fn"><a href="#a1" id="a1-link">1</a></sup></p><!-- wp:footnotes /-->', 'oak walnut', null, array( 'meta_input' => array( 'footnotes' => '[{"id":"a1","content":"Walnut"}]' ) ) ),
	'a paragraph with a custom field'    => array( fn () => '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"wood"}}}}} --><p>Zebrawood</p><!-- /wp:paragraph -->', 'walnut', 'zebrawood', array( 'meta_input' => array( 'wood' => 'Walnut' ) ) ),
	'a block of the site'                => array( fn () => '<!-- wp:acme/hours {"until":"midnight"} /-->', 'midnight', 'noon' ),
	'a shortcode'                        => array( fn () => '<p>Oak</p>[opening_hours]', 'oak noon' ),
	'a shortcode in a pattern'           => array( fn () => shown( a_pattern( 'Oak [opening_hours]' ) ), 'oak noon' ),
	'a shortcode in another one'         => array( fn () => '[box title="Walnut"]Oak [opening_hours][/box]', 'walnut oak noon' ),
	'a shortcode in a block'             => array( fn () => '<!-- wp:shortcode -->[opening_hours]<!-- /wp:shortcode -->', 'noon' ),
	'a shortcode that prints directly'   => array( fn () => 'Oak [loud]', 'oak walnut' ),
	'a shortcode in the excerpt'         => array( fn () => 'Oak', 'oak noon', null, array( 'post_excerpt' => 'Open [opening_hours]' ) ),
) );

it( 'finds a post by the text that it gives a synced pattern', function () {
	$pattern = a_pattern( '<!-- wp:paragraph {"metadata":{"name":"Offer","bindings":{"__default":{"source":"core/pattern-overrides"}}}} --><p>Zebrawood</p><!-- /wp:paragraph -->' );
	$changed = a_printed_post( shown( $pattern, ',"content":{"Offer":{"content":"Walnut"}}' ) );
	$same    = a_printed_post( shown( $pattern ) );

	expect( found( 'walnut' ) )->toBe( array( $changed ) )->and( found( 'zebrawood' ) )->toBe( array( $same ) );
} )->skip( fn () => version_compare( get_bloginfo( 'version' ), '6.6', '<' ), 'WordPress has this since 6.6.' );

it( 'does not find a post by what visitors do not see in it', function ( Closure $content, string $seen = 'oak' ) {
	$id = a_printed_post( $content() );

	expect( found( 'zebrawood' ) )->toBe( array() )->and( found_by_each( $seen ) )->toBe( array( $id ) );
} )->with( array(
	'text for members'                                => array( fn () => '<p>Oak</p>[vip]Zebrawood[/vip]', 'oak join' ),
	'the same in a pattern'                           => array( fn () => shown( a_pattern( '<p>Oak</p>[vip]Zebrawood[/vip]' ) ), 'oak join' ),
	'the same, in a shortcode with "login" in its name' => array( fn () => '<p>Oak</p>[login_offer]Zebrawood[/login_offer]', 'oak join' ),
	'a block for members'                             => array( fn () => '<p>Oak</p><!-- wp:acme/vip --><!-- wp:paragraph --><p>Zebrawood</p><!-- /wp:paragraph --><!-- /wp:acme/vip -->', 'oak join' ),
	'the same, with "login" in its name'              => array( fn () => '<p>Oak</p><!-- wp:acme/login-offer --><p>Zebrawood</p><!-- /wp:acme/login-offer -->', 'oak join' ),
	'a pattern that is only a draft'                  => array( fn () => '<p>Oak</p>' . shown( a_pattern( 'Zebrawood', array( 'post_status' => 'draft' ) ) ) ),
	'a pattern with a password'                       => array( fn () => '<p>Oak</p>' . shown( a_pattern( 'Zebrawood', array( 'post_password' => 'secret' ) ) ) ),
	'a pattern that is gone'                          => array( fn () => '<p>Oak</p>' . shown( 987654 ) ),
	'a shortcode in an attribute'                     => array( fn () => '<p title="[latest_woods]">Oak</p><a title="[box title=\'Zebrawood\']">Elm</a>', 'oak elm' ),
	'the settings of a block that nothing prints'     => array( fn () => '<!-- wp:gone/box {"text":"Zebrawood"} --><p>Oak</p><!-- /wp:gone/box -->' ),
	'what a shop says about an empty cart'            => array( fn () => '<p>Oak</p><!-- wp:pattern {"slug":"woocommerce/cart-empty-message"} /-->' ),
) );

it( 'does not find a post by a block that WordPress hides', function () {
	$id = a_printed_post( '<p>Oak</p><!-- wp:paragraph {"metadata":{"blockVisibility":false}} --><p>Zebrawood</p><!-- /wp:paragraph -->' );

	expect( found( 'zebrawood' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );
} )->skip( fn () => version_compare( get_bloginfo( 'version' ), '6.9', '<' ), 'WordPress has this since 6.9.' );

it( 'does not find a page by the other posts that it lists', function ( string $list ) {
	$other = a_post( 'Zebrawood', 'Zebrawood' );
	$id    = a_printed_post( "<p>Oak</p>$list" );

	expect( found( 'zebrawood' ) )->toBe( array( $other ) )->and( found( 'oak' ) )->toBe( array( $id ) );
} )->with( array(
	'a block of WordPress'                        => array( '<!-- wp:latest-posts /-->' ),
	'another block of WordPress'                  => array( '<!-- wp:query {"query":{"perPage":3,"postType":"post"}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->' ),
	'a shortcode that says so in its name'        => array( '[latest_woods]' ),
	'a block that says so in its name'            => array( '<!-- wp:acme/latest-woods /-->' ),
	'a shortcode that only shows it when it runs' => array( '[our_woods]' ),
	'the same, in another shortcode'              => array( '[box title="Walnut"][our_woods][/box]' ),
	'one that encloses no text'                   => array( '[latest_woods]<img src="a.jpg">[/latest_woods]' ),
) );

it( 'leaves out the titles and excerpts of other posts when they are shown next to its own text', function () {
	a_post( 'Zebrawood', '', array( 'post_excerpt' => 'Ebony' ) );
	add_shortcode(
		'extra',
		function (): string {
			$other = get_posts( array( 'title' => 'Zebrawood' ) )[0];
			$title = get_the_title( $other );

			return '<p>We like ' . ( $title ? $title : 'nothing' ) . get_the_excerpt( $other ) . '</p>' . get_the_title();
		}
	);
	hourly_check();

	expect( entry_of( a_printed_post( '[extra]' ) ) )->toBe( entry_of( a_printed_post( '<p>We like </p>Bench' ) ) );
} );

it( 'leaves out what the theme and other plugins add to every post', function () {
	with_filter(
		'the_content',
		fn ( string $html ) => "$html<p>Zebrawood</p>",
		function () {
			$id = a_printed_post( '<p>Oak</p>[opening_hours]' );
			expect( found( 'zebrawood' ) )->toBe( array() )->and( found_by_each( 'oak noon' ) )->toBe( array( $id ) );
		}
	);
} );

it( 'runs no shortcode in a custom field, because visitors may have written it', function () {
	with_filter(
		'ikes_fast_site_search_meta_keys',
		fn () => array( 'wood' ),
		function () {
			hourly_check();
			$id = a_printed_post( '[opening_hours]', array( 'meta_input' => array( 'wood' => 'Oak [loud]' ) ) );
			expect( found( 'walnut' ) )->toBe( array() )->and( found_by_each( 'oak noon' ) )->toBe( array( $id ) );
		}
	);
} );

it( 'knows by the name what is not the text of a post', function ( bool $prints, string ...$names ) {
	$rule = new PrintedNames();

	expect( array_filter( $names, fn ( string $name ) => $rule->prints( $name ) !== $prints ) )->toBe( array() );
} )->with( array(
	'its text'                => array( true, 'table', 'gallery', 'playlist', 'tablepress/table', 'acf', 'acf/hero', 'elementor-template', 'kadence/advancedheading', 'siteorigin-panels/layout-block', 'su_box', 'vc_custom_heading', 'members_access', 'poster', 'information', 'performance', 'cartoon' ),
	'other posts'             => array( false, 'products', 'recent_posts', 'display-posts', 'catlist', 'wp_sitemap_page', 'kadence/posts', 'tribe_events', 'learn_press_courses', 'bbp-forum-index', 'yoast/related-links', 'related', 'wcRecentProducts' ),
	'forms, carts, accounts'  => array( false, 'contact-form-7', 'contact_form', 'wpforms', 'gravityform', 'kadence/form', 'woocommerce_cart', 'woocommerce_checkout', 'woocommerce_my_account', 'searchform', 'wpmem_form', 'profilepress-login', 'profilepress-registration', 'newsletter_signup' ),
	'the way around the site' => array( false, 'yoast-seo/breadcrumbs', 'wcBreadcrumb', 'rank_math_breadcrumb', 'language-switcher', 'toc', 'yoast-seo/table-of-contents', 'polylang/navigation-language-switcher' ),
	'blocks of WordPress and WooCommerce' => array( false, 'core/latest-posts', 'core/query', 'core/navigation', 'core/calendar', 'core/image', 'core/paragraph', 'core/gallery', 'woocommerce/cart', 'woocommerce/product-collection', 'woocommerce/product-details' ),
	'their blocks with text from somewhere else' => array( true, 'core/block', 'core/pattern', 'core/footnotes' ),
) );

it( 'lets a site decide by the name', function ( bool $prints, string $name, string $content, bool $is_found ) {
	with_filter(
		'ikes_fast_site_search_prints',
		fn ( bool $by_default, string $asked ) => $asked === $name ? $prints : $by_default,
		function () use ( $content, $is_found ) {
			$other = a_post( 'Zebrawood' );
			$id    = a_printed_post( "<p>Oak</p>$content" );

			expect( found( 'zebrawood' ) )->toEqualCanonicalizing( $is_found ? array( $other, $id ) : array( $other ) )->and( found( 'oak' ) )->toBe( array( $id ) );
		}
	);
} )->with( array(
	'that a shortcode is printed'          => array( true, 'latest_woods', '[latest_woods]', true ),
	'that a block is printed'              => array( true, 'acme/latest-woods', '<!-- wp:acme/latest-woods /-->', true ),
	'that a block of WordPress is printed' => array( true, 'core/latest-posts', '<!-- wp:latest-posts /-->', true ),
	'that a list is printed'               => array( true, 'our_woods', '[our_woods]', true ),
	'that a shortcode is not printed'      => array( false, 'box', '[box]Zebrawood[/box]', false ),
	'that a block is not printed'          => array( false, 'acme/vip', '<!-- wp:acme/vip --><p>Zebrawood</p><!-- /wp:acme/vip -->', false ),
) );

it( 'reads all posts again when a site decides otherwise', function () {
	$id = a_printed_post( '<p>Oak</p>[latest_woods]' );

	with_filter(
		'ikes_fast_site_search_prints',
		fn ( bool $prints, string $name ) => $prints || $name === 'latest_woods',
		function () use ( $id ) {
			hourly_check();
			expect( found( 'zebrawood' ) )->toBe( array( $id ) );
		}
	);
} );

it( 'keeps brackets and blocks that WordPress shows as they are', function ( string $content, string $found ) {
	$id = a_printed_post( $content );

	expect( found_by_each( $found ) )->toBe( array( $id ) )->and( found( 'noon' ) )->toBe( array() );
} )->with( array(
	'brackets that are no shortcode' => array( 'He wrote [sic] oak', 'sic oak' ),
	'an escaped shortcode'           => array( 'Write [[opening_hours]] for oak', 'opening hours oak' ),
	'a shortcode of a plugin that is off' => array( '[gone_box]Walnut[/gone_box] oak', 'walnut oak' ),
	'a block comment without an end' => array( '<!-- wp:block {"ref":12 /--><p>Walnut</p><!-- wp:acme/hours <p>Oak</p>', 'walnut' ),
	'a block that is never closed'   => array( '<!-- wp:acme/static --><p>Walnut</p>[vip]<p>Oak</p>', 'walnut oak' ),
) );

it( 'reads what is printed when it is not UTF-8', function () {
	add_shortcode( 'extra', fn () => "<p>Caf\xe9 walnut</p>" );
	$id = a_printed_post( '<p>Oak</p>[extra]' );

	expect( found_by_each( 'oak walnut' ) )->toBe( array( $id ) );
} );

it( 'shows a pattern that contains itself once', function () {
	$pattern = a_pattern( '<p>Walnut</p>' );
	wp_update_post( array( 'ID' => $pattern, 'post_content' => '<p>Walnut</p>' . shown( $pattern ) ) );
	end_request();
	$id = a_printed_post( shown( $pattern ) );

	expect( found( 'walnut' ) )->toBe( array( $id ) );
} );

it( 'keeps no styles of the blocks that it prints, or those of all posts would fill the memory', function () {
	register_block_style( 'core/group', array( 'name' => 'fancy', 'label' => 'Fancy', 'style_data' => array( 'color' => array( 'text' => '#123456' ) ) ) );
	WP_Theme_JSON_Resolver::clean_cached_data();
	WP_Style_Engine_CSS_Rules_Store::remove_all_stores();
	$kept   = fn (): array => array_map( fn ( _WP_Dependency $style ) => $style->extra, wp_styles()->registered );
	$before = $kept();
	$groups = array_map(
		fn ( string $settings ) => "<!-- wp:group {{$settings}} --><div class=\"wp-block-group\"><p>Walnut</p></div><!-- /wp:group -->",
		array(
			'"style":{"elements":{"link":{"color":{"text":"#123456"}}}}',
			'"style":{"@mobile":{"color":{"text":"#123456"}}}',
			'"layout":{"type":"flex","justifyContent":"right"}',
			'"className":"is-style-fancy"',
		)
	);
	$id     = a_printed_post( shown( a_pattern( implode( '', $groups ) ) ) );
	unregister_block_style( 'core/group', 'fancy' );
	WP_Theme_JSON_Resolver::clean_cached_data();

	expect( found( 'walnut' ) )->toBe( array( $id ) )
		->and( WP_Style_Engine_CSS_Rules_Store::get_store( 'block-supports' )->get_all_rules() )->toBe( array() )
		->and( $kept() )->toBe( $before );
} );

it( 'counts no word twice', function ( string $printed, string $same ) {
	register_block_type( 'acf/hero', array( 'render_callback' => fn ( array $attributes ) => '<h3>' . $attributes['data']['headline'] . '</h3>', 'attributes' => array( 'data' => array( 'type' => 'object' ) ) ) );

	try {
		expect( entry_of( a_printed_post( $printed ) ) )->toBe( entry_of( a_printed_post( $same ) ) );
	} finally {
		unregister_block_type( 'acf/hero' );
	}
} )->with( array(
	'the attribute of a shortcode that is printed' => array( '[box title="Walnut"]Oak[/box]', '<h3>Walnut</h3>Oak' ),
	'the attribute of one that is not'             => array( '[latest_woods title="Walnut"]', 'Walnut' ),
	'the data of a block that is printed'          => array( '<!-- wp:acf/hero {"name":"acf/hero","data":{"headline":"Walnut","_headline":"field_1"}} /-->', '<h3>Walnut</h3>' ),
	'the data of a block that is not'              => array( '[opening_hours]<!-- wp:acf/gone {"name":"acf/gone","data":{"headline":"Walnut","_headline":"field_1"}} /-->', '<p>Monday until noon</p>Walnut' ),
) );

describe( 'a plugin that hides blocks', function () {
	beforeEach(
		function () {
			// Like Block Visibility and others: a setting that any block can have. One of its own blocks needs no setting.
			$this->hide = fn ( string $content, array $block ) => ( isset( $block['attrs']['onlyMembers'] ) || $block['blockName'] === 'acme/static' ) && ! is_user_logged_in() ? '' : $content;
			add_filter( 'render_block', $this->hide, 10, 2 );
			hourly_check();
		}
	);

	afterEach( fn () => remove_filter( 'render_block', $this->hide ) );

	it( 'hides them from searches too, also before anything is printed', function ( string $hidden ) {
		// In the admin the plugin does nothing.
		remove_filter( 'render_block', $this->hide );
		$id = a_post( 'Bench', "<p>Oak</p><!-- wp:paragraph {\"align\":\"center\"} --><p>Walnut</p><!-- /wp:paragraph -->$hidden" );
		expect( found( 'zebrawood' ) )->toBe( array() )->and( found_by_each( 'oak walnut' ) )->toBe( array( $id ) );

		add_filter( 'render_block', $this->hide, 10, 2 );
		background_work();
		expect( found( 'zebrawood' ) )->toBe( array() )->and( found_by_each( 'oak walnut' ) )->toBe( array( $id ) );
	} )->with( array(
		'by a setting' => array( '<!-- wp:group {"onlyMembers":true} --><div><!-- wp:paragraph --><p>Zebrawood</p><!-- /wp:paragraph --></div><!-- /wp:group -->' ),
		'by its name'  => array( '<!-- wp:acme/static --><p>Zebrawood</p><!-- /wp:acme/static -->' ),
		'by a shortcode that starts and ends in blocks of a plugin' => array( '<!-- wp:acme/start --><div>[vip]</div><!-- /wp:acme/start --><!-- wp:paragraph --><p>Zebrawood</p><!-- /wp:paragraph --><!-- wp:acme/end --><div>[/vip]</div><!-- /wp:acme/end -->' ),
	) );

	it( 'hides them also when it hides nothing from WP-Cron', function ( Closure $hides_nothing ) {
		remove_filter( 'render_block', $this->hide );

		$hide = fn ( string $content, array $block ) => isset( $block['attrs']['onlyMembers'] ) && ! $hides_nothing() ? '' : $content;
		$work = function () use ( $hides_nothing ) {
			expect( $hides_nothing() )->toBeTrue();
			a_printed_post( '<!-- wp:paragraph --><p>Oak</p><!-- /wp:paragraph --><!-- wp:paragraph {"onlyMembers":true} --><p>Zebrawood</p><!-- /wp:paragraph -->' );
			// Whatever WP-Cron does next, such as sending a newsletter to the members.
			expect( $hides_nothing() )->toBeTrue();
		};

		with_filter( 'wp_doing_cron', '__return_true', fn () => with_filter( 'render_block', $hide, $work ) );

		expect( found( 'oak' ) )->toHaveCount( 1 )->and( found( 'zebrawood' ) )->toBe( array() );
	} )->with( array(
		'because it asks WordPress' => array( fn () => wp_doing_cron() ),
		'like Content Control'      => array( fn () => \ContentControl\protection_is_disabled() ),
	) );

	it( 'has all posts read again when it is turned on or off', function () {
		remove_filter( 'render_block', $this->hide );
		hourly_check();
		$id = a_printed_post( '<!-- wp:paragraph {"onlyMembers":true} --><p>Zebrawood</p><!-- /wp:paragraph -->' );
		expect( found( 'zebrawood' ) )->toBe( array( $id ) );

		add_filter( 'render_block', $this->hide, 10, 2 );
		hourly_check();
		expect( found( 'zebrawood' ) )->toBe( array() );
	} );
} );

describe( 'right after a save', function () {
	it( 'finds a post by its own words, and by what it prints soon after', function () {
		$id = a_post( 'Bench', '<p>Oak</p>[opening_hours]' . shown( a_pattern( 'Walnut' ) ) );
		expect( found( 'oak' ) )->toBe( array( $id ) )->and( found( 'noon' ) )->toBe( array() )->and( index()->waiting )->toBe( 1 );

		background_work();
		expect( found_by_each( 'oak noon walnut' ) )->toBe( array( $id ) )->and( index()->waiting )->toBe( 0 );
	} );

	it( 'does not find it by text that may be hidden', function ( string $content, ?string $unknown = null ) {
		$callback = $unknown ? $GLOBALS['shortcode_tags'][ $unknown ] : null;

		// Some plugins have their shortcodes only outside of the admin.
		if ( $unknown ) {
			remove_shortcode( $unknown );
		}

		$id = a_post( 'Bench', "<p>Oak</p>$content" );

		if ( $unknown ) {
			add_shortcode( $unknown, $callback );
		}

		expect( found( 'zebrawood' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );

		background_work();
		expect( found( 'zebrawood' ) )->toBe( array() )->and( found_by_each( 'oak join' ) )->toBe( array( $id ) );
	} )->with( array(
		'in a shortcode'                             => array( '[vip]Zebrawood[/vip]' ),
		'in one that this request does not know'     => array( '[vip level="gold"]Zebrawood[/vip]', 'vip' ),
		'in a block'                                 => array( '<!-- wp:acme/vip --><p>Zebrawood</p><!-- /wp:acme/vip -->' ),
		'in brackets in a block'                     => array( '<!-- wp:acme/vip --><p>[Zebrawood] [vip]</p><!-- /wp:acme/vip -->' ),
		'in a block inside of another one'           => array( '<!-- wp:group --><div><!-- wp:acme/vip --><p>Zebrawood</p><!-- /wp:acme/vip --></div><!-- /wp:group -->' ),
		'in a shortcode that starts and ends in blocks' => array( '<!-- wp:acme/frame --><p>[vip level="gold"]</p><!-- /wp:acme/frame --><p>Zebrawood</p><!-- wp:group --><div><!-- wp:acme/frame --><p>[/vip]</p><!-- /wp:acme/frame --></div><!-- /wp:group -->' ),
	) );

	it( 'does not find it by text in a block that the admin does not know, but the rest of the site does', function () {
		$content = '<p>Oak</p><!-- wp:acme/vip --><p>Zebrawood</p><!-- /wp:acme/vip -->';
		$type    = unregister_block_type( 'acme/vip' );
		set_current_screen( 'edit-post' );

		try {
			$id = a_post( 'Bench', $content );
		} finally {
			unset( $GLOBALS['current_screen'] );
			register_block_type( $type );
		}

		expect( found( 'zebrawood' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );

		background_work();
		expect( found( 'zebrawood' ) )->toBe( array() )->and( found_by_each( 'oak join' ) )->toBe( array( $id ) );
	} );

	it( 'finds it by the text of a block that only the editor knows', function () {
		$id = a_post( 'Bench', '<!-- wp:acme/gone --><p>Oak</p><!-- /wp:acme/gone -->' );
		expect( found( 'oak' ) )->toBe( array( $id ) );

		background_work();
		expect( found( 'oak' ) )->toBe( array( $id ) );
	} );

	it( 'leaves nothing to do when a post prints nothing', function ( string $content ) {
		$id = a_post( 'Bench', $content );

		expect( found( 'oak' ) )->toBe( array( $id ) )
			->and( index()->waiting )->toBe( 0 )
			->and( wp_next_scheduled( 'ikes_fast_site_search_work' ) )->toBeFalse();
	} )->with( array(
		'plain text'                       => array( 'Oak [1]' ),
		'blocks of WordPress'              => array( '<!-- wp:heading {"level":3} --><h3>Oak</h3><!-- /wp:heading --><!-- wp:latest-posts /-->' ),
		'a shortcode that is not printed'  => array( 'Oak [latest_woods title="Walnut"]' ),
		'an image with a caption'          => array( '[caption width="5"]<img src="a.jpg"> Oak[/caption]' ),
	) );

	it( 'does not find it by a block that shows something else', function ( string $attributes ) {
		$id = a_post( 'Bench', "<p>Oak</p><!-- wp:paragraph $attributes --><p>Zebrawood</p><!-- /wp:paragraph -->" );

		expect( found( 'zebrawood' ) )->toBe( array() )->and( found( 'oak' ) )->toBe( array( $id ) );
	} )->with( array(
		'the text of a custom field'     => array( '{"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"wood"}}}}}' ),
		'nothing, because it is hidden'  => array( '{"metadata":{"blockVisibility":false}}' ),
	) );

	it( 'gives the same as an index that is made anew', function () {
		$content = '<p>Oak</p>[opening_hours][vip]Zebrawood[/vip]<!-- wp:acme/hours /-->' . shown( a_pattern( 'Walnut [box title="Cherry"]' ) );
		$id      = a_printed_post( $content );
		$before  = entry_of( $id );

		do_action( 'ikes_fast_site_search_reindex', $id );
		end_request();
		background_work();
		expect( entry_of( $id ) )->toBe( $before );

		delete_option( 'ikes_fast_site_search_index' );
		hourly_check();
		expect( entry_of( $id ) )->toBe( $before );
	} );
} );

it( 'makes no index anew by turns because WP-Cron and WP-CLI know different shortcodes', function () {
	$here     = fn (): array => json_decode( (string) get_option( 'ikes_fast_site_search_index' ), true )['live'];
	$with     = fn ( string ...$known ) => update_option( 'ikes_fast_site_search_index', preg_replace( '~"content:[^"]*"(,"content:[^"]*")*~', implode( ',', array_map( json_encode( ... ), $known ) ), (string) get_option( 'ikes_fast_site_search_index' ) ) );
	$cron     = $here()['influences'][0];
	$wp_cli   = 'content:cli:0-others';
	expect( $cron )->toStartWith( 'content:cron:' );

	// WP-CLI has made it.
	$with( $wp_cli );
	hourly_check();
	$number = $here()['number'];
	expect( $here()['influences'] )->toBe( array( $wp_cli, $cron ) );

	hourly_check();
	expect( $here()['number'] )->toBe( $number );

	// But when WP-Cron itself knows others than before, something has changed.
	$with( $wp_cli, 'content:cron:0-others' );
	hourly_check();
	expect( $here()['number'] )->toBeGreaterThan( $number )->and( $here()['influences'] )->toBe( array( $cron ) );
} );

describe( 'what is printed somewhere else', function () {
	it( 'changes in all posts that show it when a pattern changes', function ( Closure $change, string $found ) {
		$inner = a_pattern( 'Walnut' );
		$shown = array( a_printed_post( shown( $inner ) ), a_printed_post( shown( a_pattern( '<p>Oak</p>' . shown( $inner ) ) ) ) );
		$other = a_printed_post( '<p>Elm</p>' . shown( a_pattern( 'Pine' ) ) );
		// Making them were changes too.
		run_events();
		expect( found( 'walnut' ) )->toEqualCanonicalizing( $shown );

		$change( $inner );
		end_request();
		run_events();
		run_events();

		expect( found( 'walnut' ) )->toBe( array() )
			->and( $found === '' ? $shown : found_by_each( $found ) )->toEqualCanonicalizing( $shown )
			->and( found_by_each( 'elm pine' ) )->toBe( array( $other ) )
			->and( index()->waiting )->toBe( 0 );
	} )->with( array(
		'its text'          => array( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => 'Cherry' ) ), 'cherry' ),
		'it goes to the trash' => array( fn ( int $id ) => wp_trash_post( $id ), '' ),
		'it is deleted'     => array( fn ( int $id ) => wp_delete_post( $id, true ), '' ),
	) );

	it( 'changes with the theme, which has patterns of its own', function () {
		$id = a_printed_post( '<p>Oak</p><!-- wp:pattern {"slug":"acme/hero"} /-->' );
		unregister_block_pattern( 'acme/hero' );
		register_block_pattern( 'acme/hero', array( 'title' => 'Hero', 'content' => '<p>Cherry</p>' ) );
		do_action( 'switch_theme', 'Extra', wp_get_theme(), wp_get_theme() );
		end_request();
		run_events();

		expect( found( 'walnut' ) )->toBe( array() )->and( found_by_each( 'oak cherry' ) )->toBe( array( $id ) );
	} );

	it( 'changes when a table does', function ( string $content, string $event, array $tables, bool $is_read ) {
		$until = 'noon';
		$real  = $GLOBALS['shortcode_tags']['table'] ?? null;
		add_shortcode( 'table', function () use ( &$until ) { return $until; } );
		hourly_check();

		try {
			$id    = a_printed_post( $content );
			$until = 'midnight';
			do_action( "tablepress_event_$event", ...$tables );
			end_request();
			run_events();
			run_events();

			expect( found( 'midnight' ) )->toBe( $is_read ? array( $id ) : array() );
		} finally {
			// TablePress itself may be on the test site, and other tests need it.
			$real ? add_shortcode( 'table', $real ) : remove_shortcode( 'table' );
		}
	} )->with( array(
		'saved'                      => array( '[table id=5 /]', 'saved_table', array( '5' ), true ),
		'saved, with quotes'         => array( '[table id="price-list" /]', 'saved_table', array( 'price-list' ), true ),
		'saved, without a slash'     => array( '[table id=5]', 'saved_table', array( '5' ), true ),
		'saved, with other settings' => array( '[table class="wide" id=5 filter=true]', 'saved_table', array( '5' ), true ),
		'deleted'                    => array( '[table id=5 /]', 'deleted_table', array( '5' ), true ),
		'another number'             => array( '[table id=5 /]', 'changed_table_id', array( '6', '5' ), true ),
		'saved, on lines of its own' => array( "[table\n\tid=5\n\tfilter=true\n/]", 'saved_table', array( '5' ), true ),
		'saved, with some spaces'    => array( '[table id = 5 filter = true]', 'saved_table', array( '5' ), true ),
		'saved, with more spaces'    => array( '[table id = "5" /]', 'saved_table', array( '5' ), true ),
		'saved, with quotes of text' => array( '[table id=“5” /]', 'saved_table', array( '5' ), true ),
		'saved, copied from a page'  => array( '[table id=”5″ /]', 'saved_table', array( '5' ), true ),
		'another one is saved'       => array( '[table id=65 /]', 'saved_table', array( '5' ), false ),
	) );

	it( 'is looked for only a few times when many change at once, as in an import', function () {
		$until = 'noon';
		$real  = $GLOBALS['shortcode_tags']['table'] ?? null;
		add_shortcode( 'table', function () use ( &$until ) { return $until; } );
		hourly_check();

		try {
			$patterns = array_map( fn () => a_pattern( 'Walnut' ), range( 1, 30 ) );
			$ids      = array( a_printed_post( shown( $patterns[29] ) ), a_printed_post( '<!-- wp:tablepress/table {"id":"30"} /-->[table id=30 /]' ) );
			run_events();
			$until = 'midnight';
			array_map( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => 'Cherry' ) ), $patterns );
			array_map( fn ( int $id ) => do_action( 'tablepress_event_saved_table', (string) $id ), range( 1, 30 ) );
			end_request();
			expect( SharedTextWatcher::waiting() )->toBeLessThan( 15 );

			run_events();
			expect( found( 'cherry' ) )->toBe( array( $ids[0] ) )->and( found( 'midnight' ) )->toBe( array( $ids[1] ) )->and( index()->waiting )->toBe( 0 );
		} finally {
			// TablePress itself may be on the test site, and other tests need it.
			$real ? add_shortcode( 'table', $real ) : remove_shortcode( 'table' );
		}
	} );

	it( 'comes after the posts that somebody saves when many have to be read again', function () {
		$pattern = a_pattern( 'Walnut' );
		$posts   = array_map( fn ( int $i ) => wp_insert_post( array( 'post_title' => "Bench $i", 'post_content' => shown( $pattern ), 'post_status' => 'publish' ) ), range( 1, 60 ) );
		end_request();
		background_work();

		// Another process is busy all the time.
		$other = index_lock( new Database( another_connection() ) );
		expect( $other->acquire() )->toBeTrue();

		$change_pattern = function ( string $wood ) use ( $pattern ): void {
			wp_update_post( array( 'ID' => $pattern, 'post_content' => $wood ) );
			end_request();
			run_events();
		};

		$change_pattern( 'Cherry' );
		// Not even an import holds up what is saved after it.
		$imported = array_map( fn ( int $i ) => wp_insert_post( array( 'post_title' => "Shelf $i", 'post_status' => 'publish' ) ), range( 1, 60 ) );
		sleep( 1 );
		rename_post( $posts[0], 'Chair' );
		$new = a_post( 'Table' );
		array_map( $change_pattern, array( 'Elm', 'Pine' ) );
		$other->release();

		$read = array();
		$note = function ( array $post_ids ) use ( &$read ) { $read[] = $post_ids; return $post_ids; };
		with_filter( 'ikes_fast_site_search_post_ids', $note, fn () => background_work() );
		expect( $read[0] )->toHaveCount( 50 )->toContain( $posts[0], $imported[59], $new )->not->toContain( $posts[59] )
			->and( found( 'pine' ) )->toHaveCount( 60 )
			->and( index()->waiting )->toBe( 0 );
	} );

	it( 'is looked for without losing the events that somebody else asks WordPress for meanwhile', function ( bool $fails ) {
		array_map( fn () => a_pattern( 'Walnut' ), range( 1, 2 ) );
		wp_clear_scheduled_hook( 'ikes_fast_site_search_work' );
		$other_request = function ( string $sql ) use ( &$is_over ) {
			if ( ! $is_over && str_contains( $sql, 'post_content LIKE' ) ) {
				$is_over = true;
				ask_elsewhere_for_event( another_connection(), 'publish_future_post' );
			}

			return $sql;
		};

		with_filter( 'query', $other_request, $fails ? fn () => while_failing( '/post_content LIKE/', run_events( ... ) ) : run_events( ... ), 1 );
		wp_cache_flush();
		expect( $is_over )->toBeTrue()->and( wp_next_scheduled( 'publish_future_post' ) )->not->toBeFalse();
	} )->with( array(
		'it is found'      => false,
		'the database fails' => true,
	) );

	it( 'has a post printed once when several things in it have changed', function () {
		$times = 0;
		add_shortcode( 'extra', function () use ( &$times ) { $times++; return 'Elm'; } );
		hourly_check();
		$patterns = array_map( fn () => a_pattern( '<p>Walnut</p>' ), range( 1, 3 ) );
		$id       = a_printed_post( '[extra]' . implode( '', array_map( shown( ... ), $patterns ) ) );
		run_events();

		$times = 0;
		array_map( fn ( int $id ) => wp_update_post( array( 'ID' => $id, 'post_content' => '<p>Cherry</p>' ) ), $patterns );
		end_request();
		run_events();

		expect( found( 'cherry' ) )->toBe( array( $id ) )->and( found( 'walnut' ) )->toBe( array() )->and( $times )->toBe( 1 );
	} );

	it( 'changes when a plugin says so', function () {
		$until = 'noon';
		add_shortcode( 'extra', function () use ( &$until ) { return $until; } );
		hourly_check();
		$id    = a_printed_post( '[extra]' );
		$until = 'midnight';

		do_action( 'ikes_fast_site_search_reindex', $id );
		end_request();
		background_work();
		expect( found( 'midnight' ) )->toBe( array( $id ) );
	} );

	it( 'changes when a plugin with a shortcode is turned on or off', function () {
		$id = a_printed_post( 'Oak [extra]Walnut[/extra]' );
		expect( found( 'walnut' ) )->toBe( array( $id ) );

		add_shortcode( 'extra', fn () => 'Cherry' );
		do_action( 'activated_plugin', 'extra/extra.php', false );
		background_work();
		expect( found( 'walnut' ) )->toBe( array() )->and( found( 'cherry' ) )->toBe( array( $id ) );

		remove_shortcode( 'extra' );
		do_action( 'deactivated_plugin', 'extra/extra.php', false );
		background_work();
		expect( found( 'walnut' ) )->toBe( array( $id ) )->and( found( 'cherry' ) )->toBe( array() );
	} );
} );
