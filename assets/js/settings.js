/**
 * "Send a test" buttons on Draft Links → Settings.
 */
( function () {
	document.querySelectorAll( '.erdo-dl-test button' ).forEach( function ( button ) {
		var result = button.parentNode.querySelector( '.erdo-dl-test__result' );

		button.addEventListener( 'click', function () {
			var field = document.getElementById( 'erdo-dl-webhook_url' );

			button.disabled = true;
			result.textContent = '…';
			result.classList.remove( 'is-error' );

			window.wp
				.apiFetch( {
					path: '/erdo-draft-links/v1/test-message',
					method: 'POST',
					data: { channel: button.dataset.channel, url: field ? field.value : '' },
				} )
				.then(
					function ( data ) {
						result.textContent = data.message;
					},
					function ( error ) {
						result.textContent = ( error && error.message ) || button.dataset.failed;
						result.classList.add( 'is-error' );
					}
				)
				.finally( function () {
					button.disabled = false;
				} );
		} );
	} );
}() );
