<?php

namespace IkesFastSiteSearch\Administration\Infrastructure;

use Closure;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use wpdb;

/**
 * The terms and the pages of the site by their names, each with those above it: "Trail Reports › Alps". When others are called
 * the same, the end of its address tells which one it is: "Contact (contact-2)". Where even that is the same, its number does.
 *
 * WordPress would load the whole text of every page for that.
 */
final readonly class TermsAndPages {

	/** Nobody looks through more than this in one list. Then a part of the name is needed as well. */
	private const int MOST = 500;

	/** So deep no site has its pages. Ends a circle, in which two pages are below each other. */
	private const int DEEPEST = 50;

	/** In bytes. Some hosts throw long statements away, and a name can be in one six times. */
	private const int LONGEST = 500;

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
		return $this->named( $this->find_terms( ... ), self::TERM, $this->find_terms( self::TERM . ' = %d', array( $id ) ), 't.name', 'x.taxonomy' );
	}

	/**
	 * @return array{id: int, kind: string, path: string}|null Null when it is gone.
	 */
	public function page( int $id ): ?array {
		return $this->named( $this->find_pages( ... ), self::PAGE, $this->find_pages( "p.post_status <> 'trash' AND " . self::PAGE . ' = %d', array( $id ) ), 'p.post_title', "p.post_status IN ( 'publish', 'private' ) AND p.post_type" );
	}

	/**
	 * @param list<int|string> $args
	 *
	 * @return list<array<string, string|null>>
	 */
	private function find_terms( string $where, array $args ): array {
		return $this->db->rows( "SELECT t.term_id AS id, t.name AS name, t.slug AS slug, x.parent AS parent, x.taxonomy AS kind FROM %i t JOIN %i x ON x.term_id = t.term_id WHERE $where", array( $this->wpdb->terms, $this->wpdb->term_taxonomy, ...$args ) );
	}

	/**
	 * @param list<int|string> $args
	 *
	 * @return list<array<string, string|null>>
	 */
	private function find_pages( string $where, array $args ): array {
		return $this->db->rows( "SELECT p.ID AS id, p.post_title AS name, p.post_name AS slug, p.post_parent AS parent, p.post_type AS kind FROM %i p WHERE $where", array( $this->wpdb->posts, ...$args ) );
	}

	/**
	 * @param Closure( string, list<int|string> ): list<array<string, string|null>> $find
	 * @param string                                                                $id    Column with the number.
	 * @param list<array<string, string|null>>                                      $found The one that is asked for, if it is there.
	 * @param string                                                                $name  Column with the name.
	 * @param string                                                                $kind  Column with the taxonomy or the post type.
	 *
	 * @return array{id: int, kind: string, path: string}|null
	 */
	private function named( Closure $find, string $id, array $found, string $name, string $kind ): ?array {
		if ( ! $found ) {
			return null;
		}

		$one    = $this->with_paths( $find, $id, $found )[0];
		$called = self::name( $found[0] );

		// Nobody sees two spaces or HTML in a name, and there is no telling in how many ways others can have that.
		if ( strlen( $called ) > self::LONGEST || ! in_array( $found[0]['name'], array( '', $called, htmlspecialchars( $called, ENT_NOQUOTES ) ), true ) ) {
			return array( 'path' => "$one[path] ($one[address])" ) + $one;
		}

		// Others can look the same with the "&" as HTML or not, and as a name that ends like an address.
		$alike  = array( $called, "$called ($one[address])", (string) preg_replace( '/ \([^()]+\)$/', '', $called ) );
		$alike  = array_unique( array( ...$alike, ...array_map( fn ( string $text ) => htmlspecialchars( $text, ENT_NOQUOTES ), $alike ) ) );
		$others = $find( "$kind = %s AND $name IN (" . Database::marks( $alike, '%s' ) . ") AND $id <> %d LIMIT %d", array( $one['kind'], ...$alike, $one['id'], self::MOST + 1 ) );

		// There can be a page with this name for each of a thousand towns. Nobody waits until all of them are looked at.
		return count( $others ) > self::MOST
			? array( 'path' => "$one[path] ($one[address])" ) + $one
			: self::told_apart( array( $one, ...$this->with_paths( $find, $id, $others ) ) )[0];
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

		// WordPress writes "&" as HTML in the names of terms, and in titles by users who may not use all HTML.
		$written = $search === '' ? array() : array( $search, htmlspecialchars( $search, ENT_NOQUOTES ) );
		$is_like = $written ? "AND ( $name LIKE %s OR $name LIKE %s )" : '';
		$like    = array_map( fn ( string $part ) => '%' . $this->wpdb->esc_like( $part ) . '%', $written );
		$found   = $find( "$kind IN (" . Database::marks( $kinds, '%s' ) . ") $is_like ORDER BY $name, $id LIMIT %d", array( ...$kinds, ...$like, self::MOST + 1 ) );
		$listed  = $this->with_paths( $find, $id, array_slice( $found, 0, self::MOST ) );
		$order   = array_flip( $kinds );
		// So that what is below something comes right after it.
		$key = fn ( array $one ) => remove_accents( str_replace( ' › ', "\0", $one['path'] ) );
		usort( $listed, fn ( array $a, array $b ) => $order[ $a['kind'] ] <=> $order[ $b['kind'] ] ?: strcasecmp( $key( $a ), $key( $b ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- The second order.

		return array( self::told_apart( $listed ), count( $found ) > self::MOST );
	}

	/**
	 * @param Closure( string, list<int|string> ): list<array<string, string|null>> $find
	 * @param string                                                                $id    Column with the number.
	 * @param list<array<string, string|null>>                                      $found
	 *
	 * @return list<array{id: int, kind: string, path: string, address: string}>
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
				'id'      => (int) $one['id'],
				'kind'    => (string) $one['kind'],
				'path'    => implode( ' › ', array_map( self::name( ... ), self::line( $one, $known ) ) ),
				'address' => self::readable( implode( '/', array_column( self::line( $one, $known ), 'slug' ) ) ),
			),
			$found
		);
	}

	/**
	 * The address of "100%bad" has a "%ba", which is no text, and WordPress shows nothing at all of a name with such a byte.
	 */
	private static function readable( string $address ): string {
		$text = rawurldecode( $address );

		return mb_check_encoding( $text, 'UTF-8' ) ? $text : $address;
	}

	/**
	 * @param array<string, string|null>             $one
	 * @param array<int, array<string, string|null>> $known By ID.
	 *
	 * @return list<array<string, string|null>> It and all above it, from the top.
	 */
	private static function line( array $one, array $known ): array {
		$line = array();

		for ( $depth = 0; $one !== null && $depth < self::DEEPEST; $depth++ ) {
			array_unshift( $line, $one );
			$one = $known[ (int) $one['parent'] ] ?? null;
		}

		return $line;
	}

	/**
	 * @param array<string, string|null> $one
	 */
	private static function name( array $one ): string {
		// A browser shows many spaces as one.
		$name = trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( (string) $one['name'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );

		/* translators: %d: number of a post that has no title */
		return $name === '' ? sprintf( __( 'Post %d, without a title', 'ikes-fast-site-search' ), $one['id'] ) : $name;
	}

	/**
	 * @param list<array{id: int, kind: string, path: string, address: string}> $named
	 *
	 * @return list<array{id: int, kind: string, path: string, address: string}>
	 */
	private static function told_apart( array $named ): array {
		$key = fn ( array $one ) => "$one[kind] $one[path]";

		foreach ( array( 'address', 'id' ) as $more ) {
			$times = array_count_values( array_map( $key, $named ) );
			$named = array_map( fn ( array $one ) => $times[ $key( $one ) ] > 1 ? array( 'path' => "$one[path] ($one[$more])" ) + $one : $one, $named );
		}

		return $named;
	}
}
