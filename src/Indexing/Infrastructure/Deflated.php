<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use RuntimeException;

/**
 * Something that the index stores as small as it gets, and that it must not read wrongly when a part of it was lost.
 */
final readonly class Deflated {

	private const int CHECKSUM = 4;

	public static function pack( string $content ): string {
		// Nearly every server has zlib.
		$deflated = function_exists( 'gzdeflate' ) ? gzdeflate( $content, 6 ) : false;
		$stored   = $deflated !== false && strlen( $deflated ) < strlen( $content ) ? "1$deflated" : "0$content";

		return $stored . pack( 'V', crc32( $stored ) );
	}

	public static function unpack( string $packed, int $max_length = 0 ): string {
		$length = strlen( $packed ) - self::CHECKSUM;
		$stored = substr( $packed, 0, max( 0, $length ) );

		if ( $length < 1 || crc32( $stored ) !== unpack( 'V', $packed, $length )[1] ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		if ( $stored[0] === '0' ) {
			if ( $max_length > 0 && $length - 1 > $max_length ) {
				throw new DamagedIndex( 'A part of the index is damaged.' );
			}

			return substr( $stored, 1 );
		}

		if ( $stored[0] !== '1' ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		if ( ! function_exists( 'gzinflate' ) ) {
			throw new RuntimeException( 'The index was made on a server with the PHP extension "zlib", and this one needs it too.' );
		}

		$content = @gzinflate( substr( $stored, 1 ), $max_length ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Checked immediately below.

		if ( $content === false || ( $max_length > 0 && strlen( $content ) > $max_length ) ) {
			throw new DamagedIndex( 'A part of the index is damaged.' );
		}

		return $content;
	}
}
