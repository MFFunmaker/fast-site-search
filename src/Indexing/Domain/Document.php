<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * A post as the index reads it.
 */
final readonly class Document {

	/**
	 * @param string                $modified        When the post was last changed, as WordPress has it.
	 * @param array<string, string> $fields          Plain text by field name (Field).
	 * @param bool                  $is_members_only Whether only members may read it. Its fields are those that everybody sees.
	 * @param bool                  $is_complete     Whether that is all of it. What its blocks and shortcodes print can only be
	 *     read in the background.
	 * @param bool                  $is_postponed    Whether it is so long that it has to be read on its own. Then it has no fields.
	 * @param bool                  $is_kept_out     Whether another plugin keeps it out of searches. Then it has no fields either.
	 */
	public function __construct(
		public int $post_id,
		public string $type,
		public string $status,
		public string $modified,
		public array $fields,
		public bool $is_members_only = false,
		public bool $is_complete = true,
		public bool $is_postponed = false,
		public bool $is_kept_out = false,
	) {}
}
