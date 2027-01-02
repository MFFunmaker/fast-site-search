<?php

use IkesFastSiteSearch\Indexing\Application\CheckIndex;
use IkesFastSiteSearch\Indexing\Application\DescribeIndex;
use IkesFastSiteSearch\Indexing\Application\IndexChanges;
use IkesFastSiteSearch\Indexing\Application\KeepIndex;
use IkesFastSiteSearch\Indexing\Application\RebuildIndex;
use IkesFastSiteSearch\Indexing\Domain\Blueprint;
use IkesFastSiteSearch\Indexing\Domain\Corpus;
use IkesFastSiteSearch\Indexing\Domain\DamagedIndex;
use IkesFastSiteSearch\Indexing\Domain\Generation;
use IkesFastSiteSearch\Indexing\Domain\TakenOver;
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

it( 'does not make a new index wait until very many changes are in the one that is in use', function () {
	$site = indexed_site( ...many_titles( 1200 ) );
	$old  = live_index( $site );
	array_map( fn ( int $i ) => $site->change( $i, "changed$i" ), range( 1, 1200 ) );

	// Not even when its time is over right away does a process read posts for the new one.
	expect( keep( $site, blueprint( 'second' ), 1 ) )->toBeFalse()->and( ( new DescribeIndex( $site, $site ) )()->posts_read )->toBe( 0 );

	expect( keep( $site, blueprint( 'second' ) ) )->toBeTrue()
		->and( $site->found() )->toBe( $site->posts )
		->and( array_sum( $old->writes ) )->toBeLessThan( 600 );
} );

it( 'brings the index in use up to date all the same when the new one can not be used', function () {
	$site         = indexed_site( ...many_titles( 1200 ) );
	$old          = live_index( $site );
	$site->broken = range( 1, 100 );
	array_map( fn ( int $i ) => $site->change( $i, "changed$i" ), range( 101, 1200 ) );

	expect( keep( $site, blueprint( 'second' ) ) )->toBeTrue()
		->and( live_index( $site ) )->toBe( $old )
		->and( $old->count() )->toBe( 0 )
		->and( array_slice( $site->found(), 100, null, true ) )->toBe( array_slice( $site->posts, 100, null, true ) );
} );

it( 'finds a changed post at once by what it can read of it, and leaves the rest to another process', function () {
	$site             = indexed_site( 'oak', 'walnut' );
	$site->incomplete = array( 1 );
	$site->change( 1, 'maple' );
	$site->change( 2, 'ash' );

	index_changes( $site, array( 1, 2 ) );
	expect( $site->found() )->toBe( array( 1 => 'maple', 2 => 'ash' ) )->and( live_index( $site )->next( 5 ) )->toBe( array( 1 => 1 ) );

	$site->incomplete = array();
	expect( keep( $site ) )->toBeTrue()->and( live_index( $site )->count() )->toBe( 0 );
} );

it( 'keeps what is known of a post when it can read only a part of it, and goes on with the others', function () {
	$site             = indexed_site( ...many_titles( 120 ) );
	$before           = $site->posts;
	$site->incomplete = range( 1, 70 );
	array_map( fn ( int $i ) => $site->change( $i, "changed$i" ), range( 1, 120 ) );

	// It ends, and says that there is more to do.
	expect( keep( $site ) )->toBeFalse()
		->and( $site->found() )->toBe( array_slice( $before, 0, 70, true ) + $site->posts )
		->and( live_index( $site )->count() )->toBe( 70 );

	$site->incomplete = array();
	expect( keep( $site ) )->toBeTrue()->and( $site->found() )->toBe( $site->posts );
} );

it( 'does not go through very many changes in vain that all need another process', function () {
	$site             = indexed_site( ...many_titles( 3000 ) );
	$site->incomplete = range( 1, 3000 );
	array_map( fn ( int $i ) => $site->change( $i, "changed$i" ), $site->incomplete );
	$batches = 0;
	$count   = function () use ( &$batches ): bool {
		$batches++;

		return true;
	};

	expect( ( new KeepIndex( $site, $site, fn () => analysis()->tokenizer ) )( blueprint(), $count ) )->toBeFalse()
		->and( $batches )->toBe( 20 )
		->and( live_index( $site )->count() )->toBe( 3000 );
} );

it( 'reads a new index up to the post that needs another process, which goes on from there', function () {
	$site             = new SmallSite( ...many_titles( 120 ) );
	$site->incomplete = array( 60, 90 );

	foreach ( array( 1, 2 ) as $try ) {
		expect( keep( $site ) )->toBeFalse()
			->and( $site->found() )->toBeNull()
			->and( ( new DescribeIndex( $site, $site ) )()->posts_read )->toBe( 59 );
	}

	$site->incomplete = array();
	expect( keep( $site ) )->toBeTrue()->and( $site->found() )->toBe( $site->posts );
} );

it( 'loses little of what was slow to read when something ends the process', function ( array $broken ) {
	$site = new SmallSite( ...many_titles( 120 ) );
	// Then each post of its batch is read again by itself.
	$site->broken = $broken;
	$slow = new KeepIndex( $site, $site, fn () => analysis()->tokenizer, seconds: 0 );
	$step = 0;
	$kill = function () use ( &$step ) {
		return ++$step < 5 ?: throw new Error( 'Killed' );
	};

	expect( fn () => $slow( blueprint(), $kill ) )->toThrow( Error::class, 'Killed' )
		->and( ( new DescribeIndex( $site, $site ) )()->posts_read )->toBe( 4 - count( $broken ) )
		->and( keep( $site ) )->toBeTrue()
		->and( $site->found() )->toBe( array_diff_key( $site->posts, array_flip( $broken ) ) );
} )->with( array(
	'when all can be read' => array( array() ),
	'when one fails'       => array( array( 1 ) ),
) );

it( 'saves a new index more often when this process has little memory', function ( int $memory, int $saved ) {
	$site = new SmallSite( ...many_titles( 50 ) );
	$keep = new KeepIndex( $site, $site, fn () => analysis()->tokenizer, memory: $memory );

	expect( fn () => $keep( blueprint(), fn () => throw new Error( 'Killed' ) ) )->toThrow( Error::class, 'Killed' )
		->and( ( new DescribeIndex( $site, $site ) )()->posts_read )->toBe( $saved );
} )->with( array(
	'plenty' => array( 200_000_000, 0 ),
	'little' => array( 12_000_000, 49 ),
) );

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

it( 'gets the new index ready although the one in use is damaged', function () {
	$site = indexed_site( ...many_titles( 120 ) );
	keep( $site, blueprint( 'other words' ), steps: 1 );
	$made                      = $site->latest()->next()->number;
	live_index( $site )->error = new DamagedIndex( 'Somebody has changed it' );
	$site->change( 5, 'walnut' );

	for ( $step = 1; ! keep( $site, blueprint( 'other words' ), steps: 1 ); $step++ ) {
		expect( $step )->toBeLessThan( 20 );
	}

	expect( $site->latest()->live()->number )->toBe( $made )->and( $site->found() )->toBe( $site->posts );
} );

it( 'says so when the index in use is damaged and no other is being made', function () {
	$site                      = indexed_site( 'oak' );
	live_index( $site )->error = new DamagedIndex( 'Somebody has changed it' );
	$site->change( 1, 'walnut' );

	expect( fn () => keep( $site ) )->toThrow( DamagedIndex::class );
} );

it( 'gives no number twice, whoever has it', function () {
	$site             = indexed_site( 'oak' );
	$site->indexes[7] = new Tests\Fakes\SmallIndex( $site );
	( new RebuildIndex( $site, $site ) )( blueprint() );

	expect( $site->latest()->next()->number )->toBe( 8 );
} );

it( 'reads more than one post at once, however little memory there is', function () {
	$site  = new SmallSite( ...many_titles( 50 ) );
	$steps = 0;
	$keep  = new KeepIndex( $site, $site, fn () => analysis()->tokenizer, memory: 0 );
	$keep( blueprint(), function () use ( &$steps ) {
		return (bool) ++$steps;
	} );

	expect( $steps )->toBeLessThan( 10 )->and( $site->found() )->toBe( $site->posts );
} );
