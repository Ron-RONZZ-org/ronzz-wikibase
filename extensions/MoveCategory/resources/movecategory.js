( function () {
	'use strict';
	var active = document.querySelector( '[data-movecategory-active="1"]' );
	if ( active ) {
		window.setTimeout( function () {
			window.location.reload();
		}, 5000 );
	}
}() );
