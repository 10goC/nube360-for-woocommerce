( function () {
	'use strict';

	document.addEventListener( 'click', function ( event ) {
		var opener = event.target.closest( '[data-nube360-size-guide]' );

		if ( opener ) {
			var dialog = document.getElementById( opener.getAttribute( 'data-nube360-size-guide' ) );

			if ( dialog && 'function' === typeof dialog.showModal ) {
				dialog.showModal();
			}

			return;
		}

		var dialogs = document.querySelectorAll( 'dialog.nube360-wc-size-guide__dialog[open]' );

		Array.prototype.forEach.call( dialogs, function ( dialog ) {
			if ( event.target.closest( '.nube360-wc-size-guide__close' ) ) {
				dialog.close();
				return;
			}

			// A click on the backdrop is reported on the dialog itself, and so is one on its
			// padding: it only closes if it was outside the box of the dialog.
			if ( event.target === dialog ) {
				var box = dialog.getBoundingClientRect();

				if ( event.clientX < box.left || event.clientX > box.right || event.clientY < box.top || event.clientY > box.bottom ) {
					dialog.close();
				}
			}
		} );
	} );
}() );
