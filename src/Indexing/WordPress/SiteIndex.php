<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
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
		$names  = array_map( fn ( IndexedField $field ) => $field->name, ( $this->reader )()?->fields() ?? array() );
		$wanted = array_map( Field::meta( ... ), ( new WordPressCorpus( $this->selections->current() ) )->current()->meta_keys );

		// A custom field that was just removed is there until the next index is ready.
		return array_values( array_filter( $names, fn ( string $name ) => ! Field::is_meta( $name ) || in_array( $name, $wanted, true ) ) );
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
		// Nobody can choose a post type while the plugin that has made it is off, so it stays as it was.
		$absent = array_diff( $this->selections->current()->left_out_types, WordPressCorpus::searchable_types() );

		if ( ( $this->select_content )( new Selection( array( ...$left_out_types, ...$absent ), $meta_keys ) ) ) {
			$this->worker->start_over();
		}
	}

	public function rebuild(): bool {
		return $this->worker->start_over();
	}

	public function work( float $seconds ): void {
		if ( MembersOnly::is_active() ) {
			// Some membership plugins say that nothing is protected when they are asked in the admin or by its scripts.
			$this->worker->continue_later();

			return;
		}

		wp_raise_memory_limit( 'admin' );
		$this->worker->work( $seconds );
	}

	public function cron_url(): string {
		return $this->worker->cron_url();
	}
}
