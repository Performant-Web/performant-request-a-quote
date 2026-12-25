/* Add to quote: keeps the list in localStorage; no request, no cookie (SPEC F1, Must never 7). */
( function () {
	var KEY = 'perfquote_list';
	var MAX = 100;
	var t = window.perfquoteText || {};

	function say( box, text, url ) {
		box.textContent = text + ( url ? ' ' : '' );
		if ( url ) {
			var a = document.createElement( 'a' );
			a.href = url;
			a.textContent = t.view;
			box.appendChild( a );
		}
	}

	function variation( btn ) {
		var wrap = btn.parentNode.querySelector( '.perfquote-variations' );
		if ( wrap ) {
			var chosen = {};
			var selects = wrap.querySelectorAll( 'select' );
			for ( var i = 0; i < selects.length; i++ ) {
				if ( ! selects[ i ].value ) {
					return -1;
				}
				chosen[ selects[ i ].getAttribute( 'data-attr' ) ] = selects[ i ].value;
			}
			var map = JSON.parse( wrap.getAttribute( 'data-variations' ) || '[]' );
			for ( var j = 0; j < map.length; j++ ) {
				var ok = true;
				for ( var k in chosen ) {
					var v = map[ j ].a[ k ];
					if ( v && v !== chosen[ k ] ) {
						ok = false;
					}
				}
				if ( ok ) {
					return map[ j ].id;
				}
			}
			return -1;
		}
		var form = document.querySelector( 'form.variations_form' );
		if ( form ) {
			var input = form.querySelector( 'input.variation_id' );
			var id = input ? parseInt( input.value, 10 ) : 0;
			return id > 0 ? id : -1;
		}
		return 0;
	}

	function add( btn ) {
		var box = btn.parentNode.querySelector( '.perfquote-notice' );
		var p = parseInt( btn.getAttribute( 'data-product' ), 10 );
		var v = variation( btn );
		if ( v < 0 ) {
			return say( box, t.choose );
		}
		var list;
		try {
			list = JSON.parse( window.localStorage.getItem( KEY ) || '[]' );
			if ( ! Array.isArray( list ) ) {
				list = [];
			}
		} catch ( e ) {
			return say( box, t.blocked );
		}
		var line = null;
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].p === p && list[ i ].v === v ) {
				line = list[ i ];
			}
		}
		if ( line ) {
			line.q += 1;
		} else if ( list.length >= MAX ) {
			return say( box, t.full );
		} else {
			list.push( { p: p, v: v, q: 1 } );
		}
		try {
			window.localStorage.setItem( KEY, JSON.stringify( list ) );
		} catch ( e ) {
			return say( box, t.blocked );
		}
		// The link comes from the script's own data, not the page, so nothing in the DOM can become a URL.
		say( box, t.added, t.url );
	}

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest && e.target.closest( '.perfquote-add' );
		if ( btn ) {
			e.preventDefault();
			add( btn );
		}
	} );
} )();
