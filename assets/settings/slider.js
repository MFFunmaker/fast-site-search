/**
 * The sliders of the settings page.
 *
 * Each one is the browser's own range input, so keyboards, screen readers and touch work as everywhere. Only what is seen is
 * drawn here. The thumb goes where the pointer goes and not from step to step, is held a little by each whole number, gives
 * way past the ends and springs back.
 */
( function ( app ) {
	const { Spring } = app.motion;

	/** How firmly a whole number holds the thumb: 1 is not at all. */
	const HOLD = 2.2;
	/** How far the track can be pulled past its end, in pixels. */
	const MOST_PULL = 14;

	const clamp = ( value, least, most ) => Math.min( most, Math.max( least, value ) );
	const held = ( position ) => {
		const nearest = Math.round( position );
		const away = position - nearest;

		return nearest + Math.sign( away ) * Math.pow( Math.abs( away ) * 2, HOLD ) / 2;
	};

	/**
	 * @param {HTMLElement} slider With the input in it.
	 *
	 * @return {{draw: Function}} Draw it whenever the input has another value.
	 */
	app.slider = ( slider ) => {
		const input = slider.querySelector( 'input' );
		const most = Number( input.max );
		const value = () => Number( input.value );
		let pointer = null;
		let isFollowing = false;

		// In steps, so 5 is the middle of a slider from 0 to 10.
		const place = new Spring( value(), ( at ) => slider.style.setProperty( '--at', at / most ), { response: 0.36, bounce: 0.2 } );
		// What is left of the way from where the thumb was to the pointer.
		const behind = new Spring( 0, () => isFollowing && follow(), { response: 0.2 } );
		// The track gets longer and thinner, as if it was of rubber.
		const pull = new Spring( 0, ( by ) => {
			slider.style.setProperty( '--pull', by );
			slider.style.setProperty( '--stretch', 1 + Math.abs( by ) / slider.offsetWidth );
			slider.style.setProperty( '--thin', 1 - 0.4 * Math.min( 1, Math.abs( by ) / MOST_PULL ) );
		}, { response: 0.5 } );

		const read = ( event, thumb, isFlipped ) => {
			const box = slider.getBoundingClientRect();
			const from = isFlipped ? box.right - event.clientX : event.clientX - box.left;

			return { steps: ( from - thumb / 2 ) / ( box.width - thumb ) * most, step: ( box.width - thumb ) / most };
		};

		const position = () => clamp( held( clamp( pointer.steps - pointer.grip, 0, most ) ), value() - 0.5, value() + 0.5 );

		const follow = () => {
			// The input decides what the value is. The thumb is never further from it than half a step.
			const at = position();

			place.set( clamp( at + behind.value, 0, most ) );

			return at;
		};

		const pulled = () => {
			const over = ( pointer.steps - pointer.grip - clamp( pointer.steps - pointer.grip, 0, most ) ) * pointer.step;

			return over / ( 1.5 + Math.abs( over ) / MOST_PULL );
		};

		const start = () => {
			const from = place.value;

			isFollowing = true;
			behind.set( 0 );
			behind.shift( from - position() );
			behind.to( 0 );
		};

		let drag = null;

		const end = () => {
			if ( ! pointer ) {
				return;
			}

			drag?.abort();
			drag = null;
			pointer = null;
			isFollowing = false;
			behind.stop();
			slider.removeAttribute( 'data-held' );
			pull.to( 0 );
			draw();
		};

		const draw = () => {
			if ( ! isFollowing ) {
				place.to( value() );
			}
		};

		input.addEventListener( 'pointerdown', ( event ) => {
			if ( event.button !== 0 || pointer ) {
				return;
			}

			const style = getComputedStyle( slider );
			const thumb = parseFloat( style.getPropertyValue( '--thumb' ) );
			const isFlipped = style.direction === 'rtl';
			const { steps, step } = read( event, thumb, isFlipped );
			const isOnThumb = Math.abs( steps - place.value ) * step <= 14;

			// Taken at its edge, it stays so.
			pointer = { id: event.pointerId, steps, step, grip: isOnThumb ? steps - place.value : 0, thumb, isFlipped };
			slider.dataset.held = event.pointerType;

			// Bound only while dragging, so removing a custom field leaves no listeners on window.
			drag = new AbortController();
			const { signal } = drag;

			window.addEventListener( 'pointermove', ( moved ) => {
				if ( pointer?.id === moved.pointerId ) {
					Object.assign( pointer, read( moved, pointer.thumb, pointer.isFlipped ) );

					if ( isFollowing ) {
						follow();
						pull.set( pulled() );
					}
				}
			}, { signal } );
			[ 'pointerup', 'pointercancel' ].forEach( ( type ) => window.addEventListener( type, ( ended ) => pointer?.id === ended.pointerId && end(), { signal } ) );
			window.addEventListener( 'blur', end, { signal } );

			if ( isOnThumb ) {
				start();
			}
		} );

		input.addEventListener( 'input', () => {
			// After a press beside the thumb, or once a finger goes along the slider and not down the page.
			if ( pointer && ! isFollowing ) {
				start();
			} else if ( isFollowing ) {
				follow();
			}
		} );

		place.set( value() );

		return { draw };
	};
}( window.ikesFastSiteSearch ??= {} ) );
