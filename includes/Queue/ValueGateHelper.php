<?php
/**
 * Value-gate helpers (deterministic MICRO: count). Public for unit testing.
 *
 * @package PG\PostsGenerator
 */

namespace PG\PostsGenerator\Queue;

defined( 'ABSPATH' ) || exit;

class ValueGateHelper {

	/**
	 * Count occurrences of the exact marker "MICRO:" in text (deterministic gate).
	 *
	 * @param string $plain Plain or HTML text.
	 * @return int Number of "MICRO:" occurrences.
	 */
	public static function count_micro_marker( $plain ) {
		$plain = is_string( $plain ) ? $plain : '';
		$plain = strip_tags( $plain );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return substr_count( $plain, 'MICRO:' );
	}
}
