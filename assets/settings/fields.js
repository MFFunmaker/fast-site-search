/**
 * What counts most: a slider for each field.
 */
( function ( app ) {
	const { __, sprintf } = wp.i18n;
	const { open, close, glide, reveal, isOn, isLeaving } = app.motion;
	const { say } = app.text;
	const page = document.getElementById( 'ikes-fast-site-search' );
	const find = ( selector, within = page ) => within.querySelector( selector );

	/**
	 * @param {Object}   options
	 * @param {Function} options.changed   Is called after each change.
	 * @param {Function} options.highlight Shows at the results what a field does. Null is for none.
	 */
	app.fields = ( { changed, highlight } ) => {
		const list = find( '[data-fields]' );
		const usualButton = find( '[data-usual-weights]' );
		const template = find( '[data-field-template]' );
		const sliders = new WeakMap();
		const all = () => [ ...list.children ].filter( ( field ) => ! isLeaving( field ) );
		const inputOf = ( field ) => find( 'input', field );
		const weightOf = ( field ) => Number( inputOf( field ).value );
		const labelOf = ( field ) => find( 'label', field ).textContent;
		const fieldFor = ( name, among = all() ) => among.find( ( field ) => field.dataset.field === name );

		const draw = ( field ) => {
			const value = find( '.fss-value', field );
			const weight = weightOf( field );

			field.toggleAttribute( 'data-off', weight === 0 );
			say( value, weight === 0 ? value.dataset.off : String( weight ) );
			inputOf( field ).setAttribute( 'aria-valuetext', value.textContent );
			find( '.fss-thumb', field ).dataset.value = value.textContent;
			sliders.get( field )?.draw();
		};

		const drawAll = () => {
			all().forEach( draw );
			usualButton.hidden = all().every( ( field ) => inputOf( field ).value === field.dataset.usual );
		};

		const prepare = ( field ) => {
			/* translators: %s: name of a custom field */
			find( '[data-remove-field]', field )?.setAttribute( 'aria-label', sprintf( __( 'Stop searching %s', 'ikes-fast-site-search' ), labelOf( field ) ) );
			sliders.set( field, app.slider( find( '.fss-slider', field ) ) );
			draw( field );
		};

		const make = ( name, label, weight ) => {
			const field = template.content.firstElementChild.cloneNode( true );
			const input = inputOf( field );

			field.dataset.field = name;
			input.id = `fss-field-${ encodeURIComponent( name ) }`;
			input.value = weight;
			find( 'label', field ).htmlFor = input.id;
			find( 'label', field ).textContent = label;
			prepare( field );

			return field;
		};

		/** One that is just leaving comes back. */
		const leavingOrNew = ( name, label ) => fieldFor( name, [ ...list.children ] ) ?? make( name, label, 1 );

		/** Leads to the slider of a field. */
		const pointAt = ( field ) => {
			inputOf( field ).focus( { preventScroll: true } );
			field.removeAttribute( 'data-found' );
			requestAnimationFrame( () => field.setAttribute( 'data-found', '' ) );
			setTimeout( () => field.removeAttribute( 'data-found' ), 1200 );
		};

		const check = () => {
			const hasOne = all().some( ( field ) => weightOf( field ) > 0 );

			reveal( find( '[data-fields-error]' ), hasOne ? '' : __( 'Turn at least one up, or nobody finds anything.', 'ikes-fast-site-search' ) );

			return hasOne ? null : inputOf( list );
		};

		const isChanged = () => {
			drawAll();
			check();
			changed();
		};

		/* What a field does for the results: when the mouse rests on it, while its thumb is held, and with the keyboard. */

		let resting;
		const highlightSoon = ( field, delay ) => {
			clearTimeout( resting );
			resting = setTimeout( () => highlight( field?.dataset.field ?? null ), delay );
		};
		const focusedField = () => list.querySelector( 'input:focus-visible' )?.closest( '.fss-field' );

		list.addEventListener( 'pointerover', ( event ) => {
			if ( event.pointerType === 'mouse' && ! app.motion.isPressed() ) {
				highlightSoon( event.target.closest( '.fss-field' ), 100 );
			}
		} );
		list.addEventListener( 'pointerleave', () => app.motion.isPressed() || highlightSoon( focusedField(), 100 ) );
		list.addEventListener( 'pointerdown', ( event ) => highlightSoon( event.target.closest( '.fss-field' ), 0 ) );
		// After a press the pointer may be anywhere.
		document.addEventListener( 'pointerup', ( event ) => highlightSoon( event.pointerType === 'mouse' ? list.querySelector( '.fss-field:hover' ) : null, 100 ) );
		list.addEventListener( 'focusin', () => focusedField() && highlightSoon( focusedField(), 0 ) );
		list.addEventListener( 'focusout', () => highlightSoon( null, 0 ) );

		/* What people do */

		list.addEventListener( 'input', isChanged );

		// A digit is the value, and a 0 after a 1 makes it 10.
		let typed = '';
		let typedTarget = null;
		let typing;

		list.addEventListener( 'keydown', ( event ) => {
			if ( /^\d$/.test( event.key ) && event.target.matches( 'input' ) && ! ( event.ctrlKey || event.metaKey || event.altKey ) ) {
				clearTimeout( typing );
				if ( event.target !== typedTarget ) {
					typed = '';
					typedTarget = event.target;
				}
				typed = Number( typed + event.key ) <= Number( event.target.max ) ? String( Number( typed + event.key ) ) : event.key;
				typing = setTimeout( () => {
					typed = '';
					typedTarget = null;
				}, 800 );
				event.target.value = typed;
				isChanged();
			}
		} );

		list.addEventListener( 'click', ( event ) => {
			const field = event.target.closest( '[data-remove-field]' )?.closest( '.fss-field' );

			if ( field ) {
				close( field );
				find( '[data-add-field]' ).focus( { preventScroll: true } );
				isChanged();
			}
		} );

		usualButton.addEventListener( 'click', () => {
			all().forEach( ( field ) => ( inputOf( field ).value = field.dataset.usual ) );
			// The button goes away.
			inputOf( list ).focus( { preventScroll: true } );
			isChanged();
		} );

		all().forEach( ( field ) => {
			field.dataset.field = decodeURIComponent( field.dataset.field );
			prepare( field );
		} );
		drawAll();

		return {
			check,
			names: () => all().map( ( field ) => field.dataset.field ),
			labels: () => Object.fromEntries( all().map( ( field ) => [ field.dataset.field, labelOf( field ) ] ) ),
			has: ( name ) => Boolean( fieldFor( name ) ),

			show: ( name ) => {
				const field = fieldFor( name );

				pointAt( field );
				field.scrollIntoView( { block: 'nearest', behavior: isOn() ? 'smooth' : 'auto' } );
			},

			add: ( name, label ) => {
				const field = leavingOrNew( name, label );

				inputOf( field ).value = 1;
				field.isConnected || list.append( field );
				open( field, { isSought: true } );
				pointAt( field );
				isChanged();
			},

			read: () => Object.fromEntries( all().map( ( field ) => [ field.dataset.field, weightOf( field ) ] ) ),

			custom: () => all().filter( ( field ) => 'custom' in field.dataset ).map( ( field ) => field.dataset.field.slice( 'meta:'.length ) ),

			/** Changes only what is different, so what stays can move from where it is. */
			write: ( weights, custom, labels ) => {
				const names = custom.map( ( key ) => `meta:${ key }` );
				const isCustom = ( field ) => 'custom' in field.dataset;
				const others = all().filter( ( field ) => ! isCustom( field ) ).length;

				all().filter( ( field ) => isCustom( field ) && ! names.includes( field.dataset.field ) ).forEach( ( field ) => close( field ) );
				glide( all, () => names.forEach( ( name, i ) => {
					const isThere = fieldFor( name );
					const field = isThere ?? leavingOrNew( name, labels[ name ] );

					field.isConnected || list.append( field );
					isThere || open( field );

					// Moving the one with the focus would lose it.
					if ( all()[ others + i ] !== field ) {
						all()[ others + i ].before( field );
					}
				} ) );
				all().forEach( ( field ) => ( inputOf( field ).value = weights[ field.dataset.field ] ?? inputOf( field ).value ) );
				drawAll();
				reveal( find( '[data-fields-error]' ), '' );
			},

			/** Shows which fields a result owes its place to. Null is for no result. */
			showOnly: ( names ) => all().forEach( ( field ) => field.toggleAttribute( 'data-quiet', Boolean( names ) && ! names.includes( field.dataset.field ) ) ),
		};
	};
}( window.ikesFastSiteSearch ??= {} ) );
