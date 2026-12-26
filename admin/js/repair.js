/* global wp, cobifRepair */
( function () {
	'use strict';

	const { __, _n, sprintf } = wp.i18n;
	const api = wp.apiFetch;
	const byId = ( id ) => document.getElementById( 'cobif-' + id );
	const number = ( value ) => Number( value ).toLocaleString();
	const wait = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );
	const list = byId( 'list' );
	let isAll = false;

	function showError( text ) {
		const box = byId( 'message' );
		box.hidden = ! text;
		box.querySelector( 'p' ).textContent = text || '';
		if ( text ) {
			box.scrollIntoView( { block: 'nearest' } );
		}
	}

	// Opens the Media Library and returns the chosen image, or null.
	function chooseImage( title, button ) {
		return new Promise( ( resolve ) => {
			const frame = wp.media( { title, button: { text: button }, library: { type: 'image' }, multiple: false } );
			let chosen = null;
			// Start with existing images. WordPress may otherwise open the upload tab.
			frame.on( 'open', () => frame.content.mode( 'browse' ) );
			frame.on( 'select', () => {
				chosen = frame.state().get( 'selection' ).first().toJSON();
			} );
			frame.on( 'close', () => setTimeout( () => resolve( chosen ), 0 ) );
			frame.open();
		} );
	}

	// Prepares a repair and opens its preview. The server changes nothing yet.
	async function prepare( data, button ) {
		showError( '' );
		if ( 'replace' === data.action && ! data.replacement ) {
			const image = await chooseImage( __( 'Choose the new image', 'broken-image-fixer' ), __( 'Use this image', 'broken-image-fixer' ) );
			if ( ! image ) {
				return;
			}
			data.replacement = image.id;
		}
		button.disabled = true;
		try {
			window.location.href = ( await api( { path: cobifRepair.root + '/repairs', method: 'POST', data } ) ).url;
		} catch ( error ) {
			showError( error.message );
			button.disabled = false;
		}
	}

	const checked = ( selector ) => [ ...document.querySelectorAll( selector + ':checked' ) ].map( ( box ) => Number( box.value ) );

	document.addEventListener( 'click', ( event ) => {
		const button = event.target.closest( '[data-cobif-action]' );
		if ( ! button ) {
			return;
		}
		const set = button.dataset;
		const data = { action: set.cobifAction };
		if ( set.replacement ) {
			data.replacement = Number( set.replacement );
		}
		if ( set.batch ) {
			data.batch = Number( set.batch );
			if ( 'operations' === set.selected ) {
				data.operations = checked( '.cobif-op' );
				if ( ! data.operations.length ) {
					showError( __( 'Select at least one change first.', 'broken-image-fixer' ) );
					return;
				}
			}
		} else if ( set.place ) {
			data.places = [ Number( set.place ) ];
		} else if ( 'all' in set ) {
			data.filters = cobifRepair.filters;
		} else {
			const places = 'places' === set.selected ? checked( '.cobif-place' ) : [];
			if ( places.length ) {
				data.places = places;
			} else {
				data.images = [ cobifRepair.image ];
			}
		}
		prepare( data, button );
	} );

	// Placeholder choices under Settings.
	document.querySelectorAll( '.cobif-picker' ).forEach( ( box ) => {
		const input = box.querySelector( 'input' );
		const preview = box.querySelector( 'img' );
		const clear = box.querySelector( '[data-cobif-clear]' );
		const choose = box.querySelector( '[data-cobif-pick]' );
		const show = ( id, url ) => {
			input.value = id;
			preview.hidden = clear.hidden = ! id;
			if ( url ) {
				preview.src = url;
			}
		};
		choose.addEventListener( 'click', async () => {
			const image = await chooseImage( __( 'Choose a placeholder', 'broken-image-fixer' ), __( 'Use this image', 'broken-image-fixer' ) );
			if ( image ) {
				show( image.id, image.sizes && image.sizes.thumbnail ? image.sizes.thumbnail.url : image.url );
			}
		} );
		clear.addEventListener( 'click', () => {
			show( 0 );
			choose.focus();
		} );
	} );

	// Restoring a file.
	const restore = byId( 'restore' );
	if ( restore ) {
		restore.addEventListener( 'submit', async ( event ) => {
			event.preventDefault();
			const button = restore.querySelector( 'button' );
			button.disabled = true;
			showError( '' );
			try {
				window.location.href = ( await api( { path: cobifRepair.root + '/images/' + cobifRepair.image + '/restore', method: 'POST', body: new FormData( restore ) } ) ).url;
			} catch ( error ) {
				showError( error.message );
				button.disabled = false;
			}
		} );
	}

	// Actions for selected images in the list.
	if ( list ) {
		const bar = byId( 'all' );
		const total = Number( list.dataset.total );
		const boxes = [ ...list.querySelectorAll( '.cobif-select' ) ];

		const renderBar = () => {
			const isPage = boxes.length > 0 && boxes.every( ( box ) => box.checked );
			isAll = isAll && isPage;
			bar.hidden = ! isPage || total <= boxes.length;
			if ( bar.hidden ) {
				return;
			}
			/* translators: %s: number of images. */
			const page = sprintf( _n( '%s image on this page is selected.', '%s images on this page are selected.', boxes.length, 'broken-image-fixer' ), number( boxes.length ) );
			/* translators: %s: number of images. */
			const every = sprintf( __( 'All %s images in this list are selected.', 'broken-image-fixer' ), number( total ) );
			/* translators: %s: number of images. */
			const more = sprintf( __( 'Select all %s images in this list', 'broken-image-fixer' ), number( total ) );
			bar.querySelector( 'span' ).textContent = isAll ? every : page;
			bar.querySelector( 'button' ).textContent = isAll ? __( 'Select only this page', 'broken-image-fixer' ) : more;
		};
		bar.querySelector( 'button' ).addEventListener( 'click', () => {
			isAll = ! isAll;
			renderBar();
		} );
		// WordPress ticks the other boxes itself, a moment after the click.
		list.addEventListener( 'click', () => setTimeout( renderBar, 0 ) );
		list.addEventListener( 'keyup', () => setTimeout( renderBar, 0 ) );

		list.addEventListener( 'submit', ( event ) => {
			if ( document.activeElement.matches( '.current-page' ) ) {
				// Going to another page. Leave out fields that only repairs need.
				list.querySelectorAll( 'select, [type=checkbox], [name^=_wp]' ).forEach( ( field ) => {
					field.disabled = true;
				} );
				return;
			}
			event.preventDefault();
			const isBottom = event.submitter && 'doaction2' === event.submitter.id;
			const action = list.querySelector( isBottom ? '[name=action2]' : '[name=action]' ).value;
			const images = checked( '.cobif-select' );
			if ( '-1' === action ) {
				showError( __( 'Choose an action first.', 'broken-image-fixer' ) );
			} else if ( ! images.length ) {
				showError( __( 'Select at least one image first.', 'broken-image-fixer' ) );
			} else {
				prepare( Object.assign( { action }, isAll ? { filters: cobifRepair.filters } : { images } ), event.submitter );
			}
		} );
	}

	// One repair: approval and progress.
	let batch = cobifRepair.batch;
	const approve = byId( 'approve' );
	const command = ( name, data ) => api( { path: cobifRepair.root + '/repairs/' + batch.id + '/' + name, method: 'POST', data } );

	if ( approve ) {
		approve.addEventListener( 'click', async () => {
			approve.disabled = true;
			showError( '' );
			try {
				await command( 'approve', { plan: batch.plan } );
				window.location.reload();
			} catch ( error ) {
				showError( error.message );
				approve.disabled = false;
			}
		} );
	}

	const work = byId( 'work' );
	if ( ! work ) {
		return;
	}
	const isWorking = () => [ 'planning', 'running' ].includes( batch.status );
	let announced = 0;

	function render() {
		const isPlanning = 'planning' === batch.status;
		const bar = byId( 'bar' );
		if ( ! isPlanning && batch.total ) {
			bar.max = batch.total;
			bar.value = batch.done;
		} else {
			bar.removeAttribute( 'value' );
		}
		/* translators: 1: number done, 2: total. */
		let text = sprintf( __( '%1$s of %2$s done', 'broken-image-fixer' ), number( batch.done ), number( batch.total ) );
		if ( isPlanning ) {
			/* translators: %s: number of changes. */
			text = sprintf( _n( 'Preparing a preview. %s change so far. Nothing is changed yet.', 'Preparing a preview. %s changes so far. Nothing is changed yet.', batch.total, 'broken-image-fixer' ), number( batch.total ) );
		}
		byId( 'step' ).textContent = text;
		if ( Date.now() - announced > 10000 ) {
			announced = Date.now();
			byId( 'announce' ).textContent = batch.statusText + '. ' + text;
		}
		const allowed = {
			running: [ 'pause', 'cancel' ],
			paused: [ 'resume', 'cancel' ],
			failed: batch.plan || 'recheck' === batch.action ? [ 'resume', 'cancel' ] : [ 'cancel' ],
		}[ batch.status ] || [];
		work.querySelectorAll( '[data-command]' ).forEach( ( button ) => {
			button.hidden = ! allowed.includes( button.dataset.command );
		} );
		byId( 'discard' ).hidden = ! isPlanning;
		byId( 'background' ).hidden = 'running' !== batch.status;
		if ( batch.error ) {
			showError( batch.error );
		}
	}

	async function loop() {
		let failures = 0;
		while ( isWorking() ) {
			const before = batch.status;
			try {
				const next = await command( 'run' );
				batch = next;
				if ( failures ) {
					failures = 0;
					showError( '' );
				}
				if ( next.status !== before ) {
					// The preview or the results are ready.
					window.location.reload();
					return;
				}
				render();
				if ( next.busy ) {
					await wait( 3000 );
				}
			} catch ( error ) {
				failures++;
				if ( error.data && [ 401, 403, 404 ].includes( error.data.status ) ) {
					showError( error.message );
					return;
				}
				showError( __( 'The connection was interrupted. Progress is saved. Trying again…', 'broken-image-fixer' ) );
				await wait( Math.min( 30000, 2000 * failures ) );
			}
		}
	}

	work.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( '[data-command]' );
		if ( ! button ) {
			return;
		}
		button.disabled = true;
		showError( '' );
		try {
			await command( button.dataset.command );
			window.location.reload();
		} catch ( error ) {
			showError( error.message );
			button.disabled = false;
		}
	} );

	render();
	loop();
}() );
