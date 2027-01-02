/**
 * How the settings page writes text and numbers.
 */
( function ( app ) {
	const numbers = ( options ) => {
		try {
			return new Intl.NumberFormat( document.documentElement.lang, options );
		} catch {
			// Not every language code of WordPress is one to browsers.
			return new Intl.NumberFormat( undefined, options );
		}
	};

	/** Screen readers read some elements out, so they are only touched when they say something else. */
	const say = ( element, text ) => {
		if ( element.textContent !== text ) {
			element.textContent = text;
		}
	};

	/**
	 * As the index writes words: small letters without accents, and without the vowel signs of Hebrew and Arabic. In other
	 * scripts such signs are part of the word, as Tokenizer.php says. Some letters depend on the language, so the server tells.
	 */
	const plain = ( text ) => text.toLowerCase()
		.normalize( 'NFC' ).replace( /\P{ASCII}/gu, ( letter ) => app.start?.letters?.[ letter ] ?? letter )
		.normalize( 'NFD' ).replace( /([\p{Script=Latin}ا])\p{M}+|(\p{Script=Greek})[\u0301\u0308]+/gu, '$1$2' )
		.normalize( 'NFC' ).replace( /[\u0300-\u036F\u0591-\u05BD\u05BF\u05C1\u05C2\u05C4\u05C5\u05C7\u0640\u064B-\u065F\u0670\u00AD\u200C\u200D\u2060\uFEFF]/g, '' );

	app.text = {
		number: numbers(),
		tenths: numbers( { minimumFractionDigits: 1, maximumFractionDigits: 1 } ),
		say,

		/** Between the items of a list. Not every language has the same one. */
		comma: wp.i18n._x( ', ', 'between the items of a list', 'ikes-fast-site-search' ),

		plain,

		/** A button that can't be used for a moment. If it was disabled, a browser would take the focus away from it. */
		setWaiting: ( button, isWaiting ) => {
			button.setAttribute( 'aria-disabled', isWaiting );
			button.classList.toggle( 'disabled', isWaiting );
		},

		/** Keeps only http(s) URLs so untrusted data can never inject javascript: links. */
		safeUrl: ( url ) => {
			if ( ! url ) {
				return '';
			}

			try {
				const parsed = new URL( url, window.location.origin );

				return parsed.protocol === 'http:' || parsed.protocol === 'https:' ? parsed.href : '';
			} catch {
				return '';
			}
		},

		/** An element without text is hidden. */
		show: ( element, text ) => {
			element.hidden = ! text;
			say( element, text );
		},

		/** Where something is in a text, whatever its accents and capitals. */
		placesOf: ( part, text ) => {
			const letters = [ ...text ];
			const starts = [];
			let length = 0;

			// A letter can become several, or none, so each one is looked at on its own.
			const all = letters.map( ( letter ) => {
				const its = plain( letter );

				starts.push( ...Array( its.length ).fill( length ) );
				length += letter.length;

				return its;
			} ).join( '' );
			const places = [];

			for ( let at = all.indexOf( part ); part && at >= 0; at = all.indexOf( part, at + part.length ) ) {
				places.push( [ starts[ at ], starts[ at + part.length ] ?? text.length ] );
			}

			return places;
		},

		/**
		 * Writes a text with some places in it marked.
		 *
		 * @param {Element}               element
		 * @param {string}                text
		 * @param {Array<[number,number]>} places Where each one starts and ends.
		 */
		mark: ( element, text, places ) => {
			const parts = [];
			let end = 0;

			for ( const [ from, to ] of places.toSorted( ( a, b ) => a[ 0 ] - b[ 0 ] || b[ 1 ] - a[ 1 ] ) ) {
				if ( from >= end ) {
					const mark = document.createElement( 'mark' );

					mark.textContent = text.slice( from, to );
					parts.push( text.slice( end, from ), mark );
					end = to;
				}
			}

			element.replaceChildren( ...parts, text.slice( end ) );
		},
	};
}( window.ikesFastSiteSearch ??= {} ) );
