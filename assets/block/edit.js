/**
 * Editor UI for the Precision Analytics "Popular Posts" block.
 *
 * Plain JS against the global wp.* runtime — no build step. The block is
 * server-rendered, so the editor shows a settings-aware placeholder rather than
 * fetching live data.
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var c = wp.components;

	// The Precision Analytics tree (src/Brand.php), in its colours, for the inserter.
	var tree = el(
		'svg',
		{ viewBox: '0 0 400 400', xmlns: 'http://www.w3.org/2000/svg' },
		el( 'path', { fill: '#355E43', d: 'M116 124c7-50 61-82 112-82 84 0 145 69 145 150 0 53-22 85-60 85-14-53-32-96-65-124-37-39-85-62-132-29' } ),
		el( 'path', { fill: '#91A87B', d: 'M55 213c17-53 64-80 115-80 65 0 108 56 128 144l-48-2c-42-1-48-22-67-43-35-42-81-48-128-19' } ),
		el( 'path', { fill: '#D99A47', d: 'M20 302c6-41 42-84 90-86 37-2 64 16 80 42-32 2-48 20-73 30-28 11-48-13-97 14' } ),
		el( 'path', { fill: '#695032', d: 'M167 281c25-18 45-7 53 17 11-13 28-14 50-12-30 17-38 40 5 66q-54-9-128 2c31-17 47-40 36-60q-6-9-16-13' } )
	);

	wp.blocks.registerBlockType( 'precision-analytics/popular-posts', {
		icon: tree,
		edit: function ( props ) {
			var a = props.attributes;

			var controls = el(
				InspectorControls,
				{},
				el(
					c.PanelBody,
					{ title: __( 'Popular Posts', 'precision-analytics' ), initialOpen: true },
					el( c.SelectControl, {
						label: __( 'Time window', 'precision-analytics' ),
						value: a.window,
						options: [
							{ label: __( 'Last 12 hours', 'precision-analytics' ), value: '12h' },
							{ label: __( 'Last 24 hours', 'precision-analytics' ), value: '24h' },
							{ label: __( 'Last 7 days', 'precision-analytics' ), value: '7d' },
							{ label: __( 'Last 30 days', 'precision-analytics' ), value: '30d' }
						],
						onChange: function ( v ) { props.setAttributes( { window: v } ); }
					} ),
					el( c.RangeControl, {
						label: __( 'Number of posts', 'precision-analytics' ),
						value: a.count, min: 1, max: 20,
						onChange: function ( v ) { props.setAttributes( { count: v } ); }
					} ),
					el( c.TextControl, {
						label: __( 'Post type (blank = posts)', 'precision-analytics' ),
						value: a.postType,
						onChange: function ( v ) { props.setAttributes( { postType: v } ); }
					} ),
					el( c.ToggleControl, {
						label: __( 'Show view counts', 'precision-analytics' ),
						checked: !! a.showViews,
						onChange: function ( v ) { props.setAttributes( { showViews: v } ); }
					} )
				)
			);

			var placeholder = el(
				'div',
				{ style: { border: '1px dashed #c3c4c7', padding: '1em', borderRadius: '4px' } },
				el( 'strong', {}, __( 'Precision Analytics — Popular Posts', 'precision-analytics' ) ),
				el( 'p', { style: { margin: '.4em 0 0' } }, __( 'Your most-read posts render here on the front end.', 'precision-analytics' ) ),
				el( 'p', { style: { margin: '.2em 0 0', opacity: 0.7 } }, __( 'Window', 'precision-analytics' ) + ': ' + a.window + ' · ' + __( 'Count', 'precision-analytics' ) + ': ' + a.count )
			);

			return el( 'div', useBlockProps(), controls, placeholder );
		},
		save: function () { return null; }
	} );
} )( window.wp );
