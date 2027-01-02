<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Application\Contracts\Preview;
use IkesFastSiteSearch\Searching\Application\Contracts\SearchTuning;
use IkesFastSiteSearch\Searching\Application\CountPosts;
use IkesFastSiteSearch\Searching\Application\PreviewSearch;
use IkesFastSiteSearch\Searching\Application\TuneSearch;
use IkesFastSiteSearch\Searching\Domain\Engine;
use IkesFastSiteSearch\Searching\Domain\PostsOfTypes;
use IkesFastSiteSearch\Searching\Domain\Rule;
use IkesFastSiteSearch\Searching\Domain\Synonyms;
use IkesFastSiteSearch\Searching\Domain\Tuning;
use IkesFastSiteSearch\Searching\Domain\Tunings;
use IkesFastSiteSearch\Searching\Infrastructure\PostsLeftOut;
use RuntimeException;
use WP_Query;

/**
 * The settings of the current site's search.
 */
final readonly class SiteTuning implements SearchTuning {

	/** So many results show whether the best ones are at the top. */
	private const int PREVIEWED = 8;

	/**
	 * @param Closure(): Analysis                 $analysis
	 * @param Closure(): TuneSearch               $tune_search
	 * @param Closure(): ?PreviewSearch           $preview_search Gives null as long as the site has no index.
	 * @param Closure(): ?CountPosts              $count_posts    The same.
	 * @param Closure(): list<string>             $types          The post types that visitors can find now.
	 * @param Closure( list<Rule> ): PostsLeftOut $left_out       What is left out by these rules, and one by one.
	 * @param list<string>                        $code_fields    Those with product numbers.
	 */
	public function __construct(
		private Tunings $tunings,
		private Closure $analysis,
		private Closure $tune_search,
		private Closure $preview_search,
		private Closure $count_posts,
		private Closure $types,
		private Closure $left_out,
		private array $code_fields,
	) {}

	public function weights( array $fields ): array {
		return self::worth( $this->tunings->current(), $fields );
	}

	public function usual_weights( array $fields ): array {
		return self::worth( $this->tunings->current()->untouched(), $fields );
	}

	public function most(): int {
		return Tuning::MOST;
	}

	public function synonyms(): array {
		return $this->tunings->current()->synonyms;
	}

	public function rules(): array {
		return array_column( $this->tunings->current()->rules, 'written' );
	}

	public function has_other_influence(): bool {
		// The last one takes away places to search in.
		return has_filter( 'ikes_fast_site_search_weights' ) || has_filter( 'ikes_fast_site_search_synonyms' ) || has_filter( 'post_search_columns' );
	}

	public function save( array $weights, array $synonyms, array $rules ): array {
		$tuning   = $this->tunings->current()->with( $weights, $synonyms, Rule::all( $rules ) );
		$unusable = ( $this->tune_search )()( $tuning );

		// WordPress says the same when the database has refused to store something as when nothing was new.
		if ( ! $unusable && $this->tunings->current() != $tuning ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- Two objects with the same in them.
			throw new RuntimeException( 'The database has not stored the settings of the search' );
		}

		return $unusable;
	}

	public function preview( string $search, array $weights, array $synonyms, array $types, array $rules, bool $is_thorough = false ): ?Preview {
		$preview_search = ( $this->preview_search )();

		if ( ! $preview_search ) {
			return null;
		}

		$query = $this->query( $search );
		$asked = new WordPressSearch( $query->conditions );

		// WordPress answers it.
		if ( $asked->needs_exact_text( $query ) ) {
			return null;
		}

		$analysis = ( $this->analysis )();
		$current  = $this->tunings->current();
		$changed  = $current->with( $weights, $synonyms, Rule::all( $rules ) );
		$engine   = fn ( Tuning $tuning ): Engine => $asked->limit( ( new SiteEngine( $tuning, $this->code_fields ) )->for( $query, $analysis ) );
		// The page doesn't name a custom field that was removed, but the index has it until there is a new one.
		$custom_fields = array_values( array_filter( array_map( strval( ... ), array_keys( $weights ) ), Field::is_meta( ... ) ) );

		try {
			return $preview_search(
				$search,
				$engine( $changed )->only_of_group( 'meta', $custom_fields ),
				$engine( $current ),
				new PostsOfTypes( $types, ( $this->left_out )( $changed->rules )->without( ... ) ),
				new PostsOfTypes( ( $this->types )(), ( $this->left_out )( $current->rules )->without( ... ) ),
				self::PREVIEWED,
				$is_thorough ? array_map( strval( ... ), array_keys( $weights ) ) : null
			);
		} catch ( RuntimeException $error ) {
			// The index can't be read, so WordPress answers visitors as well.
			wp_trigger_error( __METHOD__, $error->getMessage(), E_USER_WARNING );

			return null;
		}
	}

	public function posts_with( array $words ): ?array {
		$count_posts = ( $this->count_posts )();

		try {
			return $count_posts ? $count_posts( $words ) : null;
		} catch ( RuntimeException ) {
			// Without the numbers there is still a page, and the button on it that makes a new index.
			return null;
		}
	}

	/**
	 * @param list<string> $fields
	 *
	 * @return array<string, float>
	 */
	private static function worth( Tuning $tuning, array $fields ): array {
		$engine = new Engine( $tuning->weights(), Synonyms::none() );

		return array_combine( $fields, array_map( $engine->weight( ... ), $fields ) );
	}

	/**
	 * What a visitor's search would be, without running it.
	 *
	 * @return WP_Query&object{conditions: string} With its conditions on the words.
	 */
	private function query( string $search ): WP_Query {
		$query = new class() extends WP_Query {

			public string $conditions = '';

			/**
			 * Plugins tell the search of the page from other lists by this.
			 */
			public function is_main_query(): bool {
				return true;
			}

			public function read( string $search ): void {
				// Filters ask it what it is. WordPress sets all this in parse_query(), but other plugins would hear of that one.
				$this->is_search = true;
				$this->query     = array( 's' => wp_slash( $search ) );
				// WordPress decodes a search once when the address has no "s", as here. Or "C++" would become "C".
				$this->query_vars = array(
					's'         => rawurlencode( $search ),
					'post_type' => 'any',
				) + $this->fill_query_vars( $this->query );
				$this->conditions = $this->parse_search( $this->query_vars );
			}
		};

		$query->read( $search );

		return $query;
	}
}
