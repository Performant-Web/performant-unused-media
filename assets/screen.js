/* Unused Media screen: starts, cancels and resumes a scan, and follows its progress. Vanilla JS, no build. */
( function () {
	var root = document.getElementById( 'perfum-screen' );
	if ( ! root || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var base = '/performant-unused-media/v1';
	var busy = false;

	function buttons( disabled ) {
		root.querySelectorAll( '[data-perfum-action]' ).forEach( function ( b ) {
			b.disabled = disabled;
		} );
	}

	function notice( message ) {
		var box = document.getElementById( 'perfum-notice' );
		if ( box ) {
			box.textContent = message;
			box.hidden = ! message;
		}
	}

	function render( status ) {
		var bar = document.getElementById( 'perfum-progress' );
		var line = document.getElementById( 'perfum-progress-line' );
		if ( bar ) {
			bar.max = status.total || 100;
			bar.value = status.done || 0;
		}
		if ( line && status.phase_label ) {
			line.textContent = root.dataset.stepText
				.replace( '%1$d', status.phase_index )
				.replace( '%2$d', status.phase_count )
				.replace( '%3$s', status.phase_label )
				.replace( '%4$d', status.done )
				.replace( '%5$d', status.total );
		}
	}

	function poll() {
		wp.apiFetch( { path: base + '/status' } ).then( function ( status ) {
			if ( status.state === 'running' || status.state === 'cancelling' ) {
				render( status );
				window.setTimeout( poll, 2000 );
				return;
			}
			wp.a11y.speak( root.dataset.stoppedText );
			window.location.reload();
		}, function ( error ) {
			notice( error.message );
		} );
	}

	root.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '[data-perfum-action]' );
		if ( ! button || busy ) {
			return;
		}
		busy = true;
		buttons( true );
		notice( '' );
		wp.apiFetch( { path: base + button.dataset.perfumAction, method: 'POST' } ).then( function ( status ) {
			render( status );
			window.location.reload();
		}, function ( error ) {
			notice( error.message );
			busy = false;
			buttons( false );
		} );
	} );

	if ( root.dataset.polling === '1' ) {
		poll();
	}
}() );
