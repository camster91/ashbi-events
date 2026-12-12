/**
 * Choosing tickets: shows the total as people pick. The form works without this.
 */
( function () {
	'use strict';

	/**
	 * A number as the shop writes prices, such as "$1,234.50".
	 *
	 * @param {number} amount Amount.
	 * @param {Object} money  The shop's format, symbol, decimals and separators.
	 * @return {string} Price.
	 */
	function price( amount, money ) {
		var fixed = amount.toFixed( money.decimals ).split( '.' );
		var whole = fixed[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, money.thousand );
		var text = fixed[ 1 ] ? whole + money.decimal + fixed[ 1 ] : whole;
		return money.format.replace( '%1$s', money.symbol ).replace( '%2$s', text );
	}

	document.querySelectorAll( 'form[data-ashbev-tickets]' ).forEach( function ( form ) {
		var total = form.querySelector( '[data-ashbev-total]' );
		var out = total && total.querySelector( 'output' );
		var money;
		try {
			money = JSON.parse( form.getAttribute( 'data-money' ) );
		} catch ( e ) {
			return;
		}
		if ( ! out || ! money ) {
			return;
		}
		function sum() {
			var amount = 0;
			form.querySelectorAll( 'input[type="number"][data-price]' ).forEach( function ( box ) {
				var count = parseInt( box.value, 10 );
				if ( count > 0 ) {
					amount += count * parseFloat( box.getAttribute( 'data-price' ) );
				}
			} );
			out.textContent = price( amount, money );
		}
		form.addEventListener( 'input', sum );
		form.addEventListener( 'change', sum );
		total.hidden = false;
		sum();
	} );
}() );
