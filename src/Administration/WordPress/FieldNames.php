<?php

namespace IkesFastSiteSearch\Administration\WordPress;

/**
 * What people call a custom field.
 */
final class FieldNames {

	/** What nobody writes in small letters. */
	private const string ABBREVIATION = '/\b(api|ean|faq|gtin|id|isbn|mpn|pdf|sku|upc|url|vat)\b/i';

	/** @var array<string, string>|null Memoized labels from registered post meta for this instance. */
	private ?array $registered_labels = null;

	public function of( string $key ): string {
		$name = $this->given( $key ) ?? $this->registered( $key ) ?? '';

		return $name === '' ? self::readable( $key ) : $name;
	}

	/**
	 * The name that its owner has given it in Advanced Custom Fields.
	 */
	private function given( string $key ): ?string {
		// It takes a number for the ID of a field.
		$field = function_exists( 'acf_get_field' ) && ! is_numeric( $key ) ? acf_get_field( $key ) : null;

		return is_array( $field ) && is_string( $field['label'] ?? null ) ? self::text( $field['label'] ) : null;
	}

	/**
	 * The one that a plugin has given it. WordPress keeps those since 6.7.
	 */
	private function registered( string $key ): ?string {
		if ( $this->registered_labels === null ) {
			$this->registered_labels = array();

			foreach ( array( '', ...get_post_types( array( 'exclude_from_search' => false ) ) ) as $type ) {
				foreach ( get_registered_meta_keys( 'post', $type ) as $meta_key => $meta ) {
					$label = $meta['label'] ?? '';

					if ( ! isset( $this->registered_labels[ $meta_key ] ) && is_string( $label ) && $label !== '' ) {
						$this->registered_labels[ $meta_key ] = self::text( $label );
					}
				}
			}
		}

		return $this->registered_labels[ $key ] ?? null;
	}

	/**
	 * "country_of_origin" and "countryOfOrigin" are "Country of origin".
	 */
	private static function readable( string $key ): string {
		$words = trim( (string) preg_replace( array( '/(?<=\p{Lu})(?=\p{Lu}\p{Ll})/u', '/(?<=[\p{Ll}\d])(?=\p{Lu})/u', '/[_\-\s]+/u' ), ' ', $key ) );
		$words = $words === $key ? $words : (string) preg_replace_callback( '/(?<= )\p{Lu}(?=\p{Ll})/u', fn ( array $letter ) => mb_strtolower( $letter[0] ), $words );

		$words = (string) preg_replace_callback( self::ABBREVIATION, fn ( array $name ) => strtoupper( $name[0] ), $words );

		return $words === '' ? $key : mb_strtoupper( mb_substr( $words, 0, 1 ) ) . mb_substr( $words, 1 );
	}

	private static function text( string $label ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
