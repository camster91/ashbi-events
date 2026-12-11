/**
 * Signing up. The form works without this.
 */
( function () {
	'use strict';

	document.querySelectorAll( 'form[data-ashbev-signup]' ).forEach( function ( form ) {
		var sent = false;
		form.addEventListener( 'submit', function ( event ) {
			if ( sent ) {
				event.preventDefault(); // One press is enough.
				return;
			}
			sent = true;
			form.elements[ 'ashbev[took]' ].value = Math.round( performance.now() );
		} );
		window.addEventListener( 'pageshow', function () {
			sent = false; // They came back.
		} );
	} );
}() );
