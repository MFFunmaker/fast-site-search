<?php

namespace IkesFastSiteSearch\Administration\Infrastructure;

use Closure;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * The terms and the pages of the site by their names, each with those above it: "Trail Reports › Alps".
 *
 * WordPress would load the whole text of every page for that.
 */
final readonly class TermsAndPages {

	/** Nobody looks through more than this in one list. Then a part of the name is needed as well. */
	private const int MOST = 500;

	/** So deep no site has its pages. Ends a circle, in which two pages are below each other. */
	private const int DEEPEST = 50;

	private const string TERM = 't.term_id';
	private const string PAGE = 'p.ID';

	public function __construct(
		private Database $db,
		private wpdb $wpdb,
	) {}

	/**
	 * @param list<string> $taxonomies
	 * @param string       $search     A part of the name, or an empty string for all.
	 *
	 * @return array{list<array{id: int, kind: string, path: string}>, bool} By taxonomy and name, and whether there are more.
	 */
	public function terms( array $taxonomies, string $search ): array {
		return $this->listed( $this->find_terms( ... ), self::TERM, 'x.taxonomy', $taxonomies, 't.name', $search );
	}

	/**
	 * @param list<string> $types  Post types.
	 * @param string       $search A part of the title, or an empty string for all.
	 *
	 * @return array{list<array{id: int, kind: string, path: string}>, bool} By type and title, and whether there are more.
	 */
	public function pages( array $types, string $search ): array {
		return $this->listed( $this->find_pages( ... ), self::PAGE, "p.post_status IN ( 'publish', 'private' ) AND p.post_type", $types, 'p.post_title', $search );
	}

	/**
	 * @return array{id: int, kind: string, path: string}|null Null when it is gone.
	 */
	public function term( int $id ): ?array {
		return $this->with_paths( $this->find_terms( ... ), self::TERM, $this->find_terms( self::TERM . ' = %d', array( $id ) ) )[0] ?? null;
	}

	/**
	 * @return array{id: int, kind: string, path: string}|null Null when it is gone.
	 */
	public function page( int $id ): ?array {
		return $this->with_paths( $this->find_pages( ... ), self::PAGE, $this->find_pages( "p.post_status <> 'trash' AND " . self::PAGE . ' = %d', array( $id ) ) )[0] ?? null;
	}

	/**
	 * @param list<int|string> $args
	 *
	 * @return list<array<string, string|null>>
	 */
	private function find_terms( string $where, array $args ): array {
		return $this->db->rows( "SELECT t.term_id AS id, t.name AS name, x.parent AS parent, x.taxonomy AS kind FROM %i t JOIN %i x ON x.term_id = t.term_id WHERE $where", array( $this->wpdb->terms, $this->wpdb->term_taxonomy, ...$args ) );
	}

	/**
	 * @param list<int|string> $args
	 *
	 * @return list<array<string, string|null>>
	 */
	private function find_pages( string $where, array $args ): array {
		return $this->db->rows( "SELECT p.ID AS id, p.post_title AS name, p.post_parent AS parent, p.post_type AS kind FROM %i p WHERE $where", array( $this->wpdb->posts, ...$args ) );
	}

	/**
	 * @param Closure( string, list<int|string> ): list<array<string, string|null>> $find
	 * @param string                                                                $id    Column with the number.
	 * @param string                                                                $kind  Column with the taxonomy or the post type.
	 * @param list<string>                                                          $kinds
	 * @param string                                                                $name  Column with the name.
	 *
	 * @return array{list<array{id: int, kind: string, path: string}>, bool}
	 */
	private function listed( Closure $find, string $id, string $kind, array $kinds, string $name, string $search ): array {
		if ( ! $kinds ) {
			return array( array(), false );
		}

		$is_like = $search === '' ? '' : "AND $name LIKE %s";
		$like    = $search === '' ? array() : array( '%' . $this->wpdb->esc_like( $search ) . '%' );
		$found   = $find( "$kind IN (" . Database::marks( $kinds, '%s' ) . ") $is_like ORDER BY $name LIMIT %d", array( ...$kinds, ...$like, self::MOST + 1 ) );
		$listed  = $this->with_paths( $find, $id, array_slice( $found, 0, self::MOST ) );
		$order   = array_flip( $kinds );
		// So that what is below something comes right after it.
		$key = fn ( array $one ) => remove_accents( str_replace( ' › ', "\0", $one['path'] ) );
		usort( $listed, fn ( array $a, array $b ) => $order[ $a['kind'] ] <=> $order[ $b['kind'] ] ?: strcasecmp( $key( $a ), $key( $b ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- The second order.

		return array( $listed, count( $found ) > self::MOST );
	}

	/**
	 * @param Closure( string, list<int|string> ): list<array<string, string|null>> $find
	 * @param string                                                                $id    Column with the number.
	 * @param list<array<string, string|null>>                                      $found
	 *
	 * @return list<array{id: int, kind: string, path: string}>
	 */
	private function with_paths( Closure $find, string $id, array $found ): array {
		$known = array_column( $found, null, 'id' );
		$above = $found;

		for ( $depth = 0; $above && $depth < self::DEEPEST; $depth++ ) {
			$missing = array_values( array_diff( array_unique( array_map( intval( ... ), array_column( $above, 'parent' ) ) ), array( 0, ...array_keys( $known ) ) ) );
			$above   = $missing ? $find( "$id IN (" . Database::marks( $missing, '%d' ) . ')', $missing ) : array();
			$known  += array_column( $above, null, 'id' );
		}

		return array_map(
			fn ( array $one ) => array(
				'id'   => (int) $one['id'],
				'kind' => (string) $one['kind'],
				'path' => self::path( $one, $known ),
			),
			$found
		);
	}

	/**
	 * @param array<string, string|null>             $one
	 * @param array<int, array<string, string|null>> $known By ID.
	 */
	private static function path( array $one, array $known ): string {
		$names = array();

		for ( $depth = 0; $one !== null && $depth < self::DEEPEST; $depth++ ) {
			$name = trim( html_entity_decode( wp_strip_all_tags( (string) $one['name'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			/* translators: %d: number of a post that has no title */
			array_unshift( $names, $name === '' ? sprintf( __( 'Post %d, without a title', 'ikes-fast-site-search' ), $one['id'] ) : $name );
			$one = $known[ (int) $one['parent'] ] ?? null;
		}

		return implode( ' › ', $names );
	}
}
