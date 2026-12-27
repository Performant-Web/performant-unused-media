/* Unused Media screen: starts, cancels and resumes a scan, and follows its progress. Vanilla JS, no build. */
( function () {
	var root = document.getElementById( 'perfum-screen' );
	if ( ! root || ! window.wp || ! wp.apiFetch ) {
		return;
	}
	var base = '/performant-unused-media/v1';
	var busy = false;
	var pageLoaded = Date.now();

	function buttons( disabled ) {
		root.querySelectorAll( '[data-perfum-action], .tablenav input[type="submit"], [data-perfum-restore]' ).forEach( function ( b ) {
			b.disabled = disabled;
		} );
	}

	// One line, or several (an array), in the notice area; kind is error, success or info.
	function notice( message, kind, csv ) {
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
		if ( csv ) {
			var p = document.createElement( 'p' );
			var a = document.createElement( 'a' );
			a.href = csv;
			a.textContent = window.perfumText.downloadCsv;
			p.appendChild( a );
			box.appendChild( p );
		}
		box.hidden = ! lines.length;
		if ( lines.length ) {
			wp.a11y.speak( lines.join( ' ' ) );
		}
	}

	function fill( text, values ) {
		return values.reduce( function ( out, v, i ) {
			return out.split( '%' + ( i + 1 ) + '$d' ).join( v ).split( '%' + ( i + 1 ) + '$s' ).join( v ).replace( '%d', v );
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

	// A bulk action needs at least one ticked row; say so rather than doing nothing.
	function rowsTicked( boxes ) {
		if ( boxes.length ) {
			return true;
		}
		notice( window.perfumText.selectOne, 'error' );
		return false;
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
		if ( busy || ! rowsTicked( boxes ) ) {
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


	// Delete permanently (F6): check, typed count, batches, result with the CSV link.
	function closePanel() {
		var old = document.getElementById( 'perfum-delete-panel' );
		if ( old ) {
			old.remove();
		}
	}

	function el( tag, text, attrs ) {
		var node = document.createElement( tag );
		node.textContent = text || '';
		Object.keys( attrs || {} ).forEach( function ( k ) {
			node.setAttribute( k, attrs[ k ] );
		} );
		return node;
	}

	function startDelete( boxes ) {
		var text = window.perfumText;
		var titles = {};
		var ids = boxes.map( function ( b ) {
			titles[ b.value ] = b.dataset.title;
			return parseInt( b.value, 10 );
		} );
		var deletable = [];
		var leftOut = [];
		var done = 0;
		if ( busy || ! rowsTicked( boxes ) ) {
			return;
		}
		busy = true;
		buttons( true );
		closePanel();
		function checkNext() {
			if ( done >= ids.length ) {
				busy = false;
				buttons( false );
				afterCheck();
				return;
			}
			var chunk = ids.slice( done, done + 20 );
			notice( fill( text.checking, [ done, ids.length ] ), 'info' );
			wp.apiFetch( { path: base + '/delete', method: 'POST', data: { ids: chunk, check: true } } ).then( function ( result ) {
				deletable = deletable.concat( result.deletable );
				leftOut = leftOut.concat( result.left_out );
				done += chunk.length;
				checkNext();
			}, function ( error ) {
				busy = false;
				buttons( false );
				notice( error.message );
			} );
		}
		function afterCheck() {
			var lines = [];
			if ( leftOut.length ) {
				lines.push( text.notDeleted );
				leftOut.forEach( function ( f ) {
					lines.push( f.title + ': ' + f.reason );
				} );
			}
			if ( ! deletable.length ) {
				lines.push( text.noneDeletable );
				notice( lines, 'error' );
				return;
			}
			notice( lines, 'warning' );
			openPanel( deletable, titles );
		}
		checkNext();
	}

	function openPanel( deletable, titles ) {
		var text = window.perfumText;
		var count = deletable.length;
		var bytes = deletable.reduce( function ( sum, f ) {
			return sum + f.size;
		}, 0 );
		var panel = el( 'div', '', { id: 'perfum-delete-panel', role: 'region', 'aria-label': text.panelLabel, class: 'notice notice-warning inline' } );
		var input = el( 'input', '', { type: 'number', min: '0', id: 'perfum-delete-count', class: 'small-text', 'aria-label': text.typeCount } );
		var go = el( 'button', text.deleteButton, { type: 'button', class: 'button button-primary' } );
		var cancel = el( 'button', text.cancel, { type: 'button', class: 'button' } );
		go.disabled = true;
		panel.appendChild( el( 'p', fill( text.confirmDelete, [ count, formatSize( bytes ) ] ) ) );
		panel.appendChild( el( 'p', text.cannotUndo ) );
		var row = el( 'p' );
		[ input, document.createTextNode( ' ' ), go, document.createTextNode( ' ' ), cancel ].forEach( function ( n ) {
			row.appendChild( n );
		} );
		panel.appendChild( row );
		var form = root.querySelector( 'form' );
		form.parentNode.insertBefore( panel, form );
		input.addEventListener( 'input', function () {
			go.disabled = input.value.trim() !== String( count );
		} );
		panel.addEventListener( 'keydown', function ( event ) {
			if ( event.key === 'Escape' ) {
				closePanel();
			}
		} );
		cancel.addEventListener( 'click', closePanel );
		go.addEventListener( 'click', function () {
			if ( ! go.disabled ) {
				closePanel();
				runDelete( deletable.map( function ( f ) {
					return f.id;
				} ), count, titles );
			}
		} );
		input.focus();
		wp.a11y.speak( panel.querySelector( 'p' ).textContent );
	}

	function runDelete( ids, count, titles ) {
		var text = window.perfumText;
		var since = Math.floor( parseInt( root.dataset.now, 10 ) + ( Date.now() - pageLoaded ) / 1000 );
		var csv = root.dataset.csvUrl + '&since=' + since;
		var deleted = [];
		var skipped = [];
		var bytes = 0;
		busy = true;
		buttons( true );
		function titleOf( id ) {
			return titles[ id ] || String( id );
		}
		function finish( error ) {
			var lines = [ fill( text.deleted, [ deleted.length, formatSize( bytes ) ] ) ];
			skipped.forEach( function ( s ) {
				lines.push( s.title + ': ' + s.reason );
			} );
			if ( error ) {
				var left = ids.filter( function ( id ) {
					return deleted.indexOf( id ) < 0;
				} ).map( titleOf );
				lines = [ fill( text.deleteStopped, [ error.message, deleted.map( titleOf ).join( ', ' ) || text.none, left.join( ', ' ) || text.none ] ) ];
			}
			if ( deleted.length > 0 ) {
				window.sessionStorage.setItem( 'perfumResult', JSON.stringify( { lines: lines, kind: error ? 'error' : 'success', csv: csv } ) );
				window.location.reload();
				return;
			}
			notice( lines, error ? 'error' : 'success', csv );
			busy = false;
			buttons( false );
		}
		function next( offset ) {
			notice( fill( text.deleting, [ deleted.length, count ] ), 'info' );
			wp.apiFetch( { path: base + '/delete', method: 'POST', data: { ids: ids, confirm: count, offset: offset } } ).then( function ( result ) {
				result.deleted.forEach( function ( d ) {
					deleted.push( d.id );
				} );
				skipped = skipped.concat( result.skipped );
				bytes += result.deleted_bytes;
				if ( result.error ) {
					finish( result.error );
				} else if ( result.next === null ) {
					finish( null );
				} else {
					next( result.next );
				}
			}, finish );
		}
		next( 0 );
	}

	// Show the result of the action that reloaded the page.
	var stored = window.sessionStorage.getItem( 'perfumResult' );
	if ( stored ) {
		window.sessionStorage.removeItem( 'perfumResult' );
		var result = JSON.parse( stored );
		notice( result.lines, result.kind, result.csv );
	}

	// Typing in the page-number box and pressing Enter submits the form with the first Apply button as the submitter,
	// so the focused text box is what tells the two apart. Those submits page normally.
	function typing( form ) {
		var focused = document.activeElement;
		return !! focused && focused.form === form && focused.tagName === 'INPUT' && [ 'text', 'number', 'search' ].indexOf( focused.type ) >= 0;
	}

	// Capture phase: core's common.js also listens on the form and refuses an empty bulk action with its own notice.
	// Running first lets us show ours (in #perfum-notice) and stop there.
	root.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		var button = event.submitter;
		if ( ! button || ( button.id !== 'doaction' && button.id !== 'doaction2' ) || typing( form ) ) {
			return;
		}
		var select = form.querySelector( 'select[name="' + ( button.id === 'doaction2' ? 'action2' : 'action' ) + '"]' );
		if ( ! select || [ 'hold', 'restore', 'delete' ].indexOf( select.value ) < 0 ) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		var checked = [].slice.call( form.querySelectorAll( 'input[name="ids[]"]:checked' ) );
		if ( select.value === 'delete' ) {
			startDelete( checked );
		} else {
			confirmAndRun( select.value, checked );
		}
	}, true );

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

	// Save the interval, then take the texts under it from a fresh copy of this page, so dates keep the site's format.
	var saveSchedule = document.getElementById( 'perfum-schedule-save' );
	if ( saveSchedule ) {
		saveSchedule.addEventListener( 'click', function () {
			var select = document.getElementById( 'perfum-schedule-interval' );
			notice( '' );
			saveSchedule.disabled = true;
			wp.apiFetch( { path: base + '/schedule', method: 'POST', data: { interval: select.value } } ).then( function () {
				return window.fetch( window.location.href, { credentials: 'same-origin' } ).then( function ( r ) {
					return r.text();
				} );
			} ).then( function ( html ) {
				var fresh = new DOMParser().parseFromString( html, 'text/html' ).getElementById( 'perfum-schedule-texts' );
				var texts = document.getElementById( 'perfum-schedule-texts' );
				if ( fresh && texts ) {
					texts.innerHTML = fresh.innerHTML;
				}
				saveSchedule.disabled = false;
				wp.a11y.speak( window.perfumText.saved );
			}, function ( error ) {
				notice( error.message );
				saveSchedule.disabled = false;
			} );
		} );
	}

	var copy = document.getElementById( 'perfum-copy-diagnostics' );
	if ( copy ) {
		copy.addEventListener( 'click', function () {
			var area = document.getElementById( 'perfum-diagnostics' );
			// Select-and-copy for browsers without the Clipboard API, or when it refuses (a denied permission).
			function copyBySelection() {
				var details = area.closest( 'details' );
				var wasOpen = details.open;
				details.open = true;
				area.select();
				var ok = document.execCommand( 'copy' );
				details.open = wasOpen;
				wp.a11y.speak( ok ? window.perfumText.copied : window.perfumText.copyFailed );
			}
			if ( navigator.clipboard && navigator.clipboard.writeText ) {
				navigator.clipboard.writeText( area.value ).then( function () {
					wp.a11y.speak( window.perfumText.copied );
				}, copyBySelection );
				return;
			}
			copyBySelection();
		} );
	}

	if ( root.dataset.polling === '1' ) {
		poll();
	}
}() );
