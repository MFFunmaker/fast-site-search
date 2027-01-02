<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use Closure;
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
		return has_filter( 'ikes_fast_site_search_weights' ) || has_filter( 'ikes_fast_site_search_synonyms' );
	}

	public function save( array $weights, array $synonyms, array $rules ): array {
		return ( $this->tune_search )()( $this->tunings->current()->with( $weights, $synonyms, Rule::all( $rules ) ) );
	}

	public function preview( string $search, array $weights, array $synonyms, array $types, array $rules, bool $is_thorough = false ): ?Preview {
		$preview_search = ( $this->preview_search )();
		$query          = $preview_search ? $this->query( $search ) : null;

		if ( ! $preview_search || ! $query ) {
			return null;
		}

		$analysis = ( $this->analysis )();
		$current  = $this->tunings->current();
		$changed  = $current->with( $weights, $synonyms, Rule::all( $rules ) );
		$tried    = ( new SiteEngine( $changed, $this->code_fields ) )->for( $query, $analysis );
		$live     = ( new SiteEngine( $current, $this->code_fields ) )->for( $query, $analysis );

		return $preview_search(
			$search,
			$tried,
			$live,
			new PostsOfTypes( $types, ( $this->left_out )( $changed->rules )->without( ... ) ),
			new PostsOfTypes( ( $this->types )(), ( $this->left_out )( $current->rules )->without( ... ) ),
			self::PREVIEWED,
			$is_thorough ? array_map( strval( ... ), array_keys( $weights ) ) : null
		);
	}

	public function posts_with( array $words ): ?array {
		$count_posts = ( $this->count_posts )();

		return $count_posts ? $count_posts( $words ) : null;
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
	 * @return WP_Query|null Null when WordPress answers it, because it asks for exact text.
	 */
	private function query( string $search ): ?WP_Query {
		$query = new class() extends WP_Query {

			public string $conditions = '';

			public function read( string $search ): void {
				$this->query_vars = $this->fill_query_vars( array( 's' => wp_slash( $search ) ) );
				$this->conditions = $this->parse_search( $this->query_vars );
			}
		};

		$query->read( $search );

		return ( new WordPressSearch( $query->conditions ) )->needs_exact_text( $query ) ? null : $query;
	}
}
