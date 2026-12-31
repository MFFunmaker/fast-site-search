<?php

use IkesFastSiteSearch\Indexing\Application\SelectContent;
use IkesFastSiteSearch\Indexing\Domain\Selection;
use IkesFastSiteSearch\Indexing\Domain\Selections;

it( 'needs a new index only for another choice', function () {
	$selections = new class() implements Selections {
		public ?Selection $saved = null;

		public function current(): Selection {
			return $this->saved ?? new Selection();
		}

		public function save( Selection $selection ): void {
			$this->saved = $selection;
		}
	};
	$select     = new SelectContent( $selections );

	expect( $select( new Selection() ) )->toBeFalse()->and( $selections->saved )->toBeNull();

	expect( $select( new Selection( array( 'page', 'post' ), array( 'colour', 'size' ) ) ) )->toBeTrue()
		->and( $selections->saved->left_out_types )->toBe( array( 'page', 'post' ) )
		->and( $selections->saved->meta_keys )->toBe( array( 'colour', 'size' ) )
		// The same, as someone else might write it or in another order.
		->and( $select( new Selection( array( 'post', 'page', 'page' ), array( '', ' size ', 'colour' ) ) ) )->toBeFalse()
		->and( $select( new Selection( array( 'page' ) ) ) )->toBeTrue()
		->and( $select( new Selection() ) )->toBeTrue();
} );
