<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Shared\Infrastructure\Database;
use RuntimeException;

/**
 * An entry as it is stored: its postings in eight bytes each, and what is needed to take them out again.
 */
final readonly class PackedEntry {

	/** The bytes of a posting: four for the post and four for the rest. See Posting. */
	public const int BYTES = 8;

	private const int HIGHEST_ID = 0xFFFFFFFF;

	/**
	 * @param array<int, int>           $lengths  By field number.
	 * @param array<int|string, string> $postings By term, eight bytes per occurrence (post_id + code).
	 * @param array<int|string, string> $codes    By term, four bytes per occurrence (code only, for incremental diffing).
	 */
	private function __construct(
		public int $post_id,
		public int $kind,
		public string $modified,
		public string $fingerprint,
		public array $lengths,
		public array $postings,
		public array $codes,
		public bool $is_members_only,
	) {}

	public static function of( Entry $entry, Catalog $catalog ): self {
		if ( $entry->post_id > self::HIGHEST_ID ) {
			throw new RuntimeException( 'Post IDs above 4,294,967,295 can not be indexed.' );
		}

		$kind     = $catalog->kind( $entry->type, $entry->status );
		$lengths  = array();
		$postings = array();
		$codes    = array();

		foreach ( $entry->fields as $name => $field ) {
			$number             = $catalog->field( (string) $name );
			$lengths[ $number ] = $field->length;
			$packed             = array();
			$packed_codes       = array();

			foreach ( $field->counts as $term => $count ) {
				if ( ! isset( $packed[ $count ] ) ) {
					$code                   = Posting::code( $kind, $number, $count, $field->length );
					$packed[ $count ]       = pack( 'VV', $entry->post_id, $code );
					$packed_codes[ $count ] = pack( 'V', $code );
				}

				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . $packed[ $count ];
				$codes[ $term ]    = ( $codes[ $term ] ?? '' ) . $packed_codes[ $count ];
			}
		}

		return new self( $entry->post_id, $kind, $entry->modified, $entry->fingerprint, $lengths, $postings, $codes, $entry->is_members_only );
	}

	/**
	 * @param list<list<int|string>> $rows From row().
	 */
	public static function save( array $rows, Database $db, string $table ): void {
		$db->insert(
			'INSERT INTO %i (post_id, kind_id, modified, fingerprint, lengths, terms, members_only)',
			array( $table ),
			'(%d,%d,%s,%b,%b,%b,%d)',
			$rows,
			'ON DUPLICATE KEY UPDATE kind_id = VALUES( kind_id ), modified = VALUES( modified ), fingerprint = VALUES( fingerprint ), lengths = VALUES( lengths ), terms = VALUES( terms ), members_only = VALUES( members_only )'
		);
	}

	/**
	 * @return array<int, int> By field number.
	 */
	public static function lengths( string $stored ): array {
		if ( strlen( $stored ) % 6 !== 0 ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$lengths = array();

		foreach ( $stored === '' ? array() : str_split( $stored, 6 ) as $pair ) {
			$numbers                      = unpack( 'vfield/Vlength', $pair );
			$lengths[ $numbers['field'] ] = $numbers['length'];
		}

		return $lengths;
	}

	/**
	 * @return list<string>
	 */
	public static function terms( string $stored ): array {
		if ( $stored === '' ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$tag = $stored[0];

		if ( $tag === '0' || $tag === '1' ) {
			$terms = self::decode_payload( $stored, $tag === '1' );

			return $terms === '' ? array() : explode( ' ', $terms );
		}

		if ( $tag === '2' || $tag === '3' ) {
			return array_map( strval( ... ), array_keys( self::unpack_term_codes( self::decode_payload( $stored, $tag === '2' ) ) ) );
		}

		throw new RuntimeException( 'What the index has of the post is damaged.' );
	}

	/**
	 * Extracts per-term packed 4-byte posting codes for Format '2'/'3' rows, or null for legacy Format '0'/'1' rows.
	 *
	 * @return array<int|string, string>|null Raw 4-byte code bytes per term.
	 */
	public static function term_codes( string $stored ): ?array {
		if ( $stored === '' ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$tag = $stored[0];

		if ( $tag === '0' || $tag === '1' ) {
			return null;
		}

		if ( $tag === '2' || $tag === '3' ) {
			return self::unpack_term_codes( self::decode_payload( $stored, $tag === '2' ) );
		}

		throw new RuntimeException( 'What the index has of the post is damaged.' );
	}

	/**
	 * All but the postings.
	 *
	 * @return list<int|string>
	 */
	public function row(): array {
		$lengths = '';

		foreach ( $this->lengths as $field => $length ) {
			$lengths .= pack( 'vV', $field, $length );
		}

		$n = count( $this->codes );

		if ( $n === 0 ) {
			$payload = pack( 'V', 0 );
		} else {
			$counts = array();

			foreach ( $this->codes as $code_bytes ) {
				$counts[] = strlen( $code_bytes ) >> 2;
			}

			$payload = pack( 'V', $n )
				. pack( 'v*', ...$counts )
				. implode( '', $this->codes )
				. implode( ' ', array_keys( $this->codes ) );
		}

		// Nearly every server has zlib. Format '2' stores compressed SoA (count + code counts + 4-byte codes + terms).
		$compressed = function_exists( 'gzdeflate' ) ? gzdeflate( $payload, 1 ) : false;
		$terms      = $compressed !== false ? "2$compressed" : "3$payload";

		return array( $this->post_id, $this->kind, $this->modified, $this->fingerprint, $lengths, $terms, (int) $this->is_members_only );
	}

	private static function decode_payload( string $stored, bool $compressed ): string {
		if ( ! $compressed ) {
			return substr( $stored, 1 );
		}

		if ( ! function_exists( 'gzinflate' ) ) {
			throw new RuntimeException( 'This server needs the PHP extension "zlib" to read compressed index entries.' );
		}

		$decoded = @gzinflate( substr( $stored, 1 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt blobs are checked below and turned into an exception.

		if ( $decoded === false ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		return $decoded;
	}

	/**
	 * @return array<int|string, string>
	 */
	private static function unpack_term_codes( string $payload ): array {
		$length = strlen( $payload );

		if ( $length < 4 ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$n = unpack( 'V', $payload )[1];

		if ( $n === 0 ) {
			if ( $length !== 4 ) {
				throw new RuntimeException( 'What the index has of the post is damaged.' );
			}

			return array();
		}

		$codes_offset = 4 + 2 * $n;

		if ( $codes_offset > $length ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$counts      = unpack( "v$n", $payload, 4 );
		$total_codes = array_sum( $counts );
		$terms_at    = $codes_offset + 4 * $total_codes;

		if ( $terms_at > $length ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$terms_str = substr( $payload, $terms_at );
		$terms     = $terms_str === '' ? array() : explode( ' ', $terms_str );

		if ( count( $terms ) !== $n ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		$result = array();
		$cursor = $codes_offset;

		foreach ( $terms as $i => $term ) {
			$bytes = $counts[ $i + 1 ] << 2;

			if ( $bytes <= 0 ) {
				throw new RuntimeException( 'What the index has of the post is damaged.' );
			}

			$result[ $term ] = substr( $payload, $cursor, $bytes );
			$cursor         += $bytes;
		}

		return $result;
	}
}
