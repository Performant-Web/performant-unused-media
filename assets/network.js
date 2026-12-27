/* Network Admin → Unused Media: starts the network scan and follows it. Vanilla JS, no build. */
( function () {
	var root = document.getElementById( 'perfum-network' );
	if ( ! root || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var base = '/performant-unused-media/v1';
	var button = document.getElementById( 'perfum-network-scan' );

	function fail( error ) {
		var box = document.getElementById( 'perfum-network-notice' );
		box.textContent = error && error.message ? error.message : '';
		box.hidden = false;
		button.disabled = false;
	}

	function show( status ) {
		var line = document.getElementById( 'perfum-network-state' );
		var name = status.current ? status.current.name : '';
		line.textContent = root.dataset.scanText
			.replace( '%1$d', Math.min( status.total, status.done + 1 ) )
			.replace( '%2$d', status.total )
			.replace( '%3$s', name );
	}

	function poll() {
		wp.apiFetch( { path: base + '/network/status' } ).then( function ( status ) {
			if ( status.state === 'running' ) {
				show( status );
				window.setTimeout( poll, 5000 );
				return;
			}
			wp.a11y.speak( root.dataset.doneText );
			// Reload after the live region has had time to announce; an immediate reload drops it.
			window.setTimeout( function () {
				window.location.reload();
			}, 1000 );
		}, fail );
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		wp.apiFetch( { path: base + '/network/scan', method: 'POST' } ).then( function ( status ) {
			if ( status.state === 'running' ) {
				poll();
				return;
			}
			window.location.reload();
		}, fail );
	} );

	if ( root.dataset.polling === '1' ) {
		window.setTimeout( poll, 5000 );
	}
} )();
