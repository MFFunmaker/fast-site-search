<?php

namespace IkesFastSiteSearch\Indexing\Application\Contracts;

/**
 * Lets the owner of the current site look after its index.
 */
interface IndexManagement {

	public function description(): IndexDescription;

	/**
	 * @return array<string, bool> Every post type that could be found, and whether it is.
	 */
	public function types(): array;

	/**
	 * @return list<string> The custom fields that the owner has added.
	 */
	public function meta_keys(): array;

	/**
	 * @return list<string> The taxonomies whose terms are indexed.
	 */
	public function taxonomies(): array;

	/**
	 * @return list<AddedField> The fields that other plugins add to posts.
	 */
	public function added_fields(): array;

	/**
	 * @return list<string> The names of all fields that the posts in the index have, but for custom fields that were removed since.
	 */
	public function fields(): array;

	/**
	 * Whether another plugin or the theme decides as well what is indexed.
	 */
	public function has_other_influence(): bool;

	/**
	 * @return list<string> The names of membership plugins on this site whose protected posts everybody finds by their text,
	 *     because the index can't tell which ones they are.
	 */
	public function unknown_memberships(): array;

	/**
	 * Chooses what is found. If that changes the index, a new one is made in the background.
	 *
	 * @param list<string> $left_out_types
	 * @param list<string> $meta_keys
	 */
	public function select( array $left_out_types, array $meta_keys ): void;

	/**
	 * Starts a new index. The present one answers searches until it is ready.
	 *
	 * @return bool False when another process is working on the index at this moment.
	 */
	public function rebuild(): bool;

	/**
	 * Does some of the work that waits, unless another process is at it.
	 *
	 * @param float $seconds About how long.
	 */
	public function work( float $seconds ): void;

	/**
	 * Signed WP-Cron trigger URL that lets the settings page poke background indexing without cookies.
	 */
	public function cron_url(): string;
}
