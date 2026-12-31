/**
 * How things move on the settings page.
 *
 * Everything that moves is a spring. A spring has no fixed duration, and when it is sent somewhere else on its way it keeps
 * its speed, so nothing ever stops short or starts over. What people do with the keyboard doesn't move at all: they do it
 * often, and their hands are ahead of any animation.
 */
( function ( app ) {
	const calm = window.matchMedia( '(prefers-reduced-motion: reduce)' );
	const root = document.documentElement;
	const moving = new Set();
	let frame = 0;
	let byPointer = false;
	let isPressed = false;

	const step = ( now ) => {
		frame = 0;
		moving.forEach( ( spring ) => spring.draw( now ) );
		start();
	};

	const start = () => {
		if ( moving.size && ! frame ) {
			frame = requestAnimationFrame( step );
		}
	};

	class Spring {
		/**
		 * @param {number}   value           Where it is.
		 * @param {Function} show            Gets the value whenever it changes.
		 * @param {Object}   nature
		 * @param {number}   nature.response About how many seconds it takes.
		 * @param {number}   nature.bounce   From 0, which never goes too far, to 1.
		 * @param {boolean}  nature.isOwn    Whether it moves by itself, and not because of something that people do.
		 */
		constructor( value, show, { response = 0.32, bounce = 0, isOwn = false } = {} ) {
			Object.assign( this, { value, show, response, bounce, isOwn, target: value, speed: 0 } );
		}

		/** Sends it somewhere. */
		to( target, nature = {} ) {
			Object.assign( this, nature );

			if ( this.isOwn ? calm.matches : ! motion.isOn() ) {
				this.set( target );
				return;
			}

			if ( target === this.target && ( moving.has( this ) || this.value === target ) ) {
				return;
			}

			// It starts with the next frame, however long the page takes until then. If it's on its way, it goes on from the last one.
			Object.assign( this, { target, from: this.value, push: this.speed, since: this.speed ? this.now : null } );
			moving.add( this );
			start();
		}

		/** Puts it somewhere at once, and leaves it there. */
		set( value ) {
			this.stop();
			Object.assign( this, { value, target: value, speed: 0 } );
			this.show( value );
		}

		/** For something whose place on the page has changed: it seems to be where it was, and is as fast as before. */
		shift( by ) {
			const speed = this.isMoving ? this.speed : 0;

			this.stop();
			this.speed = speed;
			this.value += by;
			this.target = NaN;
		}

		stop() {
			moving.delete( this );
			this.speed = 0;
		}

		get isMoving() {
			return moving.has( this );
		}

		/** Where a damped spring is after some time, by its equation and not in steps, so it looks the same on any screen. */
		draw( now ) {
			this.now = now;
			this.since ??= now;

			const time = Math.max( 0, ( now - this.since ) / 1000 );
			const pace = 2 * Math.PI / this.response;
			const damping = 1 - this.bounce;
			const away = this.from - this.target;
			const fade = Math.exp( -damping * pace * time );
			let left;

			if ( damping < 1 ) {
				const beat = pace * Math.sqrt( 1 - damping * damping );
				const swing = ( this.push + damping * pace * away ) / beat;
				const cos = Math.cos( beat * time );
				const sin = Math.sin( beat * time );

				left = fade * ( away * cos + swing * sin );
				this.speed = fade * ( ( swing * beat - damping * pace * away ) * cos - ( away * beat + damping * pace * swing ) * sin );
			} else {
				const swing = this.push + pace * away;

				left = fade * ( away + swing * time );
				this.speed = fade * ( swing - pace * ( away + swing * time ) );
			}

			const size = Math.max( 1e-6, Math.abs( away ) + Math.abs( this.push ) * this.response );

			if ( Math.abs( left ) < size / 1000 && Math.abs( this.speed ) < size / 50 ) {
				this.set( this.target );
				return;
			}

			this.value = this.target + left;
			this.show( this.value );
		}
	}

	/** Browsers draw whole pixels. Left to themselves, lines of text would each jump to the next one at another moment. */
	const whole = ( size ) => Math.round( size * window.devicePixelRatio ) / window.devicePixelRatio;

	const pixels = ( size ) => parseFloat( size ) || 0;

	const heightOf = ( element ) => element.getBoundingClientRect().height;

	/** Scrolls until all of an element is in sight and not under the bar, along with something that is on its way from 0 to 1. */
	const seek = ( element ) => {
		const { top, bottom } = element.getBoundingClientRect();
		const { scrollPaddingBlockStart, scrollPaddingBlockEnd } = getComputedStyle( root );
		const above = top - pixels( scrollPaddingBlockStart );
		const below = bottom - root.clientHeight + pixels( scrollPaddingBlockEnd );
		const way = above < 0 ? above : Math.max( 0, Math.min( above, below ) );
		let gone = 0;

		return ( part ) => {
			const now = Math.round( way * part );

			window.scrollBy( { top: now - gone, behavior: 'instant' } );
			gone = now;
		};
	};

	/**
	 * Something that opens and closes between other things.
	 *
	 * It takes up a little more or less room in each frame. So what is below it moves because the page is laid out like that, and
	 * never lies over anything. What is in it keeps its size and its place, and is covered by what comes closer.
	 */
	class Fold {
		constructor( element, isOpen ) {
			this.element = element;
			this.spring = new Spring( Number( isOpen ), () => this.draw() );
		}

		/**
		 * @param {boolean}  isOpen
		 * @param {Object}   options
		 * @param {boolean}  options.isOwn    See Spring.
		 * @param {boolean}  options.isSought Whether the page scrolls along until it's in sight.
		 * @param {Element}  options.box      What is in it and has a border. That isn't covered but gets lower, so it's always whole.
		 * @param {Function} options.gone     Is called when it has closed.
		 */
		to( isOpen, { isOwn = false, isSought = false, box = null, gone } ) {
			const { element, spring } = this;

			if ( ! spring.isMoving ) {
				const { display, rowGap } = getComputedStyle( element.parentElement );

				this.gap = pixels( getComputedStyle( element ).marginBlockStart ) + ( display === 'flex' ? pixels( rowGap ) : 0 );
				this.box = box;
				this.full = box && heightOf( box );
			}

			this.gone = gone;
			this.from = spring.value;
			this.scroll = isSought ? seek( element ) : null;
			spring.to( Number( isOpen ), { isOwn, response: isOpen ? 0.32 : 0.28 } );

			if ( spring.isMoving ) {
				this.draw();
			}
		}

		draw() {
			const { element, spring, box, full, from } = this;
			const open = spring.value;

			if ( spring.isMoving ) {
				const boxHeight = box ? heightOf( box ) : 0;
				const height = heightOf( element ) + ( box ? full - boxHeight : 0 );
				let missing = whole( ( 1 - open ) * ( height + this.gap ) );

				if ( box ) {
					// What is below it in the element is covered first.
					const clipped = Math.max( 0, Math.min( full, height - missing ) );

					Object.assign( box.style, { height: `${ clipped }px`, overflow: 'clip' } );
					missing -= full - clipped;
				}

				Object.assign( element.style, {
					marginBlockEnd: `${ -missing }px`,
					// Only from below: some things stick out at the sides.
					clipPath: `inset(-2px -60px ${ missing - 2 }px)`,
					opacity: Math.min( 1, Math.max( 0, ( open - 0.3 ) / 0.6 ) ),
				} );
			} else {
				Object.assign( element.style, { marginBlockEnd: '', clipPath: '', opacity: '' } );
				Object.assign( box?.style ?? {}, { height: '', overflow: '' } );

				if ( ! open ) {
					this.gone?.();
				}
			}

			this.scroll?.( spring.isMoving && Math.abs( 1 - from ) > 1e-6 ? ( open - from ) / ( 1 - from ) : 1 );
		}
	}

	const folds = new WeakMap();

	const foldOf = ( element, isOpen ) => {
		if ( ! folds.has( element ) ) {
			folds.set( element, new Fold( element, isOpen ) );
		}

		return folds.get( element );
	};

	/** How far elements are from where they belong. */
	const offsets = new WeakMap();

	const offsetsOf = ( element ) => {
		if ( ! offsets.has( element ) ) {
			const show = () => {
				const { x, y } = offsets.get( element );

				element.style.transform = x.value || y.value ? `translate(${ x.value }px, ${ y.value }px)` : '';
			};

			offsets.set( element, { x: new Spring( 0, show ), y: new Spring( 0, show ) } );
		}

		return offsets.get( element );
	};

	/** What has been taken out of a line fades where it was, and is covered by what takes its place. */
	const letGo = ( element, { box, gap, isFlipped } ) => {
		const there = new Spring( 1, ( value ) => {
			const covered = ( 1 - value ) * ( box.width + gap );

			if ( there.isMoving ) {
				Object.assign( element.style, { opacity: value * value, clipPath: isFlipped ? `inset(0 0 0 ${ covered }px)` : `inset(0 ${ covered }px 0 0)` } );
			} else {
				element.remove();
			}
		} );

		element.inert = true;
		element.classList.add( 'fss-ghost' );
		Object.assign( element.style, { transform: '', top: `${ box.top }px`, left: `${ box.left }px`, width: `${ box.width }px` } );
		document.getElementById( 'ikes-fast-site-search' ).append( element );
		there.to( 0 );
	};

	/** The heights of what grows and shrinks by itself. */
	const heights = new WeakMap();

	const heightFor = ( element, show ) => {
		if ( ! heights.has( element ) ) {
			const height = new Spring( 0, ( value ) => {
				element.style.height = height.isMoving ? `${ whole( value ) }px` : '';
				height.also?.( value );
			} );

			heights.set( element, height );
		}

		return Object.assign( heights.get( element ), { also: show } );
	};

	/** Only the last bit of what rolls up fades, where it can't get any lower than its own padding. */
	const opacityAt = ( height ) => Math.min( 1, Math.max( 0, ( height - 16 ) / 32 ) );

	const motion = {
		Spring,

		/** Whether what happens now may move. */
		isOn: () => byPointer && ! calm.matches,

		/** Whether a button or finger is down. */
		isPressed: () => isPressed,

		/** Makes room for something that is new on the page, or that was about to go. */
		open: ( element, options = {} ) => {
			element.hidden = element.inert = false;
			element.removeAttribute( 'data-leaving' );
			foldOf( element, false ).to( true, options );
		},

		/** Takes something from the page. Until the gap has closed it's still there, but nobody can use it any more. */
		close: ( element, options = {} ) => {
			element.inert = true;
			element.setAttribute( 'data-leaving', '' );
			foldOf( element, true ).to( false, { gone: () => element.remove(), ...options } );
		},

		isLeaving: ( element ) => 'leaving' in element.dataset,

		/** Opens or closes something that is hidden when there is no use for it. */
		toggle: ( element, isWanted, options = {} ) => {
			if ( isWanted === ( ! element.hidden && ! motion.isLeaving( element ) ) ) {
				return;
			}

			if ( isWanted ) {
				motion.open( element, options );
			} else {
				motion.close( element, { gone: () => ( element.hidden = true ), ...options } );
			}
		},

		/** A line that is only there when it says something. */
		reveal: ( element, text, options ) => {
			if ( text ) {
				app.text.say( element, text );
			}

			motion.toggle( element, Boolean( text ), options );
		},

		/** Lets something grow or shrink to the height that a change gives it. */
		resize: ( element, change, also ) => {
			const before = heightOf( element );

			change();
			element.style.height = '';

			const after = heightOf( element );
			const height = heightFor( element, also );

			if ( ! height.isMoving ) {
				height.set( before );
			}

			height.to( after, { response: 0.32 } );
			height.show( height.value );
		},

		/**
		 * Rolls something down that lies over the page. It's never see-through, because two texts over each other can't be read.
		 *
		 * @param {Element}  element
		 * @param {Function} change  Fills it. It can be called again when it's open and something else belongs in it.
		 */
		unroll: ( element, change ) => {
			let scroll;
			let from;
			let to;

			element.inert = false;
			element.removeAttribute( 'data-leaving' );
			motion.resize( element, () => {
				from = heightOf( element );
				element.hidden = false;
				change();
				element.style.height = '';
				to = heightOf( element );
				scroll = seek( element );
			}, ( height ) => {
				element.style.opacity = height === to ? '' : opacityAt( height );
				scroll( height === to || to === from ? 1 : ( height - from ) / ( to - from ) );
			} );
		},

		/** Rolls it up again. */
		rollUp: ( element ) => {
			const height = heightFor( element, ( value ) => {
				element.style.opacity = value ? opacityAt( value ) : '';
				element.hidden = ! value;
			} );

			if ( ! height.isMoving ) {
				height.set( heightOf( element ) );
			}

			element.inert = true;
			element.setAttribute( 'data-leaving', '' );
			height.to( 0, { response: 0.24 } );
		},

		/**
		 * Lets elements glide to their new places after a change of their order or number.
		 *
		 * @param {Function} elements Gives them.
		 * @param {Function} change
		 */
		glide: ( elements, change ) => {
			if ( ! motion.isOn() ) {
				change();
				return;
			}

			const before = new Map( elements().map( ( element ) => {
				const { columnGap, direction } = getComputedStyle( element.parentElement );

				return [ element, { box: element.getBoundingClientRect(), gap: pixels( columnGap ), isFlipped: direction === 'rtl' } ];
			} ) );

			change();

			for ( const element of elements() ) {
				const old = before.get( element )?.box;
				const now = element.getBoundingClientRect();
				const { x, y } = offsetsOf( element );

				if ( old ) {
					for ( const [ spring, away ] of [ [ x, old.left - now.left ], [ y, old.top - now.top ] ] ) {
						if ( Math.abs( away ) > 0.5 ) {
							spring.shift( away );
							spring.to( 0 );
						}
					}
				} else if ( ! folds.get( element )?.spring.isMoving ) {
					motion.fade( element, 0, 1, 200 );
				}
			}

			before.forEach( ( old, element ) => element.isConnected || letGo( element, old ) );
		},

		/** Fades something in or out. This is gentle enough for everyone. */
		fade: ( element, from, to, duration = 160 ) => element.animate( [ { opacity: from }, { opacity: to } ], { duration, easing: 'ease-out' } ),
	};

	const isUsing = ( pointer ) => {
		byPointer = pointer;
		root.toggleAttribute( 'data-fss-keyboard', ! pointer );
	};

	document.addEventListener( 'pointerdown', () => {
		isPressed = true;
		isUsing( true );
	}, true );
	[ 'pointerup', 'pointercancel' ].forEach( ( type ) => document.addEventListener( type, () => ( isPressed = false ), true ) );
	document.addEventListener( 'keydown', ( event ) => {
		// These are also held while clicking.
		if ( ! [ 'Control', 'Shift', 'Alt', 'Meta' ].includes( event.key ) ) {
			isUsing( false );
		}
	}, true );

	app.motion = motion;
}( window.ikesFastSiteSearch ??= {} ) );
