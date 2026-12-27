/* "No media entry" view: starts, cancels and resumes the listing, and follows it. Vanilla JS, no build. */
( function () {
	var root = document.getElementById( 'perfum-orphans' );
	if ( ! root || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var base = '/performant-unused-media/v1';
	var text = window.perfumOrphansText || {};

	function showError( message ) {
		var box = document.getElementById( 'perfum-orphans-notice' );
		if ( box ) {
			box.textContent = message;
			box.hidden = false;
		}
		wp.a11y.speak( message );
	}

	function post( action ) {
		root.querySelectorAll( '[data-perfum-orphans]' ).forEach( function ( b ) {
			b.disabled = true;
		} );
		wp.apiFetch( { path: base + '/orphans/scan', method: 'POST', data: { action: action } } ).then( function () {
			window.location.reload();
		}, function ( error ) {
			root.querySelectorAll( '[data-perfum-orphans]' ).forEach( function ( b ) {
				b.disabled = false;
			} );
			showError( ( error && error.message ) || text.failed );
		} );
	}

	root.querySelectorAll( '[data-perfum-orphans]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			post( b.getAttribute( 'data-perfum-orphans' ) );
		} );
	} );

	function poll() {
		wp.apiFetch( { path: base + '/orphans?page=1' } ).then( function ( data ) {
			var line = document.getElementById( 'perfum-orphans-progress' );
			if ( data.job.state === 'running' || data.job.state === 'cancelling' ) {
				if ( line ) {
					line.textContent = line.getAttribute( 'data-template' )
						.replace( '%1$s', root.getAttribute( 'data-folder' ) )
						.replace( '%2$d', data.job.done );
				}
				window.setTimeout( poll, 5000 );
				return;
			}
			wp.a11y.speak( data.job.state === 'failed' ? text.failedEnd : text.done );
			window.location.reload();
		}, function () {
			window.setTimeout( poll, 5000 );
		} );
	}

	if ( root.getAttribute( 'data-polling' ) === '1' ) {
		window.setTimeout( poll, 5000 );
	}
}() );
