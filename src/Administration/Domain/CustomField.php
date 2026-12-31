<?php

namespace IkesFastSiteSearch\Administration\Domain;

/**
 * A custom field of the site's posts, with what tells an owner whether to search it.
 */
final readonly class CustomField {

	/** Names of fields that are often for the site's own people only. */
	private const string PRIVATE_NAME = '/(^|[^a-z])((?:e-?mail|phone|telephone|tel|mobile|cell|fax|address|birth(?:day|date)?|dob|ssn|iban|bank|tax|vat|salary|cost|wholesale|supplier|vendor|margin|profit|purchase|internal|private|secret|token|password|passwd|passphrase|passcode|api|apikey|key|auth|oauth|jwt|bearer|credential|webhook|stripe|paypal|billing|invoice|credit|card|cvv|passport|license|customer|client|user|username|staff|employee|reviewer|session|cookie|ip)(?:e?s)?)([^a-z]|$)/i';

	/** An e-mail address, international telephone number, JWT, known API key prefix, or URL with credentials. */
	private const string PRIVATE_VALUE = '/[^\s@]+@[^\s@]+\.[a-z]{2,}|^\+\d[\d ().-]{7,}$|^eyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.|\b(?:sk_live_|rk_live_|AKIA[0-9A-Z]{16}|gh[pousr]_[A-Za-z0-9]{20,}|xox[baprs]-[A-Za-z0-9-]{10,})|https?:\/\/[^\/\s:@]+:[^\/\s@]+@/i';

	private ValueKind $kind;
	private bool $is_private;

	/**
	 * @param string             $name    As in the database.
	 * @param list<string>       $samples Some of its values, all different.
	 * @param array<string, int> $posts   By post type: how many of the posts that were looked at have it.
	 * @param int|null           $example A post that has the first of these values.
	 */
	public function __construct(
		public string $name,
		public array $samples,
		public array $posts,
		public ?int $example = null,
	) {
		$kinds = array_count_values( array_map( fn ( string $value ) => ValueKind::of( $value )->value, $this->samples ) );
		arsort( $kinds );
		$this->kind = ValueKind::from( (string) ( array_key_first( $kinds ) ?? ValueKind::TEXT->value ) );

		$words            = strtolower( (string) preg_replace( array( '/(?<=[A-Z])(?=[A-Z][a-z])/', '/(?<=[a-z\d])(?=[A-Z])/' ), '_', $this->name ) );
		$trimmed_samples  = array_map( trim( ... ), $this->samples );
		$this->is_private = (bool) ( preg_match( self::PRIVATE_NAME, $words ) || preg_grep( self::PRIVATE_VALUE, $trimmed_samples ) );
	}

	/**
	 * What most of its values are.
	 */
	public function kind(): ValueKind {
		return $this->kind;
	}

	/**
	 * Whether it may be nothing for visitors. Searching a field lets everyone find out what is in it, and a warning too many
	 * does less harm than one too few.
	 */
	public function looks_private(): bool {
		return $this->is_private;
	}

	/**
	 * The most promising first: those that visitors may look for, and of these the ones that more posts have.
	 *
	 * @param list<self> $fields
	 *
	 * @return list<self>
	 */
	public static function by_promise( array $fields ): array {
		usort(
			$fields,
			fn ( self $a, self $b ) => array( $a->looks_private(), ! $a->kind()->is_searched_for(), array_sum( $b->posts ), $a->name )
				<=> array( $b->looks_private(), ! $b->kind()->is_searched_for(), array_sum( $a->posts ), $b->name )
		);

		return $fields;
	}
}
