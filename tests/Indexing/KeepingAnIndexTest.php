<?php

use FastSiteSearch\Indexing\Application\CheckIndex;
use FastSiteSearch\Indexing\Application\DescribeIndex;
use FastSiteSearch\Indexing\Application\IndexChanges;
use FastSiteSearch\Indexing\Application\KeepIndex;
use FastSiteSearch\Indexing\Application\RebuildIndex;
use FastSiteSearch\Indexing\Domain\Blueprint;
use FastSiteSearch\Indexing\Domain\Corpus;
use FastSiteSearch\Indexing\Domain\DamagedIndex;
use FastSiteSearch\Indexing\Domain\Generation;
use FastSiteSearch\Indexing\Domain\TakenOver;
use Tests\Fakes\SmallSite;

function blueprint( string $analysis = 'words', array $types = array( 'post' ) ): Blueprint {
	return new Blueprint( '1', 'en_US', $analysis, new Corpus( $types, array( 'publish' ), array(), array() ) );
}

/**
 * One process that works on the index of a site.
 *
 * @param int|null $steps After how many steps it has to stop, if it does.
 */
function keep( SmallSite $site, ?Blueprint $wanted = null, ?int $steps = null ): bool {
	return ( new KeepIndex( $site, $site, fn () => analysis()->tokenizer ) )(
		$wanted ?? blueprint(),
		function () use ( &$steps ) {
			return $steps === null || --$steps > 0;
		}
	);
}

/**
 * A site with an index that is ready.
 */
function indexed_site( string ...$titles ): SmallSite {
	$site = new SmallSite( ...$titles );
	expect( keep( $site ) )->toBeTrue()->and( $site->found() )->toBe( $site->posts );

	return $site;
}

function live_index( SmallSite $site ): Tests\Fakes\SmallIndex {
	return $site->indexes[ $site->latest()->live()->number ];
}

/**
 * @return list<string>
 */
function many_titles( int $count ): array {
	return array_map( fn ( int $i ) => "post number$i", range( 1, $count ) );
}

it( 'makes an index of all posts', function ( int $posts ) {
	indexed_site( ...many_titles( $posts ) );
} )->with( array( 1, 50, 51, 333 ) );

it( 'is ready at once on a site without posts', function () {
	$site = new SmallSite();

	expect( keep( $site ) )->toBeTrue()->and( $site->found() )->toBe( array() );
} );

it( 'goes on where another process had to stop', function () {
	$site      = new SmallSite( ...many_titles( 333 ) );
	$processes = 1;

	while ( ! keep( $site, steps: 1 ) ) {
		expect( $site->found() )->toBeNull();
		++$processes;
	}

	expect( $site->found() )->toBe( $site->posts )->and( $processes )->toBeGreaterThan( 10 );
} );

it( 'has every change that was made at any moment of the build', function () {
	$site = new SmallSite( ...many_titles( 333 ) );
	$step = 0;

	do {
		// One that was read already, one that is still to come, a new one, and one that goes.
		$site->change( 1 + $step, "changed$step" );
		$site->change( 333 - $step, "altered$step" );
		$site->change( 400 + $step, "new$step" );
		$site->change( 100 + $step, null );
		++$step;
		$is_done = keep( $site, steps: 1 );
	} while ( ! $is_done && $step < 25 );

	expect( keep( $site ) )->toBeTrue();
	ksort( $site->posts );
	expect( $site->found() )->toBe( $site->posts )->and( $step )->toBeGreaterThan( 10 );
} );

it( 'answers from the old index until the new one is ready', function () {
	$site = indexed_site( ...many_titles( 120 ) );

	for ( $step = 1; ! keep( $site, blueprint( 'other words' ), steps: 1 ); $step++ ) {
		expect( $site->latest()->searchable()->blueprint->analysis )->toBe( 'words' );

		// The old one still hears of changes.
		if ( $step <= 3 ) {
			$site->change( 5, "changed$step" );
			keep( $site, blueprint( 'other words' ), steps: 1 );
			expect( $site->found()[5] )->toBe( "changed$step" );
		}
	}

	expect( $site->latest()->searchable()->blueprint->analysis )->toBe( 'other words' )
		->and( $site->found() )->toBe( $site->posts );
} );

it( 'does not make a new index without a reason', function () {
	$site = indexed_site( 'oak' );
	keep( $site );
	keep( $site );

	expect( $site->indexes )->toHaveCount( 1 );
} );

it( 'gives up a new index that nobody wants any more', function () {
	$site = new SmallSite( ...many_titles( 200 ) );
	keep( $site, blueprint( 'first' ), steps: 1 );
	keep( $site, blueprint( 'second' ) );

	expect( $site->latest()->searchable()->blueprint->analysis )->toBe( 'second' )->and( $site->found() )->toBe( $site->posts );
} );

it( 'does not use a new index that misses too many posts', function () {
	$site         = new SmallSite( ...many_titles( 100 ) );
	$site->broken = array( 3, 70 );

	// There is nothing more to do now, but it is not ready.
	expect( keep( $site ) )->toBeTrue()->and( $site->found() )->toBeNull();

	$site->broken = array();
	keep( $site );
	expect( $site->found() )->toBeNull();

	( new CheckIndex( $site, $site ) )( false );
	keep( $site );
	expect( $site->found() )->toBe( $site->posts );
} );

it( 'does not replace a good index by one in which every post failed', function () {
	$site         = indexed_site( 'oak', 'walnut' );
	$site->broken = array( 1, 2 );
	keep( $site, blueprint( 'other words' ) );

	expect( $site->found() )->toBe( array( 1 => 'oak', 2 => 'walnut' ) );
} );

it( 'uses a new index in spite of one post in a hundred, and tells why it is missing', function () {
	$site         = new SmallSite( ...many_titles( 100 ) );
	$site->broken = array( 70 );
	keep( $site );

	expect( $site->found() )->toBe( array_diff_key( $site->posts, array( 70 => 1 ) ) )
		->and( ( new DescribeIndex( $site, $site ) )()->failures )->toBe( array( 70 => 'Post 70 is broken' ) );
} );

it( 'makes an index again whose tables are gone', function () {
	$site          = indexed_site( 'oak' );
	$site->indexes = array();
	expect( keep( $site ) )->toBeTrue()->and( $site->found() )->toBe( array( 1 => 'oak' ) );
} );

it( 'forgets a new index whose tables are gone when it is no longer wanted', function () {
	$site = indexed_site( ...many_titles( 200 ) );
	keep( $site, blueprint( 'other words' ), steps: 1 );
	unset( $site->indexes[ $site->latest()->next()->number ] );
	keep( $site );

	expect( $site->latest()->next() )->toBeNull();
} );

it( 'does not trust an index after a time in which nobody watched', function () {
	$site  = indexed_site( 'oak' );
	$state = $site->latest();
	$state->stop_watching();
	$site->save( $state );
	$site->posts[1] = 'walnut';

	expect( $site->found() )->toBeNull()
		->and( keep( $site ) )->toBeTrue()
		->and( $site->found() )->toBe( array( 1 => 'walnut' ) );
} );

it( 'cleans up what old indexes left', function () {
	$site = indexed_site( 'oak' );
	keep( $site, blueprint( 'other words' ) );
	expect( $site->indexes )->toHaveCount( 2 );

	( new CheckIndex( $site, $site ) )( false );
	expect( $site->indexes )->toHaveCount( 1 )->and( $site->found() )->toBe( array( 1 => 'oak' ) );
} );

it( 'finds changes that nobody noticed, when it looks at every post', function () {
	$site           = indexed_site( 'oak', 'walnut' );
	$site->posts[1] = 'cherry';

	( new CheckIndex( $site, $site ) )( false );
	keep( $site );
	expect( $site->found()[1] )->toBe( 'oak' );

	( new CheckIndex( $site, $site ) )( true );
	keep( $site );
	expect( $site->found()[1] )->toBe( 'cherry' );
} );

it( 'makes a new index when someone asks for it', function () {
	$site = indexed_site( 'oak' );
	( new RebuildIndex( $site, $site ) )( blueprint() );

	expect( $site->latest()->next() )->toBeInstanceOf( Generation::class )->and( $site->found() )->toBe( array( 1 => 'oak' ) );

	$first = $site->latest()->live()->number;
	keep( $site );
	expect( $site->latest()->live()->number )->toBeGreaterThan( $first );
} );

it( 'tells how the index is doing', function () {
	$site     = new SmallSite( ...many_titles( 200 ) );
	$describe = new DescribeIndex( $site, $site );
	expect( $describe()->is_searchable )->toBeFalse()->and( $describe()->stage )->toBeNull();

	keep( $site, steps: 2 );
	expect( $describe()->is_searchable )->toBeFalse()
		->and( $describe()->stage )->toBe( 'reading' )
		->and( $describe()->posts_read )->toBe( 100 )
		->and( $describe()->posts_expected )->toBe( 200 );

	keep( $site );
	$site->change( 1, 'oak' );
	expect( $describe()->is_searchable )->toBeTrue()
		->and( $describe()->stage )->toBeNull()
		->and( $describe()->posts )->toBe( 200 )
		->and( $describe()->waiting )->toBe( 1 );
} );

it( 'tells a new index that can not be used from one that is not ready', function () {
	$site     = indexed_site( ...many_titles( 200 ) );
	$describe = new DescribeIndex( $site, $site );

	// One post in two hundred can be missing, so this one is used.
	$site->broken = array( 3 );
	keep( $site, blueprint( 'second' ) );
	expect( $describe()->is_held_up )->toBeFalse()->and( $describe()->failures )->toHaveCount( 1 );

	$site->broken = array( 3, 70, 90 );
	keep( $site, blueprint( 'third' ), steps: 2 );
	expect( $describe()->is_held_up )->toBeFalse()->and( $describe()->stage )->toBe( 'reading' );

	keep( $site, blueprint( 'third' ) );
	expect( $describe()->is_held_up )->toBeTrue()
		->and( $describe()->is_searchable )->toBeTrue()
		->and( array_keys( $describe()->failures ) )->toBe( array( 3, 70, 90 ) );

	// An hour later they are tried again, and by then they can be read.
	$site->broken = array();
	( new CheckIndex( $site, $site ) )( false );
	expect( $describe()->is_held_up )->toBeFalse();

	keep( $site, blueprint( 'third' ) );
	expect( $describe()->is_held_up )->toBeFalse()
		->and( $describe()->stage )->toBeNull()
		->and( $site->found() )->toBe( $site->posts );
} );

/**
 * Brings the live index up to date, as at the end of a request.
 */
function index_changes( SmallSite $site, ?array $post_ids = null ): int {
	$live = $site->latest()->live();

	return ( new IndexChanges( $site->changes( $live ), $site->documents( $live ), $site->index( $live ), analysis()->tokenizer ) )( $post_ids );
}

it( 'indexes what changed and removes what is gone', function () {
	$site = indexed_site( 'oak', 'walnut', 'cherry' );
	$site->change( 1, 'maple' );
	$site->change( 3, null );
	$site->change( 9, 'ash' );

	expect( index_changes( $site ) )->toBe( 3 )
		->and( $site->found() )->toBe( array( 1 => 'maple', 2 => 'walnut', 9 => 'ash' ) )
		->and( index_changes( $site ) )->toBe( 0 );
} );

it( 'indexes only the posts it is asked for', function () {
	$site = indexed_site( 'oak', 'walnut' );
	$site->change( 1, 'maple' );
	$site->change( 2, 'ash' );

	expect( index_changes( $site, array( 2, 77 ) ) )->toBe( 1 )
		->and( $site->found() )->toBe( array( 1 => 'oak', 2 => 'ash' ) );
} );

it( 'keeps a change that was made while it worked', function () {
	$site = indexed_site( 'oak' );
	$site->change( 1, 'walnut' );
	$site->after_reading = fn () => $site->change( 1, 'cherry' );

	index_changes( $site );
	expect( $site->found() )->toBe( array( 1 => 'walnut' ) )->and( live_index( $site )->count() )->toBe( 1 );

	index_changes( $site );
	expect( $site->found() )->toBe( array( 1 => 'cherry' ) )->and( live_index( $site )->count() )->toBe( 0 );
} );

it( 'sets a post aside that fails, and indexes the others', function () {
	$site         = indexed_site( 'oak', 'walnut', 'cherry' );
	$site->broken = array( 2 );
	array_map( $site->change( ... ), array( 1, 2, 3 ), array( 'ash', 'elm', 'pine' ) );

	index_changes( $site );
	expect( $site->found() )->toBe( array( 1 => 'ash', 2 => 'walnut', 3 => 'pine' ) )
		->and( live_index( $site )->failures( 5 ) )->toBe( array( 2 => 'Post 2 is broken' ) )
		->and( index_changes( $site ) )->toBe( 0 );

	// As soon as it changes, it is tried again.
	$site->broken = array();
	$site->change( 2, 'maple' );
	index_changes( $site );
	expect( $site->found()[2] )->toBe( 'maple' )->and( live_index( $site )->failures( 5 ) )->toBe( array() );
} );

it( 'loses no change while the database is out of order', function () {
	$site                      = indexed_site( 'oak', 'walnut' );
	live_index( $site )->error = new RuntimeException( 'The server has gone away' );
	$site->change( 1, 'ash' );
	$site->change( 2, 'elm' );

	expect( fn () => index_changes( $site ) )->toThrow( RuntimeException::class, 'gone away' )
		->and( live_index( $site )->count() )->toBe( 2 )
		->and( live_index( $site )->count_failures() )->toBe( 0 );
} );

it( 'stops at once when it is not the fault of the posts', function ( RuntimeException $error ) {
	$site                      = indexed_site( 'oak', 'walnut' );
	live_index( $site )->error = $error;
	$site->change( 1, 'ash' );

	expect( fn () => index_changes( $site ) )->toThrow( $error::class )
		->and( live_index( $site )->count_failures() )->toBe( 0 );
} )->with( array(
	'a damaged index' => fn () => new DamagedIndex( 'Only half of it was written' ),
	'another process' => fn () => new TakenOver( 'It took too long' ),
) );

it( 'writes very long posts apart, so that they fit in memory', function () {
	$site = indexed_site( 'oak', 'walnut', 'cherry' );
	$long = implode( ' ', array_map( fn ( int $i ) => "w$i", range( 1, 6000 ) ) );
	array_map( $site->change( ... ), array( 1, 2, 3 ), array( $long, $long, 'ash' ) );
	index_changes( $site );

	expect( live_index( $site )->writes )->toBe( array( 2, 1 ) )->and( $site->found() )->toBe( array( 1 => $long, 2 => $long, 3 => 'ash' ) );
} );

it( 'advances past a whole batch of failing posts without looping forever', function () {
	$site         = new SmallSite( ...many_titles( 120 ) );
	$site->broken = range( 1, 60 );
	$steps        = 0;

	while ( ! keep( $site, steps: 1 ) && $steps < 20 ) {
		++$steps;
	}

	expect( $steps )->toBeLessThan( 20 )
		->and( ( new DescribeIndex( $site, $site ) )()->is_held_up )->toBeTrue()
		->and( ( new DescribeIndex( $site, $site ) )()->posts_read )->toBe( 60 );
} );
