<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use DateTimeImmutable;
use IkesFastSiteSearch\Searching\Domain\Rule;
use IkesFastSiteSearch\Shared\Infrastructure\Cache;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * The posts that visitors don't find because the owner has left them out, by rules or one by one.
 *
 * Every search asks the site itself which ones these are, and the index knows nothing of them. So a rule works the moment it is
 * saved, however many posts it is about. A post gets too old without anybody having to notice, and when a category or a page
 * gets another place, its posts are left out or found again with the next search.
 *
 * One of these is for one search, because it remembers what it has asked.
 */
final class PostsLeftOut {

	/** The custom field that a post has when it was left out by itself. It starts with "_", so WordPress shows it nowhere. */
	public const string SINGLE = '_ikes_fast_site_search_left_out';

	/** So deep no site has its pages. Ends a circle, in which two pages are below each other. */
	private const int DEEPEST = 50;

	/** @var array<string, list<Rule>> By kind. */
	private readonly array $rules;

	/** @var array<int, true>|null The posts that were left out one by one, as keys. */
	private ?array $single = null;

	/** @var list<list<int>>|null The pages that are named in a rule, then those right below them, and so on. */
	private ?array $pages = null;

	/** @var array<int, true>|null All of these, as keys. */
	private ?array $listed = null;

	/** @var list<int>|null The terms that are named in a rule, with all below them, as the table of relationships has them. */
	private ?array $terms = null;

	/** @var list<PostFilter>|null Each gives posts that are left out. */
	private ?array $filters = null;

	/**
	 * @param list<Rule>        $rules
	 * @param DateTimeImmutable $now              In the time of the site.
	 * @param bool              $has_single_posts Whether those are meant too that were left out one by one.
	 */
	public function __construct(
		private readonly Database $db,
		private readonly wpdb $wpdb,
		array $rules,
		private readonly DateTimeImmutable $now,
		private readonly bool $has_single_posts = true,
	) {
		$by_kind = array();

		foreach ( $rules as $rule ) {
			$by_kind[ $rule->kind ][] = $rule;
		}

		$this->rules = $by_kind;
	}

	/**
	 * @template T
	 *
	 * @param array<int, T> $posts By ID.
	 *
	 * @return array<int, T> The others, in the same order.
	 */
	public function without( array $posts ): array {
		if ( $this->listed() ) {
			$posts = array_diff_key( $posts, $this->listed() );
		}

		foreach ( $this->filters() as $filter ) {
			$posts = array_diff_key( $posts, $filter->keep( $posts ) );
		}

		return $posts;
	}

	/**
	 * What a statement about the posts table needs so that it gives none of them. It is short however many they are.
	 *
	 * @return string Starting with "AND", or an empty string when nothing is left out.
	 */
	public function condition(): string {
		$left_out = $this->left_out();

		return $left_out === '' ? '' : " AND NOT ( $left_out )";
	}

	/**
	 * What is another one when other posts are left out, as long as the same posts have the same terms and dates.
	 */
	public function signature(): string {
		$left_out = $this->left_out();

		return $left_out === '' ? '' : md5( $left_out . implode( ',', array_keys( $this->listed() ) ) );
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $statuses
	 *
	 * @return int How many posts without a password these are.
	 */
	public function count( array $types, array $statuses ): int {
		$left_out = $this->left_out();

		return $left_out === '' || ! $types || ! $statuses ? 0 : (int) $this->db->value( "SELECT COUNT(*) {$this->published( $types, $statuses )} AND ( $left_out )", array( ...$types, ...$statuses ) );
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $statuses
	 *
	 * @return list<int> The newest of them.
	 */
	public function newest( array $types, array $statuses, int $most ): array {
		$left_out = $this->left_out();

		return $left_out === '' ? array() : $this->newest_with( "AND ( $left_out )", $types, $statuses, $most );
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $statuses
	 *
	 * @return list<int> The newest posts without a password that are none of them.
	 */
	public function newest_others( array $types, array $statuses, int $most ): array {
		return $this->newest_with( $this->condition(), $types, $statuses, $most );
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $statuses
	 *
	 * @return list<int>
	 */
	private function newest_with( string $condition, array $types, array $statuses, int $most ): array {
		$posts = $this->wpdb->posts;

		return ! $types || ! $statuses ? array() : array_map(
			intval( ... ),
			$this->db->column( "SELECT $posts.ID {$this->published( $types, $statuses )} $condition ORDER BY $posts.post_date DESC, $posts.ID DESC LIMIT %d", array( ...$types, ...$statuses, $most ) )
		);
	}

	/**
	 * @param list<string> $types
	 * @param list<string> $statuses
	 */
	private function published( array $types, array $statuses ): string {
		$posts = $this->wpdb->posts;

		return "FROM $posts WHERE $posts.post_type IN (" . Database::marks( $types, '%s' ) . ") AND $posts.post_status IN (" . Database::marks( $statuses, '%s' ) . ") AND $posts.post_password = ''";
	}

	/**
	 * @return string The conditions that they meet, of which one is enough. Empty when nothing is left out.
	 */
	private function left_out(): string {
		$posts      = $this->wpdb->posts;
		$conditions = array();

		if ( $this->single() ) {
			$conditions[] = "$posts.ID IN ( SELECT post_id FROM {$this->wpdb->postmeta} WHERE meta_key = '" . self::SINGLE . "' )";
		}

		if ( $this->terms() ) {
			// WordPress keeps what a statement has found until a post changes. With this it also notices when a post gets a term.
			$version      = str_replace( '*/', '', Cache::terms_version() );
			$conditions[] = "$posts.ID IN ( SELECT object_id FROM {$this->wpdb->term_relationships} WHERE term_taxonomy_id IN (" . implode( ',', $this->terms() ) . ") /* $version */ )";
		}

		if ( isset( $this->rules[ Rule::OLDER ] ) ) {
			$conditions[] = $this->too_old();
		}

		if ( $this->pages() ) {
			$above        = implode( ',', $this->pages()[0] );
			$conditions[] = "$posts.ID IN ($above)";

			// Media belong to the page that they were uploaded to, but that is not what people call below it.
			foreach ( array_slice( $this->pages(), 1 ) as $depth => $pages ) {
				$conditions[] = "$posts.post_parent IN ($above) AND $posts.post_type <> 'attachment'";
				$above        = "SELECT above_$depth.ID FROM $posts above_$depth WHERE above_$depth.post_parent IN ($above)";
			}
		}

		return implode( ' OR ', array_map( fn ( string $condition ) => "( $condition )", $conditions ) );
	}

	private function too_old(): string {
		$posts = $this->wpdb->posts;
		// From the start of the day, so that all searches of a day have the same conditions and can be kept in an object cache.
		$today = $this->now->setTime( 0, 0 );

		return implode(
			' OR ',
			array_map(
				fn ( Rule $rule ) => "( $posts.post_type = '$rule->type' AND $posts.post_date < '{$today->modify( "-$rule->number years" )->format( 'Y-m-d H:i:s' )}' )",
				$this->rules[ Rule::OLDER ]
			)
		);
	}

	/**
	 * @return list<PostFilter>
	 */
	private function filters(): array {
		if ( $this->filters !== null ) {
			return $this->filters;
		}

		$this->filters = array();
		$version       = Cache::using_external() ? Cache::results_version() : null;

		foreach ( Database::portions( $this->terms() ) as $portion ) {
			$this->filters[] = new PostFilter( $this->db, 'object_id', $this->wpdb->term_relationships, 'term_taxonomy_id IN (' . implode( ',', $portion ) . ')', $version === null ? null : $version . ':' . Cache::terms_version() );
		}

		if ( isset( $this->rules[ Rule::OLDER ] ) ) {
			$this->filters[] = new PostFilter( $this->db, "{$this->wpdb->posts}.ID", $this->wpdb->posts, $this->too_old(), $version );
		}

		return $this->filters;
	}

	/**
	 * @return array<int, true>
	 */
	private function listed(): array {
		return $this->listed ??= $this->single() + array_fill_keys( array_merge( ...$this->pages() ), true );
	}

	/**
	 * @return array<int, true>
	 */
	private function single(): array {
		return $this->single ??= $this->has_single_posts
			? array_fill_keys( array_map( intval( ... ), $this->db->column( 'SELECT post_id FROM %i WHERE meta_key = %s', array( $this->wpdb->postmeta, self::SINGLE ) ) ), true )
			: array();
	}

	/**
	 * @return list<int>
	 */
	private function terms(): array {
		if ( $this->terms !== null ) {
			return $this->terms;
		}

		$this->terms = array();
		$named       = array_column( $this->rules[ Rule::TERM ] ?? array(), 'number' );

		if ( ! $named ) {
			return $this->terms;
		}

		$with_children = $named;

		// The plugin that has made a taxonomy may be off. Then WordPress knows no children, but the term itself still counts.
		foreach ( $this->db->rows( 'SELECT term_id, taxonomy FROM %i WHERE term_id IN (' . Database::marks( $named, '%d' ) . ')', array( $this->wpdb->term_taxonomy, ...$named ) ) as $term ) {
			$children = get_term_children( (int) $term['term_id'], (string) $term['taxonomy'] );
			array_push( $with_children, ...( is_array( $children ) ? array_map( intval( ... ), $children ) : array() ) );
		}

		foreach ( Database::portions( array_values( array_unique( $with_children ) ) ) as $portion ) {
			$ids = implode( ',', $portion );
			array_push( $this->terms, ...array_map( intval( ... ), $this->db->column( "SELECT term_taxonomy_id FROM %i WHERE term_id IN ($ids) ORDER BY term_taxonomy_id", array( $this->wpdb->term_taxonomy ) ) ) );
		}

		return $this->terms;
	}

	/**
	 * @return list<list<int>> Empty when no rule is about a page.
	 */
	private function pages(): array {
		if ( $this->pages !== null ) {
			return $this->pages;
		}

		$this->pages = array();
		$next        = array_column( $this->rules[ Rule::BELOW ] ?? array(), 'number' );
		$seen        = array_fill_keys( $next, true );

		for ( $depth = 0; $next && $depth < self::DEEPEST; $depth++ ) {
			$this->pages[] = $next;
			$below         = array();

			foreach ( Database::portions( $next ) as $portion ) {
				$ids    = implode( ',', $portion );
				$below += array_fill_keys( array_map( intval( ... ), $this->db->column( "SELECT ID FROM %i WHERE post_parent IN ($ids) AND post_type NOT IN ( 'attachment', 'revision' )", array( $this->wpdb->posts ) ) ), true );
			}

			$next  = array_keys( array_diff_key( $below, $seen ) );
			$seen += $below;
		}

		return $this->pages;
	}
}
