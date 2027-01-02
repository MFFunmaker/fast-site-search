/**
 * The checkbox "Leave this out of the search" in the block editor, below the status and the date of a post.
 */
( function ( wp ) {
	const { createElement } = wp.element;
	const { __ } = wp.i18n;
	const { useSelect, useDispatch } = wp.data;
	// Before WordPress 6.6 it was in the other one.
	const PluginPostStatusInfo = wp.editor?.PluginPostStatusInfo ?? wp.editPost.PluginPostStatusInfo;
	const FIELD = 'ikes_fast_site_search_left_out';

	const LeaveOut = () => {
		const isLeftOut = useSelect( ( select ) => select( 'core/editor' ).getEditedPostAttribute( FIELD ), [] );
		const { editPost } = useDispatch( 'core/editor' );

		// What nobody searches, such as a template, doesn't have this field.
		return typeof isLeftOut === 'boolean' && createElement(
			PluginPostStatusInfo,
			null,
			createElement( wp.components.CheckboxControl, {
				__nextHasNoMarginBottom: true,
				label: __( 'Leave this out of the search', 'ikes-fast-site-search' ),
				checked: isLeftOut,
				onChange: ( isChecked ) => editPost( { [ FIELD ]: isChecked } ),
			} )
		);
	};

	wp.plugins.registerPlugin( 'ikes-fast-site-search', { render: LeaveOut } );
}( window.wp ) );
