/**
 * What is left out of the search: a line for each rule, and the sentence that makes a new one.
 *
 * A rule is a short text, such as "term:12" for a category. The server says what that is called and how many posts it leaves out.
 */
( function ( app ) {
	const { __, _n, sprintf } = wp.i18n;
	const { open, close, toggle, isLeaving } = app.motion;
	const { say, number, safeUrl } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector, within = page ) => within.querySelector( selector );

	/**
	 * @param {Object}   options
	 * @param {Function} options.ask     Asks the server.
	 * @param {Object}   options.start   What the page came with.
	 * @param {Function} options.changed Is called after each change.
	 */
	app.rules = ( { ask, start, changed } ) => {
		const list = find( '[data-rules]' );
		const single = find( '[data-single]', list );
		// What the server has said about rules
		const known = new Map( start.rules.map( ( rule ) => [ rule.rule, rule ] ) );
		const allLines = () => [ ...list.querySelectorAll( '[data-rule]' ) ];
		const lines = () => allLines().filter( ( line ) => ! isLeaving( line ) );
		const read = () => lines().map( ( line ) => line.dataset.rule );

		const learn = async ( rule ) => {
			if ( ! known.has( rule ) ) {
				known.set( rule, await ask( `left-out?rule=${ encodeURIComponent( rule ) }` ) );
			}

			return known.get( rule );
		};

		/* The lines */

		const makeLine = ( rule ) => {
			const line = find( '[data-rule-template]' ).content.firstElementChild.cloneNode( true );
			const { label, posts } = known.get( rule );

			line.dataset.rule = rule;
			find( '.fss-label', line ).textContent = label;
			find( '.fss-count', line ).textContent = number.format( posts );
			/* translators: %s: a rule, such as "Everything in Reports" */
			find( '[data-remove-rule]', line ).setAttribute( 'aria-label', sprintf( __( 'Don’t leave out any more: %s', 'ikes-fast-site-search' ), label ) );

			return line;
		};

		/** Changes only the lines that are different. One that is just leaving comes back. */
		const write = ( rules ) => {
			lines().filter( ( line ) => ! rules.includes( line.dataset.rule ) ).forEach( ( line ) => close( line ) );
			rules.forEach( ( rule, i ) => {
				const line = allLines().find( ( its ) => its.dataset.rule === rule ) ?? makeLine( rule );
				const isNew = ! line.isConnected || isLeaving( line );

				if ( isNew || lines()[ i ] !== line ) {
					( lines()[ i ] ?? single ).before( line );
				}

				isNew && open( line );
			} );
		};

		list.addEventListener( 'click', ( event ) => {
			const line = event.target.closest( '[data-remove-rule]' )?.closest( '[data-rule]' );

			if ( line ) {
				const at = lines().indexOf( line );
				const near = lines()[ at + 1 ] ?? lines()[ at - 1 ];

				close( line );
				( near ? find( '[data-remove-rule]', near ) : adding.hidden ? about : adding ).focus( { preventScroll: true } );
				describe();
				changed();
			}
		} );

		/* Those that were left out one by one */

		find( '[data-show-single]', single )?.addEventListener( 'click', async ( { currentTarget: button } ) => {
			const names = document.createElement( 'span' );

			names.className = 'fss-more';
			button.disabled = true;

			try {
				const items = await ask( 'left-out/single' );
				const links = items.map( ( { title, url } ) => {
					const link = document.createElement( 'a' );

					link.textContent = title;
					link.href = safeUrl( url );

					return link;
				} );

				names.append( ...links.flatMap( ( link, i ) => i ? [ ', ', link ] : [ link ] ) );

				if ( start.single > items.length ) {
					/* translators: %s: number of posts, after a list of other ones */
					names.append( ' ', sprintf( __( 'and %s more', 'ikes-fast-site-search' ), number.format( start.single - items.length ) ) );
				}
			} catch ( error ) {
				names.textContent = error.message;
			}

			button.replaceWith( names );
			names.querySelector( 'a' )?.focus( { preventScroll: true } );
		} );

		/* The sentence */

		const builder = find( '#fss-builder' );
		const adding = find( '[data-add-rule]' );
		const about = find( '[data-about]', builder );
		const would = find( '[data-would]', builder );
		const taking = find( '[data-take-rule]', builder );
		const partOf = ( kind, name ) => find( `[data-for="${ kind }"][data-${ name }]`, builder );
		// The lists that have been asked for, each with what there is to say when nothing is in it
		const lists = new Map();

		/** The rule that it makes now. Empty as long as nothing can be chosen. */
		const chosen = () => about.value === 'age'
			? `older:${ partOf( 'age', 'years' ).value }:${ partOf( 'age', 'type' ).value }`
			: partOf( about.value, 'choices' ).value;

		/** Says what the rule would do. */
		const describe = async () => {
			const rule = chosen();
			const isThere = read().includes( rule );

			taking.disabled = ! rule || isThere;
			would.toggleAttribute( 'data-old', ! taking.disabled && ! known.has( rule ) );

			if ( taking.disabled ) {
				say( would, isThere ? __( 'This is left out already.', 'ikes-fast-site-search' ) : lists.get( about.value )?.why ?? '' );
				return;
			}

			const text = await learn( rule ).then(
				/* translators: %s: number of posts, pages and so on */
				( { posts } ) => sprintf( _n( 'Leaves out %s item.', 'Leaves out %s items.', posts, 'ikes-fast-site-search' ), number.format( posts ) ),
				( error ) => error.message
			);

			// Somebody may have gone on in the meantime.
			if ( chosen() === rule && ! read().includes( rule ) ) {
				would.removeAttribute( 'data-old' );
				say( would, text );
			}
		};

		const makeOption = ( { rule, label } ) => new Option( label, rule );

		const makeGroup = ( { label, choices } ) => {
			const group = document.createElement( 'optgroup' );

			group.label = label;
			group.append( ...choices.map( makeOption ) );

			return group;
		};

		/** Gets what there is to choose. If that is too much for one list, a part of the name is asked for as well. */
		const load = async ( kind, search = '' ) => {
			const select = partOf( kind, 'choices' );
			const list = { why: '' };
			let groups = [];

			lists.set( kind, list );
			select.disabled = true;
			select.options.length || select.append( new Option( __( 'Loading…', 'ikes-fast-site-search' ), '' ) );

			try {
				const answer = await ask( `left-out/choices?about=${ kind }&search=${ encodeURIComponent( search ) }` );

				groups = answer.groups;
				list.why = groups.length ? '' : __( 'None found', 'ikes-fast-site-search' );

				if ( answer.has_more ) {
					partOf( kind, 'narrow' ).dataset.narrow = 'needed';
				}
			} catch ( error ) {
				list.why = error.message;
				list.hasFailed = true;
			}

			// Somebody may have typed more in the meantime.
			if ( lists.get( kind ) === list ) {
				select.replaceChildren( ...( groups.length > 1 ? groups.map( makeGroup ) : groups.flatMap( ( { choices } ) => choices.map( makeOption ) ) ) );
				select.disabled = false;
				draw();
			}
		};

		/** Shows the part of the sentence that belongs to what it is about. */
		const draw = () => {
			if ( about.value !== 'age' && ! lists.has( about.value ) ) {
				load( about.value );
			}

			builder.querySelectorAll( '[data-for]' ).forEach( ( control ) => {
				control.hidden = control.dataset.for !== about.value || control.dataset.narrow === '' || control.options?.length === 0;
			} );

			describe();
		};

		const show = ( isOpen ) => {
			adding.hidden = isOpen;
			adding.setAttribute( 'aria-expanded', isOpen );
			toggle( builder, isOpen, { isSought: isOpen } );
			( isOpen ? about : adding ).focus( { preventScroll: true } );

			if ( isOpen ) {
				// What has failed is asked for again.
				lists.forEach( ( { hasFailed }, kind ) => hasFailed && lists.delete( kind ) );
				draw();
			}
		};

		let narrowing;

		builder.addEventListener( 'change', ( { target } ) => target.matches( 'select' ) && draw() );
		builder.addEventListener( 'input', ( { target } ) => {
			if ( target.matches( '[data-narrow]' ) ) {
				clearTimeout( narrowing );
				narrowing = setTimeout( () => load( target.dataset.for, target.value.trim() ), 200 );
			}
		} );
		adding.addEventListener( 'click', () => show( true ) );
		find( '[data-cancel-rule]', builder ).addEventListener( 'click', () => show( false ) );
		taking.addEventListener( 'click', async () => {
			const rule = chosen();

			try {
				await learn( rule );
			} catch ( error ) {
				say( would, error.message );
				return;
			}

			if ( ! read().includes( rule ) ) {
				write( [ ...read(), rule ] );
				show( false );
				changed();
			}
		} );

		return { read, write };
	};
}( window.ikesFastSiteSearch ??= {} ) );
