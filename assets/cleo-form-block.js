( function ( wp ) {
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var TextControl = wp.components.TextControl;

	// apiVersion and title match the PHP registration in cleo-by-regenai.php.
	wp.blocks.registerBlockType( 'cleo/form', {
		apiVersion: 3,
		title: __( 'CLEO form', 'cleo-by-regenai' ),
		category: 'widgets',
		icon: 'feedback',
		attributes: { formId: { type: 'string', default: '' } },
		edit: function ( props ) {
			var formId = props.attributes.formId;
			return el(
				'div',
				useBlockProps( { className: 'cleo-form-placeholder' } ),
				el( 'strong', null, __( 'CLEO form', 'cleo-by-regenai' ) ),
				el( TextControl, {
					__next40pxDefaultSize: true,
					__nextHasNoMarginBottom: true,
					label: __( 'Form ID', 'cleo-by-regenai' ),
					value: formId,
					help: __( 'Copy the form ID from CLEO, Leads > Sourcing > Forms.', 'cleo-by-regenai' ),
					onChange: function ( value ) {
						props.setAttributes( { formId: value } );
					},
				} ),
				el(
					'p',
					null,
					formId
						? __( 'The form appears here on your live page.', 'cleo-by-regenai' )
						: __( 'Enter a form ID to show a form.', 'cleo-by-regenai' )
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
