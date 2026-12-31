<?php

namespace IkesFastSiteSearch\Indexing\Domain;

/**
 * How far a new index is.
 */
enum Stage: string {

	/** The posts are being read, in the order of their IDs. */
	case READING = 'reading';

	/** What was read is being put in the order in which searches need it. */
	case SORTING = 'sorting';

	/** The posts that changed since the reading began are being read again. */
	case CATCHING_UP = 'catching up';

	/** Searches can use it. */
	case COMPLETE = 'complete';
}
