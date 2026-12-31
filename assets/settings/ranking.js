/**
 * Ranks the results of a search again for other weights, without asking the server.
 *
 * The formula is that of Relevance.php, and Contracts/Preview.php explains what it is given. tests/scripts checks that both
 * give the same order. The server still has the last word: the page asks it as soon as a change is made.
 */
( function ( app ) {
	/**
	 * What one clause of the search is worth in one of its readings.
	 *
	 * @param {Object} terms   Amounts by closeness and field.
	 * @param {Object} weights By field.
	 * @param {number} rarity
	 * @param {number} saturation
	 *
	 * @return {{worth: number, sum: number, values: Object}} With what each field adds to the sum.
	 */
	const judgeReading = ( terms, weights, rarity, saturation ) => {
		const values = Object.create( null );
		let sum = 0;
		let nearest = 0;

		for ( const [ closeness, amounts ] of Object.entries( terms ) ) {
			let isSearched = false;

			for ( const [ field, amount ] of Object.entries( amounts ) ) {
				const value = amount * ( Object.hasOwn( weights, field ) ? weights[ field ] : 0 );

				if ( value > 0 ) {
					values[ field ] = ( values[ field ] ?? 0 ) + value;
					sum += value;
					isSearched = true;
				}
			}

			if ( isSearched ) {
				nearest = Math.max( nearest, Number( closeness ) );
			}
		}

		return { worth: rarity * nearest * sum / ( saturation + sum ), sum, values };
	};

	/**
	 * @param {Object} evidence A post's: readings by clause.
	 * @param {Object} weights  By field.
	 * @param {Object} found    What the server found.
	 *
	 * @return {{score: number, met: number, isFound: boolean, parts: Object}} The score, how many of the needed clauses the
	 *     post meets, whether one of these is enough to find it, and how much of the score each field has brought.
	 */
	const judge = ( evidence, weights, found ) => {
		const parts = Object.create( null );
		let score = 0;
		let met = 0;
		let isFound = false;

		for ( const [ clause, readings ] of Object.entries( evidence ) ) {
			const best = Object.values( readings )
				.map( ( terms ) => judgeReading( terms, weights, found.rarities[ clause ], found.saturation ) )
				.reduce( ( a, b ) => b.worth > a.worth ? b : a );

			if ( best.worth > 0 ) {
				score += best.worth;
				met += Number( clause ) < found.needed ? 1 : 0;
				isFound ||= Number( clause ) < found.leading;

				for ( const [ field, value ] of Object.entries( best.values ) ) {
					parts[ field ] = ( parts[ field ] ?? 0 ) + best.worth * value / best.sum;
				}
			}
		}

		return { score, met, isFound, parts };
	};

	/**
	 * @param {Object}   found   What the server found, with the evidence of each post.
	 * @param {Object}   weights By field.
	 * @param {string[]} leftOut Post types that are not found.
	 *
	 * @return {Array<{post: Object, score: number, met: number, isFound: boolean, parts: Object}>} The results among these posts, the best first.
	 */
	app.rank = ( found, weights, leftOut = [] ) => {
		const some = found.posts
			.filter( ( post ) => ! leftOut.includes( post.type ) )
			.map( ( post ) => ( { post, ...judge( post.evidence, weights, found ) } ) )
			.filter( ( { isFound } ) => isFound );
		const complete = some.filter( ( { met } ) => met === found.needed );
		const results = found.needed > 1 && complete.length >= found.enough ? complete : some;

		// Of those with the same score the newer one comes first.
		return results.sort( ( a, b ) => b.score - a.score || b.post.id - a.post.id );
	};
}( globalThis.ikesFastSiteSearch ??= {} ) );
