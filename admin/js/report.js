/* global wp */
( function () {
	'use strict';

	const { __, sprintf } = wp.i18n;
	const LIMIT = 10;

	function link( url, text, title ) {
		const node = document.createElement( 'a' );
		node.href = url;
		node.textContent = text;
		const hidden = document.createElement( 'span' );
		hidden.className = 'screen-reader-text';
		hidden.textContent = ' ' + title;
		node.append( hidden );
		return node;
	}

	function item( place ) {
		const node = document.createElement( 'li' );
		const about = [ place.type, place.status, place.source + ( place.detail ? ' (' + place.detail + ')' : '' ) ].filter( Boolean ).join( ' · ' );
		const title = document.createElement( 'strong' );
		title.textContent = place.title;
		node.append( title, ' ' + about + ' ' );
		if ( place.edit ) {
			node.append( link( place.edit, __( 'Edit', 'broken-image-fixer' ), place.title ), ' ' );
		}
		if ( place.view ) {
			node.append( link( place.view, __( 'View', 'broken-image-fixer' ), place.title ) );
		}
		return node;
	}

	document.addEventListener( 'click', async ( event ) => {
		const button = event.target.closest( '[data-cobif-places]' );
		if ( ! button || event.metaKey || event.ctrlKey || event.shiftKey ) {
			return;
		}
		event.preventDefault();
		const row = button.closest( 'tr' );
		const id = 'cobif-places-' + button.dataset.cobifPlaces;
		let detail = document.getElementById( id );
		if ( detail ) {
			detail.hidden = ! detail.hidden;
			button.setAttribute( 'aria-expanded', String( ! detail.hidden ) );
			return;
		}

		detail = document.createElement( 'tr' );
		detail.id = id;
		detail.className = 'cobif-detail';
		const cell = document.createElement( 'td' );
		cell.colSpan = row.children.length;
		cell.setAttribute( 'role', 'status' );
		cell.textContent = __( 'Loading places…', 'broken-image-fixer' );
		detail.append( cell );
		row.after( detail );
		button.setAttribute( 'aria-controls', id );
		button.setAttribute( 'aria-expanded', 'true' );

		try {
			const data = await wp.apiFetch( { path: 'broken-image-fixer/v1/images/' + button.dataset.cobifPlaces + '/places' } );
			const list = document.createElement( 'ul' );
			list.append( ...data.places.map( item ) );
			cell.replaceChildren( list );
			if ( data.total > LIMIT ) {
				const all = document.createElement( 'a' );
				all.href = button.href;
				/* translators: %s: number of places. */
				all.textContent = sprintf( __( 'See all %s places', 'broken-image-fixer' ), Number( data.total ).toLocaleString() );
				cell.append( all );
			}
		} catch ( error ) {
			// The link still opens the full page.
			window.location.href = button.href;
		}
	} );
}() );
