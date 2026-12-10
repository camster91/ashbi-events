/* The blocks' settings. WordPress draws them, with the same code as the shortcodes. */
( function ( wp ) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var c = wp.components;
	var be = wp.blockEditor;
	var ServerSideRender = wp.serverSideRender.ServerSideRender || wp.serverSideRender.default || wp.serverSideRender;
	var data = window.ashbevEditor || {};

	function options( rows ) {
		return ( rows || [] ).map( function ( row ) {
			return { value: row[ 0 ], label: row[ 1 ] };
		} );
	}

	function categories( now ) {
		var list = [ { value: '', label: __( 'All categories', 'ashbi-events' ) } ].concat( options( data.categories ) );
		if ( now && ! list.some( function ( o ) { return o.value === now; } ) ) {
			list.push( { value: now, label: now } );
		}
		return list;
	}

	/** Controls for one block: each takes an attribute's name. */
	function controls( props ) {
		var a = props.attributes;
		function set( key ) {
			return function ( value ) {
				var next = {};
				next[ key ] = value;
				props.setAttributes( next );
			};
		}
		// Asking for the new sizes stops WordPress warning about the old ones.
		var size = { __nextHasNoMarginBottom: true, __next40pxDefaultSize: true };
		function control( type, key, label, more ) {
			return el( type, Object.assign( {}, size, { key: key, label: label, value: a[ key ], onChange: set( key ) }, more ) );
		}
		return {
			select: function ( key, label, list, more ) {
				return control( c.SelectControl, key, label, Object.assign( { options: list }, more ) );
			},
			text: function ( key, label, more ) {
				return control( c.TextControl, key, label, more );
			},
			number: function ( key, label, min, max ) {
				return control( c.RangeControl, key, label, { min: min, max: max, onChange: function ( v ) { set( key )( Number( v ) || min ); } } );
			},
			toggle: function ( key, label, more ) {
				return control( c.ToggleControl, key, label, Object.assign( { checked: !! a[ key ], value: undefined, __next40pxDefaultSize: undefined }, more ) );
			},
		};
	}

	wp.blocks.registerBlockType( 'ashbev/events', {
		edit: function ( props ) {
			var a = props.attributes;
			var on = controls( props );
			return el( 'div', be.useBlockProps(),
				el( be.InspectorControls, null,
					el( c.PanelBody, { title: __( 'Events', 'ashbi-events' ) },
						on.select( 'layout', __( 'Layout', 'ashbi-events' ), options( [ [ 'list', __( 'List', 'ashbi-events' ) ], [ 'cards', __( 'Cards', 'ashbi-events' ) ], [ 'month', __( 'Month calendar', 'ashbi-events' ) ] ] ) ),
						on.select( 'category', __( 'Category', 'ashbi-events' ), categories( a.category ) ),
						a.layout !== 'month' && on.number( 'limit', __( 'How many at once', 'ashbi-events' ), 1, 100 ),
						a.layout === 'cards' && on.number( 'columns', __( 'Columns', 'ashbi-events' ), 1, 6 ),
						on.text( 'heading', __( 'Heading (optional)', 'ashbi-events' ) ),
						on.toggle( 'filters', __( 'Category buttons', 'ashbi-events' ), { help: __( 'They show once you have two categories.', 'ashbi-events' ) } ),
						on.toggle( 'search', __( 'Search box', 'ashbi-events' ) ),
						a.layout !== 'month' && on.toggle( 'past', __( 'Link to past events', 'ashbi-events' ) )
					),
					el( c.PanelBody, { title: __( 'Design', 'ashbi-events' ) },
						on.select( 'look', __( 'Look', 'ashbi-events' ), options( data.looks ) ),
						on.select( 'corners', __( 'Corners', 'ashbi-events' ), options( data.corners ) ),
						on.select( 'shadow', __( 'Shadow', 'ashbi-events' ), options( data.shadows ) ),
						on.select( 'font', __( 'Font', 'ashbi-events' ), options( data.fonts ) ),
						on.select( 'theme', __( 'Colors', 'ashbi-events' ), options( [ [ 'light', __( 'Match page', 'ashbi-events' ) ], [ 'dark', __( 'Dark', 'ashbi-events' ) ], [ 'auto', __( 'Auto', 'ashbi-events' ) ] ] ) ),
						on.text( 'accent', __( 'Accent color', 'ashbi-events' ), { placeholder: '#2457ff', help: __( 'A hex color such as #2457ff. Leave blank for the default.', 'ashbi-events' ) } )
					)
				),
				el( c.Disabled, null, el( ServerSideRender, { block: 'ashbev/events', attributes: a } ) )
			);
		},
		save: function () {
			return null;
		},
	} );
}( window.wp ) );
