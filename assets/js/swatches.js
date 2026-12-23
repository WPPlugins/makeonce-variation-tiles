/**
 * Variation Tiles – swatches controller.
 *
 * One controller per variations form instance. The native select stays the source of truth:
 * a swatch click sets the select value and triggers "change", WooCommerce does the rest
 * (matching, availability, price, image, reset). The controller only mirrors the select state.
 *
 * Event: "variant-studio:selection-changed" (CustomEvent, bubbles) on the form,
 * detail: { attribute: select name, value: selected value or "" }.
 */
( function ( $ ) {
	'use strict';

	if ( ! $ ) {
		return;
	}

	function findSelect( form, name ) {
		var selects = form.querySelectorAll( 'select' );
		for ( var i = 0; i < selects.length; i++ ) {
			if ( selects[ i ].name === name ) {
				return selects[ i ];
			}
		}
		return null;
	}

	function findOption( select, value ) {
		for ( var i = 0; i < select.options.length; i++ ) {
			if ( select.options[ i ].value === value ) {
				return select.options[ i ];
			}
		}
		return null;
	}

	function coversSelect( container, select ) {
		var values = {};
		var buttons = container.querySelectorAll( '.variant-studio-swatch' );
		for ( var i = 0; i < buttons.length; i++ ) {
			values[ 'v' + buttons[ i ].getAttribute( 'data-value' ) ] = true;
		}
		for ( var j = 0; j < select.options.length; j++ ) {
			var value = select.options[ j ].value;
			if ( value !== '' && ! values[ 'v' + value ] ) {
				return false;
			}
		}
		return true;
	}

	function Controller( form ) {
		this.form = form;
		this.groups = [];

		var containers = form.querySelectorAll( '.variant-studio-swatches[data-variant-studio-select]' );
		for ( var i = 0; i < containers.length; i++ ) {
			var select = findSelect( form, containers[ i ].getAttribute( 'data-variant-studio-select' ) );
			if ( ! select || ! coversSelect( containers[ i ], select ) ) {
				// Leave the native select in charge when some of its options have no swatch.
				continue;
			}
			this.groups.push( { container: containers[ i ], select: select } );
			select.classList.add( 'variant-studio-select-hidden' );
			select.setAttribute( 'aria-hidden', 'true' );
			select.tabIndex = -1;
			containers[ i ].hidden = false;
		}
		if ( ! this.groups.length ) {
			return;
		}

		var self = this;
		form.addEventListener( 'click', function ( event ) {
			self.onClick( event );
		} );
		$( form ).on(
			'woocommerce_update_variation_values.variantStudio reset_data.variantStudio found_variation.variantStudio',
			function () {
				self.sync();
			}
		);
		// WooCommerce moves focus to the first (now hidden) select after reset: move it to the first usable swatch.
		$( form ).on( 'reset_focus.variantStudio', function () {
			self.focusFirst();
		} );
		$( form ).on( 'change.variantStudio', 'select', function () {
			self.onSelectChange( this );
		} );
		this.sync();
	}

	Controller.prototype.onClick = function ( event ) {
		var button = event.target && event.target.closest ? event.target.closest( '.variant-studio-swatch' ) : null;
		if ( ! button || ! this.form.contains( button ) ) {
			return;
		}
		event.preventDefault();
		if ( button.getAttribute( 'aria-disabled' ) === 'true' ) {
			return;
		}
		var group = this.groupOf( button );
		if ( ! group || group.select.disabled ) {
			return;
		}
		var value = button.getAttribute( 'data-value' );
		// Click on the selected swatch clears the choice (same as "Choose an option").
		var next = group.select.value === value ? '' : value;
		if ( next !== '' && ! findOption( group.select, next ) ) {
			return;
		}
		$( group.select ).val( next ).trigger( 'change' );
	};

	Controller.prototype.onSelectChange = function ( select ) {
		for ( var i = 0; i < this.groups.length; i++ ) {
			if ( this.groups[ i ].select === select ) {
				this.sync();
				this.form.dispatchEvent(
					new CustomEvent( 'variant-studio:selection-changed', {
						bubbles: true,
						detail: { attribute: select.name, value: select.value },
					} )
				);
				return;
			}
		}
	};

	Controller.prototype.groupOf = function ( button ) {
		for ( var i = 0; i < this.groups.length; i++ ) {
			if ( this.groups[ i ].container.contains( button ) ) {
				return this.groups[ i ];
			}
		}
		return null;
	};

	Controller.prototype.focusFirst = function () {
		var buttons = this.groups[ 0 ].container.querySelectorAll( '.variant-studio-swatch' );
		for ( var i = 0; i < buttons.length; i++ ) {
			if ( buttons[ i ].getAttribute( 'aria-disabled' ) !== 'true' ) {
				buttons[ i ].focus();
				return;
			}
		}
	};

	// Mirrors WooCommerce: a missing option = impossible combination, a disabled option = not purchasable.
	Controller.prototype.sync = function () {
		for ( var i = 0; i < this.groups.length; i++ ) {
			var group = this.groups[ i ];
			var buttons = group.container.querySelectorAll( '.variant-studio-swatch' );
			for ( var j = 0; j < buttons.length; j++ ) {
				var value = buttons[ j ].getAttribute( 'data-value' );
				var option = findOption( group.select, value );
				var available = !! option && ! option.disabled && ! group.select.disabled;
				var selected = value !== '' && group.select.value === value;
				buttons[ j ].setAttribute( 'aria-pressed', selected ? 'true' : 'false' );
				buttons[ j ].setAttribute( 'aria-disabled', available ? 'false' : 'true' );
				buttons[ j ].classList.toggle( 'is-selected', selected );
				buttons[ j ].classList.toggle( 'is-unavailable', ! available );
			}
		}
	};

	function init( form ) {
		if ( ! form || form.getAttribute( 'data-variant-studio-ready' ) ) {
			return;
		}
		form.setAttribute( 'data-variant-studio-ready', '1' );
		new Controller( form ); // eslint-disable-line no-new
	}

	// WooCommerce fires "wc_variation_form" on every form it initializes (also quick views and shortcodes).
	$( document ).on( 'wc_variation_form', '.variations_form', function () {
		init( this );
	} );
	$( function () {
		var forms = document.querySelectorAll( '.variations_form' );
		for ( var i = 0; i < forms.length; i++ ) {
			init( forms[ i ] );
		}
	} );
} )( window.jQuery );
