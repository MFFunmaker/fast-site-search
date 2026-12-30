<?php

namespace FastSiteSearch\Searching\WordPress;

use FastSiteSearch\Indexing\Application\Contracts\Field;
use WP_Query;

/**
 * A search that WP_Query is about to run: the parts of its SQL that ask for the words, so that they can be told from
 * the rest, and what is found instead.
 */
final class WordPressSearch {

	/** The conditions on the words, exactly as WordPress wrote them. */
	public readonly string $conditions;

	/** The order by relevance, or an empty string when the query has another. */
	public string $order = '';

	/** The whole statement, before other plugins see it. */
	public string $request = '';

	/** @var list<int>|null The posts of the page, when WordPress need not look for them any more. */
	public ?array $page = null;

	/** How many posts there are on all pages, when WordPress can't count them. */
	public ?int $total = null;

	/** Whether the original query had a LIMIT clause. */
	public bool $has_limits = false;

	public function __construct( string $conditions ) {
		$this->conditions = $conditions;
	}

	/**
	 * Whether it asks for something that the index can't tell: words next to each other, or words that must not be there.
	 */
	public function needs_exact_text( WP_Query $query ): bool {
		if ( $query->get( 'exact' ) || $query->get( 'sentence' ) || str_contains( $this->without_literals(), ' NOT LIKE ' ) ) {
			return true;
		}

		// WordPress splits a search at its spaces, except inside quotation marks. When there is nothing worth looking for, or
		// more than nine words, it takes the whole search as one, but nobody has asked for that.
		foreach ( (array) $query->get( 'search_terms' ) as $term ) {
			if ( $term !== $query->get( 's' ) && preg_match( '/\S\s+\S/', $term ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>|null The fields that it is limited to, or null when it searches all that WordPress would.
	 */
	public function fields(): ?array {
		$sql     = $this->without_literals();
		$columns = array(
			Field::TITLE   => 'post_title',
			Field::EXCERPT => 'post_excerpt',
			Field::CONTENT => 'post_content',
		);
		$used    = array_keys( array_filter( $columns, fn ( string $column ) => str_contains( $sql, ".$column LIKE " ) ) );

		return count( $used ) === count( $columns ) ? null : $used;
	}

	/**
	 * Conditions with single-quoted literals emptied so user search text can't mimic SQL fragments.
	 */
	private function without_literals(): string {
		return (string) preg_replace( "/'(?:[^'\\\\]|\\\\.|'')*'/", "''", $this->conditions );
	}
}
