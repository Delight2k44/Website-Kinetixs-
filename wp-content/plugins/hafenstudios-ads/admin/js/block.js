( function ( blocks, element, components, blockEditor ) {
	'use strict';

	var el = element.createElement;
	var TextControl = components.TextControl;
	var PanelBody = components.PanelBody;
	var InspectorControls = blockEditor.InspectorControls;
	var useBlockProps = blockEditor.useBlockProps;

	blocks.registerBlockType( 'adjet/ad', {
		title: 'Adjet Ad',
		icon: 'megaphone',
		category: 'widgets',
		description: 'Place an Adjet ad block inside the editor.',
		attributes: {
			id: { type: 'number', default: 0 }
		},
		edit: function ( props ) {
			var attrs = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps( { className: 'adjet-block-placeholder' } );
			var control = el( TextControl, {
				label: 'Adjet Block ID',
				type: 'number',
				min: 1,
				value: attrs.id || '',
				onChange: function ( value ) {
					setAttributes( { id: parseInt( value, 10 ) || 0 } );
				},
				help: 'Copy the ID from Hafenstudios Ads → Ad Blocks.'
			} );
			return el(
				element.Fragment,
				null,
				el( InspectorControls, null, el( PanelBody, { title: 'Adjet', initialOpen: true }, control ) ),
				el( 'div', blockProps, el( 'strong', null, 'Adjet' ), el( 'p', null, attrs.id ? 'Ad block #' + attrs.id : 'Choose an Adjet block ID.' ) )
			);
		},
		save: function () {
			return null;
		}
	} );
} )( window.wp.blocks, window.wp.element, window.wp.components, window.wp.blockEditor );
