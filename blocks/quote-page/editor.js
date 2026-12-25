/* The quote page block in the editor: a preview rendered by the server, the same HTML the page prints. */
( function ( wp ) {
	var el = wp.element.createElement;
	wp.blocks.registerBlockType( 'performant-request-a-quote/quote-page', {
		edit: function () {
			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el( wp.serverSideRender, { block: 'performant-request-a-quote/quote-page' } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
