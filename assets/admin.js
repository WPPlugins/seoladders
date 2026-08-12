/* SEOLadders — admin settings screen behaviour */
( function () {
	'use strict';

	document.addEventListener( 'DOMContentLoaded', function () {
		var input = document.getElementById( 'seo-ladders-pairing-code' );
		if ( input ) {
			input.focus();
			// Trim pasted whitespace so a stray space never breaks pairing.
			input.addEventListener( 'input', function () {
				input.value = input.value.trim();
			} );
		}
	} );
} )();
