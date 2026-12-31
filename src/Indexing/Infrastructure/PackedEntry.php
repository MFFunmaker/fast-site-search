<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\Entry;
use IkesFastSiteSearch\Indexing\Domain\Posting;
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
	 * @param array<int|string, string> $postings By term, one after the other.
	 */
	private function __construct(
		public int $post_id,
		public int $kind,
		public string $modified,
		public string $fingerprint,
		public array $lengths,
		public array $postings,
		public bool $is_members_only,
	) {}

	public static function of( Entry $entry, Catalog $catalog ): self {
		if ( $entry->post_id > self::HIGHEST_ID ) {
			throw new RuntimeException( 'Post IDs above 4,294,967,295 can not be indexed.' );
		}

		$kind     = $catalog->kind( $entry->type, $entry->status );
		$lengths  = array();
		$postings = array();

		foreach ( $entry->fields as $name => $field ) {
			$number             = $catalog->field( (string) $name );
			$lengths[ $number ] = $field->length;
			$packed             = array();

			foreach ( $field->counts as $term => $count ) {
				$packed[ $count ] ??= pack( 'VV', $entry->post_id, Posting::code( $kind, $number, $count, $field->length ) );
				$postings[ $term ] = ( $postings[ $term ] ?? '' ) . $packed[ $count ];
			}
		}

		return new self( $entry->post_id, $kind, $entry->modified, $entry->fingerprint, $lengths, $postings, $entry->is_members_only );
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

		if ( $stored[0] === '1' ) {
			if ( ! function_exists( 'gzinflate' ) ) {
				throw new RuntimeException( 'This server needs the PHP extension "zlib" to read compressed index entries.' );
			}

			$terms = @gzinflate( substr( $stored, 1 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt blobs are checked below and turned into an exception.
		} elseif ( $stored[0] === '0' ) {
			$terms = substr( $stored, 1 );
		} else {
			$terms = false;
		}

		if ( $terms === false ) {
			throw new RuntimeException( 'What the index has of the post is damaged.' );
		}

		return $terms === '' ? array() : explode( ' ', $terms );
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

		$terms = implode( ' ', array_keys( $this->postings ) );
		// Nearly every server has zlib.
		$compressed = function_exists( 'gzdeflate' ) ? gzdeflate( $terms, 1 ) : false;
		$terms      = $compressed !== false ? "1$compressed" : "0$terms";

		return array( $this->post_id, $this->kind, $this->modified, $this->fingerprint, $lengths, $terms, (int) $this->is_members_only );
	}
}
