/* Unused Media screen: starts, cancels and resumes a scan, and follows its progress. Vanilla JS, no build. */
( function () {
	var root = document.getElementById( 'perfum-screen' );
	if ( ! root || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var base = '/performant-unused-media/v1';
	var busy = false;

	function buttons( disabled ) {
		root.querySelectorAll( '[data-perfum-action], .tablenav input[type="submit"], [data-perfum-restore]' ).forEach( function ( b ) {
			b.disabled = disabled;
		} );
	}

	// One line, or several (an array), in the notice area; kind is error, success or info.
	function notice( message, kind ) {
		var box = document.getElementById( 'perfum-notice' );
		var lines = [].concat( message || [] );
		if ( ! box ) {
			return;
		}
		box.className = 'notice inline notice-' + ( kind || 'error' );
		box.setAttribute( 'role', kind === 'error' || ! kind ? 'alert' : 'status' );
		box.textContent = '';
		lines.forEach( function ( line ) {
			var p = document.createElement( 'p' );
			p.textContent = line;
			box.appendChild( p );
		} );
		box.hidden = ! lines.length;
		if ( lines.length ) {
			wp.a11y.speak( lines.join( ' ' ) );
		}
	}

	function fill( text, values ) {
		return values.reduce( function ( out, v, i ) {
			return out.replace( '%' + ( i + 1 ) + '$d', v ).replace( '%' + ( i + 1 ) + '$s', v ).replace( '%d', v );
		}, text );
	}

	function formatSize( bytes ) {
		var units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		var i = 0;
		while ( bytes >= 1024 && i < units.length - 1 ) {
			bytes /= 1024;
			i++;
		}
		return ( Math.round( bytes * 10 ) / 10 ) + ' ' + units[ i ];
	}

	// Hold or restore the files in chunks, then show the result and reload the list.
	function run( kind, ids ) {
		var text = window.perfumText;
		var size = kind === 'hold' ? 20 : 100;
		var done = 0;
		var okCount = 0;
		var skipped = [];
		busy = true;
		buttons( true );
		function finish( error ) {
			var lines = [ fill( kind === 'hold' ? text.held : text.restored, [ okCount ] ) ];
			skipped.forEach( function ( s ) {
				lines.push( s.title + ': ' + s.reason );
			} );
			if ( error ) {
				lines[ 0 ] = fill( text.failed, [ error.message, okCount ] );
			}
			if ( okCount > 0 ) {
				window.sessionStorage.setItem( 'perfumResult', JSON.stringify( { lines: lines, kind: error ? 'error' : 'success' } ) );
				window.location.reload();
				return;
			}
			notice( lines, error ? 'error' : 'success' );
			busy = false;
			buttons( false );
		}
		function next() {
			if ( done >= ids.length ) {
				finish( null );
				return;
			}
			var chunk = ids.slice( done, done + size );
			notice( fill( kind === 'hold' ? text.holding : text.restoring, [ done, ids.length ] ), 'info' );
			wp.apiFetch( { path: base + '/' + kind, method: 'POST', data: { ids: chunk } } ).then( function ( result ) {
				okCount += ( kind === 'hold' ? result.held : result.restored ).length;
				skipped = skipped.concat( result.skipped );
				done += chunk.length;
				next();
			}, finish );
		}
		next();
	}

	function confirmAndRun( kind, boxes ) {
		var text = window.perfumText;
		var ids = boxes.map( function ( b ) {
			return parseInt( b.value, 10 );
		} );
		if ( ! ids.length || busy ) {
			return;
		}
		var bytes = boxes.reduce( function ( sum, b ) {
			return sum + parseInt( b.dataset.size || '0', 10 );
		}, 0 );
		var question = kind === 'hold' ? fill( text.confirmHold, [ ids.length, formatSize( bytes ) ] ) : fill( text.confirmRestore, [ ids.length ] );
		if ( window.confirm( question ) ) {
			run( kind, ids );
		}
	}

	// Show the result of the action that reloaded the page.
	var stored = window.sessionStorage.getItem( 'perfumResult' );
	if ( stored ) {
		window.sessionStorage.removeItem( 'perfumResult' );
		var result = JSON.parse( stored );
		notice( result.lines, result.kind );
	}

	root.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var second = event.submitter && event.submitter.id === 'doaction2';
		var select = form.querySelector( 'select[name="' + ( second ? 'action2' : 'action' ) + '"]' );
		event.preventDefault();
		if ( select && ( select.value === 'hold' || select.value === 'restore' ) ) {
			confirmAndRun( select.value, [].slice.call( form.querySelectorAll( 'input[name="ids[]"]:checked' ) ) );
		}
	} );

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
		var restore = event.target.closest( '[data-perfum-restore]' );
		if ( restore ) {
			event.preventDefault();
			if ( ! busy ) {
				run( 'restore', [ parseInt( restore.dataset.perfumRestore, 10 ) ] );
			}
			return;
		}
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
