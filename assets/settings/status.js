/**
 * How the index is doing, at the top of the settings page. While the page is open, it goes on with the work.
 */
( function ( app ) {
	const { __, _n, sprintf } = wp.i18n;
	const { Spring } = app.motion;
	const { say, number, safeUrl, setWaiting } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector, within = page ) => within.querySelector( selector );
	const pause = ( ms ) => new Promise( ( done ) => setTimeout( done, ms ) );

	/**
	 * @param {Object}   options
	 * @param {Function} options.ask     Asks the server.
	 * @param {Object}   options.start   What the page came with.
	 * @param {Function} options.isReady Is called whenever there is a new index.
	 */
	app.status = ( { ask, start, isReady } ) => {
		const line = find( '[data-status]' );
		const more = find( '[data-status-more]' );
		const progress = find( '[data-progress]' );
		const rebuildButton = find( '[data-rebuild]' );
		const failures = find( '[data-failures]' );
		const unprinted = find( '[data-unprinted]' );
		// What is in these two lists
		const drawn = new Map();
		// The server tells every two seconds or so how far it is. In between, the line goes on.
		const done = new Spring( 0, ( value ) => ( progress.value = value ), { response: 2.4, isOwn: true } );

		let status = start.status;
		let since = null;
		let epoch = 0;

		/** From how fast it has been so far. */
		const timeLeft = ( { read, expected } ) => {
			since ??= { read, time: performance.now() };

			const speed = ( read - since.read ) / ( performance.now() - since.time );
			const minutes = ( expected - read ) / speed / 60000;

			if ( ! ( performance.now() - since.time > 4000 && speed > 0 ) || minutes < 0 ) {
				return '';
			}

			return minutes < 1
				? __( 'Less than a minute left.', 'ikes-fast-site-search' )
				/* translators: %s: number of minutes */
				: sprintf( _n( 'About %s minute left.', 'About %s minutes left.', Math.round( minutes ), 'ikes-fast-site-search' ), number.format( Math.round( minutes ) ) );
		};

		/** What is read out when it changes, and what is only there to be seen because it changes all the time. */
		const textsFor = ( now ) => {
			if ( now.held_up ) {
				return [ __( 'The new index has to wait, because too many items could not be read.', 'ikes-fast-site-search' ) ];
			}

			if ( now.stage === 'reading' ) {
				return [
					__( 'Building the index.', 'ikes-fast-site-search' ),
					/* translators: 1: number of posts, pages and so on, 2: how many there are */
					sprintf( __( '%1$s of %2$s items read.', 'ikes-fast-site-search' ), number.format( now.read ), number.format( Math.max( now.read, now.expected ) ) ),
					timeLeft( now ),
				];
			}

			if ( now.stage ) {
				return [ __( 'Building the index: sorting the words.', 'ikes-fast-site-search' ) ];
			}

			if ( ! now.searchable ) {
				return [ __( 'The first index is about to be built.', 'ikes-fast-site-search' ) ];
			}

			if ( now.outdated ) {
				return [ __( 'A new index is about to be built.', 'ikes-fast-site-search' ) ];
			}

			return [
				now.waiting
					/* translators: %s: number of posts, pages and so on that have changed */
					? sprintf( _n( '%s change is waiting.', '%s changes are waiting.', now.waiting, 'ikes-fast-site-search' ), number.format( now.waiting ) )
					: __( 'The index is up to date.', 'ikes-fast-site-search' ),
				/* translators: %s: number of posts, pages and so on */
				sprintf( _n( '%s item in it.', '%s items in it.', now.posts, 'ikes-fast-site-search' ), number.format( now.posts ) ),
			];
		};

		/** Shows some posts, each with a link and a reason, or nothing when there are none. */
		const drawItems = ( list, summary, items ) => {
			const key = JSON.stringify( items );

			list.hidden = ! items.length;

			// Somebody may be at one of the links.
			if ( items.length && drawn.get( list ) !== key ) {
				drawn.set( list, key );
				find( 'summary', list ).textContent = summary;
				find( 'ul', list ).replaceChildren( ...items.map( ( { title, url, reason } ) => {
					const item = document.createElement( 'li' );
					const href = safeUrl( url );
					const link = document.createElement( href ? 'a' : 'span' );

					link.textContent = title;
					if ( href ) {
						link.href = href;
					}
					item.append( link, ` ${ reason }` );

					return item;
				} ) );
			}
		};

		const draw = ( now, fromPoll = false ) => {
			if ( ! fromPoll ) {
				epoch++;
			}

			const isBuilding = Boolean( now.stage ) && ! now.held_up;
			const isWaiting = now.stage || ! now.searchable || now.outdated;
			const isNew = now.searchable && ( ! status.searchable || ( status.stage && ! now.stage ) || ( status.outdated && ! now.outdated ) );

			if ( now.stage === 'reading' && since && now.read < since.read ) {
				since = null;
			}

			const [ heard, ...seen ] = textsFor( now );

			if ( isWaiting ) {
				seen.push( now.searchable
					? __( 'Visitors search the previous one until then.', 'ikes-fast-site-search' )
					: __( 'WordPress answers searches until then.', 'ikes-fast-site-search' ) );
			}

			status = now;
			line.parentElement.dataset.state = isWaiting ? 'waiting' : 'ready';
			say( line, heard );
			say( more, seen.filter( Boolean ).join( ' ' ) );

			progress.hidden = ! isBuilding;
			progress.max = Math.max( 1, now.expected );
			setWaiting( rebuildButton, isBuilding );

			if ( now.stage === 'reading' ) {
				now.read < done.value ? done.set( now.read ) : done.to( now.read );
			} else {
				done.stop();
				since = null;
				progress.removeAttribute( 'value' );
			}

			failures.open ||= now.held_up;
			drawItems( failures, __( 'Some items could not be read. They are tried again within the hour.', 'ikes-fast-site-search' ), now.failures );
			drawItems( unprinted, __( 'Some items can’t be found by what their blocks and shortcodes show, because that ends with an error. They are tried again when you save them.', 'ikes-fast-site-search' ), now.unprinted );
			isNew && isReady();
		};

		/**
		 * Starts WP-Cron without the cookies of the owner, because plugins may show more to a browser that has some. Only a site
		 * that is behind a password as a whole answers nothing without them.
		 */
		const startCron = async () => {
			const request = ( credentials ) => fetch( status.cron, { credentials } );

			( await request( 'omit' ) ).ok || await request( 'same-origin' );
		};

		/** What changes while the work goes on. The address of WP-Cron changes on its own. */
		const howFar = ( { cron, ...now } ) => JSON.stringify( now );

		let isFollowing = false;
		const MIN_INTERVAL = 600;
		const BASE_RETRY = 5000;
		const MAX_RETRY = 60000;

		/** Goes on with the work as long as there is some and somebody is looking. */
		const follow = async () => {
			if ( isFollowing ) {
				return;
			}

			isFollowing = true;
			let retryDelay = BASE_RETRY;

			while ( ! status.held_up && ( status.stage || status.waiting || status.outdated || ! status.searchable ) ) {
				while ( document.hidden ) {
					await new Promise( ( seen ) => document.addEventListener( 'visibilitychange', seen, { once: true } ) );
				}

				const myEpoch = epoch;
				const started = performance.now();

				try {
					const before = howFar( status );
					const next = await ask( 'index/work', { method: 'POST' } );
					retryDelay = BASE_RETRY;

					// A save or manual rebuild superseded this poll while it was in flight.
					if ( myEpoch !== epoch ) {
						continue;
					}

					draw( next, true );

					const elapsed = performance.now() - started;

					// If nothing has changed, another process is at it, or has to be: blocks and shortcodes are only read in the
					// background, as for a visitor. WordPress can't always start that itself. Space out the follow-up requests
					// so hosts with strict per-second limits (such as Pressable's 2 req/s cap) do not return 429.
					if ( before === howFar( status ) ) {
						if ( elapsed < MIN_INTERVAL ) {
							await pause( MIN_INTERVAL - elapsed );
						}

						startCron().catch( () => {} );
						await pause( 2000 );
					} else if ( elapsed < MIN_INTERVAL ) {
						await pause( MIN_INTERVAL - elapsed );
					}
				} catch ( error ) {
					const code = error?.data?.status ?? error?.status;

					if ( code === 401 || code === 403 ) {
						say( line, error.message );
						break;
					}

					if ( code === 429 ) {
						await pause( retryDelay );
						retryDelay = Math.min( MAX_RETRY, retryDelay * 2 );
					} else {
						await pause( 10000 );
					}
				}
			}

			isFollowing = false;
		};

		rebuildButton.addEventListener( 'click', async () => {
			if ( rebuildButton.getAttribute( 'aria-disabled' ) === 'true' ) {
				return;
			}

			setWaiting( rebuildButton, true );

			try {
				draw( await ask( 'index/rebuild', { method: 'POST' } ) );
				follow();
			} catch ( error ) {
				say( line, error.message );
				setWaiting( rebuildButton, false );
			}
		} );

		return { draw, follow, now: () => status };
	};
}( window.ikesFastSiteSearch ??= {} ) );
