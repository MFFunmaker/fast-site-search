<?php

namespace IkesFastSiteSearch\Indexing\Infrastructure\Membership;

use UserAccessManager\Config\WordpressConfig;
use UserAccessManager\UserGroup\AbstractUserGroup;
use UserAccessManager\UserGroup\UserGroupHandler;

/**
 * It could also be asked whether the current user has access to a post. But that answer depends on more than the user: on
 * the address that the request comes from, and on whether it is for the dashboard.
 */
final class UserAccessManager extends MembershipPlugin {

	/** How the names of its tables begin, and its settings. One says whether a rule counts for all below a page or category. */
	public const array RULES = array( 'uam_accessgroup', 'uamAdminOptions' );

	/** The group of everybody who isn't logged in. */
	private const string VISITORS = 'user|0';

	private ?UserGroupHandler $groups = null;

	public function among( array $post_ids ): array {
		if ( $this->groups === null ) {
			$uam = $GLOBALS['userAccessManager'];
			// Its own one remembers which groups a post has; allocate once per indexer instance.
			$this->groups = new UserGroupHandler( $uam->getWordpress(), new WordpressConfig( $uam->getWordpress(), '' ), $uam->getConfig(), $uam->getDatabase(), $uam->getObjectHandler(), $uam->getUserHandler(), $uam->getUserGroupFactory() );
		}

		return $this->ask( $post_ids, fn ( int $post_id ) => self::is_closed( $this->groups->getUserGroupsForObject( (string) get_post_type( $post_id ), $post_id ) ), false );
	}

	/**
	 * @param array<AbstractUserGroup> $groups Those that a post is kept for.
	 */
	private static function is_closed( array $groups ): bool {
		return $groups && ! array_filter( $groups, fn ( AbstractUserGroup $group ) => $group->getReadAccess() === 'all' || $group->getId() === self::VISITORS );
	}
}
