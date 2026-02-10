<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores outline and draft fingerprints for similarity checks.
 * Only compares with existing posts (wp_post_id in wp_posts). Cleans orphans on read.
 */
final class SimilarityStore {

	const OPTION_OUTLINE_HISTORY = 'pg_outline_simhash_history';
	const MAX_OUTLINE_HISTORY    = 50;

	/**
	 * Append outline fingerprint to history (call after successful outline generation).
	 *
	 * @param string $outline_simhash_dec Simhash in decimal (string).
	 * @param int    $run_id
	 * @param int    $wp_post_id 0 until post is created.
	 */
	public static function record_outline( $outline_simhash_dec, $run_id, $wp_post_id = 0 ) {
		$history = get_option( self::OPTION_OUTLINE_HISTORY, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = [
			'simhash'    => $outline_simhash_dec,
			'run_id'     => (int) $run_id,
			'wp_post_id' => (int) $wp_post_id,
			'created_at' => current_time( 'mysql' ),
		];
		$history = array_slice( $history, -self::MAX_OUTLINE_HISTORY );
		update_option( self::OPTION_OUTLINE_HISTORY, $history );
	}

	/**
	 * Get recent outline fingerprints for similarity check. Only returns entries for existing posts
	 * (or run_id-only entries before post creation). Removes orphans (deleted posts).
	 *
	 * @param int $limit
	 * @return array<array{simhash: string, run_id: int, wp_post_id: int}>
	 */
	public static function get_recent_outline_fingerprints( $limit = 30 ) {
		global $wpdb;
		$history = get_option( self::OPTION_OUTLINE_HISTORY, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history = array_slice( array_reverse( $history ), 0, $limit * 2 );
		$valid = [];
		$posts_table = $wpdb->posts;
		foreach ( $history as $entry ) {
			$post_id = (int) ( $entry['wp_post_id'] ?? 0 );
			if ( $post_id === 0 ) {
				$valid[] = $entry;
				continue;
			}
			$exists = $wpdb->get_var( $wpdb->prepare(
				"SELECT ID FROM $posts_table WHERE ID = %d AND post_status IN ('publish','draft') LIMIT 1",
				$post_id
			) );
			if ( $exists ) {
				$valid[] = $entry;
			}
		}
		return array_slice( $valid, 0, $limit );
	}

	/**
	 * Check if outline (simhash decimal) is too similar to recent outlines.
	 *
	 * @param string $outline_simhash_dec
	 * @param int    $threshold Hamming distance threshold (<= means too similar).
	 * @return array{too_similar: bool, min_dist: int, closest_run_id: int|null}
	 */
	public static function is_outline_too_similar( $outline_simhash_dec, $threshold = 10 ) {
		$recent = self::get_recent_outline_fingerprints( (int) Settings::get( 'pg_outline_history_size', 50 ) );
		$bits = \PG\PostsGenerator\Queue\Uniqueness::decimal_to_bits( $outline_simhash_dec );
		$min_dist = 64;
		$closest_run_id = null;
		foreach ( $recent as $entry ) {
			$other = $entry['simhash'] ?? '';
			if ( $other === '' ) {
				continue;
			}
			$other_bits = \PG\PostsGenerator\Queue\Uniqueness::decimal_to_bits( $other );
			$dist = \PG\PostsGenerator\Queue\Uniqueness::hamming_distance( $bits, $other_bits );
			if ( $dist < $min_dist ) {
				$min_dist = $dist;
				$closest_run_id = isset( $entry['run_id'] ) ? (int) $entry['run_id'] : null;
			}
		}
		return [
			'too_similar'     => $min_dist <= $threshold,
			'min_dist'       => $min_dist,
			'closest_run_id' => $closest_run_id,
		];
	}

	/**
	 * When a post is created for a run, set wp_post_id on the outline record so we only compare with existing posts.
	 *
	 * @param int $run_id
	 * @param int $wp_post_id
	 */
	public static function set_post_id_for_run( $run_id, $wp_post_id ) {
		$history = get_option( self::OPTION_OUTLINE_HISTORY, [] );
		if ( ! is_array( $history ) ) {
			return;
		}
		$run_id = (int) $run_id;
		$wp_post_id = (int) $wp_post_id;
		foreach ( array_reverse( $history ) as $i => $entry ) {
			if ( (int) ( $entry['run_id'] ?? 0 ) === $run_id && (int) ( $entry['wp_post_id'] ?? 0 ) === 0 ) {
				$history[ count( $history ) - 1 - $i ]['wp_post_id'] = $wp_post_id;
				update_option( self::OPTION_OUTLINE_HISTORY, $history );
				return;
			}
		}
	}

	/**
	 * Clear outline history (on reset similarity).
	 */
	public static function reset_outline_history() {
		update_option( self::OPTION_OUTLINE_HISTORY, [] );
	}
}
