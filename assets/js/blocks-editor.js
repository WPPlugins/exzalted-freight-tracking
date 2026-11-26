( function ( blocks, element, blockEditor, components, serverSideRender, i18n ) {
	'use strict';

	var el = element.createElement;
	var Fragment = element.Fragment;
	var __ = i18n.__;
	var ServerSideRender = serverSideRender;
	var InspectorControls = blockEditor.InspectorControls;
	var PanelColorSettings = blockEditor.PanelColorSettings;
	var Disabled = components.Disabled;

	function register( name ) {
		blocks.registerBlockType( name, {
			edit: function ( props ) {
				var blockProps = blockEditor.useBlockProps();
				var color = props.attributes.color || '';

				return el(
					Fragment,
					null,
					el(
						InspectorControls,
						null,
						el( PanelColorSettings, {
							title: __( 'Color', 'exzalted-freight-tracking' ),
							initialOpen: true,
							colorSettings: [
								{
									value: color,
									onChange: function ( value ) {
										props.setAttributes( { color: value || '' } );
									},
									label: __( 'Accent color (overrides the theme color in Freight Tracking settings)', 'exzalted-freight-tracking' )
								}
							]
						} )
					),
					el(
						'div',
						blockProps,
						el( Disabled, null, el( ServerSideRender, { block: name, attributes: props.attributes } ) )
					)
				);
			},
			save: function () {
				return null;
			}
		} );
	}

	register( 'consignly/tracking' );
	register( 'consignly/quote-form' );
	register( 'consignly/portal' );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.serverSideRender, window.wp.i18n );
