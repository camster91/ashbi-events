/**
 * The Design screen: starts the kit's Studio, and keeps the page buttons up to date with what's picked.
 */
( function () {
	'use strict';
	var config = window.ashbevDesign;
	var root = document.getElementById( 'ashbev-studio' );
	if ( ! config || ! root ) {
		return;
	}
	config.onChange = function ( state ) {
		document.querySelectorAll( '[data-ashbev-design]' ).forEach( function ( field ) {
			field.value = JSON.stringify( state );
		} );
	};
	// Links and searches in the preview would lead away from this screen.
	var stay = function ( event ) {
		var host = event.target.closest( '.ashbev-studio__host' );
		if ( host && ( 'submit' === event.type || event.target.closest( 'a' ) ) ) {
			event.preventDefault();
		}
	};
	root.addEventListener( 'click', stay );
	root.addEventListener( 'submit', stay );
	window.ashbevStudio.init( root, config );
}() );
