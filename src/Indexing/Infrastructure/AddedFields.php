<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure;

use Closure;
use IkesFastSiteSearch\Indexing\Application\Contracts\AddedField;
use IkesFastSiteSearch\Indexing\Application\Contracts\Field;

/**
 * The fields that other plugins add to posts, as they announce them.
 */
final readonly class AddedFields {

	private const array OWN = array( Field::TITLE, Field::CONTENT, Field::EXCERPT, Field::AUTHOR );

	/**
	 * @return list<AddedField>
	 */
	public static function all(): array {
		/**
		 * Filters the fields that plugins add to posts with ikes_fast_site_search_batch_fields or ikes_fast_site_search_fields. Those
		 * work without this too, but here they get a name and a slider on the settings page, and a usual weight. A new
		 * index is made when this list changes. So it has the fields soon after a plugin is turned on, and nothing of them
		 * soon after it is turned off.
		 *
		 * Announce them in every request, because any of them may work on the index.
		 *
		 * @param array<string, array{label: string|Closure(): string, weight?: int, version?: int}> $fields By name, such
		 *     as "barcodes". The label is what people call it. Give a function for it, and its translation is only loaded
		 *     where it is shown. The weight is what it is worth as long as the owner hasn't changed it: a whole number from
		 *     0 to 10, and 1 if you give none. Count the version up when your plugin starts to put something else into the
		 *     field, and all posts are read again.
		 */
		$announced = (array) apply_filters( 'ikes_fast_site_search_added_fields', array() );
		$fields    = array();

		foreach ( $announced as $name => $field ) {
			$name = (string) $name;

			if ( ! is_array( $field ) || ! self::is_free( $name ) ) {
				continue;
			}

			$weight   = $field['weight'] ?? 1;
			$fields[] = new AddedField(
				$name,
				self::label( $field['label'] ?? '', $name ),
				is_numeric( $weight ) && is_finite( (float) $weight ) ? self::whole( (float) $weight ) : 1.0,
				is_numeric( $field['version'] ?? 1 ) ? (int) ( $field['version'] ?? 1 ) : 1,
			);
		}

		return $fields;
	}

	/**
	 * The sliders on the settings page have only whole numbers. With another one, the page would show and save something
	 * else than what the search uses. A field that is worth little is still searched.
	 */
	private static function whole( float $weight ): float {
		return $weight > 0 ? max( 1.0, round( $weight ) ) : 0.0;
	}

	/**
	 * Whether a plugin may call a field of its own this.
	 */
	private static function is_free( string $name ): bool {
		return $name !== '' && $name !== '*' && mb_check_encoding( $name, 'UTF-8' ) && ! in_array( $name, self::OWN, true ) && ! Field::is_meta( $name ) && ! Field::is_taxonomy( $name );
	}

	/**
	 * @return Closure(): string
	 */
	private static function label( mixed $label, string $name ): Closure {
		return static function () use ( $label, $name ): string {
			$text = $label instanceof Closure ? $label() : $label;

			return is_string( $text ) && $text !== '' ? $text : $name;
		};
	}
}
