<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Shared\Infrastructure\Database;

/**
 * The condition that a row of WordPress's posts table meets when it belongs to a corpus. A post with a password does not,
 * because results would give its text away.
 */
final readonly class SearchablePosts {

	/** With placeholders for wpdb::prepare(). The table is called p. */
	public string $condition;

	/** The same without the password, so that the database can answer it from an index of WordPress. */
	public string $rough_condition;

	/** @var list<string> The values for them. */
	public array $values;

	public function __construct( Corpus $corpus ) {
		if ( ! $corpus->types || ! $corpus->statuses ) {
			$this->condition       = '1 = 0';
			$this->rough_condition = $this->condition;
			$this->values          = array();
			return;
		}

		$this->rough_condition = 'p.post_type IN (' . Database::marks( $corpus->types, '%s' ) . ') AND p.post_status IN (' . Database::marks( $corpus->statuses, '%s' ) . ')';
		$this->condition       = "$this->rough_condition AND p.post_password = ''";
		$this->values          = array( ...$corpus->types, ...$corpus->statuses );
	}
}
