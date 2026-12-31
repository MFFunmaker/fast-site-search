<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

/**
 * Restrict Content, which is called Kadence Memberships now. It still has its old version in it, and a site that used that
 * one goes on using it.
 */
final class RestrictContent extends MembershipPlugin {

	/** The two versions don't have the same kinds of rules. */
	public const array RULES = array( ...self::FIELDS, 'rcp_restricted_post_types', self::TERM_OPTION, 'restrict_content_chosen_version' );

	private const array FIELDS = array( '_is_paid', 'rcp_subscription_level', 'rcp_user_level', 'rcp_access_level', 'rcp_restricted_meta' );

	/** The rule for a term was in an option of this name and the term's number, before terms could have custom fields. */
	private const string TERM_OPTION = 'rcp_category_meta_';

	private ?bool $term_options = null;

	/** @var list<string>|null */
	private ?array $restricted_types = null;

	public function among( array $post_ids ): array {
		if ( ! function_exists( 'rcp_user_can_access' ) ) {
			return $this->ask(
				$this->with_fields( $post_ids, array( 'rcp_user_level' ) ),
				static function ( int $post_id ): bool {
					$level = get_post_meta( $post_id, 'rcp_user_level', true );

					return is_string( $level ) && $level !== '' && strcasecmp( $level, 'None' ) !== 0;
				}
			);
		}

		if ( ! $this->is_filtered( 'rcp_member_can_access', 'rcp_is_restricted_content', 'rcp_has_post_restrictions', 'rcp_get_term_restrictions', 'rcp_get_content_subscription_levels' ) && ! $this->has_term_options() ) {
			$this->restricted_types ??= array_map( strval( ... ), array_keys( (array) get_option( 'rcp_restricted_post_types', array() ) ) );
			$post_ids                 = array( ...$this->with_fields( $post_ids, self::FIELDS ), ...$this->of_types( $post_ids, $this->restricted_types ) );
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => ! rcp_user_can_access( 0, $post_id ) );
	}

	private function has_term_options(): bool {
		return $this->term_options ??= (bool) $this->db->value( 'SELECT 1 FROM %i WHERE option_name LIKE %s LIMIT 1', array( $this->wpdb->options, $this->wpdb->esc_like( self::TERM_OPTION ) . '%' ) );
	}
}
