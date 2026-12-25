/**
 * Handles clearing the events search input on the archive page to restore the full list of upcoming events.
 */
( function() {
	/**
	 * The archive URL with the filters the form carries, so clearing the search keeps them applied.
	 *
	 * @param {HTMLFormElement} form The events search form.
	 * @return {string} The URL to load.
	 */
	function getClearedUrl( form ) {
		const url = new URL( form.action );

		form.querySelectorAll( 'input[type="hidden"]' ).forEach( ( field ) => {
			// The form widens the time to "all" for a search; without one, the list starts at upcoming.
			if ( field.name && 'event_time' !== field.name ) {
				url.searchParams.append( field.name, field.value );
			}
		} );

		return url.toString();
	}

	function init() {
		const forms = document.querySelectorAll( '.wp-block-search[data-events-search-form]' );
		forms.forEach( function( form ) {
			const input = form.querySelector( 'input[type="search"], input[name="s"]' );
			if ( ! input ) {
				return;
			}
			input.addEventListener( 'search', function() {
				if ( ! this.value ) {
					location.href = getClearedUrl( form );
				}
			} );
			form.addEventListener( 'submit', function( e ) {
				if ( ! input.value.trim() ) {
					e.preventDefault();
					location.href = getClearedUrl( form );
				}
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
