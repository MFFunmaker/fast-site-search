<?php

namespace IkesFastSiteSearch\Indexing\WordPress;

/**
 * Notices when somebody changes who may read posts, and has all posts compared with the index. One rule can be about a
 * whole category or post type.
 *
 * Most membership plugins tell nobody that a rule has changed. But all of them write it to the database.
 *
 * What is put below another category or page may have the rules of that one from then on, and so may all that is below it.
 */
final class RuleWatcher {

	private bool $has_changed = false;

	/**
	 * @param non-empty-list<string> $rules Words of which each statement has one that changes a rule.
	 */
	public function __construct(
		private readonly array $rules,
		private readonly Worker $worker,
	) {}

	public function boot(): void {
		add_filter( 'query', $this->look_at( ... ) );
		// WordPress deletes custom fields by number, so their names are not in that statement.
		add_action( 'deleted_post_meta', $this->meta_deleted( ... ), 10, 3 );
		add_action( 'deleted_term_meta', $this->meta_deleted( ... ), 10, 3 );
		add_action( 'edited_term', $this->term_edited( ... ) );
		add_action( 'post_updated', $this->post_updated( ... ), 10, 3 );
		// Not at once, because the statement has yet to run.
		add_action( 'shutdown', $this->finish( ... ) );
	}

	private function look_at( mixed $sql ): mixed {
		if ( ! $this->has_changed && is_string( $sql ) && preg_match( '/^\s*(?:INSERT|REPLACE|UPDATE|DELETE|TRUNCATE)\b/i', $sql ) ) {
			$this->has_changed = (bool) array_filter( $this->rules, fn ( string $rule ) => str_contains( $sql, $rule ) );
		}

		return $sql;
	}

	private function meta_deleted( mixed $meta_ids = null, mixed $object_id = null, mixed $key = null ): void {
		$this->has_changed = $this->has_changed || in_array( $key, $this->rules, true );
	}

	private function term_edited(): void {
		$this->has_changed = true;
	}

	private function post_updated( mixed $post_id = null, mixed $after = null, mixed $before = null ): void {
		$this->has_changed = $this->has_changed || ( $after->post_parent ?? 0 ) !== ( $before->post_parent ?? 0 );
	}

	private function finish(): void {
		if ( $this->has_changed ) {
			$this->worker->compare_later();
		}
	}
}
