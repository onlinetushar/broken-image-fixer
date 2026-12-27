/**
 * Broken Image Fixer: Frontend Protection.
 *
 * When an image fails, tries another size of it, then a placeholder, then hides it. Each step is tried once.
 * Nothing is sent anywhere.
 */
( function () {
	'use strict';

	const config = window.cobifProtect || {};
	const images = config.images || {};
	const states = new WeakMap();
	const LIMIT = 6; // Failures allowed per image, in case another script keeps changing it.

	const addressOf = ( img ) => img.currentSrc || img.src;
	const isBroken = ( img ) => img.complete && ! img.naturalWidth;

	function stateOf( img ) {
		if ( ! states.has( img ) ) {
			states.set( img, { errors: 0, count: 0, failed: [], hidden: [], text: null, sizes: img.getAttribute( 'srcset' ) || '' } );
		}
		return states.get( img );
	}

	// "*" stands for any text. The parts must appear in order.
	function matches( url, pattern ) {
		let from = 0;
		return pattern.split( '*' ).every( ( part ) => {
			const at = url.indexOf( part, from );
			from = at + part.length;
			return at >= 0;
		} );
	}

	function isExcluded( img, url ) {
		return ( config.skipUrl || [] ).some( ( pattern ) => matches( url, pattern ) ) ||
			( config.skip || [] ).some( ( selector ) => {
				try {
					return !! img.closest( selector );
				} catch ( error ) {
					return false; // Not a valid selector.
				}
			} );
	}

	function placeholderFor( img ) {
		if ( images.product && img.closest( '.product, [class*="woocommerce"]:not(body), [class*="wc-block"]:not(body)' ) ) {
			return images.product;
		}
		if ( images.featured && img.closest( '.wp-post-image, .wp-block-post-featured-image' ) ) {
			return images.featured;
		}
		return images.all || '';
	}

	function clearSizes( img ) {
		if ( img.parentElement && 'PICTURE' === img.parentElement.tagName ) {
			img.parentElement.querySelectorAll( 'source' ).forEach( ( source ) => source.remove() );
		}
		img.removeAttribute( 'srcset' );
		img.removeAttribute( 'sizes' );
	}

	// Another address of the same picture: its normal one, or else the largest that has not failed.
	function otherSize( img, state ) {
		const failed = state.failed;
		if ( img.getAttribute( 'src' ) && ! failed.includes( img.src ) ) {
			return img.src;
		}
		let best = '';
		let width = 0;
		state.sizes.split( /,\s+/ ).forEach( ( entry ) => {
			const [ address, size ] = entry.trim().split( /\s+/ );
			if ( ! address ) {
				return;
			}
			const url = new URL( address, document.baseURI ).href;
			if ( ! failed.includes( url ) && ( parseFloat( size ) || 1 ) > width ) {
				best = url;
				width = parseFloat( size ) || 1;
			}
		} );
		return best;
	}

	function conceal( element, state ) {
		if ( ! element.hidden ) {
			element.hidden = true;
			element.style.setProperty( 'display', 'none', 'important' );
			state.hidden.push( element );
		}
	}

	function hide( img, state ) {
		conceal( img, state );
		const only = ( box ) => 1 === box.querySelectorAll( 'img' ).length && ! box.querySelector( 'video, iframe, svg, button, input' );

		const link = img.closest( 'a, button' );
		if ( link && only( link ) && ! link.textContent.trim() && ! link.getAttribute( 'aria-label' ) ) {
			const alt = ( img.getAttribute( 'alt' ) || '' ).trim();
			const hasTwin = link.href && Array.from( document.links ).some( ( other ) => other !== link && other.href === link.href && other.textContent.trim() );
			if ( 'A' === link.tagName && ( hasTwin || ! alt ) ) {
				conceal( link, state );
			} else if ( alt ) {
				// The only way to a page, such as a logo, stays usable.
				state.text = document.createElement( 'span' );
				state.text.textContent = alt;
				link.append( state.text );
				return;
			}
		}
		// The caption would describe nothing.
		const figure = img.closest( 'figure.wp-block-image, .wp-caption' );
		if ( figure && only( figure ) ) {
			conceal( figure, state );
		}
	}

	function show( state ) {
		state.hidden.forEach( ( element ) => {
			element.hidden = false;
			element.style.removeProperty( 'display' );
		} );
		state.hidden = [];
		if ( state.text ) {
			state.text.remove();
			state.text = null;
		}
	}

	function handle( img ) {
		const url = addressOf( img );
		// An empty address is a picture that a lazy-loading script fills in later.
		if ( ! url || ( ! img.getAttribute( 'src' ) && ! img.currentSrc ) || ! isBroken( img ) || isExcluded( img, url ) ) {
			return;
		}
		const state = stateOf( img );
		if ( state.hidden.length ) {
			return;
		}
		state.failed.push( url );
		if ( ++state.count > LIMIT ) {
			hide( img, state );
			return;
		}

		const other = url === state.placeholder || state.count > 2 ? '' : otherSize( img, state );
		if ( other ) {
			clearSizes( img );
			img.src = other;
			return;
		}
		const placeholder = placeholderFor( img );
		if ( placeholder && ! state.failed.includes( new URL( placeholder, document.baseURI ).href ) ) {
			const width = img.getAttribute( 'width' );
			const height = img.getAttribute( 'height' );
			clearSizes( img );
			if ( width > 0 && height > 0 ) {
				// Keeps the space the picture had.
				img.style.aspectRatio = width + ' / ' + height;
				img.style.objectFit = 'cover';
			}
			state.placeholder = new URL( placeholder, document.baseURI ).href;
			img.src = placeholder;
			return;
		}
		hide( img, state );
	}

	// "error" and "load" do not bubble, so they are caught on the way down. This also covers images added later.
	document.addEventListener( 'error', ( event ) => {
		const img = event.target;
		if ( img instanceof HTMLImageElement ) {
			const url = addressOf( img );
			if ( ++stateOf( img ).errors > LIMIT && ! isExcluded( img, url ) ) {
				event.stopPropagation(); // Another script keeps trying addresses that fail. End that here.
			}
			// Another script may have its own fallback. It goes first.
			setTimeout( () => {
				if ( addressOf( img ) === url ) {
					handle( img );
				}
			} );
		}
	}, true );

	document.addEventListener( 'load', ( event ) => {
		const state = states.get( event.target );
		if ( state && ( state.hidden.length || state.text ) ) {
			show( state ); // A slider or gallery has put a working picture here.
		}
	}, true );

	// Images that failed before this script ran. decode() tells them from pictures that merely have no size.
	// Firefox can answer before it reports a failure. Reported failures are left to the listener above,
	// so the page's own fallback still goes first.
	const sweep = () => Array.from( document.images ).filter( isBroken ).forEach( ( img ) => {
		if ( img.decode ) {
			img.decode().catch( () => setTimeout( () => {
				if ( ! stateOf( img ).errors ) {
					handle( img );
				}
			}, 200 ) );
		}
	} );
	sweep();
	if ( 'complete' !== document.readyState ) {
		window.addEventListener( 'load', sweep, { once: true } );
	}
}() );
