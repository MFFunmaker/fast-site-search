<?php

namespace IkesFastSiteSearch\Searching\Infrastructure;

use Closure;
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

	/** So many bytes the numbers of pages or terms may have in a statement. More are described by what is above them. */
	private const int LONGEST_LIST = 2000;

	/** @var array<string, list<Rule>> By kind. */
	private readonly array $rules;

	/** @var array<int, true>|null The posts that were left out one by one, as keys. */
	private ?array $single = null;

	/** @var list<list<int>>|null The pages that are named in a rule, then those right below them, and so on. */
	private ?array $pages = null;

	/** @var array<int, true>|null All of these, as keys. */
	private ?array $listed = null;

	/** @var list<list<int>>|null The terms that are named in a rule, then those right below them, and so on. */
	private ?array $terms = null;

	/** @var list<int>|null All of these, as the table of relationships has them. */
	private ?array $listed_terms = null;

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
			$conditions[] = "$posts.ID IN ( SELECT object_id FROM {$this->wpdb->term_relationships} WHERE term_taxonomy_id IN ({$this->terms_in_sql()}) /* $version */ )";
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
				$above        = self::in_sql( $pages, "SELECT above_$depth.ID FROM $posts above_$depth WHERE above_$depth.post_parent IN ($above)" );
			}
		}

		return implode( ' OR ', array_map( fn ( string $condition ) => "( $condition )", $conditions ) );
	}

	/**
	 * The terms as the table of relationships has them.
	 */
	private function terms_in_sql(): string {
		$taxonomy   = $this->wpdb->term_taxonomy;
		$above      = implode( ',', $this->terms()[0] );
		$conditions = array( "term_id IN ($above)" );

		foreach ( array_slice( $this->terms(), 1 ) as $depth => $terms ) {
			$conditions[] = "parent IN ($above)";
			$above        = self::in_sql( $terms, "SELECT above_$depth.term_id FROM $taxonomy above_$depth WHERE above_$depth.parent IN ($above)" );
		}

		return self::in_sql( $this->listed_terms(), "SELECT term_taxonomy_id FROM $taxonomy WHERE " . implode( ' OR ', $conditions ) );
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return string The IDs, or when they are too many, the statement that finds them.
	 */
	private static function in_sql( array $ids, string $statement ): string {
		$list = implode( ',', $ids );

		return strlen( $list ) > self::LONGEST_LIST ? $statement : $list;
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

		// The posts that it is asked about get into the same statement, and need more than half of the room.
		foreach ( Database::portions( $this->listed_terms(), 10 ) as $portion ) {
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
	private function listed_terms(): array {
		if ( $this->listed_terms !== null ) {
			return $this->listed_terms;
		}

		$this->listed_terms = array();

		foreach ( Database::portions( array_merge( ...$this->terms() ) ) as $portion ) {
			$ids = implode( ',', $portion );
			array_push( $this->listed_terms, ...array_map( intval( ... ), $this->db->column( "SELECT term_taxonomy_id FROM %i WHERE term_id IN ($ids) ORDER BY term_taxonomy_id", array( $this->wpdb->term_taxonomy ) ) ) );
		}

		return $this->listed_terms;
	}

	/**
	 * @return list<list<int>> Empty when no rule is about a term that is still there.
	 */
	private function terms(): array {
		if ( $this->terms !== null ) {
			return $this->terms;
		}

		$named       = array_column( $this->rules[ Rule::TERM ] ?? array(), 'number' );
		$this->terms = array();
		$children    = array();

		if ( ! $named ) {
			return $this->terms;
		}

		$rows = $this->db->rows( 'SELECT term_id, taxonomy FROM %i WHERE term_id IN (' . Database::marks( $named, '%d' ) . ')', array( $this->wpdb->term_taxonomy, ...$named ) );

		// The plugin that has made a taxonomy may be off. Then WordPress knows no children, but the term itself still counts.
		foreach ( array_unique( array_column( $rows, 'taxonomy' ) ) as $taxonomy ) {
			$children += _get_term_hierarchy( $taxonomy );
		}

		// Not get_term_children(), which never ends in a circle.
		$this->terms = self::levels( array_map( intval( ... ), array_column( $rows, 'term_id' ) ), fn ( array $above ) => array_merge( ...array_values( array_intersect_key( $children, array_flip( $above ) ) ) ) );

		return $this->terms;
	}

	/**
	 * @return list<list<int>> Empty when no rule is about a page.
	 */
	private function pages(): array {
		if ( $this->pages !== null ) {
			return $this->pages;
		}

		$this->pages = self::levels(
			array_column( $this->rules[ Rule::BELOW ] ?? array(), 'number' ),
			function ( array $above ): array {
				$below = array();

				foreach ( Database::portions( $above ) as $portion ) {
					$ids = implode( ',', $portion );
					array_push( $below, ...$this->db->column( "SELECT ID FROM %i WHERE post_parent IN ($ids) AND post_type NOT IN ( 'attachment', 'revision' )", array( $this->wpdb->posts ) ) );
				}

				return $below;
			}
		);

		return $this->pages;
	}

	/**
	 * Goes down from some pages or terms to all below them. WordPress prevents that two are below each other, but an import
	 * doesn't. So each is there only once.
	 *
	 * @param list<int>                                       $named
	 * @param Closure( non-empty-list<int> ): list<int|string> $below Gives those right below some others.
	 *
	 * @return list<list<int>>
	 */
	private static function levels( array $named, Closure $below ): array {
		$levels = array();
		$seen   = array();
		$next   = array_fill_keys( $named, true );

		while ( $next ) {
			$level    = array_keys( $next );
			$levels[] = $level;
			$seen    += $next;
			$next     = array_diff_key( array_fill_keys( array_map( intval( ... ), $below( $level ) ), true ), $seen );
		}

		return $levels;
	}
}
