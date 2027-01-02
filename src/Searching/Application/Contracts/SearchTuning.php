<?php

namespace IkesFastSiteSearch\Searching\Application\Contracts;

/**
 * Lets the owner of the current site set its search.
 */
interface SearchTuning {

	/**
	 * What fields are worth now.
	 *
	 * @param list<string> $fields
	 *
	 * @return array<string, float> By field.
	 */
	public function weights( array $fields ): array;

	/**
	 * What fields are worth when nobody has changed it.
	 *
	 * @param list<string> $fields
	 *
	 * @return array<string, float> By field.
	 */
	public function usual_weights( array $fields ): array;

	/**
	 * The most that a field can be worth.
	 */
	public function most(): int;

	/**
	 * @return list<list<string>> Sets of words that mean the same.
	 */
	public function synonyms(): array;

	/**
	 * @return list<string> The rules about what visitors don't find. LeftOut says how they are written.
	 */
	public function rules(): array;

	/**
	 * Whether another plugin or the theme changes these settings as well.
	 */
	public function has_other_influence(): bool;

	/**
	 * @param array<string, float|int> $weights  By field.
	 * @param list<list<string>>       $synonyms
	 * @param list<string>             $rules
	 *
	 * @return list<string> The words that can't be synonyms. If there are any, nothing is saved.
	 */
	public function save( array $weights, array $synonyms, array $rules ): array;

	/**
	 * Searches as visitors would if these settings were saved.
	 *
	 * @param array<string, float|int> $weights     By field.
	 * @param list<list<string>>       $synonyms
	 * @param list<string>             $types       The post types that can be found.
	 * @param list<string>             $rules
	 * @param bool                     $is_thorough Whether the posts are wanted as well that another weight of one of these
	 *     fields could bring to the top.
	 *
	 * @return Preview|null Null when the index doesn't answer this search.
	 */
	public function preview( string $search, array $weights, array $synonyms, array $types, array $rules, bool $is_thorough = false ): ?Preview;

	/**
	 * In how many posts each word is, in any of its forms.
	 *
	 * @param list<string> $words
	 *
	 * @return array<int|string, int>|null By word. Null as long as there is no index.
	 */
	public function posts_with( array $words ): ?array;
}
