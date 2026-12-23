<?php
/**
 * Human readable validation messages.
 *
 * @package VariantStudio
 */

namespace MakeOnce\VariantStudio\Admin;

use MakeOnce\VariantStudio\Config\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Turns Schema error codes into translated plain-text messages (escape on output).
 */
final class Messages {

	/**
	 * Message for one error.
	 *
	 * @param array{code: string, field: string} $error Error entry.
	 * @return string
	 */
	public static function for_error( array $error ): string {
		switch ( $error['code'] ) {
			case 'too_long':
				/* translators: %d: maximum number of characters. */
				$text = sprintf( __( 'Label is longer than %d characters.', 'makeonce-variation-tiles' ), Schema::MAX_LABEL_LENGTH );
				break;
			case 'invalid_color':
				$text = __( 'Color must be a hex value such as #1a2b3c.', 'makeonce-variation-tiles' );
				break;
			case 'invalid_image':
				$text = __( 'Image must be the ID of an image in the media library.', 'makeonce-variation-tiles' );
				break;
			case 'invalid_type':
				$text = __( 'Unknown swatch type.', 'makeonce-variation-tiles' );
				break;
			case 'invalid_choice':
				$text = __( 'Invalid option.', 'makeonce-variation-tiles' );
				break;
			case 'form_truncated':
				$text = __( 'The form was cut off by the server limit (max_input_vars). Variation Tiles settings were not saved and the previous configuration is kept. Other product fields may have been cut off too. Ask your host to raise max_input_vars.', 'makeonce-variation-tiles' );
				break;
			case 'too_many':
				$text = __( 'Too many entries.', 'makeonce-variation-tiles' );
				break;
			default:
				$text = __( 'Invalid data.', 'makeonce-variation-tiles' );
		}
		if ( '' === $error['field'] ) {
			return $text;
		}
		/* translators: 1: field path, 2: error message. */
		return sprintf( __( '%1$s: %2$s', 'makeonce-variation-tiles' ), $error['field'], $text );
	}
}
