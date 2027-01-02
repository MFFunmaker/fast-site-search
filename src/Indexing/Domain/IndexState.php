<?php

namespace IkesFastSiteSearch\Indexing\Domain;

use InvalidArgumentException;
use LogicException;

/**
 * Which index answers searches and which one is being made. This decides when a new one is needed and when it is good
 * enough to take over.
 */
final class IndexState {

	/** In every hundred posts, how many may fail in a new index that still replaces the old one. */
	private const int MOST_FAILURES = 1;

	/**
	 * @param Generation|null $live       The one that was made last.
	 * @param Generation|null $next       The one that is being made.
	 * @param bool            $has_missed Whether posts may have changed while nobody was watching.
	 */
	public function __construct(
		private ?Generation $live = null,
		private ?Generation $next = null,
		private bool $has_missed = false,
	) {
		if ( $live !== null && $live->stage !== Stage::COMPLETE ) {
			throw new InvalidArgumentException( 'A live generation must be complete.' );
		}

		if ( $next !== null && $next->stage === Stage::COMPLETE ) {
			throw new InvalidArgumentException( 'A building generation cannot already be complete.' );
		}

		if ( $live === null && $has_missed ) {
			$this->has_missed = false;
		}
	}

	public function live(): ?Generation {
		return $this->live;
	}

	public function next(): ?Generation {
		return $this->next;
	}

	public function has_missed_changes(): bool {
		return $this->has_missed;
	}

	/**
	 * The index that searches may use. Without one, WordPress answers them.
	 */
	public function searchable(): ?Generation {
		return $this->has_missed ? null : $this->live;
	}

	/**
	 * @return list<Generation> Those that have to hear of every change.
	 */
	public function kept(): array {
		return array_values( array_filter( array( $this->live, $this->next ) ) );
	}

	public function needs_build( Blueprint $wanted ): bool {
		if ( $this->next ) {
			return ! $this->next->blueprint->equals( $wanted );
		}

		return ! $this->live || $this->has_missed || ! $this->live->blueprint->equals( $wanted );
	}

	/**
	 * Starts a new index. One that was being made to another blueprint is given up.
	 *
	 * @param int $highest The highest number that is taken, whoever has it. A process that is late may still be writing there.
	 */
	public function start_build( Blueprint $wanted, int $highest = 0 ): Generation {
		$this->next = new Generation( 1 + max( $highest, $this->live?->number ?? 0, $this->next?->number ?? 0 ), $wanted );

		return $this->next;
	}

	public function reach( Stage $stage ): void {
		$expected = match ( $this->next?->stage ) {
			Stage::READING => Stage::SORTING,
			Stage::SORTING => Stage::CATCHING_UP,
			default        => null,
		};

		if ( $stage !== $expected ) {
			throw new LogicException( 'Only an index that is being made has stages in order, and publish() completes it.' );
		}

		$this->next = $this->next->at( $stage );
	}

	/**
	 * Whether the new index has everything it needs to answer searches.
	 */
	public function can_publish( int $posts, int $waiting, int $failed ): bool {
		return $this->next?->stage === Stage::CATCHING_UP && $waiting === 0 && ! $this->has_too_many_failures( $posts, $failed );
	}

	/**
	 * Whether the new index is waiting only because too many posts failed.
	 */
	public function is_held_up( int $posts, int $waiting, int $failed ): bool {
		return $this->next?->stage === Stage::CATCHING_UP && $waiting === 0 && $this->has_too_many_failures( $posts, $failed );
	}

	/**
	 * Lets the new index answer searches, if it has what they need.
	 *
	 * @param int $posts   How many posts it has.
	 * @param int $waiting How many changed posts it has not read yet.
	 * @param int $failed  How many posts could not be read.
	 *
	 * @return bool Whether it did.
	 */
	public function publish( int $posts, int $waiting, int $failed ): bool {
		if ( ! $this->can_publish( $posts, $waiting, $failed ) ) {
			return false;
		}

		$this->live       = $this->next->at( Stage::COMPLETE );
		$this->next       = null;
		$this->has_missed = false;

		return true;
	}

	/**
	 * An index is gone, for example because the site was copied without its tables.
	 */
	public function lose( Generation $lost ): void {
		if ( $this->live?->number === $lost->number ) {
			$this->live       = null;
			$this->has_missed = false;
		}

		if ( $this->next?->number === $lost->number ) {
			$this->next = null;
		}
	}

	/**
	 * From now on nobody notes which posts change.
	 */
	public function stop_watching(): void {
		$this->has_missed = $this->live !== null;
		$this->next       = null;
	}

	private function has_too_many_failures( int $posts, int $failed ): bool {
		return $failed > 0 && $failed * 100 > ( $posts + $failed ) * self::MOST_FAILURES;
	}
}
