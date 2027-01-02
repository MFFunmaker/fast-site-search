/**
 * The synonyms: each set is a line of words that count as one another.
 *
 * A word becomes a tile as soon as a comma or Enter follows it. The arrow keys go from the text back to the tiles, where Enter
 * takes one back into the text and Delete removes it.
 */
( function ( app ) {
	const { __, _n, sprintf } = wp.i18n;
	const { open, close, toggle, reveal, resize, glide, isPressed, isLeaving } = app.motion;
	const { say, comma, number, plain } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector, within = page ) => within.querySelector( selector );

	const SEPARATORS = /[,;=\n،、]/;

	const partsOf = ( text ) => text.split( SEPARATORS ).map( ( part ) => part.trim() ).filter( Boolean );
	const isWord = ( text ) => ! /\s/.test( text );

	/**
	 * @param {Object}   options
	 * @param {Function} options.ask     Asks the server.
	 * @param {Object}   options.start   What the page came with.
	 * @param {Function} options.changed Is called after each change.
	 */
	app.words = ( { ask, start, changed } ) => {
		const list = find( '[data-synonyms]' );
		const legend = find( '[data-words-legend]' );
		// In how many posts words are. The empty list of PHP is an array here.
		const posts = new Map( Object.entries( start.words ?? {} ) );
		const sets = () => [ ...list.children ].filter( ( set ) => ! isLeaving( set ) );
		const tiles = ( set ) => [ ...set.querySelectorAll( '.fss-word' ) ];
		const wordsOf = ( set ) => tiles( set ).map( ( tile ) => tile.dataset.word );
		const inputOf = ( set ) => find( 'input', set );
		const boxOf = ( set ) => find( '.fss-box', set );
		const setOf = ( event ) => event.target.closest( '.fss-words' );
		const isDraft = ( set ) => Boolean( inputOf( set ).value.trim() );

		/* How it looks */

		const drawLegend = ( options ) => toggle( legend, posts.size > 0 && sets().some( ( set ) => tiles( set ).length > 0 ), options );

		const draw = ( set, options ) => {
			const words = wordsOf( set );
			const name = words.join( comma );
			const isKnown = words.length > 0 && words.every( ( word ) => posts.has( word ) );
			const input = inputOf( set );

			/* translators: %s: words with commas between them */
			find( '[data-remove-words]', set ).setAttribute( 'aria-label', sprintf( __( 'Remove %s', 'ikes-fast-site-search' ), name || __( 'this empty line', 'ikes-fast-site-search' ) ) );
			/* translators: %s: words with commas between them */
			input.setAttribute( 'aria-label', name ? sprintf( __( 'Another word for %s', 'ikes-fast-site-search' ), name ) : __( 'A word', 'ikes-fast-site-search' ) );
			input.placeholder = [ __( 'A word', 'ikes-fast-site-search' ), __( 'Another word for it', 'ikes-fast-site-search' ) ][ words.length ] ?? '';

			tiles( set ).forEach( ( tile ) => {
				const count = posts.get( tile.dataset.word );
				const button = tile.firstElementChild;

				tile.toggleAttribute( 'data-nowhere', count === 0 );
				say( find( '.fss-count', tile ), count === undefined ? '' : number.format( count ) );
				button.setAttribute( 'aria-label', count === undefined
					? tile.dataset.word
					/* translators: 1: a word, 2: number of posts, pages and so on */
					: sprintf( _n( '%1$s, %2$s item', '%1$s, %2$s items', count, 'ikes-fast-site-search' ), tile.dataset.word, number.format( count ) ) );
			} );

			reveal( find( '[data-words-hint]', set ), isKnown && words.length > 1 && words.every( ( word ) => posts.get( word ) === 0 )
				? __( 'None of these words are on your site yet, so nobody finds more with them.', 'ikes-fast-site-search' )
				: '', options );
		};

		const makeTile = ( word ) => {
			const tile = find( '[data-word-template]' ).content.firstElementChild.cloneNode( true );
			const [ button, remove ] = tile.children;

			tile.dataset.word = word;
			button.firstElementChild.textContent = word;
			/* translators: %s: a word */
			remove.setAttribute( 'aria-label', sprintf( __( 'Remove %s', 'ikes-fast-site-search' ), word ) );

			return tile;
		};

		const makeSet = ( words = [] ) => {
			const set = find( '[data-words-template]' ).content.firstElementChild.cloneNode( true );

			words.forEach( ( word ) => inputOf( set ).before( makeTile( word ) ) );

			return set;
		};

		/** Changes the tiles of a set, and the size of its box with them. */
		const rearrange = ( set, change ) => resize( boxOf( set ), () => glide( () => [ ...tiles( set ), inputOf( set ) ], change ) );

		let counting;

		/** Finds out where the new words are. */
		const count = () => {
			const words = [ ...new Set( sets().flatMap( wordsOf ).filter( ( word ) => ! posts.has( word ) ) ) ];

			clearTimeout( counting );

			if ( words.length ) {
				counting = setTimeout( async () => {
					for ( let i = 0; i < words.length; i += 500 ) {
						const found = await ask( 'words', { method: 'POST', data: { words: words.slice( i, i + 500 ) } } ).catch( () => null );

						Object.entries( found ?? {} ).forEach( ( [ word, its ] ) => posts.set( word, its ) );
					}

					sets().forEach( ( set ) => draw( set, { isOwn: true } ) );
					drawLegend( { isOwn: true } );
				}, 150 );
			}
		};

		/* Mistakes are pointed out when a line is left, and go as soon as they are mended. */

		const check = ( set, unusable = [] ) => {
			const input = inputOf( set );
			const error = find( '.fss-error', set );
			const words = wordsOf( set );
			const text = input.value.trim();
			const wrong = partsOf( text ).find( ( part ) => ! isWord( part ) ) ?? words.find( ( word ) => unusable.includes( word ) );
			let mistake = '';

			if ( wrong ) {
				/* translators: %s: what somebody typed */
				mistake = sprintf( __( '“%s” isn’t a single word, and only those work here.', 'ikes-fast-site-search' ), wrong );
			} else if ( words.length + partsOf( text ).length === 1 ) {
				mistake = __( 'Add a second word that means the same.', 'ikes-fast-site-search' );
			}

			error.id ||= `fss-error-${ Math.random().toString( 36 ).slice( 2 ) }`;
			reveal( error, mistake );

			if ( mistake ) {
				input.setAttribute( 'aria-invalid', 'true' );
			} else {
				input.removeAttribute( 'aria-invalid' );
			}

			input.setAttribute( 'aria-describedby', mistake ? `${ error.id } fss-words-help` : 'fss-words-help' );

			return mistake ? input : null;
		};

		const isChanged = ( set ) => {
			draw( set );
			drawLegend();

			if ( inputOf( set ).hasAttribute( 'aria-invalid' ) ) {
				check( set );
			}

			count();
			changed();
		};

		/* Between the text and the tiles */

		/** Makes tiles of what is typed. What isn't a word stays, so it can be mended. */
		const take = ( set, text = inputOf( set ).value ) => {
			const input = inputOf( set );
			const words = wordsOf( set );
			const parts = partsOf( text );
			const isNew = ( word, i ) => parts.findIndex( ( part ) => plain( part ) === plain( word ) ) === i && ! words.some( ( known ) => plain( known ) === plain( word ) );
			const taken = parts.filter( ( part, i ) => isWord( part ) && isNew( part, i ) );

			input.value = parts.filter( ( part ) => ! isWord( part ) ).join( ', ' );
			taken.forEach( ( word ) => input.before( makeTile( word ) ) );

			if ( taken.length ) {
				isChanged( set );
			}

			return ! input.value;
		};

		/** Gives a set these words. The tiles that it has already stay. */
		const fill = ( set, words ) => JSON.stringify( wordsOf( set ) ) === JSON.stringify( words ) || rearrange( set, () => {
			tiles( set ).filter( ( tile ) => ! words.includes( tile.dataset.word ) ).forEach( ( tile ) => tile.remove() );
			words.forEach( ( word, i ) => {
				const tile = tiles( set ).find( ( its ) => its.dataset.word === word ) ?? makeTile( word );

				// Moving the one with the focus would lose it.
				if ( tiles( set )[ i ] !== tile ) {
					( tiles( set )[ i ] ?? inputOf( set ) ).before( tile );
				}
			} );
		} );

		const remove = ( tile ) => {
			const set = tile.closest( '.fss-words' );

			rearrange( set, () => tile.remove() );
			isChanged( set );
		};

		/** Takes a word back into the text. */
		const edit = ( tile ) => {
			const set = tile.closest( '.fss-words' );
			const input = inputOf( set );

			if ( ! take( set ) ) {
				input.focus();
				check( set );
				return;
			}

			resize( boxOf( set ), () => {
				input.value = tile.dataset.word;
				tile.remove();
			} );
			input.focus();
			isChanged( set );
		};

		const nextTo = ( set, by ) => sets()[ sets().indexOf( set ) + by ];

		const removeSet = ( set ) => {
			const near = nextTo( set, 1 ) ?? nextTo( set, -1 );

			close( set, { box: boxOf( set ) } );
			( near ? inputOf( near ) : find( '[data-add-words]' ) ).focus( { preventScroll: true } );
			drawLegend();
			changed();
		};

		const addSet = () => {
			const set = makeSet();

			list.append( set );
			draw( set );
			open( set, { isSought: true, box: boxOf( set ) } );
			inputOf( set ).focus( { preventScroll: true } );
		};

		list.addEventListener( 'input', ( event ) => {
			const { value } = event.target;
			let end = -1;

			for ( let i = value.length - 1; i >= 0; i-- ) {
				if ( SEPARATORS.test( value[ i ] ) ) {
					end = i;
					break;
				}
			}

			if ( end >= 0 && ! event.isComposing ) {
				const set = setOf( event );
				const rest = value.slice( end + 1 ).trimStart();

				if ( take( set, value.slice( 0, end ) ) ) {
					event.target.value = rest;
				} else {
					event.target.value = rest ? `${ event.target.value }, ${ rest }` : event.target.value;
					check( set );
				}
			} else if ( event.target.hasAttribute( 'aria-invalid' ) ) {
				check( setOf( event ) );
			}
		} );

		list.addEventListener( 'paste', ( event ) => {
			const text = event.clipboardData.getData( 'text' );

			// The browser would take the line breaks out of a list.
			if ( /[\n\t]/.test( text.trim() ) ) {
				event.preventDefault();
				take( setOf( event ), `${ event.target.value },${ text.replace( /[\n\t]+/g, ',' ) }` );
			}
		} );

		list.addEventListener( 'keydown', ( event ) => {
			const set = setOf( event );
			const tile = event.target.closest( '.fss-word' );
			const all = tiles( set );
			const isFlipped = getComputedStyle( set ).direction === 'rtl';
			const [ back, on ] = isFlipped ? [ 'ArrowRight', 'ArrowLeft' ] : [ 'ArrowLeft', 'ArrowRight' ];
			const input = inputOf( set );
			const go = ( to ) => {
				event.preventDefault();
				( to?.firstElementChild ?? input ).focus();
			};

			if ( event.isComposing || event.ctrlKey || event.metaKey || event.altKey ) {
				return;
			}

			if ( tile ) {
				const at = all.indexOf( tile );

				if ( event.key === back ) {
					go( all[ Math.max( 0, at - 1 ) ] );
				} else if ( event.key === on ) {
					go( all[ at + 1 ] );
				} else if ( event.key === 'Home' ) {
					go( all[ 0 ] );
				} else if ( event.key === 'End' ) {
					go( null );
				} else if ( event.key === 'Delete' || event.key === 'Backspace' ) {
					go( event.key === 'Delete' ? all[ at + 1 ] : all[ at - 1 ] ?? all[ at + 1 ] );
					remove( tile );
				}
			} else if ( event.target === input ) {
				const isAtStart = input.selectionStart === 0 && input.selectionEnd === 0;

				if ( event.key === back && isAtStart && all.length ) {
					go( all.at( -1 ) );
				} else if ( event.key === 'Backspace' && isAtStart && ! input.value && all.length && ! event.repeat ) {
					event.preventDefault();
					edit( all.at( -1 ) );
				} else if ( event.key === 'Enter' ) {
					event.preventDefault();

					if ( input.value.trim() ) {
						take( set ) || check( set );
					} else if ( all.length ) {
						nextTo( set, 1 ) ? inputOf( nextTo( set, 1 ) ).focus() : addSet();
					}
				}
			}
		} );

		list.addEventListener( 'click', ( event ) => {
			const set = setOf( event );
			const tile = event.target.closest( '.fss-word' );

			if ( event.target.closest( '[data-remove-words]' ) ) {
				removeSet( set );
			} else if ( event.target.closest( '[data-remove-word]' ) ) {
				remove( tile );
				// On a phone this would open the keyboard.
				window.matchMedia( '(pointer: fine)' ).matches && inputOf( set ).focus();
			} else if ( tile ) {
				edit( tile );
			} else if ( event.target.closest( '.fss-box' ) ) {
				inputOf( set ).focus();
			}
		} );

		list.addEventListener( 'focusout', ( event ) => {
			const set = setOf( event );

			if ( set.contains( event.relatedTarget ) ) {
				return;
			}

			const leave = () => set.isConnected && ! isLeaving( set ) && ! set.contains( document.activeElement ) && ( take( set ), check( set ) );

			if ( isPressed() ) {
				// What appears now would move the button away from under the pointer.
				const done = new AbortController();
				const finish = () => {
					done.abort();
					queueMicrotask( leave );
				};

				[ 'pointerup', 'pointercancel' ].forEach( ( type ) => document.addEventListener( type, finish, { signal: done.signal } ) );
			} else {
				leave();
			}
		} );

		find( '[data-add-words]' ).addEventListener( 'click', addSet );

		sets().forEach( ( set ) => draw( set ) );
		drawLegend();

		return {
			/** Takes what is still being typed. */
			finish: () => sets().forEach( ( set ) => take( set ) ),

			/** The first input with a mistake. */
			check: ( unusable ) => sets().map( ( set ) => check( set, unusable ) ).find( Boolean ),

			isTyping: () => sets().some( isDraft ),

			/** Takes away what is no word yet. */
			forget: () => sets().forEach( ( set ) => ( inputOf( set ).value = '' ) ),

			read: () => sets().map( wordsOf ).filter( ( words ) => words.length > 0 ),

			/** Refreshes post counts after a new index becomes ready. */
			refresh: () => {
				posts.clear();
				count();
			},

			/**
			 * Changes only what is different, so what stays can move from where it is. What is no word yet stays as well, because
			 * nothing else has it.
			 */
			write: ( synonyms ) => {
				// First those that stay as they are, then those that are just leaving, then those with one of the words.
				const left = [ ...sets(), ...[ ...list.children ].filter( isLeaving ) ];
				const wanted = [];
				const match = ( isMatch ) => synonyms.forEach( ( words, i ) => {
					const at = wanted[ i ] ? -1 : left.findIndex( ( set ) => isMatch( set, wordsOf( set ), words ) );

					if ( at >= 0 ) {
						wanted[ i ] = left.splice( at, 1 )[ 0 ];
					}
				} );

				match( ( set, its, words ) => JSON.stringify( its ) === JSON.stringify( words ) );
				match( ( set, its, words ) => ! isLeaving( set ) && its.some( ( word ) => words.includes( word ) ) );
				left.filter( ( set ) => ! isLeaving( set ) && ( tiles( set ).length || ! isDraft( set ) ) ).forEach( ( set ) => close( set, { box: boxOf( set ) } ) );

				glide( sets, () => synonyms.forEach( ( words, i ) => {
					const set = wanted[ i ] ?? makeSet( words );
					const isNew = ! set.isConnected || isLeaving( set );

					set.isConnected || list.append( set );
					isNew && open( set, { box: boxOf( set ) } );

					if ( sets()[ i ] !== set ) {
						sets()[ i ].before( set );
					}

					fill( set, words );

					if ( words.includes( inputOf( set ).value.trim() ) ) {
						inputOf( set ).value = '';
					}

					draw( set );
					check( set );
				} ) );
				drawLegend();
				count();
			},
		};
	};
}( window.ikesFastSiteSearch ??= {} ) );
