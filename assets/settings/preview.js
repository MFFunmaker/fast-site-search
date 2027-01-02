/**
 * The search on the settings page: shows at once what a change does to the site's own results.
 *
 * With every answer the server sends what speaks for each post, also for those that could get to the top. So while somebody
 * drags a slider, the results are ranked here and follow without any delay, and the server confirms them afterwards.
 */
( function ( app ) {
	const { __, _n, sprintf } = wp.i18n;
	const { Spring, fade, isOn } = app.motion;

	const MOST = 8;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector ) => page.querySelector( selector );

	/**
	 * @param {Object}   options
	 * @param {Function} options.read         Gives the settings as they are on the page.
	 * @param {Function} options.ask          Asks the server.
	 * @param {Object}   options.start        What the page came with.
	 * @param {Function} options.isReady      Whether there is an index to search.
	 * @param {Function} options.fields       The names of the fields, in the order of their sliders.
	 * @param {Function} options.labelOf      What a field is called at its slider.
	 * @param {Function} options.showFieldsOf Shows at the sliders which fields a result owes its place to.
	 */
	app.preview = ( { read, ask, start, isReady, fields: fieldNames, labelOf, showFieldsOf } ) => {
		const search = find( '#fss-search' );
		const list = find( '[data-results]' );
		const gone = find( '[data-gone]' );
		const heard = find( '[data-heard]' );
		const message = find( '[data-message]' );
		const { say, show, comma, number, tenths, plain, mark, safeUrl } = app.text;
		const rows = new Map();
		// For fields that have no slider
		const labels = Object.create( null );

		let shown = [];
		let shownFor = null;
		let answer = null;
		// The answer that has everything for ranking here, and what it is an answer to.
		let contenders = null;
		let highlighted = null;

		/* One result */

		const makeRow = ( id ) => {
			const item = document.createElement( 'li' );
			const row = { item, id, widths: new Map() };

			item.className = 'fss-result';
			item.dataset.id = id;
			item.innerHTML = '<span class="fss-place"></span><span class="fss-picture" aria-hidden="true"></span><a target="_blank" rel="noopener noreferrer"><span></span> <span class="screen-reader-text"></span></a><span class="fss-moved"><span aria-hidden="true"></span><span class="screen-reader-text"></span></span><span class="fss-found"></span><span class="fss-score" aria-hidden="true"></span>';
			/* translators: Hidden accessibility text. */
			item.querySelector( 'a' ).lastChild.textContent = __( '(opens in a new tab)', 'ikes-fast-site-search' );
			row.part = Object.fromEntries( [ 'place', 'picture', 'moved', 'found', 'score' ].map( ( name ) => [ name, item.querySelector( `.fss-${ name }` ) ] ) );
			row.link = item.querySelector( 'a' );
			row.y = new Spring( 0, ( y ) => {
				item.style.transform = y ? `translateY(${ y }px)` : '';

				if ( ! y ) {
					item.removeAttribute( 'data-rising' );
				}
			}, { response: 0.38, bounce: 0.12 } );

			return row;
		};

		/** Marks the words that were looked for. Good enough to find them in a title again. */
		const writeTitle = ( element, title, terms ) => mark(
			element,
			title,
			[ ...title.matchAll( /[\p{L}\p{N}\p{M}]+(?:['’][\p{L}]+)*/gu ) ]
				.filter( ( { 0: word } ) => terms.has( plain( word ).replace( /['’]s$|['’]/g, '' ) ) )
				.map( ( { 0: word, index } ) => [ index, index + word.length ] )
		);

		const writeMoved = ( element, before, place ) => {
			const by = before === null ? 0 : before - place;
			const [ seen, read ] = element.children;

			element.toggleAttribute( 'data-up', before === null || by > 0 );

			if ( before === null ) {
				say( seen, __( 'New', 'ikes-fast-site-search' ) );
				say( read, __( 'New here', 'ikes-fast-site-search' ) );
			} else if ( by === 0 ) {
				say( seen, '' );
				say( read, '' );
			} else {
				say( seen, `${ by > 0 ? '↑' : '↓' } ${ Math.abs( by ) }` );
				say( read, sprintf(
					by > 0
						/* translators: %d: number of places */
						? _n( 'Up %d place', 'Up %d places', by, 'ikes-fast-site-search' )
						/* translators: %d: number of places */
						: _n( 'Down %d place', 'Down %d places', -by, 'ikes-fast-site-search' ),
					Math.abs( by )
				) );
			}
		};

		const writeFound = ( element, fields ) => {
			const names = fields.map( ( field ) => {
				const name = document.createElement( 'span' );

				name.dataset.in = field;
				name.toggleAttribute( 'data-on', field === highlighted );
				name.textContent = labelOf( field ) ?? labels[ field ];

				return name;
			} );
			/* translators: %s: names of fields, such as "Title, Text" */
			const [ before, after = '' ] = __( 'Found in: %s', 'ikes-fast-site-search' ).split( '%s' );

			element.replaceChildren( before, ...names.flatMap( ( name, i ) => i ? [ comma, name ] : [ name ] ), after );
		};

		/** The line under a result: as long as its score, with a part for each field that the words are in. */
		const drawScore = ( row ) => {
			let at = 0;
			const stops = [];

			row.widths.forEach( ( width, field ) => {
				if ( width.value > 0.001 ) {
					const from = `${ ( at * 100 ).toFixed( 2 ) }%`;
					const to = `${ ( ( at + width.value ) * 100 ).toFixed( 2 ) }%`;
					const colour = field === highlighted ? 'var(--fss-accent)' : 'var(--fss-score)';

					stops.push( `${ colour } ${ from } calc(${ to } - 2px)`, `transparent calc(${ to } - 2px) ${ to }` );
					at += width.value;
				}
			} );
			row.part.score.style.background = stops.length ? `linear-gradient(var(--fss-onward), ${ stops.join( ', ' ) }, transparent ${ ( at * 100 ).toFixed( 2 ) }%)` : '';
		};

		const safeImageUrl = ( image ) => {
			const clean = safeUrl( image );

			if ( ! clean ) {
				return '';
			}

			try {
				return encodeURI( decodeURI( clean ) );
			} catch {
				return encodeURI( clean );
			}
		};

		const writeRow = ( row, { post, score, parts }, place, best, found, isNew ) => {
			const fields = Object.keys( parts ).sort( ( a, b ) => parts[ b ] - parts[ a ] );
			const key = JSON.stringify( [ shownFor, post.title, post.url, post.image, found.terms ] );
			const fieldKey = JSON.stringify( fields );

			say( row.part.place, String( place ) );
			writeMoved( row.part.moved, post.before, place );

			if ( row.key !== key ) {
				const href = safeUrl( post.url );
				const image = safeImageUrl( post.image );

				row.key = key;
				if ( href ) {
					row.link.href = href;
				} else {
					row.link.removeAttribute( 'href' );
				}
				row.link.title = post.title;
				writeTitle( row.link.firstChild, post.title, found.termSet );
				row.part.picture.style.backgroundImage = image ? `url("${ image.replaceAll( '"', '%22' ) }")` : '';
			}

			if ( row.fields !== fieldKey ) {
				row.fields = fieldKey;
				writeFound( row.part.found, fields );
			}

			// In the order of the sliders, so that a part grows where it is.
			for ( const field of new Set( [ ...fieldNames(), ...fields, ...row.widths.keys() ] ) ) {
				const share = best > 0 ? ( parts[ field ] ?? 0 ) / best : 0;

				if ( share > 0 && ! row.widths.has( field ) ) {
					row.widths.set( field, new Spring( isNew ? share : 0, () => drawScore( row ), { response: 0.34 } ) );
				}

				row.widths.get( field )?.to( share );
			}

			drawScore( row );
		};

		/* All of them */

		const leave = ( row, top ) => {
			const { item } = row;

			row.y.stop();
			row.widths.forEach( ( width ) => width.stop() );
			rows.delete( row.id );

			if ( top === undefined ) {
				item.remove();
				return;
			}

			// It fades where it was, and no longer takes any room.
			item.style.top = `${ top }px`;
			item.style.transform = '';
			gone.append( item );
			item.animate( [ { opacity: 1, transform: 'none' }, { opacity: 0, transform: 'translateY(16px)' } ], { duration: 160, easing: 'ease-out' } ).finished.finally( () => item.remove() );
		};

		const drawResults = ( ranked, found ) => {
			const top = ranked.slice( 0, MOST );
			const isMoving = isOn();
			// A small screen has room for the first few only, and a hidden one has no place to move from or to.
			const isInSight = ( row ) => row.item.offsetParent !== null;
			const seen = new Map( isMoving ? [ ...rows.values() ].filter( isInSight ).map( ( row ) => [ row, row.item.offsetTop ] ) : [] );
			const focused = list.contains( document.activeElement ) ? document.activeElement : null;
			const ids = new Set( top.map( ( { post } ) => post.id ) );
			const best = top[ 0 ]?.score;

			rows.forEach( ( row ) => ids.has( row.id ) || leave( row, seen.has( row ) ? seen.get( row ) + row.y.value : undefined ) );
			page.toggleAttribute( 'data-pictures', found?.posts.some( ( post ) => post.image ) ?? false );

			top.forEach( ( result, i ) => {
				const isNew = ! rows.has( result.post.id );
				const row = rows.get( result.post.id ) ?? makeRow( result.post.id );

				rows.set( result.post.id, row );
				writeRow( row, result, i + 1, best, found, isNew );

				if ( list.children[ i ] !== row.item ) {
					list.insertBefore( row.item, list.children[ i ] ?? null );
				}
			} );

			for ( const { post } of top ) {
				const row = rows.get( post.id );

				if ( ! isMoving || ! isInSight( row ) ) {
					row.y.set( 0 );
					continue;
				}

				const before = seen.get( row );

				if ( before === undefined ) {
					// What gets here comes from below.
					row.y.shift( 24 );
					fade( row.item, 0, 1, 200 );
				} else if ( before !== row.item.offsetTop ) {
					row.item.toggleAttribute( 'data-rising', before > row.item.offsetTop );
					row.y.shift( before - row.item.offsetTop );
				} else {
					continue;
				}

				row.y.to( 0 );
			}

			if ( focused && document.activeElement !== focused ) {
				( focused.isConnected && list.contains( focused ) ? focused : list.querySelector( 'a' ) ?? search ).focus( { preventScroll: true } );
			}

			find( '[data-legend]' ).hidden = ! top.length;
			shown = top;
		};

		const time = new Spring( 0, ( ms ) => say( find( '.fss-ms' ), ms < 9.95 ? tenths.format( Math.max( 0, ms ) ) : number.format( Math.round( ms ) ) ), { response: 0.4 } );

		/* translators: %s: a word */
		const quoted = ( word ) => sprintf( __( '“%s”', 'ikes-fast-site-search' ), word );

		const messageFor = ( found, words, problem ) => {
			if ( problem ) {
				return problem;
			}

			if ( ! isReady() ) {
				return __( 'You can try searches here as soon as the index is ready.', 'ikes-fast-site-search' );
			}

			if ( ! words ) {
				return start.searches.length
					? __( 'Type something that your visitors look for, or try one of these:', 'ikes-fast-site-search' )
					: __( 'Type something that your visitors look for.', 'ikes-fast-site-search' );
			}

			if ( ! found ) {
				if ( /[\p{L}\p{N}]/u.test( words ) && /"|(?:^|[\s,+])-/.test( words ) ) {
					return __( 'WordPress itself answers searches with “quotes” or a -minus, so you can’t try them here. It doesn’t find what you leave out either.', 'ikes-fast-site-search' );
				}

				// What is longer than that is no word for the index either.
				return /(?<![\p{L}\p{N}])[\p{L}\p{N}]{1,64}(?![\p{L}\p{N}])/u.test( words )
					? __( 'WordPress itself answers this search, so you can’t try it here.', 'ikes-fast-site-search' )
					: __( 'There is no word in this, so WordPress itself answers it.', 'ikes-fast-site-search' );
			}

			if ( ! found.total ) {
				/* translators: %s: what somebody typed */
				return sprintf( __( 'With these settings, nothing is found for “%s”.', 'ikes-fast-site-search' ), words );
			}

			return found.corrections
				/* translators: 1: misspelled word, 2: other words */
				.map( ( { typed, meant } ) => sprintf( __( 'Nothing is found for “%1$s”, so this looks for %2$s.', 'ikes-fast-site-search' ), typed, meant.map( quoted ).join( comma ) ) )
				.join( ' ' );
		};

		/** Only what is about the words in the field can be seen. Its room stays, so the results below it don't jump while somebody types. */
		const showMessage = () => ( message.style.visibility = search.value.trim() === shownFor ? '' : 'hidden' );

		const writeTotal = ( total ) => {
			/* translators: %s: number of results */
			say( find( '.fss-total' ), sprintf( _n( '%s result', '%s results', total, 'ikes-fast-site-search' ), number.format( total ) ) );
		};

		const learn = ( found ) => {
			found.termSet = new Set( found.terms );
			for ( const [ key, value ] of Object.entries( found.labels ?? {} ) ) {
				labels[ key ] = value;
			}
		};

		/** What the server says. */
		const draw = ( found, words, problem ) => {
			answer = found;
			shownFor = words;

			if ( found ) {
				learn( found );
				time.to( found.milliseconds );
				writeTotal( found.total );
			}

			show( message, messageFor( found, words, problem ) );
			showMessage();
			find( '[data-speed]' ).hidden = ! found;
			find( '[data-searches]' ).hidden = Boolean( words ) || ! isReady();

			// Its order is the server's. The formula only adds what each field has brought.
			const judged = new Map( found ? app.rank( found, found.weights ).map( ( result ) => [ result.post.id, result ] ) : [] );

			drawResults( ( found?.posts ?? [] ).slice( 0, Math.min( MOST, found?.total ?? 0 ) ).map( ( post ) => judged.get( post.id ) ?? { post, score: 0, parts: {} } ), found );
		};

		/* Ranking here */

		const keyOf = ( words, { synonyms, rules } ) => JSON.stringify( [ words, synonyms, rules ] );

		/** Shows what the present weights do, if everything for it is here. */
		const drawAtOnce = () => {
			const words = search.value.trim();
			const settings = read();

			if ( contenders?.key !== keyOf( words, settings ) ) {
				return false;
			}

			const { found } = contenders;
			const ranked = app.rank( found, { ...found.weights, ...settings.weights }, settings.left_out_types );

			// When nothing is left, the server looks for other words.
			if ( ! ranked.length || ( ranked.length < MOST && ! found.has_all ) ) {
				return false;
			}

			if ( found.has_all ) {
				writeTotal( ranked.length );
			}

			show( message, messageFor( { ...found, total: ranked.length }, words ) );
			drawResults( ranked, found );

			return true;
		};

		/* Asking the server */

		let timer;
		let isAsking = false;
		let isOutdated = false;
		let isRankedHere = false;
		let version = 0;

		const askSoon = ( delay = 0 ) => {
			version++;
			showMessage();
			clearTimeout( timer );
			timer = setTimeout( askNow, delay );
		};

		const request = ( words, settings, thorough ) => ask( 'preview', {
			method: 'POST',
			data: { search: words, weights: settings.weights, synonyms: settings.synonyms, left_out_types: thorough ? [] : settings.left_out_types, rules: settings.rules, thorough },
		} );

		/** One question at a time, and always about the latest settings, so an old answer never comes after a new one. */
		const askNow = async () => {
			isOutdated = true;

			if ( isAsking ) {
				return;
			}

			isAsking = true;

			while ( isOutdated ) {
				const words = search.value.trim();
				const settings = read();
				const myVersion = version;

				isOutdated = false;

				try {
					const found = words && isReady() ? await request( words, settings, false ) : null;

					// While somebody moves a slider, this is better than nothing, but what is ranked here is newer.
					if ( myVersion === version || ( words === search.value.trim() && ! isRankedHere ) ) {
						draw( found, words );
					}
				} catch ( error ) {
					if ( myVersion === version ) {
						draw( null, words, error.message );
					}
				}
			}

			isAsking = false;
			gather();
		};

		/** Gets the posts that other weights could bring to the top, before somebody takes hold of a slider. */
		const gather = async () => {
			const words = shownFor;
			const settings = read();
			const key = keyOf( words, settings );

			// If a filter changes the weights as well, only the server knows what they come to. And when it has looked for other
			// words, another weight may find those that were typed.
			if ( ! answer || answer.corrections.length || contenders?.key === key || start.has_other_weights ) {
				return;
			}

			const mine = contenders = { key: null };
			const found = await request( words, settings, true ).catch( () => null );

			// By now it can be about other words as well, if a slider was moved since the last answer was asked for.
			if ( found && ! found.corrections.length && contenders === mine ) {
				learn( found );
				contenders = { key, found };
			}
		};

		/* What is heard */

		let first = null;
		let hearing;

		/** Who can't see the results move is told when another one gets to the top. */
		const tell = () => {
			clearTimeout( hearing );
			hearing = setTimeout( () => {
				if ( search.value.trim() !== shownFor ) {
					return;
				}

				const now = shown[ 0 ]?.post.title;

				if ( now && now !== first ) {
					/* translators: %s: title of a post */
					say( heard, sprintf( __( 'First now: %s', 'ikes-fast-site-search' ), now ) );
				}

				first = now;
			}, 900 );
		};

		const highlight = ( field ) => {
			if ( field !== highlighted ) {
				highlighted = field;
				list.querySelectorAll( '[data-in]' ).forEach( ( name ) => name.toggleAttribute( 'data-on', name.dataset.in === field ) );
				rows.forEach( drawScore );
			}
		};

		search.addEventListener( 'input', () => askSoon( 120 ) );
		search.closest( 'form' ).addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			askSoon();
		} );
		find( '[data-searches]' ).addEventListener( 'click', ( event ) => {
			if ( event.target.closest( 'button' ) ) {
				search.value = event.target.textContent;
				search.focus();
				askSoon();
			}
		} );

		// Which fields a result owes its place to
		const pointAt = ( id ) => {
			const result = shown.find( ( { post } ) => post.id === Number( id ) );

			showFieldsOf( result ? Object.keys( result.parts ) : null );
		};
		let pointing;

		list.addEventListener( 'pointerover', ( event ) => {
			if ( event.pointerType === 'mouse' ) {
				clearTimeout( pointing );
				pointing = setTimeout( pointAt, 120, event.target.closest( 'li' )?.dataset.id );
			}
		} );
		list.addEventListener( 'pointerleave', () => {
			clearTimeout( pointing );
			pointAt( null );
		} );
		list.addEventListener( 'focusin', ( event ) => event.target.matches( ':focus-visible' ) && pointAt( event.target.closest( 'li' )?.dataset.id ) );
		list.addEventListener( 'focusout', () => pointAt( null ) );

		// On a narrow screen only the results stay in sight, and what is above them goes.
		new ResizeObserver( () => page.style.setProperty( '--fss-above', `${ list.parentElement.offsetTop }px` ) ).observe( find( '[data-preview]' ) );

		draw( start.preview, search.value.trim() );
		first = shown[ 0 ]?.post.title;
		gather();

		return {
			highlight,

			/** After a change of the settings. */
			update: () => {
				isRankedHere = drawAtOnce();
				askSoon( isRankedHere ? 160 : 0 );
				tell();
			},

			/** After the index or what visitors have now is another. */
			startOver: () => {
				contenders = null;
				askSoon();
			},
		};
	};
}( window.ikesFastSiteSearch ??= {} ) );
