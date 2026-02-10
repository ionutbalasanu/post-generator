<?php
namespace PG\PostsGenerator\Signals;

use PG\PostsGenerator\Settings;
use PG\PostsGenerator\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deterministic topic picker: selects best candidate from pool (score, used_at, similarity filter).
 */
final class TopicPicker {

	/**
	 * Default days after which a used topic can be reused (0 = never reuse).
	 *
	 * @var int
	 */
	const DEFAULT_REUSE_AFTER_DAYS = 0;

	/**
	 * Default Jaccard similarity threshold above which a candidate is considered too similar to a recent title.
	 *
	 * @var float
	 */
	const DEFAULT_TITLE_SIMILARITY_THRESHOLD = 0.65;

	/**
	 * Pick the best candidate. Excludes too-similar to recently used titles.
	 *
	 * @return array|null Candidate row (id, title, hook, primary_keyword, ...) or null if none.
	 */
	public static function pick() {
		$reuse_days = (int) Settings::get( 'pg_topic_reuse_after_days', self::DEFAULT_REUSE_AFTER_DAYS );
		$threshold = (float) Settings::get( 'pg_topic_title_similarity_threshold', self::DEFAULT_TITLE_SIMILARITY_THRESHOLD );
		$candidates = TopicsRepository::get_pickable_candidates( $reuse_days, 50 );
		if ( empty( $candidates ) ) {
			Logger::log( 0, 'topic_picker', 'No pickable candidates in pool', 'info' );
			return null;
		}
		$recent = TopicsRepository::get_recent_used_titles( 50 );
		$recent_titles = array_filter( array_column( $recent, 'title' ) );

		foreach ( $candidates as $c ) {
			$title = isset( $c['title'] ) ? trim( (string) $c['title'] ) : '';
			if ( $title === '' ) {
				continue;
			}
			$too_similar = false;
			foreach ( $recent_titles as $other ) {
				if ( self::trigram_jaccard( $title, $other ) >= $threshold ) {
					$too_similar = true;
					break;
				}
			}
			if ( ! $too_similar ) {
				return $c;
			}
		}
		Logger::log( 0, 'topic_picker', 'All candidates too similar to recent; returning first by score', 'info' );
		return $candidates[0];
	}

	/**
	 * Normalized trigram Jaccard similarity between two strings (0..1).
	 *
	 * @param string $a
	 * @param string $b
	 * @return float
	 */
	public static function trigram_jaccard( $a, $b ) {
		$ta = self::trigrams( $a );
		$tb = self::trigrams( $b );
		if ( empty( $ta ) || empty( $tb ) ) {
			return 0.0;
		}
		$inter = count( array_intersect_key( array_flip( $ta ), array_flip( $tb ) ) );
		$union = count( array_unique( array_merge( $ta, $tb ) ) );
		return $union > 0 ? (float) $inter / (float) $union : 0.0;
	}

	private static function trigrams( $s ) {
		$s = preg_replace( '/\s+/', ' ', trim( (string) $s ) );
		$s = mb_strtolower( $s );
		if ( function_exists( 'remove_accents' ) ) {
			$s = remove_accents( $s );
		}
		$s = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $s );
		$s = trim( preg_replace( '/\s+/', ' ', $s ) );
		$len = mb_strlen( $s );
		$out = [];
		for ( $i = 0; $i <= $len - 3; $i++ ) {
			$out[] = mb_substr( $s, $i, 3 );
		}
		return array_values( array_unique( $out ) );
	}
}
