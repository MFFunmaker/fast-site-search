<?php

namespace IkesFastSiteSearch\Searching\WordPress;

use IkesFastSiteSearch\Indexing\Application\Contracts\Field;
use IkesFastSiteSearch\Language\Domain\Analysis;
use IkesFastSiteSearch\Searching\Domain\CorrectedSearch;
use IkesFastSiteSearch\Shared\Infrastructure\InlineTags;
use WP_Post;
use WP_Query;

/**
 * The words that a search has looked for instead of misspelled ones, and the posts that have them.
 *
 * Another plugin may take posts off the page that whoever searches must not see, or show another title. A word that only
 * those have would tell him what is in them. So a word is only named when a post has it that is on the page in the end.
 */
final readonly class Corrections {

	/** How a word is written is looked up in so many posts, and in a long text only in its first bytes. */
	private const int MOST_READ    = 5;
	private const int LONGEST_READ = 100_000;

	/**
	 * @param array<int|string, array<int|string, array<string, array<int, true>>>> $found    See Findings.
	 * @param Analysis                                                              $analysis That of the index.
	 */
	public function __construct(
		private array $found,
		private Analysis $analysis,
	) {}

	/**
	 * @param WP_Query $query The search, after it has run.
	 */
	public function in( WP_Query $query ): ?CorrectedSearch {
		$posts = array();
		$meant = array();

		foreach ( $query->posts ?? array() as $post ) {
			$posts[ (int) ( $post->ID ?? $post ) ] = $post;
		}

		foreach ( $this->found as $word => $terms ) {
			foreach ( $terms as $term => $fields ) {
				$meant[ $word ] ??= $this->written( (string) $term, array_map( fn ( array $with ) => array_intersect_key( $posts, $with ), $fields ) );
			}
		}

		$meant = array_filter( $meant, is_string( ... ) );

		return $meant ? CorrectedSearch::of( (string) $query->get( 's' ), $meant, $this->analysis ) : null;
	}

	/**
	 * @param array<string, array<int, mixed>> $fields By field: the posts on the page that had the term there when they were
	 *     indexed.
	 *
	 * @return string|null The term as it is written there, or null when none of them has it.
	 */
	private function written( string $term, array $fields ): ?string {
		$tokenizer = $this->analysis->tokenizer;
		$has_term  = fn ( mixed $post ) => ! $post instanceof WP_Post || isset( $tokenizer->count( self::text( $post, Field::TITLE ) )->counts[ $term ] );

		$fields[ Field::TITLE ] = array_filter( $fields[ Field::TITLE ] ?? array(), $has_term );

		// This way the title comes first, and the long text nearly last.
		krsort( $fields );

		foreach ( $fields as $field => $posts ) {
			foreach ( array_slice( $posts, 0, self::MOST_READ ) as $post ) {
				$written = $post instanceof WP_Post ? CorrectedSearch::written( $term, self::text( $post, $field ), $tokenizer ) : null;

				if ( $written !== null ) {
					return $written;
				}
			}
		}

		// Nobody can read it there if it was printed by a shortcode, for example. Then it is written as the index has it.
		return array_filter( $fields ) ? $term : null;
	}

	/**
	 * What a field of a post says, as far as WordPress has read that already. The title is the one that is shown.
	 */
	private static function text( WP_Post $post, string $field ): string {
		$html = (string) match ( true ) {
			$field === Field::TITLE      => get_the_title( $post ),
			$field === Field::EXCERPT    => $post->post_excerpt,
			$field === Field::CONTENT    => mb_strcut( $post->post_content, 0, self::LONGEST_READ ),
			Field::is_taxonomy( $field ) => implode( ' ', array_column( (array) get_the_terms( $post, Field::key( $field ) ), 'name' ) ),
			default                      => '',
		};
		$text = InlineTags::taken_out( $html );

		// A theme may make one letter of a title larger, or put a "New" behind it that only looks like a word of its own. So each word
		// counts that is there in either way.
		if ( $field === Field::TITLE && $text !== $html ) {
			$text .= " $html";
		}

		return html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
