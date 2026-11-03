( function ( wp ) {
	var el = wp.element.createElement;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var TextControl = wp.components.TextControl;

	wp.blocks.registerBlockType( 'cleo/form', {
		apiVersion: 2,
		title: 'CLEO form',
		category: 'widgets',
		icon: 'feedback',
		attributes: { formId: { type: 'string', default: '' } },
		edit: function ( props ) {
			var formId = props.attributes.formId;
			return el(
				'div',
				useBlockProps( { className: 'cleo-form-placeholder' } ),
				el( 'strong', null, 'CLEO form' ),
				el( TextControl, {
					label: 'Form ID',
					value: formId,
					help: 'Copy the form ID from CLEO, Leads > Sourcing > Forms.',
					onChange: function ( value ) {
						props.setAttributes( { formId: value } );
					},
				} ),
				el(
					'p',
					null,
					formId ? 'The form appears here on your live page.' : 'Enter a form ID to show a form.'
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
