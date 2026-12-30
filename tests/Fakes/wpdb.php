<?php

// Minimal wpdb stub so Infrastructure tests can run without bootstrapping WordPress.

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'ARRAY_N' ) ) {
	define( 'ARRAY_N', 'ARRAY_N' );
}

if ( ! class_exists( 'wpdb', false ) ) {
	class wpdb {
		public string $prefix             = 'wp_';
		public string $posts              = 'wp_posts';
		public string $postmeta           = 'wp_postmeta';
		public string $users              = 'wp_users';
		public string $terms              = 'wp_terms';
		public string $term_taxonomy      = 'wp_term_taxonomy';
		public string $term_relationships = 'wp_term_relationships';
		public string $options            = 'wp_options';
		public string $last_error         = '';
		public mixed $dbh                 = null;
		protected bool $suppress          = false;

		public function suppress_errors( bool $suppress = true ): bool {
			$was            = $this->suppress;
			$this->suppress = $suppress;

			return $was;
		}

		public function prepare( string $query, mixed ...$args ): string {
			return $query;
		}

		public function query( string $query ): int|bool {
			return false;
		}

		public function get_results( string $query, string $output = ARRAY_A ): ?array {
			return array();
		}
	}
}
