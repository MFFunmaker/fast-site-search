/**
 * Adds a custom field: shows what is in each one that the site has, and which are worth searching.
 *
 * To screen readers this is a combobox with a list that is always open. The focus stays in the text field, and the arrow keys
 * go through the list. https://www.w3.org/WAI/ARIA/apg/patterns/combobox/
 */
( function ( app ) {
	const { __, _n, sprintf } = wp.i18n;
	const { unroll, rollUp, isPressed } = app.motion;
	const { say, show, number, plain, placesOf, mark } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector, within = page ) => within.querySelector( selector );

	/** What a value looks like, in two letters. */
	const LOOKS = { text: 'Aa', code: 'A1', number: '12', date: '31', switch: '0/1', link: '↗', data: '{ }' };

	const reasonFor = ( kind ) => ( {
		number: __( 'These are numbers, and few people search for those.', 'ikes-fast-site-search' ),
		date: __( 'These are dates, and few people search for those.', 'ikes-fast-site-search' ),
		switch: __( 'This is only yes or no, so there is nothing in it to search for.', 'ikes-fast-site-search' ),
		link: __( 'These are addresses of pages or files, and few people search for those.', 'ikes-fast-site-search' ),
		data: __( 'A plugin keeps its data in here, and nobody searches for that.', 'ikes-fast-site-search' ),
	} )[ kind ] ?? '';

	/**
	 * @param {Object}   options
	 * @param {Function} options.ask    Asks the server.
	 * @param {Function} options.has    Whether a custom field is searched already.
	 * @param {Function} options.choose Gets the name of the chosen one, and what people call it.
	 */
	app.picker = ( { ask, has, choose } ) => {
		const button = find( '[data-add-field]' );
		const panel = find( '#fss-picker' );
		const input = find( '#fss-picker-search' );
		const list = find( '#fss-picker-list' );
		const benefit = find( '[data-benefit]' );
		const template = find( '[data-option-template]' );
		const options = new Map();

		let known = null;
		let loading = null;
		let active = null;
		let isOpen = false;
		let hearing;

		/** Is asked for as soon as somebody is about to open the list, so it's there when they do. */
		const load = () => {
			loading ??= ask( 'custom-fields' ).then(
				( fields ) => {
					known = fields.map( ( field ) => ( { ...field, text: plain( [ field.label, field.name, ...field.samples ].join( '\n' ) ) } ) );
				},
				() => {
					// Next time it may work.
					loading = null;
				}
			).finally( () => {
				if ( isOpen ) {
					unroll( panel, draw );
				}
			} );
		};

		/* One field */

		/** The sample that has what is typed as a word of its own. */
		const sampleWith = ( typed, { samples } ) => {
			const isIn = ( sample ) => plain( sample ).split( /[^\p{L}\p{N}\p{M}]+/u ).includes( plain( typed ) );
			const sample = typed && samples.find( isIn );

			return sample ? [ typed, sample ] : [];
		};

		const benefitOf = ( field ) => {
			if ( field.isNew ) {
				return __( 'Your newest posts don’t have it. Check that the name is exactly as in the database.', 'ikes-fast-site-search' );
			}

			if ( has( field.name ) ) {
				return __( 'Visitors can search this one already. It takes you to its slider.', 'ikes-fast-site-search' );
			}

			if ( field.is_private ) {
				return __( 'This looks private. Anyone could find out what is in it by searching.', 'ikes-fast-site-search' );
			}

			const [ asTyped, sample ] = field.is_useful ? sampleWith( input.value.trim(), field ) : [];

			if ( sample ) {
				/* translators: 1: what somebody types into the search, 2: what is in a custom field */
				return sprintf( __( 'Whoever types “%1$s” would then find everything with “%2$s”.', 'ikes-fast-site-search' ), asTyped, sample );
			}

			return field.is_useful && field.example
				/* translators: 1: what somebody types into the search, 2: title of a post */
				? sprintf( __( 'Whoever types “%1$s” would then find “%2$s”.', 'ikes-fast-site-search' ), field.example.search, field.example.title )
				: reasonFor( field.kind );
		};

		const makeOption = ( field ) => {
			const option = template.content.firstElementChild.cloneNode( true );
			const [ first ] = field.posts.toSorted( ( a, b ) => b.with - a.with );

			option.id = `fss-option-${ options.size }`;
			option.dataset.name = field.name;
			find( '.fss-look', option ).textContent = LOOKS[ field.kind ];

			if ( first ) {
				/* translators: 1: a kind of content, such as "Products", 2: number of posts that have a custom field, 3: number of posts */
				find( '.fss-share', option ).firstChild.textContent = sprintf( __( '%1$s: %2$s of %3$s', 'ikes-fast-site-search' ), first.type, number.format( first.with ), number.format( first.of ) );
				find( '.fss-line', option ).style.setProperty( '--share', first.with / first.of );
			}

			return option;
		};

		const drawOption = ( field, words ) => {
			if ( ! options.has( field.name ) ) {
				options.set( field.name, makeOption( field ) );
			}

			const option = options.get( field.name );
			const write = ( selector, text ) => mark( find( selector, option ), text, words.flatMap( ( word ) => placesOf( word, text ) ) );

			write( '.fss-label', field.label );
			write( '.fss-samples', field.samples.join( ' · ' ) );
			write( '.fss-key', field.name );
			find( '.fss-added', option ).hidden = ! has( field.name );
			option.setAttribute( 'aria-description', benefitOf( field ) );

			return option;
		};

		const makeNew = ( name ) => {
			const option = template.content.firstElementChild.cloneNode( true );

			option.id = 'fss-option-new';
			option.dataset.name = name;
			option.dataset.new = '';
			find( '.fss-look', option ).textContent = '+';
			/* translators: %s: name of a custom field */
			find( '.fss-label', option ).textContent = sprintf( __( 'Add “%s”', 'ikes-fast-site-search' ), name );
			option.setAttribute( 'aria-description', benefitOf( { name, isNew: true } ) );

			return option;
		};

		/* The list */

		/** How well a field fits what is typed: its name counts more than what is in it. */
		const fit = ( field, words ) => words.reduce( ( sum, word ) => {
			const label = plain( field.label );

			return sum + ( label.startsWith( word ) ? 3 : label.includes( word ) || plain( field.name ).includes( word ) ? 2 : 1 );
		}, 0 );

		const groupsOf = ( fields ) => [
			[ __( 'Worth searching', 'ikes-fast-site-search' ), fields.filter( ( field ) => ! field.is_private && field.is_useful ) ],
			[ __( 'Rarely searched for', 'ikes-fast-site-search' ), fields.filter( ( field ) => ! field.is_private && ! field.is_useful ) ],
			[ __( 'Looks private', 'ikes-fast-site-search' ), fields.filter( ( field ) => field.is_private ) ],
		].filter( ( [ , its ] ) => its.length > 0 );

		const drawGroup = ( [ name, fields ], i, words ) => {
			const group = document.createElement( 'div' );
			const title = document.createElement( 'div' );

			title.id = `fss-group-${ i }`;
			title.className = 'fss-group';
			title.setAttribute( 'role', 'presentation' );
			title.textContent = name;
			group.setAttribute( 'role', 'group' );
			group.setAttribute( 'aria-labelledby', title.id );
			group.append( title, ...fields.map( ( field ) => drawOption( field, words ) ) );

			return group;
		};

		const all = () => [ ...list.querySelectorAll( '[role="option"]' ) ];

		const activate = ( option ) => {
			const field = option && ( known?.find( ( { name } ) => name === option.dataset.name && ! ( 'new' in option.dataset ) ) ?? { name: option.dataset.name, isNew: true } );

			active?.setAttribute( 'aria-selected', 'false' );
			active = option ?? null;
			active?.setAttribute( 'aria-selected', 'true' );
			input.setAttribute( 'aria-activedescendant', active?.id ?? '' );
			benefit.toggleAttribute( 'data-private', Boolean( field?.is_private ) && ! has( field.name ) );
			say( benefit, field ? benefitOf( field ) : '' );
		};

		/** What there is to choose, for those who can't see it. */
		const tell = ( text ) => {
			clearTimeout( hearing );
			hearing = setTimeout( () => say( find( '[data-heard-fields]' ), text ), 500 );
		};

		const draw = () => {
			const typed = input.value.trim();
			const words = plain( typed ).split( /\s+/ ).filter( Boolean );
			const isLoading = ! known && Boolean( loading );
			const fitting = ( known ?? [] )
				.filter( ( field ) => words.every( ( word ) => field.text.includes( word ) ) )
				.map( ( field ) => ( { field, fit: fit( field, words ) } ) )
				.sort( ( a, b ) => b.fit - a.fit )
				.map( ( { field } ) => field );
			const isKnown = known?.some( ( { name } ) => name === typed );
			const message = find( '[data-picker-message]' );

			list.replaceChildren( ...groupsOf( fitting ).map( ( group, i ) => drawGroup( group, i, words ) ), ...( typed && ! isKnown ? [ makeNew( typed ) ] : [] ) );
			list.setAttribute( 'aria-busy', isLoading );
			find( '[data-bones]' ).hidden = ! isLoading;
			show( message, isLoading || fitting.length || typed ? '' : known
				? __( 'Your posts have no custom fields yet. If you know the name of one, type it above.', 'ikes-fast-site-search' )
				: __( 'Your custom fields can’t be shown right now. If you know the name of one, type it above.', 'ikes-fast-site-search' ) );
			// Enter takes the first one. A finger takes any, so none is ahead of the others.
			activate( document.activeElement === input ? all()[ 0 ] : null );
			list.scrollTop = 0;

			tell( isLoading
				? __( 'Looking through your posts…', 'ikes-fast-site-search' )
				/* translators: %s: number of custom fields */
				: sprintf( _n( '%s custom field', '%s custom fields', fitting.length, 'ikes-fast-site-search' ), number.format( fitting.length ) ) );

			if ( known && ! typed ) {
				size();
			}
		};

		/** The list keeps the size that it has with all fields, so that it stays calm while somebody types. */
		const size = () => {
			list.style.minHeight = list.style.maxHeight = '';

			if ( list.scrollHeight > list.clientHeight ) {
				// It ends halfway through a field, never between two or below a heading. So everybody sees that there is more.
				const halves = all().map( ( option ) => option.offsetTop - list.offsetTop + option.offsetHeight / 2 );
				const height = halves.findLast( ( half ) => half <= list.clientHeight );

				list.style.maxHeight = height ? `min(${ height }px, 48dvh)` : '';
			}

			list.style.minHeight = `min(${ list.offsetHeight }px, 48dvh)`;
		};

		/* Opening and closing */

		const open = () => {
			isOpen = true;
			load();
			input.value = '';
			button.setAttribute( 'aria-expanded', 'true' );
			unroll( panel, () => {
				// On a phone this would open the keyboard over the list.
				if ( ! isPressedByTouch() ) {
					input.focus( { preventScroll: true } );
				}

				draw();
			} );
		};

		const close = () => {
			isOpen = false;
			button.setAttribute( 'aria-expanded', 'false' );
			rollUp( panel );
		};

		/** Closes it for somebody who isn't going anywhere else. */
		const leave = () => {
			close();
			button.focus( { preventScroll: true } );
		};

		const pick = ( option ) => {
			const { name } = option.dataset;

			close();
			choose( name, known?.find( ( field ) => field.name === name )?.label ?? name );
		};

		let lastPointer = '';
		const isPressedByTouch = () => isOnPointer() && lastPointer === 'touch';
		const isOnPointer = () => ! document.documentElement.hasAttribute( 'data-fss-keyboard' );

		document.addEventListener( 'pointerdown', ( event ) => {
			lastPointer = event.pointerType;
		}, true );
		button.addEventListener( 'pointerenter', load );
		button.addEventListener( 'focus', load );
		button.addEventListener( 'click', () => {
			if ( isOpen ) {
				close();
			} else {
				open();
			}
		} );

		find( '[data-close-picker]' ).addEventListener( 'click', leave );

		input.addEventListener( 'input', draw );
		input.addEventListener( 'focus', () => active || activate( all()[ 0 ] ) );
		panel.parentElement.addEventListener( 'keydown', ( event ) => {
			const step = { ArrowDown: 1, ArrowUp: -1 }[ event.key ];

			if ( event.isComposing || ! isOpen ) {
				return;
			}

			if ( step && ! event.altKey ) {
				const every = all();
				const next = every.at( active ? ( every.indexOf( active ) + step ) % every.length : step > 0 ? 0 : -1 );

				event.preventDefault();
				activate( next );
				next?.scrollIntoView( { block: 'nearest' } );
			} else if ( event.key === 'Enter' && event.target === input ) {
				event.preventDefault();
				active && pick( active );
			} else if ( event.key === 'Escape' ) {
				event.preventDefault();
				leave();
			}
		} );

		// Only when the mouse itself moves. While the arrow keys scroll the list, it rests over one option after another.
		list.addEventListener( 'pointermove', ( event ) => {
			const option = event.pointerType === 'mouse' && event.target.closest( '[role="option"]' );

			if ( option && option !== active ) {
				activate( option );
			}
		} );
		// The focus stays in the text field.
		list.addEventListener( 'mousedown', ( event ) => event.preventDefault() );
		list.addEventListener( 'click', ( event ) => {
			const option = event.target.closest( '[role="option"]' );

			option && pick( option );
		} );

		const isOutside = ( element ) => element && ! panel.contains( element ) && ! button.contains( element );

		panel.addEventListener( 'focusout', ( event ) => isOpen && ! isPressed() && isOutside( event.relatedTarget ) && close() );
		document.addEventListener( 'click', ( event ) => isOpen && event.target.isConnected && isOutside( event.target ) && close() );
	};
}( window.ikesFastSiteSearch ??= {} ) );
