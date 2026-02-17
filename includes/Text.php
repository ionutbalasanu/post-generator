<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Text {

	/**
	 * Normalize text to valid UTF-8 and collapse noisy whitespace.
	 *
	 * @param mixed $value
	 * @param bool  $decode_entities Decode HTML entities before returning.
	 * @return string
	 */
	public static function normalize_utf8( $value, $decode_entities = true ) {
		$text = is_string( $value ) ? $value : '';
		$text = wp_check_invalid_utf8( $text, true );
		if ( $decode_entities ) {
			// Repair malformed numeric entities like "&537;" then decode.
			$text = preg_replace( '/&(\d{2,5});/u', '&#$1;', $text );
			$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$converted = @mb_convert_encoding( $text, 'UTF-8', 'UTF-8' );
			if ( is_string( $converted ) ) {
				$text = $converted;
			}
		}
		if ( function_exists( 'normalizer_normalize' ) ) {
			$normalized = @normalizer_normalize( $text, \Normalizer::FORM_C );
			if ( is_string( $normalized ) ) {
				$text = $normalized;
			}
		}
		$text = preg_replace( '/[ \t]+/u', ' ', $text );
		$text = preg_replace( '/\R{3,}/u', "\n\n", $text );
		return trim( (string) $text );
	}

	/**
	 * Detect replacement chars that usually indicate broken encoding.
	 *
	 * @param mixed $value
	 * @return bool
	 */
	public static function has_replacement_char( $value ) {
		if ( ! is_string( $value ) || $value === '' ) {
			return false;
		}
		return strpos( $value, "\xEF\xBF\xBD" ) !== false;
	}
}
