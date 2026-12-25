( function () {
	// The quote page: the list from localStorage, names and images from WooCommerce's Store API, and the form
	// sent to our REST route. Prices are never shown or sent (SPEC F2, Must never 5).
	var KEY = 'perfquote_list';
	var pg = window.perfquotePage;
	var root = pg && document.querySelector( '.perfquote-page' );
	if ( ! root ) {
		return;
	}
	var form = root.querySelector( '.perfquote-form' );
	var region = root.querySelector( '.perfquote-list' );
	var status = root.querySelector( '.perfquote-status' );
	var send = root.querySelector( '.perfquote-send' );
	var tokenAsked = false;

	function read() {
		try {
			var l = JSON.parse( window.localStorage.getItem( KEY ) || '[]' );
			return Array.isArray( l ) ? l : [];
		} catch ( e ) {
			return [];
		}
	}

	function write( list ) {
		try {
			if ( list.length ) {
				window.localStorage.setItem( KEY, JSON.stringify( list ) );
			} else {
				window.localStorage.removeItem( KEY );
			}
		} catch ( e ) {}
	}

	function el( tag, text ) {
		var n = document.createElement( tag );
		if ( text ) {
			n.textContent = text;
		}
		return n;
	}

	function getJson( url ) {
		return window.fetch( url, { credentials: 'same-origin' } ).then( function ( r ) {
			return r.ok ? r.json() : null;
		} );
	}

	function draw( list, names, notes ) {
		region.textContent = '';
		notes.forEach( function ( n ) {
			region.appendChild( el( 'p', n ) );
		} );
		if ( ! list.length ) {
			region.appendChild( el( 'p', pg.empty ) );
			if ( send ) {
				send.disabled = true;
			}
			return;
		}
		var table = el( 'table' );
		table.className = 'perfquote-lines';
		var head = el( 'tr' );
		head.appendChild( el( 'th', pg.product ) );
		head.appendChild( el( 'th', pg.quantity ) );
		head.appendChild( el( 'th' ) );
		table.appendChild( el( 'thead' ) ).appendChild( head );
		var body = table.appendChild( el( 'tbody' ) );
		list.forEach( function ( line, i ) {
			var info = names[ line.v || line.p ] || {};
			var row = el( 'tr' );
			var name = el( 'td' );
			if ( info.image ) {
				var img = el( 'img' );
				img.src = info.image;
				img.alt = '';
				img.width = 48;
				img.height = 48;
				name.appendChild( img );
			}
			name.appendChild( document.createTextNode( info.name || '' ) );
			row.appendChild( name );
			var qty = el( 'input' );
			qty.type = 'number';
			qty.min = 1;
			qty.max = 9999;
			qty.value = line.q;
			qty.setAttribute( 'aria-label', pg.quantity + ': ' + ( info.name || '' ) );
			qty.addEventListener( 'change', function () {
				var q = Math.min( 9999, Math.max( 1, parseInt( qty.value, 10 ) || 1 ) );
				qty.value = q;
				var l = read();
				if ( l[ i ] ) {
					l[ i ].q = q;
					write( l );
				}
			} );
			row.appendChild( el( 'td' ) ).appendChild( qty );
			var rm = el( 'button', pg.remove );
			rm.type = 'button';
			rm.className = 'perfquote-remove button';
			rm.addEventListener( 'click', function () {
				var l = read();
				l.splice( i, 1 );
				write( l );
				draw( l, names, [] );
			} );
			row.appendChild( el( 'td' ) ).appendChild( rm );
			body.appendChild( row );
		} );
		region.appendChild( table );
	}

	function load() {
		var list = read();
		if ( ! list.length ) {
			return draw( list, {}, [] );
		}
		var ids = list.map( function ( l ) {
			return l.p;
		} );
		var calls = [ getJson( pg.store + '?per_page=100&include=' + ids.join( ',' ) ) ];
		list.forEach( function ( l ) {
			if ( l.v ) {
				calls.push( getJson( pg.store + '/' + l.v ) );
			}
		} );
		Promise.all( calls ).then( function ( res ) {
			var names = {};
			[].concat( res[ 0 ] || [], res.slice( 1 ) ).forEach( function ( p ) {
				if ( p && p.id ) {
					names[ p.id ] = { name: p.name, image: p.images && p.images[ 0 ] ? p.images[ 0 ].thumbnail : '' };
				}
			} );
			var notes = [];
			var kept = list.filter( function ( l ) {
				var ok = names[ l.p ] && ( ! l.v || names[ l.v ] );
				if ( ! ok ) {
					notes.push( pg.gone.replace( '%s', pg.aProduct ) );
				}
				return ok;
			} );
			if ( kept.length !== list.length ) {
				write( kept );
			}
			draw( kept, names, notes );
		} );
	}

	function fail( data ) {
		status.textContent = ( data && data.message ) || pg.failed;
		var field = data && data.data && data.data.field && form.querySelector( '[name="' + data.data.field + '"]' );
		if ( field ) {
			field.setAttribute( 'aria-invalid', 'true' );
			field.focus();
		}
	}

	form.addEventListener( 'focusin', function () {
		if ( tokenAsked ) {
			return;
		}
		tokenAsked = true;
		getJson( pg.api + 'token' ).then( function ( r ) {
			if ( r && r.token ) {
				form.querySelector( '[name="form_token"]' ).value = r.token;
			}
		} );
	} );

	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		var list = read();
		var data = { lines: [] };
		[].forEach.call( form.querySelectorAll( 'input[name], textarea[name]' ), function ( f ) {
			if ( f.name !== 'action' && f.name.indexOf( 'lines[' ) !== 0 ) {
				data[ f.name ] = f.value;
				f.removeAttribute( 'aria-invalid' );
			}
		} );
		list.forEach( function ( l ) {
			data.lines.push( { product_id: l.p, variation_id: l.v || 0, quantity: l.q } );
		} );
		send.disabled = true;
		window
			.fetch( pg.api + 'request', {
				method: 'POST',
				credentials: 'omit',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( data ),
			} )
			.then( function ( r ) {
				return r.json().then( function ( body ) {
					send.disabled = false;
					if ( ! r.ok ) {
						return fail( body );
					}
					write( [] );
					region.textContent = '';
					form.hidden = true;
					status.textContent = body.message;
					form.parentNode.insertBefore( status, form );
				} );
			} )
			.catch( function () {
				send.disabled = false;
				fail( null );
			} );
	} );

	load();
} )();
