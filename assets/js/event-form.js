/**
 * Makes the event form shorter: choices that don't apply are hidden. The form works without this.
 */
( function () {
	'use strict';
	var words = window.ashbevForm || {};

	// The list's "All on this page".
	var all = document.querySelector( '[data-ashbev-all]' );
	if ( all ) {
		all.addEventListener( 'change', function () {
			document.querySelectorAll( 'input[name="events[]"]' ).forEach( function ( box ) {
				box.checked = all.checked;
			} );
		} );
	}

	// A long import carries on by itself.
	var go = document.querySelector( '[data-ashbev-go]' );
	if ( go ) {
		go.submit();
	}

	var form = document.querySelector( '[data-ashbev-form]' );
	if ( ! form ) {
		return;
	}

	var names = { freq: 'ashbev[repeat][freq]', ends: 'ashbev[repeat][ends]', join: 'ashbev[join]', all_day: 'ashbev[all_day]', online: 'ashbev[online]' };

	function value( key ) {
		var field = form.elements[ names[ key ] ];
		if ( ! field ) {
			return '';
		}
		return field.type === 'checkbox' ? ( field.checked ? '1' : '' ) : field.value;
	}

	// data-ashbev-when: "online", "!online", "join=link" or "freq=daily|weekly".
	function applies( rule ) {
		var parts = rule.split( '=' );
		if ( parts[ 1 ] ) {
			return parts[ 1 ].split( '|' ).indexOf( value( parts[ 0 ] ) ) !== -1;
		}
		return rule.charAt( 0 ) === '!' ? ! value( rule.slice( 1 ) ) : !! value( rule );
	}

	function update() {
		form.querySelectorAll( '[data-ashbev-when]' ).forEach( function ( part ) {
			part.hidden = ! applies( part.getAttribute( 'data-ashbev-when' ) );
		} );
	}

	function weekday() {
		var start = form.elements[ 'ashbev[start_date]' ];
		var parts = start && start.value ? start.value.split( '-' ) : null;
		return parts ? new Date( parts[ 0 ], parts[ 1 ] - 1, parts[ 2 ] ).getDay() || 7 : 0;
	}

	form.addEventListener( 'change', function ( event ) {
		form.setAttribute( 'data-changed', '' );
		// Repeating weekly or monthly starts from the day already picked.
		if ( event.target.name === names.freq && weekday() ) {
			if ( ! form.querySelector( '[name="ashbev[repeat][days][]"]:checked' ) ) {
				form.querySelector( '[name="ashbev[repeat][days][]"][value="' + weekday() + '"]' ).checked = true;
			}
			if ( value( 'freq' ) === 'monthly_weekday' ) {
				form.elements[ 'ashbev[repeat][weekday]' ].value = weekday();
				form.elements[ 'ashbev[repeat][ordinal]' ].value = Math.ceil( form.elements[ 'ashbev[start_date]' ].value.slice( 8 ) / 7 ) > 4 ? -1 : Math.ceil( form.elements[ 'ashbev[start_date]' ].value.slice( 8 ) / 7 );
			}
		}
		update();
	} );
	update();

	// Leaving with something typed. Only fields count, so a click that changed nothing doesn't nag.
	var saving = false;
	form.addEventListener( 'submit', function () {
		saving = true;
	} );
	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! saving && form.hasAttribute( 'data-changed' ) ) {
			event.preventDefault();
		}
	} );

	// A photo too big for the site would take everything that's been typed down with it.
	var file = form.querySelector( '#ashbev-photo' );
	if ( file ) {
		file.addEventListener( 'change', function () {
			var big = file.files[ 0 ] && file.files[ 0 ].size > Number( words.max );
			file.setCustomValidity( big ? words.big : '' );
			file.reportValidity();
		} );
	}

	// One blank date to pick, and a button for more.
	var dates = form.querySelector( '[data-ashbev-dates]' );
	if ( dates ) {
		var rows = dates.querySelectorAll( 'p' );
		rows[ rows.length - 1 ].remove();
		rows[ rows.length - 2 ].remove();
		var more = document.createElement( 'button' );
		more.type = 'button';
		more.className = 'button';
		more.textContent = words.another;
		more.addEventListener( 'click', function () {
			var row = rows[ 0 ].cloneNode( true );
			row.querySelector( 'input' ).value = '';
			dates.insertBefore( row, more );
			row.querySelector( 'input' ).focus();
		} );
		dates.appendChild( more );
	}

	// Ticket types: one blank row to fill in, and a button for more.
	var tickets = form.querySelector( '[data-ashbev-tickets]' );
	if ( tickets ) {
		var sets = Array.prototype.slice.call( tickets.querySelectorAll( '.ashbev-ticket' ) );
		var blank = sets.filter( function ( set ) {
			return Array.prototype.every.call( set.querySelectorAll( 'input:not([type=checkbox])' ), function ( input ) {
				return ! input.value;
			} );
		} );
		var spare = blank.length ? blank[ 0 ].cloneNode( true ) : null;
		blank.slice( 1 ).forEach( function ( set ) {
			set.remove();
		} );
		if ( spare ) {
			var another = document.createElement( 'button' );
			another.type = 'button';
			another.className = 'button';
			another.textContent = words.addTicket;
			another.addEventListener( 'click', function () {
				// Each new row gets the next number up, so nothing typed in another is overwritten.
				var n = 0;
				tickets.querySelectorAll( '[name^="ashbev[tickets]["]' ).forEach( function ( input ) {
					n = Math.max( n, Number( input.name.match( /^ashbev\[tickets\]\[(\d+)\]/ )[ 1 ] ) + 1 );
				} );
				var row = spare.cloneNode( true );
				row.querySelectorAll( '[name], [id], [for], [aria-describedby]' ).forEach( function ( part ) {
					[ 'name', 'id', 'for', 'aria-describedby' ].forEach( function ( key ) {
						var was = part.getAttribute( key );
						if ( was ) {
							part.setAttribute( key, was.replace( /\[tickets\]\[\d+\]/, '[tickets][' + n + ']' ).replace( /tickets-\d+-/g, 'tickets-' + n + '-' ) );
						}
					} );
				} );
				row.querySelector( 'legend' ).textContent = words.ticket.replace( '%d', tickets.querySelectorAll( '.ashbev-ticket' ).length + 1 );
				tickets.insertBefore( row, another );
				row.querySelector( 'input[type=text]' ).focus();
			} );
			tickets.appendChild( another );
		}
	}

	// Photos already on the site.
	var photo = form.querySelector( '[data-ashbev-photo]' );
	if ( photo && window.wp && window.wp.media ) {
		var button = document.createElement( 'button' );
		var frame;
		button.type = 'button';
		button.className = 'button';
		button.textContent = words.library;
		button.addEventListener( 'click', function () {
			frame = frame || window.wp.media( { title: words.pick, button: { text: words.use }, library: { type: 'image' }, multiple: false } );
			frame.off( 'select' ).on( 'select', function () {
				var picked = frame.state().get( 'selection' ).first().toJSON();
				var image = photo.querySelector( 'img' ) || photo.insertBefore( document.createElement( 'img' ), photo.firstChild );
				image.src = ( picked.sizes && picked.sizes.medium || picked ).url;
				image.removeAttribute( 'srcset' );
				image.alt = picked.alt || '';
				photo.querySelector( 'input[type=hidden]' ).value = picked.id;
				form.setAttribute( 'data-changed', '' );
			} );
			frame.open();
		} );
		photo.appendChild( button );
	}

	var problems = document.querySelector( '.ashbev-problems' );
	if ( problems ) {
		problems.focus();
	}
}() );
