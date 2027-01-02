/**
 * Quick edit has one form for all lines of a list. This sets its checkbox "Leave this out of the search" for the line that is
 * edited. The column that WordPress needs for it is never seen.
 */
( function ( quickEdit ) {
	const NAME = 'ikes_fast_site_search_left_out';
	const { edit } = quickEdit;

	// When somebody hides a column, WordPress keeps the names of all hidden ones with that user, also after this plugin is gone.
	// It finds them by this ID.
	document.getElementById( NAME )?.removeAttribute( 'id' );

	quickEdit.edit = function ( line ) {
		const result = edit.apply( this, arguments );
		const id = typeof line === 'object' ? this.getId( line ) : line;
		const checkbox = document.querySelector( `#edit-${ id } input[name="${ NAME }"]` );

		if ( checkbox ) {
			checkbox.checked = document.querySelector( `#inline_${ id } .${ NAME }` )?.textContent === '1';
		}

		return result;
	};
}( window.inlineEditPost ) );
