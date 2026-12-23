/**
 * Variation Tiles admin: style preview, selection color preview and media picker.
 * Preview only changes what is shown; saving and validation happen on the server.
 */
( function () {
	'use strict';

	var HEX = /^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/;

	function previewsFor( selectId ) {
		var all = document.querySelectorAll( '[data-variant-studio-previews]' );
		for ( var i = 0; i < all.length; i++ ) {
			if ( all[ i ].getAttribute( 'data-variant-studio-previews' ) === selectId ) {
				return all[ i ];
			}
		}
		return null;
	}

	function showPreset( select ) {
		var box = previewsFor( select.id );
		if ( ! box ) {
			return;
		}
		var wanted = 'inherit' === select.value ? box.getAttribute( 'data-variant-studio-inherit' ) : select.value;
		var items = box.querySelectorAll( '[data-variant-studio-preview]' );
		for ( var i = 0; i < items.length; i++ ) {
			items[ i ].hidden = items[ i ].getAttribute( 'data-variant-studio-preview' ) !== wanted;
		}
	}

	function applyAccent( input ) {
		var box = previewsFor( input.getAttribute( 'data-variant-studio-accent' ) );
		if ( ! box ) {
			return;
		}
		var value = input.value.trim();
		var items = box.querySelectorAll( '[data-variant-studio-preview]' );
		for ( var i = 0; i < items.length; i++ ) {
			// Base = the preset's own selection color (server data), so clearing the field previews the saved result.
			items[ i ].style.setProperty( '--variant-studio-selected-color', HEX.test( value ) ? value : items[ i ].getAttribute( 'data-variant-studio-base' ) );
		}
	}

	function setThumb( inputId, url ) {
		var thumbs = document.querySelectorAll( '[data-variant-studio-thumb]' );
		for ( var i = 0; i < thumbs.length; i++ ) {
			if ( thumbs[ i ].getAttribute( 'data-variant-studio-thumb' ) !== inputId ) {
				continue;
			}
			while ( thumbs[ i ].firstChild ) {
				thumbs[ i ].removeChild( thumbs[ i ].firstChild );
			}
			if ( url ) {
				var img = document.createElement( 'img' );
				img.src = url;
				img.alt = '';
				img.width = 32;
				img.height = 32;
				thumbs[ i ].appendChild( img );
			}
		}
	}

	function openMedia( button ) {
		var input = document.getElementById( button.getAttribute( 'data-variant-studio-media' ) );
		var l10n = window.variantStudioAdmin || {};
		if ( ! input || ! window.wp || ! window.wp.media ) {
			return;
		}
		var frame = window.wp.media( {
			title: l10n.mediaTitle || '',
			button: { text: l10n.mediaButton || '' },
			library: { type: 'image' },
			multiple: false
		} );
		frame.on( 'select', function () {
			var item = frame.state().get( 'selection' ).first();
			if ( ! item ) {
				return;
			}
			var data = item.toJSON();
			var id = parseInt( data.id, 10 );
			if ( ! ( id > 0 ) ) {
				return;
			}
			input.value = String( id );
			var sizes = data.sizes || {};
			setThumb( input.id, sizes.thumbnail ? sizes.thumbnail.url : data.url );
		} );
		frame.open();
	}

	function init() {
		var selects = document.querySelectorAll( '[data-variant-studio-style-select]' );
		for ( var i = 0; i < selects.length; i++ ) {
			showPreset( selects[ i ] );
			selects[ i ].addEventListener( 'change', function ( e ) {
				showPreset( e.target );
			} );
		}
		var accents = document.querySelectorAll( '[data-variant-studio-accent]' );
		for ( var j = 0; j < accents.length; j++ ) {
			accents[ j ].addEventListener( 'input', function ( e ) {
				applyAccent( e.target );
			} );
		}
		var images = document.querySelectorAll( '[data-variant-studio-thumb]' );
		for ( var m = 0; m < images.length; m++ ) {
			var field = document.getElementById( images[ m ].getAttribute( 'data-variant-studio-thumb' ) );
			if ( field ) {
				// A typed ID is checked only on save: drop the old thumbnail so it does not suggest another image.
				field.addEventListener( 'input', function ( e ) {
					setThumb( e.target.id, '' );
				} );
			}
		}
		// Attribute value screens: WordPress color picker on the #hex field (the server validates the value).
		if ( window.jQuery && window.jQuery.fn && window.jQuery.fn.wpColorPicker ) {
			window.jQuery( '[data-variant-studio-color]' ).wpColorPicker();
		}
		if ( window.wp && window.wp.media ) {
			var buttons = document.querySelectorAll( '[data-variant-studio-media]' );
			for ( var k = 0; k < buttons.length; k++ ) {
				buttons[ k ].hidden = false;
				buttons[ k ].addEventListener( 'click', function ( e ) {
					e.preventDefault();
					openMedia( e.currentTarget );
				} );
			}
		}
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
