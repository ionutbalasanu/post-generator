<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sanitize generated HTML before save: remove leading colons that LLMs sometimes output
 * at the start of content or paragraphs. Unicode-safe.
 */
final class ContentSanitizer {

	/**
	 * Remove colon/punctuation prefix at start of content; ensure first character is letter/number.
	 * Also clean first <p> and early newlines. Safe for UTF-8.
	 *
	 * @param string $html Raw HTML from LLM or pipeline.
	 * @return string Sanitized HTML.
	 */
	public static function sanitize( $html ) {
		if ( ! is_string( $html ) || $html === '' ) {
			return $html;
		}
		// Ensure we work in UTF-8 for mb_* and /u regex.
		$enc = mb_detect_encoding( $html, [ 'UTF-8', 'ISO-8859-1', 'Windows-1252' ], true );
		if ( $enc && $enc !== 'UTF-8' ) {
			$html = mb_convert_encoding( $html, 'UTF-8', $enc );
		}

		// 1) Trim leading whitespace
		$html = preg_replace( '/^\s+/u', '', $html );

		// 2) Strip leading punctuation (":", "-", "—", "–", etc.) until first letter or digit
		$html = self::strip_leading_punctuation_until_alnum( $html );

		// 3) If still starts with ":" after trim, remove it
		$html = preg_replace( '/^\s*:\s*/u', '', $html );
		$html = self::strip_leading_punctuation_until_alnum( $html );

		// 4) First paragraph: <p> or <p ...> followed by optional whitespace and colon/punctuation
		$html = preg_replace( '/<p(\s[^>]*)?>\s*[:\-\x{2013}\x{2014}\s]+/u', '<p$1>', $html );

		// 5) After newline (early in content): \n then optional spaces, colon, spaces
		$head = mb_substr( $html, 0, 2048 );
		$tail = mb_substr( $html, 2048 );
		$head = preg_replace( '/\R\s*[:\-\x{2013}\x{2014}\s]+/u', "\n", $head );
		$html = $head . $tail;

		return $html;
	}

	/**
	 * Strip leading punctuation and whitespace until first alphanumeric or "<" (tag).
	 *
	 * @param string $html UTF-8 string.
	 * @return string
	 */
	private static function strip_leading_punctuation_until_alnum( $html ) {
		$len = mb_strlen( $html, 'UTF-8' );
		$i = 0;
		while ( $i < $len ) {
			$ch = mb_substr( $html, $i, 1, 'UTF-8' );
			if ( $ch === '<' || preg_match( '/[\p{L}\p{N}]/u', $ch ) ) {
				break;
			}
			$i++;
		}
		if ( $i > 0 ) {
			$html = mb_substr( $html, $i, null, 'UTF-8' );
		}
		return $html;
	}

	/**
	 * Language polish: uppercase first visible sentence, fix common typos, normalize spaces.
	 * Run after sanitize() and before publishing. Conservative: start-of-content + small curated map.
	 *
	 * @param string $content HTML content (UTF-8).
	 * @return string Polished content.
	 */
	public static function polish( $content ) {
		if ( ! is_string( $content ) || $content === '' ) {
			return $content;
		}
		$enc = mb_detect_encoding( $content, [ 'UTF-8', 'ISO-8859-1', 'Windows-1252' ], true );
		if ( $enc && $enc !== 'UTF-8' ) {
			$content = mb_convert_encoding( $content, 'UTF-8', $enc );
		}

		// 1) Strip leading whitespace/newlines
		$content = preg_replace( '/^\s+/u', '', $content );

		// 2) First character of content: if lowercase letter (Romanian a-z, ă, â, î, ș, ț), uppercase it
		$first = mb_substr( $content, 0, 1 );
		if ( $first !== '' && self::is_lowercase_ro( $first ) ) {
			$content = mb_strtoupper( $first, 'UTF-8' ) . mb_substr( $content, 1 );
		}

		// 3) First character inside first <p>: uppercase if lowercase
		$content = preg_replace_callback( '/<p(\s[^>]*)?>\s*([a-zăâîșț])/u', function ( $m ) {
			return '<p' . $m[1] . '>' . mb_strtoupper( $m[2], 'UTF-8' );
		}, $content, 1 );

		// 4) Common fixes map (safe, minimal) — apply to full content
		$fixes = [
			'\bFelii\b'  => 'Împarte',
			'\bFelie\b'  => 'Împarte',
			'  +'        => ' ',
		];
		foreach ( $fixes as $pattern => $replacement ) {
			$content = preg_replace( '/' . $pattern . '/u', $replacement, $content );
		}

		return $content;
	}

	/**
	 * Whether the character is a lowercase letter (Romanian alphabet).
	 *
	 * @param string $char Single character.
	 * @return bool
	 */
	private static function is_lowercase_ro( $char ) {
		if ( mb_strlen( $char ) === 0 ) {
			return false;
		}
		$lower = 'a-zăâîșț';
		return (bool) preg_match( '/^[' . $lower . ']$/u', $char );
	}
}
