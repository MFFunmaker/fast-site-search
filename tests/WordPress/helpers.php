<?php

/**
 * An empty site with an empty index that is ready.
 */
function empty_site(): void {
	global $wpdb;

	foreach ( array( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships ) as $table ) {
		$wpdb->query( "DELETE FROM $table" );
	}

	$wpdb->query( "DELETE t, x FROM $wpdb->terms t JOIN $wpdb->term_taxonomy x USING ( term_id ) WHERE t.slug <> 'uncategorized'" );
	$wpdb->query( "DELETE FROM $wpdb->users WHERE user_login <> 'admin'" );
	wp_cache_flush();
	wp_set_current_user( 0 );
	_set_cron_array( array() );

	// Notes left by the test before are for posts that are gone.
	do_action( 'shutdown' );

	foreach ( array( 'terms', 'trigrams', 'fields', 'entries', 'postings', 'changes' ) as $table ) {
		$wpdb->query( "DELETE FROM {$wpdb->prefix}fast_site_search_$table" );
	}

	do_action( 'fast_site_search_index' );
	$wpdb->last_error = '';
}

/**
 * What happens when a request is over: the plugin indexes what the request changed.
 */
function end_request(): void {
	do_action( 'shutdown' );
}

/**
 * A post that is indexed, as if another request had saved it.
 */
function a_post( string $title, string $content = '', array $more = array() ): int {
	$id = wp_insert_post(
		wp_slash(
			$more + array(
				'post_title'   => $title,
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_date'    => '2020-01-01 00:00:00',
			)
		),
		true
	);

	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}

	end_request();

	return $id;
}

/**
 * @return list<int> Post IDs in order.
 */
function found( string $search, array $more = array() ): array {
	return array_map(
		intval( ... ),
		( new WP_Query(
			$more + array(
				's'              => $search,
				'fields'         => 'ids',
				'posts_per_page' => 100,
			)
		) )->posts
	);
}

/**
 * The same search, answered by WordPress itself.
 *
 * @return list<int>
 */
function found_by_wordpress( string $search, array $more = array() ): array {
	add_filter( 'fast_site_search_answers', '__return_false' );

	try {
		return found( $search, $more );
	} finally {
		remove_filter( 'fast_site_search_answers', '__return_false' );
	}
}

/**
 * Whether the index answers this query, and not WordPress.
 */
function is_answered( array $query ): bool {
	$is_answered = false;
	$listen      = function ( bool $answers ) use ( &$is_answered ) {
		return $is_answered = $answers;
	};

	add_filter( 'fast_site_search_answers', $listen );
	found( $query['s'] ?? 'cabinet', $query );
	remove_filter( 'fast_site_search_answers', $listen );

	return $is_answered;
}

/**
 * How many posts wait to be indexed, those set aside included.
 */
function waiting(): int {
	global $wpdb;

	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}fast_site_search_changes" );
}
