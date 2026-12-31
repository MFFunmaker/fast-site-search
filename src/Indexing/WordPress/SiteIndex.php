<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexDescription;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexManagement;
use IkesFastSiteSearch\Indexing\Application\Contracts\IndexReader;
use IkesFastSiteSearch\Indexing\Application\DescribeIndex;
use IkesFastSiteSearch\Indexing\Application\SelectContent;
use IkesFastSiteSearch\Indexing\Domain\Selection;
use IkesFastSiteSearch\Indexing\Domain\Selections;
use IkesFastSiteSearch\Indexing\Infrastructure\AddedFields;
use IkesFastSiteSearch\Indexing\Infrastructure\MembersOnly;
use IkesFastSiteSearch\Indexing\Infrastructure\WordPressCorpus;

/**
 * The index of the current site, for those who look after it.
 */
final readonly class SiteIndex implements IndexManagement {

	/**
	 * @param Closure(): DescribeIndex $describe_index
	 * @param Closure(): ?IndexReader  $reader Null as long as there is no index.
	 */
	public function __construct(
		private Closure $describe_index,
		private Closure $reader,
		private Selections $selections,
		private SelectContent $select_content,
		private Worker $worker,
	) {}

	public function description(): IndexDescription {
		return ( $this->describe_index )()();
	}

	public function types(): array {
		$types    = WordPressCorpus::searchable_types();
		$left_out = $this->selections->current()->left_out_types;

		return array_combine( $types, array_map( fn ( string $type ) => ! in_array( $type, $left_out, true ), $types ) );
	}

	public function meta_keys(): array {
		return $this->selections->current()->meta_keys;
	}

	public function taxonomies(): array {
		return ( new WordPressCorpus( $this->selections->current() ) )->current()->taxonomies;
	}

	public function added_fields(): array {
		return AddedFields::all();
	}

	public function fields(): array {
		return array_values( array_map( fn ( IndexedField $field ) => $field->name, ( $this->reader )()?->fields() ?? array() ) );
	}

	public function has_other_influence(): bool {
		return has_filter( 'ikes_fast_site_search_post_types' )
			|| has_filter( 'ikes_fast_site_search_taxonomies' )
			|| has_filter( 'ikes_fast_site_search_meta_keys' )
			|| has_filter( 'ikes_fast_site_search_post_ids' );
	}

	public function unknown_memberships(): array {
		return MembersOnly::unknown_here();
	}

	public function select( array $left_out_types, array $meta_keys ): void {
		if ( ( $this->select_content )( new Selection( $left_out_types, $meta_keys ) ) ) {
			$this->worker->start_over();
		}
	}

	public function rebuild(): bool {
		return $this->worker->start_over();
	}

	public function work( float $seconds ): void {
		$this->worker->work( $seconds );
	}

	public function cron_url(): string {
		return $this->worker->cron_url();
	}
}
