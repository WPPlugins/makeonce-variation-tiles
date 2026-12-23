/**
 * Variation Tiles – tile with pieces (ADR-022).
 *
 * One controller per variations form. The native WooCommerce form stays the source of truth: every choice
 * sets the native selects and triggers "change", so WooCommerce matches the variation and swaps the main
 * image as usual. The tile only adds pieces; it sends no prices (sums are display values only).
 * All data goes into the DOM through textContent and setAttribute, never as HTML (E6).
 *
 * Event: "variant-studio:tile-changed" (CustomEvent, bubbles) on the form,
 * detail: { pieces: list of variation IDs (0 = not chosen yet) }.
 * Phones (up to 768 px): a field opens a bottom sheet (modal dialog appended to body) instead of the list.
 */
( function ( $ ) {
	'use strict';

	if ( ! $ ) {
		return;
	}

	var i18n = window.wp && window.wp.i18n ? window.wp.i18n : null;
	var uid = 0;
	var phone = window.matchMedia ? window.matchMedia( '(max-width: 768.98px)' ) : null;
	var active = null; // Tile whose sheet is open: one sheet per page.
	var lock = null; // Scroll position and inline body styles saved while a sheet is open.

	// Background scroll lock that also holds on iOS Safari (fixed body), restored exactly on close.
	function lockScroll() {
		if ( lock ) {
			return;
		}
		var body = document.body;
		lock = { y: window.pageYOffset || 0, position: body.style.position, top: body.style.top, left: body.style.left, right: body.style.right };
		document.documentElement.classList.add( 'variant-studio-sheet-open' );
		body.style.position = 'fixed';
		body.style.top = -lock.y + 'px';
		body.style.left = '0';
		body.style.right = '0'; // Not width: 100%, which overflows a body with padding.
	}

	function unlockScroll() {
		if ( ! lock ) {
			return;
		}
		var body = document.body;
		document.documentElement.classList.remove( 'variant-studio-sheet-open' );
		body.style.position = lock.position;
		body.style.top = lock.top;
		body.style.left = lock.left;
		body.style.right = lock.right;
		window.scrollTo( 0, lock.y );
		lock = null;
	}

	function isPhone() {
		return !! ( phone && phone.matches );
	}

	function plural( n ) {
		if ( i18n ) {
			/* translators: %d: number of pieces. */
			return i18n.sprintf( i18n._n( '%d piece', '%d pieces', n, 'makeonce-variation-tiles' ), n );
		}
		return n + ( 1 === n ? ' piece' : ' pieces' );
	}

	function limit( max ) {
		if ( i18n ) {
			/* translators: %d: maximum number of pieces of one variant. */
			return i18n.sprintf( i18n._n( 'You can add at most %d piece of this variant.', 'You can add at most %d pieces of this variant.', max, 'makeonce-variation-tiles' ), max );
		}
		return 'Max: ' + max;
	}

	function atLeast( min ) {
		if ( i18n ) {
			/* translators: %d: minimum number of pieces of one variant. */
			return i18n.sprintf( i18n._n( 'Choose at least %d piece of this variant.', 'Choose at least %d pieces of this variant.', min, 'makeonce-variation-tiles' ), min );
		}
		return 'Min: ' + min;
	}

	function fill( text, value ) {
		return String( text ).replace( /%(\d\$)?[sd]/, function () {
			return String( value ); // A function: "$&" in a label stays literal.
		} );
	}

	var MAX_ITEMS = 50; // Different variants in one click (Frontend\Cart::MAX_ITEMS).
	var MAX_PIECES = 50; // Rows of one tile: every click rebuilds them all.

	function totalFor( n ) {
		if ( i18n ) {
			/* translators: %d: number of pieces. */
			return i18n.sprintf( i18n._n( 'Total for %d piece', 'Total for %d pieces', n, 'makeonce-variation-tiles' ), n );
		}
		return 'Total for ' + plural( n );
	}

	// Random token of one operation: a resent form is not added twice (E5).
	function token() {
		var out = '';
		var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
		var bytes = new Uint8Array( 32 );
		if ( window.crypto && window.crypto.getRandomValues ) {
			window.crypto.getRandomValues( bytes );
		} else {
			for ( var r = 0; r < bytes.length; r++ ) {
				bytes[ r ] = Math.floor( Math.random() * 256 );
			}
		}
		for ( var i = 0; i < bytes.length; i++ ) {
			out += chars.charAt( bytes[ i ] % chars.length );
		}
		return out;
	}

	function el( tag, className, text ) {
		var node = document.createElement( tag );
		if ( className ) {
			node.className = className;
		}
		if ( undefined !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function money( amount, f ) {
		var decimals = Math.max( 0, parseInt( f.decimals, 10 ) || 0 );
		var parts = Math.abs( amount ).toFixed( decimals ).split( '.' );
		var whole = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, f.thousand );
		var text = parts[ 1 ] && ! ( f.trim_zero && /^0+$/.test( parts[ 1 ] ) ) ? whole + f.decimal + parts[ 1 ] : whole;
		text = ( amount < 0 ? '-' : '' ) + text;
		return String( f.pattern )
			.replace( /&nbsp;/g, '\u00a0' )
			.replace( '%1$s', f.symbol )
			.replace( '%2$s', text );
	}

	function matches( variation, name, value ) {
		var own = variation.attributes[ name ];
		return '' === own || undefined === own || own === value;
	}

	function Tile( wrap ) {
		this.wrap = wrap;
		this.form = wrap.closest( 'form.variations_form' );
		this.data = JSON.parse( wrap.getAttribute( 'data-variant-studio-tile' ) );
		this.attrs = this.data.attributes;
		this.all = this.data.variations; // In WooCommerce matching order, unavailable ones included.
		// Only variations some choice can reach: one covered by an earlier variation is never matched.
		var names = this.attrs.map( function ( attr ) {
			return attr.name;
		} );
		var all = this.all;
		this.vars = all.filter( function ( v, i ) {
			return ! v.off && ! all.slice( 0, i ).some( function ( earlier ) {
				return names.every( function ( name ) {
					return matches( earlier, name, v.attributes[ name ] || '' );
				} );
			} );
		} );
		this.text = this.data.text;
		this.pieces = [ this.empty() ];
		this.open = null;
		this.sheet = null;
		this.clicked = null;
		this.id = 'variant-studio-tile-' + ( ++uid );
		this.rows = wrap.querySelector( '.variant-studio-tile__rows' );
		this.cta = wrap.querySelector( '.variant-studio-tile__cta' );
		this.busy = false;
		this.error = '';
	}

	Tile.prototype.empty = function () {
		var picks = [];
		for ( var i = 0; i < this.attrs.length; i++ ) {
			picks.push( null );
		}
		return picks;
	};

	// The variation WooCommerce matches for complete values (the first one), or null when it cannot be bought.
	Tile.prototype.first = function ( picks ) {
		for ( var v = 0; v < this.all.length; v++ ) {
			var ok = true;
			for ( var a = 0; a < this.attrs.length && ok; a++ ) {
				ok = matches( this.all[ v ], this.attrs[ a ].name, picks[ a ] );
			}
			if ( ok ) {
				return this.all[ v ].off ? null : this.all[ v ];
			}
		}
		return null;
	};

	Tile.prototype.available = function ( picks, a, value ) {
		var full = picks.slice( 0, a );
		full.push( value );
		return full.indexOf( null ) < 0 && this.completes( full, { left: 20000 } );
	};

	// Whether the values chosen so far can be completed to a variation that can be bought: some combination of a
	// buyable variation must not be taken by an earlier unavailable one. Sets of values are cut apart instead of
	// trying every combination, so many "Any" values stay fast.
	Tile.prototype.completes = function ( full, budget ) {
		var attrs = this.attrs;
		var blockers = [];
		for ( var v = 0; v < this.all.length; v++ ) {
			var variation = this.all[ v ];
			if ( variation.off ) {
				blockers.push( variation );
				continue;
			}
			var box = [];
			for ( var a = 0; a < attrs.length; a++ ) {
				var values = a < full.length ? [ full[ a ] ] : attrs[ a ].options.map( function ( option ) {
					return option.value;
				} );
				var own = variation.attributes[ attrs[ a ].name ];
				if ( own ) {
					values = values.indexOf( own ) < 0 ? [] : [ own ];
				}
				if ( ! values.length ) {
					break;
				}
				box.push( values );
			}
			if ( box.length === attrs.length && this.uncovered( box, blockers, budget ) ) {
				return true;
			}
		}
		return false;
	};

	// Whether the box (values per attribute) has a combination that no blocker matches.
	Tile.prototype.uncovered = function ( box, blockers, budget ) {
		var attrs = this.attrs;
		var hit = blockers;
		var reduced = true;
		var inside = function ( blocker ) {
			return attrs.every( function ( attr, a ) {
				var own = blocker.attributes[ attr.name ];
				return ! own || box[ a ].indexOf( own ) >= 0;
			} );
		};
		// A value no blocker names is the best possible one: take it, and the blockers of that attribute are gone.
		while ( reduced ) {
			reduced = false;
			hit = hit.filter( inside );
			if ( ! hit.length ) {
				return true;
			}
			box = box.map( function ( values, a ) {
				if ( values.length < 2 ) {
					return values;
				}
				var named = {};
				hit.forEach( function ( blocker ) {
					var own = blocker.attributes[ attrs[ a ].name ];
					if ( own ) {
						named[ '=' + own ] = true;
					}
				} );
				for ( var i = 0; i < values.length; i++ ) {
					if ( ! named[ '=' + values[ i ] ] ) {
						if ( Object.keys( named ).length ) {
							reduced = true;
						}
						return [ values[ i ] ];
					}
				}
				return values;
			} );
		}
		// Cut by the blocker that leaves the fewest parts; none left to cut means it covers the whole box.
		var open = function ( blocker ) {
			return attrs.filter( function ( attr, a ) {
				return blocker.attributes[ attr.name ] && box[ a ].length > 1;
			} ).length;
		};
		var cut = hit[ 0 ];
		var parts = open( cut );
		for ( var h = 1; h < hit.length && parts > 0; h++ ) {
			var count = open( hit[ h ] );
			if ( count < parts ) {
				cut = hit[ h ];
				parts = count;
			}
		}
		if ( ! parts ) {
			return false;
		}
		if ( budget.left-- <= 0 ) {
			return true; // Extremely tangled rules: do not freeze the page, the server still checks.
		}
		var rest = box.slice();
		var others = hit.filter( function ( blocker ) {
			return blocker !== cut;
		} );
		for ( var a = 0; a < attrs.length; a++ ) {
			var own = cut.attributes[ attrs[ a ].name ];
			if ( ! own ) {
				continue;
			}
			var outside = rest[ a ].filter( function ( value ) {
				return value !== own;
			} );
			if ( outside.length ) {
				var part = rest.slice();
				part[ a ] = outside;
				if ( this.uncovered( part, others, budget ) ) {
					return true;
				}
			}
			rest[ a ] = [ own ];
		}
		return false;
	};

	// Variations compatible with the picks of attributes 0..upto-1 (plus value at upto, if given).
	Tile.prototype.candidates = function ( picks, upto, value ) {
		var out = [];
		for ( var v = 0; v < this.vars.length; v++ ) {
			var ok = true;
			for ( var a = 0; a < upto && ok; a++ ) {
				ok = null !== picks[ a ] && matches( this.vars[ v ], this.attrs[ a ].name, picks[ a ] );
			}
			if ( ok && undefined !== value ) {
				ok = matches( this.vars[ v ], this.attrs[ upto ].name, value );
			}
			if ( ok ) {
				out.push( this.vars[ v ] );
			}
		}
		return out;
	};

	Tile.prototype.variation = function ( picks ) {
		for ( var a = 0; a < picks.length; a++ ) {
			if ( null === picks[ a ] ) {
				return null;
			}
		}
		return this.first( picks );
	};

	Tile.prototype.optionImage = function ( picks, a, value ) {
		if ( a !== this.attrs.length - 1 ) {
			return ''; // Only the attribute that completes the choice shows variation photos.
		}
		var found = this.candidates( picks, a, value );
		for ( var i = 0; i < found.length; i++ ) {
			if ( found[ i ].image ) {
				return found[ i ].image;
			}
		}
		return '';
	};

	Tile.prototype.pick = function ( p, a, value ) {
		var picks = this.pieces[ p ];
		this.error = '';
		picks[ a ] = value;
		for ( var b = a + 1; b < picks.length; b++ ) {
			if ( null !== picks[ b ] && ! this.available( picks, b, picks[ b ] ) ) {
				picks[ b ] = null; // No longer available with the new choice.
			}
		}
		this.sync( picks );
		this.render();
	};

	// Native selects follow the piece chosen last: WooCommerce swaps the main image and keeps its state.
	Tile.prototype.sync = function ( picks ) {
		var form = this.form;
		var selects = [];
		for ( var a = 0; a < this.attrs.length; a++ ) {
			var select = form.querySelector( 'select[name="' + this.attrs[ a ].name.replace( /["\\]/g, '\\$&' ) + '"]' );
			if ( ! select ) {
				return;
			}
			selects.push( select );
			$( select ).val( '' );
		}
		$( selects[ 0 ] ).trigger( 'change' ); // WooCommerce restores every option before the new values are set.
		for ( var b = 0; b < selects.length; b++ ) {
			if ( null === picks[ b ] ) {
				break;
			}
			$( selects[ b ] ).val( picks[ b ] ).trigger( 'change' );
		}
	};

	Tile.prototype.state = function () {
		var ids = [];
		var complete = true;
		var same = true;
		var first = this.pieces[ 0 ].join( '\u0000' );
		for ( var p = 0; p < this.pieces.length; p++ ) {
			var v = this.variation( this.pieces[ p ] );
			ids.push( v ? v.id : 0 );
			complete = complete && !! v;
			// Same values, not only the same ID: an "Any" variation posts one value for the whole quantity.
			same = same && ( ! v || ( ids[ 0 ] === v.id && this.pieces[ p ].join( '\u0000' ) === first ) );
		}
		return { ids: ids, complete: complete, same: same };
	};

	Tile.prototype.byId = function ( id ) {
		for ( var v = 0; v < this.vars.length; v++ ) {
			if ( this.vars[ v ].id === id ) {
				return this.vars[ v ];
			}
		}
		return null;
	};

	Tile.prototype.render = function () {
		var focus = document.activeElement && this.wrap.contains( document.activeElement ) ? document.activeElement.getAttribute( 'data-key' ) : null;
		var n = this.pieces.length;
		var st = this.state();

		this.rows.textContent = '';
		for ( var p = 0; p < n; p++ ) {
			this.rows.appendChild( this.row( p ) );
		}

		this.wrap.querySelector( '.variant-studio-tile__qty' ).textContent = String( n );
		this.wrap.querySelector( '.variant-studio-tile__qty-label' ).textContent = plural( n );
		this.wrap.querySelector( '.variant-studio-tile__sub' ).textContent = 1 === n ? this.text.one : totalFor( n );
		this.wrap.querySelector( '.variant-studio-tile__minus' ).disabled = n < 2;
		this.wrap.querySelector( '.variant-studio-tile__more' ).disabled = ! st.complete || n >= MAX_PIECES;
		this.wrap.querySelector( '.variant-studio-tile__plus' ).disabled = n >= MAX_PIECES;

		// Display sums only: the cart price comes from WooCommerce.
		var sum = 0;
		var regular = 0;
		var known = true;
		for ( var i = 0; i < n; i++ ) {
			var v = this.byId( st.ids[ i ] );
			if ( ! v ) {
				known = false;
				break;
			}
			sum += v.price;
			regular += v.regular;
		}
		var low = Infinity;
		var high = -Infinity;
		var sameRegular = true;
		for ( var k = 0; k < this.vars.length; k++ ) {
			sameRegular = sameRegular && this.vars[ k ].regular === this.vars[ 0 ].regular;
			low = Math.min( low, this.vars[ k ].price );
			high = Math.max( high, this.vars[ k ].price );
		}
		if ( ! known && low === high ) {
			sum = low * n;
			// A crossed-out price only when it is the same whatever the customer chooses.
			regular = sameRegular ? this.vars[ 0 ].regular * n : 0;
			known = true;
		}
		var f = this.data.format;
		this.wrap.querySelector( '.variant-studio-tile__sum' ).textContent = known ? money( sum, f ) : fill( this.text.from, money( low * n, f ) );
		this.wrap.querySelector( '.variant-studio-tile__regular' ).textContent = known && regular > sum + 0.0001 ? money( regular, f ) : '';

		var message = this.text.missing;
		var ready = false;
		if ( st.complete && ! st.same ) {
			// Different variants: one POST with the list, validated and added by the server (Frontend\Cart, ADR-026).
			var groups = this.groups();
			if ( groups.list.length > MAX_ITEMS ) {
				message = fill( this.text.many, MAX_ITEMS );
			} else if ( groups.over ) {
				message = limit( groups.over.max );
			} else {
				message = this.text.ready;
				ready = true;
			}
		} else if ( st.complete ) {
			var chosen = this.byId( st.ids[ 0 ] );
			if ( n > chosen.max ) {
				message = limit( chosen.max );
			} else {
				message = this.text.ready;
				ready = true;
			}
		}
		if ( this.error ) {
			message = this.error;
		}
		this.cta.disabled = ! ready || this.busy;
		this.cta.textContent = ready ? this.text.add + ' \u2013 ' + money( sum, f ) : this.text.add;
		this.wrap.querySelector( '.variant-studio-tile__msg' ).textContent = message;

		if ( focus ) {
			var again = this.wrap.querySelector( '[data-key="' + focus + '"]' );
			if ( again && ! again.disabled ) {
				again.focus();
			}
		}
		this.form.dispatchEvent( new CustomEvent( 'variant-studio:tile-changed', { bubbles: true, detail: { pieces: st.ids } } ) );
	};

	Tile.prototype.row = function ( p ) {
		var picks = this.pieces[ p ];
		var row = el( 'div', 'variant-studio-tile__row' );
		row.appendChild( el( 'span', 'variant-studio-tile__n', '#' + ( p + 1 ) ) );
		var fields = el( 'div', 'variant-studio-tile__fields' );
		for ( var a = 0; a < this.attrs.length; a++ ) {
			fields.appendChild( this.field( p, a, picks ) );
		}
		row.appendChild( fields );
		if ( this.pieces.length > 1 ) {
			var rm = el( 'button', 'variant-studio-tile__remove', '\u2715' );
			rm.type = 'button';
			rm.setAttribute( 'data-remove', String( p ) );
			rm.setAttribute( 'data-key', 'r' + p );
			rm.setAttribute( 'aria-label', fill( this.text.remove, p + 1 ) );
			row.appendChild( rm );
		}
		return row;
	};

	Tile.prototype.field = function ( p, a, picks ) {
		var attr = this.attrs[ a ];
		var box = el( 'div', 'variant-studio-tile__field-box' );
		var button = el( 'button', 'variant-studio-tile__field' );
		var listId = this.id + '-list-' + p + '-' + a;
		button.type = 'button';
		button.setAttribute( 'data-piece', String( p ) );
		button.setAttribute( 'data-attr', String( a ) );
		button.setAttribute( 'data-key', 'f' + p + '-' + a );
		button.setAttribute( 'aria-haspopup', isPhone() ? 'dialog' : 'listbox' );
		var isOpen = this.open && this.open.p === p && this.open.a === a;
		button.setAttribute( 'aria-expanded', isOpen ? 'true' : 'false' );

		var blocked = null;
		for ( var b = 0; b < a; b++ ) {
			if ( null === picks[ b ] ) {
				blocked = this.attrs[ b ];
				break;
			}
		}
		var tap = isPhone(); // On phones a blocked field opens the sheet of the missing attribute.
		button.disabled = !! blocked && ! tap;

		var name = '';
		if ( null !== picks[ a ] ) {
			for ( var o = 0; o < attr.options.length; o++ ) {
				if ( attr.options[ o ].value === picks[ a ] ) {
					name = attr.options[ o ].name;
				}
			}
			var image = this.optionImage( picks, a, picks[ a ] );
			if ( image ) {
				var img = el( 'img', 'variant-studio-tile__thumb' );
				img.setAttribute( 'src', image );
				img.setAttribute( 'alt', '' );
				button.appendChild( img );
			}
		}
		var label = el( 'span', 'variant-studio-tile__field-text' );
		label.appendChild( el( 'small', '', attr.label ) );
		label.appendChild( el( 'span', '', name || ( blocked && ! tap ? fill( this.text.first, blocked.label ) : this.text.choose ) ) );
		button.appendChild( label );
		button.appendChild( el( 'span', 'variant-studio-tile__caret', '\u25be' ) );
		box.appendChild( button );

		if ( isOpen ) {
			button.setAttribute( 'aria-controls', listId );
			box.appendChild( this.list( p, a, picks, listId ) );
		}
		return box;
	};

	Tile.prototype.list = function ( p, a, picks, listId ) {
		var attr = this.attrs[ a ];
		var list = el( 'div', 'variant-studio-tile__list' );
		list.id = listId;
		list.setAttribute( 'role', 'listbox' );
		list.setAttribute( 'aria-label', attr.label );
		for ( var o = 0; o < attr.options.length; o++ ) {
			var option = attr.options[ o ];
			var item = el( 'div', 'variant-studio-tile__option' );
			var available = this.available( picks, a, option.value );
			item.setAttribute( 'role', 'option' );
			item.setAttribute( 'tabindex', '-1' );
			item.setAttribute( 'data-value', option.value );
			item.setAttribute( 'aria-selected', picks[ a ] === option.value ? 'true' : 'false' );
			if ( ! available ) {
				item.setAttribute( 'aria-disabled', 'true' );
			}
			var image = this.optionImage( picks, a, option.value );
			if ( image ) {
				var img = el( 'img', '' );
				img.setAttribute( 'src', image );
				img.setAttribute( 'alt', '' );
				img.setAttribute( 'loading', 'lazy' );
				item.appendChild( img );
			}
			item.appendChild( el( 'span', '', option.name ) );
			list.appendChild( item );
		}
		return list;
	};

	Tile.prototype.toggle = function ( p, a ) {
		this.open = this.open && this.open.p === p && this.open.a === a ? null : { p: p, a: a };
		this.render();
		if ( this.open ) {
			var list = this.wrap.querySelector( '.variant-studio-tile__list' );
			var first = list.querySelector( '[aria-selected="true"]' ) || list.querySelector( '[role="option"]:not([aria-disabled])' );
			if ( first ) {
				first.focus();
			}
		}
	};

	Tile.prototype.close = function ( refocus ) {
		if ( ! this.open ) {
			return;
		}
		var key = 'f' + this.open.p + '-' + this.open.a;
		this.open = null;
		this.render();
		if ( refocus ) {
			var field = this.wrap.querySelector( '[data-key="' + key + '"]' );
			if ( field ) {
				field.focus();
			}
		}
	};

	Tile.prototype.choose = function ( item ) {
		if ( ! this.open || 'true' === item.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		var p = this.open.p;
		var a = this.open.a;
		this.open = null;
		this.pick( p, a, item.getAttribute( 'data-value' ) );
		var next = this.wrap.querySelector( '[data-key="f' + p + '-' + ( a + 1 < this.attrs.length ? a + 1 : a ) + '"]' );
		if ( next ) {
			next.focus();
		}
	};

	Tile.prototype.add = function ( sheet ) {
		if ( this.pieces.length >= MAX_PIECES ) {
			return;
		}
		this.error = '';
		this.pieces.push( this.empty() );
		this.open = null;
		this.render();
		if ( sheet && isPhone() ) {
			this.openSheet( this.pieces.length - 1, 0 ); // As in the mockup: the new piece starts in the sheet.
			return;
		}
		var field = this.wrap.querySelector( '[data-key="f' + ( this.pieces.length - 1 ) + '-0"]' );
		if ( field ) {
			field.focus();
		}
	};

	Tile.prototype.remove = function ( p ) {
		if ( this.pieces.length < 2 ) {
			return;
		}
		this.pieces.splice( p, 1 );
		this.error = '';
		this.open = null;
		this.render();
		this.wrap.querySelector( '.variant-studio-tile__plus' ).focus();
	};

	// Bottom sheet (phones). One per tile, appended to body so theme containers cannot clip it.
	Tile.prototype.openSheet = function ( p, a ) {
		var self = this;
		if ( active && active !== this ) {
			active.closeSheet( false );
		}
		if ( ! this.sheet ) {
			var root = el( 'div', 'variant-studio-sheet-root' );
			for ( var c = 0; c < this.wrap.classList.length; c++ ) {
				if ( /^variant-studio-tile--[a-z0-9_-]+$/.test( this.wrap.classList[ c ] ) ) {
					root.classList.add( this.wrap.classList[ c ] ); // Same tile style in the sheet.
				}
			}
			var accent = window.getComputedStyle( this.wrap ).getPropertyValue( '--variant-studio-accent' ).trim();
			if ( /^#[0-9a-f]{6}$/i.test( accent ) ) {
				root.style.setProperty( '--variant-studio-accent', accent );
			}
			var node = el( 'div', 'variant-studio-sheet' );
			node.setAttribute( 'role', 'dialog' );
			node.setAttribute( 'aria-modal', 'true' );
			node.setAttribute( 'aria-labelledby', this.id + '-sheet-title' );
			node.setAttribute( 'tabindex', '-1' );
			root.appendChild( el( 'div', 'variant-studio-sheet-bg' ) );
			root.appendChild( node );
			document.body.appendChild( root );
			root.addEventListener( 'click', function ( e ) {
				self.sheetClick( e );
			} );
			root.addEventListener( 'keydown', function ( e ) {
				self.sheetKeys( e );
			} );
			// Focus moved out by another script comes back to the dialog.
			var guard = function ( e ) {
				if ( self.sheet && ! root.contains( e.target ) ) {
					var back = node.querySelector( 'button:not([disabled])' ) || node;
					back.focus();
				}
			};
			document.addEventListener( 'focusin', guard );
			// The form can be removed without a click (a quick view closing itself): the sheet goes with it.
			var watch = null;
			if ( window.MutationObserver ) {
				watch = new window.MutationObserver( function () {
					if ( ! self.wrap.isConnected ) {
						self.closeSheet( false );
					}
				} );
				watch.observe( document.documentElement, { childList: true, subtree: true } );
			}
			this.sheet = { root: root, node: node, p: p, a: a, guard: guard, watch: watch };
			active = this;
			lockScroll(); // Background does not scroll.
			void node.offsetHeight; // Start the slide-in transition from the closed position.
			node.classList.add( 'is-open' );
		}
		this.sheet.p = p;
		this.sheet.a = a;
		this.drawSheet();
	};

	Tile.prototype.drawSheet = function () {
		var s = this.sheet;
		var p = s.p;
		var a = s.a;
		var picks = this.pieces[ p ];
		var attr = this.attrs[ a ];
		var node = s.node;
		node.textContent = '';

		var head = el( 'div', 'variant-studio-sheet__head' );
		var title = el( 'h3', 'variant-studio-sheet__title', fill( this.text.sheet, attr.label ) );
		title.id = this.id + '-sheet-title';
		if ( this.pieces.length > 1 ) {
			title.appendChild( el( 'small', '', ' #' + ( p + 1 ) ) );
		}
		head.appendChild( title );
		var close = el( 'button', 'variant-studio-sheet__close', '\u2715' );
		close.type = 'button';
		close.setAttribute( 'data-sheet-close', '1' );
		close.setAttribute( 'aria-label', this.text.close );
		head.appendChild( close );
		node.appendChild( head );
		if ( a > 0 ) {
			var back = el( 'button', 'variant-studio-sheet__back' );
			back.type = 'button';
			back.setAttribute( 'data-sheet-back', '1' );
			var arrow = el( 'span', '', '\u2190 ' );
			arrow.setAttribute( 'aria-hidden', 'true' );
			back.appendChild( arrow );
			back.appendChild( document.createTextNode( fill( this.text.back, this.attrs[ a - 1 ].label ) ) );
			node.appendChild( back );
		}

		var images = [];
		var withImages = false;
		for ( var i = 0; i < attr.options.length; i++ ) {
			images.push( this.optionImage( picks, a, attr.options[ i ].value ) );
			withImages = withImages || '' !== images[ i ];
		}
		// Attribute with photos = 3-column grid, without photos = buttons (ADR-022 p. 3).
		var box = el( 'div', withImages ? 'variant-studio-sheet__grid' : 'variant-studio-sheet__buttons' );
		box.setAttribute( 'role', 'group' );
		box.setAttribute( 'aria-labelledby', title.id );
		for ( var o = 0; o < attr.options.length; o++ ) {
			var option = attr.options[ o ];
			var item = el( 'button', 'variant-studio-sheet__option' );
			item.type = 'button';
			item.setAttribute( 'data-value', option.value );
			item.setAttribute( 'aria-pressed', picks[ a ] === option.value ? 'true' : 'false' );
			item.disabled = ! this.available( picks, a, option.value );
			if ( withImages ) {
				if ( images[ o ] ) {
					var img = el( 'img', '' );
					img.setAttribute( 'src', images[ o ] );
					img.setAttribute( 'alt', '' );
					img.setAttribute( 'loading', 'lazy' );
					item.appendChild( img );
				} else {
					item.appendChild( el( 'span', 'variant-studio-sheet__noimg' ) );
				}
			}
			item.appendChild( el( 'span', 'variant-studio-sheet__name', option.name ) );
			box.appendChild( item );
		}
		node.appendChild( box );

		var focus = box.querySelector( '[aria-pressed="true"]:not([disabled])' ) || box.querySelector( 'button:not([disabled])' ) || close;
		focus.focus();
	};

	Tile.prototype.closeSheet = function ( refocus ) {
		var s = this.sheet;
		if ( ! s ) {
			return;
		}
		this.sheet = null;
		if ( active === this ) {
			active = null;
		}
		document.removeEventListener( 'focusin', s.guard );
		if ( s.watch ) {
			s.watch.disconnect();
		}
		if ( s.root.parentNode ) {
			s.root.parentNode.removeChild( s.root );
		}
		unlockScroll();
		if ( refocus ) {
			var field = this.wrap.querySelector( '[data-key="f' + s.p + '-' + s.a + '"]' );
			if ( field && ! field.disabled ) {
				field.focus( { preventScroll: true } );
			}
		}
	};

	Tile.prototype.sheetClick = function ( e ) {
		var t = e.target;
		var item = t.closest( '.variant-studio-sheet__option' );
		if ( item ) {
			if ( item.disabled ) {
				return;
			}
			var p = this.sheet.p;
			var a = this.sheet.a;
			this.pick( p, a, item.getAttribute( 'data-value' ) );
			if ( a + 1 < this.attrs.length ) {
				this.sheet.a = a + 1; // Next attribute right away, with a way back.
				this.drawSheet();
			} else {
				this.closeSheet( true );
			}
		} else if ( t.closest( '[data-sheet-back]' ) && this.sheet.a > 0 ) {
			this.sheet.a--;
			this.drawSheet();
		} else if ( t.closest( '[data-sheet-close]' ) || t.classList.contains( 'variant-studio-sheet-bg' ) ) {
			this.closeSheet( true );
		}
	};

	Tile.prototype.sheetKeys = function ( e ) {
		if ( 'Escape' === e.key ) {
			e.preventDefault();
			this.closeSheet( true );
			return;
		}
		if ( 'Tab' !== e.key ) {
			return;
		}
		// Focus stays inside the dialog.
		var all = this.sheet.node.querySelectorAll( 'button:not([disabled])' );
		if ( ! all.length ) {
			return;
		}
		var first = all[ 0 ];
		var last = all[ all.length - 1 ];
		var at = document.activeElement;
		if ( e.shiftKey && ( at === first || ! this.sheet.node.contains( at ) ) ) {
			e.preventDefault();
			last.focus();
		} else if ( ! e.shiftKey && ( at === last || ! this.sheet.node.contains( at ) ) ) {
			e.preventDefault();
			first.focus();
		}
	};

	// Pieces grouped by variation and values: one item per group (the server merges and validates again).
	Tile.prototype.groups = function () {
		var list = [];
		var index = {};
		var totals = {};
		var over = null;
		for ( var p = 0; p < this.pieces.length; p++ ) {
			var v = this.variation( this.pieces[ p ] );
			if ( ! v ) {
				continue;
			}
			var key = v.id + '\u0000' + this.pieces[ p ].join( '\u0000' );
			if ( undefined === index[ key ] ) {
				index[ key ] = list.length;
				list.push( { id: v.id, qty: 0, values: this.pieces[ p ] } );
			}
			list[ index[ key ] ].qty++;
			totals[ v.id ] = ( totals[ v.id ] || 0 ) + 1;
			if ( totals[ v.id ] > v.max && ! over ) {
				over = v;
			}
		}
		return { list: list, over: over };
	};

	// Removes the list of a previous post (back navigation): the native form must post only its own fields.
	Tile.prototype.clearPost = function () {
		var old = this.form.querySelector( '.variant-studio-tile__post' );
		if ( old ) {
			old.parentNode.removeChild( old );
		}
	};

	// Different variants: posts the native form with the list (no prices; the server validates everything).
	Tile.prototype.post = function () {
		var groups = this.groups();
		if ( this.busy || ! groups.list.length || groups.list.length > MAX_ITEMS || groups.over ) {
			return;
		}
		var form = this.form;
		this.clearPost();
		var box = document.createElement( 'div' );
		box.className = 'variant-studio-tile__post';
		box.hidden = true;
		var put = function ( name, value ) {
			var input = document.createElement( 'input' );
			input.type = 'hidden';
			input.name = name;
			input.value = String( value );
			box.appendChild( input );
		};
		// One JSON field (max_input_vars cannot cut it); the server validates everything again.
		var items = [];
		for ( var g = 0; g < groups.list.length; g++ ) {
			var attrs = {};
			for ( var a = 0; a < this.attrs.length; a++ ) {
				attrs[ this.attrs[ a ].name ] = String( groups.list[ g ].values[ a ] );
			}
			items.push( { id: String( groups.list[ g ].id ), qty: String( groups.list[ g ].qty ), attrs: attrs } );
		}
		put( 'variant_studio_count', groups.list.length );
		put( 'variant_studio_op', token() );
		put( 'variant_studio_items', JSON.stringify( items ) );
		form.insertBefore( box, form.firstChild );
		this.busy = true;
		this.error = '';
		this.render();
		// submit() skips submit handlers (AJAX add to cart of themes), so the server handler gets the whole list.
		HTMLFormElement.prototype.submit.call( form );
	};

	// 06E session 2: the native WooCommerce form adds one variant with the quantity (server validation by WooCommerce).
	Tile.prototype.submit = function () {
		var st = this.state();
		if ( st.complete && ! st.same ) {
			this.post();
			return;
		}
		var chosen = st.complete && st.same ? this.byId( st.ids[ 0 ] ) : null;
		if ( ! chosen || this.busy || this.pieces.length > chosen.max ) {
			return;
		}
		this.clearPost();
		var self = this;
		var form = this.form;
		var qty = form.querySelector( 'input[name="quantity"]' );
		var button = form.querySelector( '.single_add_to_cart_button' );
		if ( ! button ) {
			return;
		}
		var count = this.pieces.length;
		this.busy = true;
		this.error = '';
		this.sync( this.pieces[ 0 ] ); // The native selects may still show another piece (e.g. after a removal).
		this.render();
		var tries = 0;
		( function go() {
			var id = form.querySelector( 'input[name="variation_id"]' );
			if ( id && String( chosen.id ) === id.value && ! button.classList.contains( 'disabled' ) ) {
				// Check against the native quantity input as WooCommerce set it for this variation.
				var max = qty ? parseFloat( qty.getAttribute( 'max' ) ) : 1;
				var min = qty ? parseFloat( qty.getAttribute( 'min' ) ) : 1;
				var few = min > 0 && count < min; // E.g. a minimum quantity set by another plugin.
				if ( few || ( ! qty && count > 1 ) || ( max > 0 && count > max ) ) {
					self.busy = false;
					self.error = few ? atLeast( min ) : limit( max > 0 ? max : 1 );
					self.render();
					return;
				}
				if ( qty ) {
					qty.value = String( count );
					// A rule set on the native field by a script (e.g. a step): say so instead of a silent refusal.
					if ( qty.validity && ! qty.validity.valid ) {
						self.busy = false;
						self.error = self.text.error;
						self.render();
						return;
					}
				}
				// Tells the server to check stock reserved by other orders for these pieces too.
				self.clearPost();
				var mark = document.createElement( 'input' );
				mark.type = 'hidden';
				mark.name = 'variant_studio_single';
				mark.value = '1';
				mark.className = 'variant-studio-tile__post';
				form.appendChild( mark );
				button.click();
				window.setTimeout( function () {
					self.busy = false;
					self.render();
				}, 3000 );
				return;
			}
			if ( ++tries > 50 ) {
				self.busy = false; // WooCommerce did not confirm the variation: nothing is sent.
				self.error = self.text.error;
				self.render();
				return;
			}
			window.setTimeout( go, 100 );
		} )();
	};

	Tile.prototype.keys = function ( e ) {
		var item = e.target.closest( '.variant-studio-tile__option' );
		if ( 'Escape' === e.key && this.open ) {
			e.preventDefault();
			this.close( true );
			return;
		}
		if ( ! item ) {
			return;
		}
		if ( 'Enter' === e.key || ' ' === e.key ) {
			e.preventDefault();
			this.choose( item );
			return;
		}
		if ( 'ArrowDown' === e.key || 'ArrowUp' === e.key || 'Home' === e.key || 'End' === e.key ) {
			e.preventDefault();
			var all = Array.prototype.slice.call( item.parentNode.querySelectorAll( '[role="option"]:not([aria-disabled])' ) );
			var at = all.indexOf( item );
			var to = 'Home' === e.key ? 0 : 'End' === e.key ? all.length - 1 : at + ( 'ArrowDown' === e.key ? 1 : -1 );
			if ( all[ to ] ) {
				all[ to ].focus();
			}
		} else if ( 'Tab' === e.key ) {
			e.preventDefault(); // The list is rebuilt on close: keep focus on its field instead of losing it.
			this.close( true );
		}
	};

	// Values preselected in the native selects (product default attributes) become the first piece.
	Tile.prototype.defaults = function () {
		var picks = this.pieces[ 0 ];
		for ( var a = 0; a < this.attrs.length; a++ ) {
			var select = this.form.querySelector( 'select[name="' + this.attrs[ a ].name.replace( /["\\]/g, '\\$&' ) + '"]' );
			var value = select ? select.value : '';
			if ( ! value || ! this.available( picks, a, value ) ) {
				break;
			}
			picks[ a ] = value;
		}
	};

	Tile.prototype.start = function () {
		var self = this;
		this.defaults();
		this.form.classList.add( 'variant-studio-tile-active' );
		this.wrap.hidden = false;
		this.clearPost();

		this.wrap.addEventListener( 'click', function ( e ) {
			var t = e.target;
			self.clicked = e; // The rows are rebuilt below, so the document handler cannot rely on e.target.
			if ( self.busy ) {
				return; // No edits while the native form is sending.
			}
			var item = t.closest( '.variant-studio-tile__option' );
			var field = t.closest( '.variant-studio-tile__field' );
			var rm = t.closest( '[data-remove]' );
			if ( item ) {
				self.choose( item );
			} else if ( field && ! field.disabled && isPhone() ) {
				if ( self.open ) {
					self.open = null; // A list left open before a resize.
					self.render();
				}
				var piece = parseInt( field.getAttribute( 'data-piece' ), 10 );
				var at = parseInt( field.getAttribute( 'data-attr' ), 10 );
				var missing = self.pieces[ piece ].indexOf( null );
				self.openSheet( piece, missing >= 0 && missing < at ? missing : at );
			} else if ( field && ! field.disabled ) {
				self.toggle( parseInt( field.getAttribute( 'data-piece' ), 10 ), parseInt( field.getAttribute( 'data-attr' ), 10 ) );
			} else if ( rm ) {
				self.remove( parseInt( rm.getAttribute( 'data-remove' ), 10 ) );
			} else if ( t.closest( '.variant-studio-tile__more' ) ) {
				self.add( true );
			} else if ( t.closest( '.variant-studio-tile__plus' ) ) {
				self.add( false );
			} else if ( t.closest( '.variant-studio-tile__minus' ) ) {
				self.remove( self.pieces.length - 1 );
			} else if ( t.closest( '.variant-studio-tile__cta' ) ) {
				self.submit();
			}
		} );
		this.wrap.addEventListener( 'keydown', function ( e ) {
			self.keys( e );
		} );
		this.render();
	};

	// Page events of one tile. Registered once for all tiles below, so a removed form leaves no listener behind.
	Tile.prototype.outside = function ( e ) {
		// Outside this tile (also a field of another tile) or inside it but not on a field.
		if ( this.open && ( e !== this.clicked || ! e.target.closest( '.variant-studio-tile__field-box' ) ) ) {
			this.close( false );
		}
	};

	// Back from the cart page (bfcache): the page is live again, the button too.
	Tile.prototype.restored = function ( e ) {
		if ( e.persisted && this.busy ) {
			this.busy = false;
			this.clearPost();
			this.render();
		}
	};

	// Rotation or resize across the phone breakpoint: close the UI of the other mode.
	Tile.prototype.swap = function () {
		if ( isPhone() ) {
			this.close( false );
		} else {
			this.closeSheet( true );
		}
		this.render(); // aria-haspopup follows the mode.
	};

	// Calls a method on every tile that is on the page now.
	function each( method, e ) {
		var wraps = document.querySelectorAll( '[data-variant-studio-ready]' );
		for ( var i = 0; i < wraps.length; i++ ) {
			if ( wraps[ i ].variantStudioTile ) {
				wraps[ i ].variantStudioTile[ method ]( e );
			}
		}
	}

	document.addEventListener( 'click', function ( e ) {
		each( 'outside', e );
	} );
	window.addEventListener( 'pageshow', function ( e ) {
		each( 'restored', e );
	} );
	if ( phone ) {
		var changed = function () {
			each( 'swap' );
		};
		if ( phone.addEventListener ) {
			phone.addEventListener( 'change', changed );
		} else if ( phone.addListener ) {
			phone.addListener( changed );
		}
	}

	function init( root ) {
		var wraps = ( root || document ).querySelectorAll( '[data-variant-studio-tile]' );
		for ( var i = 0; i < wraps.length; i++ ) {
			if ( wraps[ i ].getAttribute( 'data-variant-studio-ready' ) ) {
				continue;
			}
			wraps[ i ].setAttribute( 'data-variant-studio-ready', '1' );
			try {
				var tile = new Tile( wraps[ i ] );
				if ( tile.form && tile.attrs.length && tile.vars.length ) {
					tile.start();
					wraps[ i ].variantStudioTile = tile;
				}
			} catch ( err ) {
				wraps[ i ].hidden = true; // Broken data: the native form stays usable.
				var form = wraps[ i ].closest( 'form' );
				if ( form ) {
					form.classList.remove( 'variant-studio-tile-active' );
				}
			}
		}
	}

	$( function () {
		init( document );
	} );
	// Quick views and other dynamic product forms.
	$( document.body ).on( 'wc_variation_form', function ( e ) {
		init( e.target && e.target.parentNode ? e.target.parentNode : document );
	} );
} )( window.jQuery );
