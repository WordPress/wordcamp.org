/* global jQuery */

jQuery( document ).ready( function( $ ) {
	function toggleVisaLetterDetailsForm( showForm ) {
		const $camptixVisaLetterDetailsForm = $( '.camptix-visa-letter-details' );

		// Only the fields whose label carries the required star. The others are optional,
		// like the accommodation in Canadian mode, and must not block the form when empty.
		const $camptixVisaLetterRequiredFields = $camptixVisaLetterDetailsForm
			.find( 'tr' )
			.has( '.tix-required-star' )
			.find( 'input,textarea,select' );

		if ( showForm ) {
			$camptixVisaLetterDetailsForm.show();
			$camptixVisaLetterRequiredFields.prop( 'required', true );
		} else {
			$camptixVisaLetterDetailsForm.hide();
			$camptixVisaLetterRequiredFields.prop( 'required', false );
		}
	}

	$( document ).on( 'change', '#camptix-need-visa-letter', function( event ) {
		toggleVisaLetterDetailsForm( event.target.checked );
	} );

	toggleVisaLetterDetailsForm( $( '#camptix-need-visa-letter' ).prop( 'checked' ) );
} );
