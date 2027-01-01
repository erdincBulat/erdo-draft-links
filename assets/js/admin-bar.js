/**
 * Admin bar "Share for review": copies the page's newest working share link,
 * creating one with the default expiry when there is none.
 */
( function () {
	'use strict';

	var settings = window.erdoDraftBar;
	var link = document.querySelector( '#wp-admin-bar-erdo-draft-links > a' );
	if ( ! settings || ! link || ! window.fetch ) {
		return;
	}

	var label = link.textContent;
	var busy = false;

	function request( path, body ) {
		return fetch( settings.url + path, {
			method: body ? 'POST' : 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': settings.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify( body ) : undefined
		} ).then( function ( response ) {
			return response.json().then( function ( data ) {
				if ( ! response.ok ) {
					throw new Error( data.error || data.message );
				}
				return data;
			} );
		} );
	}

	function show( text ) {
		link.textContent = text;
		if ( window.wp && window.wp.a11y ) {
			window.wp.a11y.speak( text );
		}
		setTimeout( function () {
			link.textContent = label;
		}, 2500 );
	}

	link.addEventListener( 'click', function ( event ) {
		event.preventDefault();
		if ( busy ) {
			return;
		}
		busy = true;
		link.textContent = settings.i18n.busy;

		request( '' )
			.then( function ( data ) {
				var usable = ( data.links || [] ).filter( function ( item ) {
					return item.url && ! item.source && ( null === item.max_views || item.view_count < item.max_views );
				} );
				return usable[ 0 ] || request( '/generate', { expiry: settings.expiry } );
			} )
			.then( function ( item ) {
				return navigator.clipboard.writeText( item.url ).then(
					function () {
						show( settings.i18n.copied );
					},
					function () {
						link.textContent = label;
						window.prompt( settings.i18n.manual, item.url ); // eslint-disable-line no-alert
					}
				);
			} )
			.catch( function () {
				show( settings.i18n.error );
			} )
			.then( function () {
				busy = false;
			} );
	} );
}() );
