/* global wp, cobifScan */
( function () {
	'use strict';

	const { __, _n, sprintf } = wp.i18n;
	const api = wp.apiFetch;
	const byId = ( id ) => document.getElementById( 'cobif-' + id );
	const form = byId( 'start' );
	const panel = byId( 'progress' );
	const message = byId( 'message' );
	const working = [ 'running', 'cancelling' ];
	const number = ( value ) => Number( value ).toLocaleString();

	let scan = cobifScan.scan;
	let looping = false;
	let announced = '';

	const phases = {
		content: __( 'Reading content', 'broken-image-fixer' ),
		media: __( 'Checking the Media Library', 'broken-image-fixer' ),
		site: __( 'Reading theme settings and widgets', 'broken-image-fixer' ),
		files: __( 'Reading theme and plugin files', 'broken-image-fixer' ),
		external: __( 'Asking other websites about their images', 'broken-image-fixer' ),
		link: __( 'Matching missing files to the Media Library', 'broken-image-fixer' ),
		clean: __( 'Removing results for deleted content', 'broken-image-fixer' ),
		recheck: __( 'Checking stored images again', 'broken-image-fixer' ),
		totals: __( 'Adding up results', 'broken-image-fixer' ),
	};
	const titles = {
		running: __( 'Scan in progress', 'broken-image-fixer' ),
		paused: __( 'Scan paused', 'broken-image-fixer' ),
		cancelling: __( 'Cancelling and saving results so far', 'broken-image-fixer' ),
		failed: __( 'Scan stopped by an error', 'broken-image-fixer' ),
		completed: __( 'Scan complete', 'broken-image-fixer' ),
		cancelled: __( 'Scan cancelled', 'broken-image-fixer' ),
	};

	function duration( seconds ) {
		if ( seconds < 60 ) {
			/* translators: %s: number of seconds. */
			return sprintf( _n( '%s second', '%s seconds', seconds, 'broken-image-fixer' ), number( seconds ) );
		}
		const minutes = Math.round( seconds / 60 );
		/* translators: %s: number of minutes. */
		return sprintf( _n( '%s minute', '%s minutes', minutes, 'broken-image-fixer' ), number( minutes ) );
	}

	function showError( text ) {
		message.hidden = ! text;
		message.querySelector( 'p' ).textContent = text || '';
	}

	function render() {
		form.hidden = !! scan;
		panel.hidden = ! scan;
		if ( ! scan ) {
			return;
		}
		const finished = [ 'completed', 'cancelled' ].includes( scan.status );
		const title = titles[ scan.status ];
		byId( 'title' ).textContent = title;
		if ( announced !== scan.status + scan.phase ) {
			announced = scan.status + scan.phase;
			byId( 'announce' ).textContent = finished ? title : title + '. ' + ( phases[ scan.phase ] || '' );
		}

		const step = byId( 'step' );
		step.hidden = finished;
		/* translators: 1: step number, 2: number of steps, 3: step name. */
		step.textContent = sprintf( __( 'Step %1$s of %2$s: %3$s', 'broken-image-fixer' ), scan.step, scan.steps, phases[ scan.phase ] || '' );

		const bar = byId( 'bar' );
		bar.hidden = finished;
		if ( scan.phaseTotal ) {
			bar.max = scan.phaseTotal;
			bar.value = Math.min( scan.phaseDone, scan.phaseTotal );
		} else {
			// The amount of work is not known, so no percentage is claimed.
			bar.removeAttribute( 'value' );
		}

		const parts = [];
		if ( ! finished && scan.phaseTotal ) {
			parts.push( Math.min( 100, Math.floor( ( scan.phaseDone / scan.phaseTotal ) * 100 ) ) + '%' );
		}
		/* translators: %s: length of time. */
		parts.push( sprintf( __( 'Working time: %s', 'broken-image-fixer' ), duration( scan.seconds ) ) );
		if ( 'running' === scan.status && scan.phaseTotal && scan.speed >= 1 ) {
			/* translators: %s: number of items. */
			parts.push( sprintf( __( '%s items per second', 'broken-image-fixer' ), number( Math.round( scan.speed ) ) ) );
		}
		if ( 'running' === scan.status && scan.batchSize ) {
			/* translators: %s: number of items. */
			parts.push( sprintf( __( 'Batch size: %s', 'broken-image-fixer' ), number( scan.batchSize ) ) );
		}
		if ( 'running' === scan.status && null !== scan.secondsLeft ) {
			/* translators: %s: length of time. */
			parts.push( sprintf( __( 'About %s left in this step', 'broken-image-fixer' ), duration( scan.secondsLeft ) ) );
		}
		byId( 'time' ).textContent = parts.join( ' · ' );

		const values = {
			items: number( scan.itemsDone ) + ( scan.itemsTotal ? ' / ' + number( Math.max( scan.itemsTotal, scan.itemsDone ) ) : '' ),
			found: number( scan.found ),
			checked: number( scan.checked ),
			broken: number( scan.broken ),
		};
		panel.querySelectorAll( '[data-value]' ).forEach( ( node ) => {
			node.textContent = values[ node.dataset.value ];
		} );

		const skipped = byId( 'skipped' );
		skipped.hidden = ! scan.skippedCount;
		if ( scan.skippedCount ) {
			skipped.textContent = sprintf(
				/* translators: 1: number of items, 2: list of IDs. */
				_n( '%1$s item could not be read and was skipped. ID: %2$s', '%1$s items could not be read and were skipped. IDs: %2$s', scan.skippedCount, 'broken-image-fixer' ),
				number( scan.skippedCount ),
				scan.skippedIds.join( ', ' ) + ( scan.skippedCount > scan.skippedIds.length ? '…' : '' )
			);
		}
		if ( 'failed' === scan.status ) {
			showError(
				'database' === scan.error
					? __( 'Results could not be saved to the database. Check that the server has free space, then choose Resume.', 'broken-image-fixer' )
					: __( 'Several attempts failed. Your site’s error log may show why. Choose Resume to try again from the same place.', 'broken-image-fixer' )
			);
		}

		const allowed = {
			running: [ 'pause', 'cancel' ],
			paused: [ 'resume', 'step', 'cancel' ],
			failed: [ 'resume', 'cancel' ],
		}[ scan.status ] || [];
		panel.querySelectorAll( '[data-command]' ).forEach( ( button ) => {
			button.hidden = ! allowed.includes( button.dataset.command );
		} );
		byId( 'current' ).hidden = finished;
		byId( 'results' ).hidden = ! finished;
		byId( 'again' ).hidden = ! finished;
		byId( 'background' ).hidden = ! working.includes( scan.status );
	}

	function update( next ) {
		// A slow reply must not bring back an older state.
		if ( next && scan && ( next.id < scan.id || ( next.id === scan.id && next.itemsDone < scan.itemsDone ) ) ) {
			return;
		}
		scan = next;
		render();
	}

	function command( name ) {
		return api( { path: cobifScan.root + '/scans/' + scan.id + '/' + name, method: 'POST' } );
	}

	const wait = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

	async function loop() {
		if ( looping ) {
			return;
		}
		looping = true;
		let failures = 0;
		const poll = setInterval( () => {
			api( { path: cobifScan.root + '/scans/current' } ).then( ( next ) => {
				if ( looping ) {
					update( next );
				}
			} ).catch( () => {} );
		}, 2500 );
		while ( scan && working.includes( scan.status ) ) {
			try {
				const next = await command( 'run' );
				update( next );
				if ( failures ) {
					failures = 0;
					showError( '' );
				}
				if ( next.busy || next.error ) {
					await wait( 3000 );
				}
			} catch ( error ) {
				failures++;
				if ( error.data && [ 401, 403, 404 ].includes( error.data.status ) ) {
					showError( error.message );
					break;
				}
				showError( __( 'The connection was interrupted. Progress is saved. Trying again…', 'broken-image-fixer' ) );
				await wait( Math.min( 30000, 2000 * failures ) );
			}
		}
		clearInterval( poll );
		looping = false;
	}

	form.addEventListener( 'change', () => {
		byId( 'custom' ).hidden = 'custom' !== new FormData( form ).get( 'type' );
	} );

	// A reloaded page may restore an earlier choice.
	form.dispatchEvent( new Event( 'change' ) );

	form.addEventListener( 'submit', async ( event ) => {
		event.preventDefault();
		const data = new FormData( form );
		const button = form.querySelector( '[type=submit]' );
		button.disabled = true;
		showError( '' );
		try {
			scan = await api( {
				path: cobifScan.root + '/scans',
				method: 'POST',
				data: {
					type: data.get( 'type' ),
					sources: data.getAll( 'sources' ),
					statuses: data.getAll( 'statuses' ),
					post_types: data.getAll( 'post_types' ),
				},
			} );
			render();
			byId( 'title' ).focus();
			loop();
		} catch ( error ) {
			showError( error.message );
		}
		button.disabled = false;
	} );

	panel.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( '[data-command]' );
		if ( ! button ) {
			return;
		}
		button.disabled = true;
		showError( '' );
		try {
			update( await command( button.dataset.command ) );
		} catch ( error ) {
			showError( error.message );
			update( await api( { path: cobifScan.root + '/scans/current' } ).catch( () => scan ) );
		}
		button.disabled = false;
		if ( button.hidden ) {
			byId( 'title' ).focus();
		}
		loop();
	} );

	byId( 'again' ).addEventListener( 'click', () => {
		scan = null;
		showError( '' );
		render();
		form.querySelector( 'input:checked' ).focus();
	} );

	render();
	loop();
}() );
