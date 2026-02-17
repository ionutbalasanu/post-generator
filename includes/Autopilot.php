<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autopilot: refresh candidate topics from RSS trends and Analytics top posts.
 * Inserts/updates pg_topics via TopicBank::upsert_candidate with kind (seo|social), source, scoring.
 */
final class Autopilot {

	const LOCK_KEY = 'pg_autopilot_lock';
	const LOCK_TTL = 600; // 10 min

	/**
	 * Refresh candidates from RSS + Analytics, score and upsert into pg_topics.
	 */
	public static function refresh() {
		if ( ! (bool) Settings::get( 'autopilot_enabled', true ) ) {
			Logger::log( 0, 'autopilot', 'refresh skipped: autopilot_enabled=false', 'info' );
			return;
		}
		if ( get_transient( self::LOCK_KEY ) ) {
			Logger::log( 0, 'autopilot', 'refresh skipped: lock held', 'info' );
			return;
		}
		set_transient( self::LOCK_KEY, 1, self::LOCK_TTL );

		$inserted = 0;
		$updated = 0;
		$skipped = 0;
		$candidates = [];

		try {
			// (1) Trends RSS
			$urls = Settings::get( 'autopilot_trends_rss_urls', [] );
			if ( is_string( $urls ) ) {
				$urls = array_filter( array_map( 'trim', explode( "\n", $urls ) ) );
			}
			$ttl_hours = max( 1, (int) Settings::get( 'autopilot_social_ttl_hours', 72 ) );
			$expires_at = gmdate( 'Y-m-d H:i:s', time() + $ttl_hours * HOUR_IN_SECONDS );

			foreach ( (array) $urls as $feed_url ) {
				if ( empty( $feed_url ) ) {
					continue;
				}
				$response = HttpHelper::get( $feed_url, [ 'timeout' => 15 ], [] );
				if ( is_wp_error( $response ) ) {
					Logger::log( 0, 'autopilot', 'RSS fetch error url=' . $feed_url . ' ' . $response->get_error_message(), 'warning' );
					continue;
				}
				$code = wp_remote_retrieve_response_code( $response );
				$body = wp_remote_retrieve_body( $response );
				if ( $code !== 200 || $body === '' ) {
					Logger::log( 0, 'autopilot', 'RSS bad response url=' . $feed_url . ' code=' . $code, 'warning' );
					continue;
				}
				$xml = @simplexml_load_string( $body );
				if ( $xml === false || ! isset( $xml->channel->item ) ) {
					Logger::log( 0, 'autopilot', 'RSS parse failed url=' . $feed_url, 'warning' );
					continue;
				}
				$items = $xml->channel->item;
				foreach ( $items as $item ) {
					$title = trim( (string) ( $item->title ?? '' ) );
					if ( $title === '' || mb_strlen( $title ) < 5 ) {
						$skipped++;
						continue;
					}
					$pubDate = isset( $item->pubDate ) ? strtotime( (string) $item->pubDate ) : time();
					$freshness_ts = $pubDate;
					$demand = 0.5 + ( 0.5 * min( 1, ( time() - $pubDate ) / ( 7 * DAY_IN_SECONDS ) ) );
					$meta = [
						'demand'       => round( $demand, 3 ),
						'freshness_ts' => $freshness_ts,
						'raw'          => [
							'title'   => $title,
							'pubDate' => isset( $item->pubDate ) ? (string) $item->pubDate : null,
							'feedUrl' => $feed_url,
						],
					];
					$score = self::score_candidate( [ 'demand' => $demand, 'performance' => 0, 'freshness' => 1 - min( 1, ( time() - $pubDate ) / ( 30 * DAY_IN_SECONDS ) ) ] );
					$res = TopicBank::upsert_candidate( [
						'seed'       => $title,
						'category'   => '',
						'kind'       => 'social',
						'source'     => 'trends_rss',
						'expires_at' => $expires_at,
						'meta'       => $meta,
						'score'      => $score,
					] );
					if ( (int) ( $res['id'] ?? 0 ) > 0 ) {
						if ( ! empty( $res['created'] ) ) {
							$inserted++;
						} else {
							$updated++;
						}
						$candidates[] = [ 'id' => $res['id'], 'seed' => $title, 'score' => $score, 'kind' => 'social' ];
					} else {
						$skipped++;
					}
				}
			}

			// (2) Analytics "what's read"
			$top_posts = Analytics::get_top_posts( 30, 20 );
			$categories = \PG\PostsGenerator\TopicBank::get_available_category_slugs();
			foreach ( $top_posts as $row ) {
				$wp_post_id = (int) ( $row['wp_post_id'] ?? 0 );
				$pageviews = (int) ( $row['pageviews'] ?? 0 );
				if ( $wp_post_id < 1 || $pageviews < 1 ) {
					continue;
				}
				$post = get_post( $wp_post_id );
				if ( ! $post || $post->post_type !== 'post' ) {
					continue;
				}
				$title = trim( (string) $post->post_title );
				if ( $title === '' ) {
					continue;
				}
				$terms = wp_get_post_terms( $wp_post_id, 'category', [ 'fields' => 'slugs' ] );
				$category = ( is_array( $terms ) && ! empty( $terms[0] ) ) ? sanitize_title( (string) $terms[0] ) : ( $categories[0] ?? \PG\PostsGenerator\Settings::get( 'pg_category_fallback', 'actualitate' ) );
				$performance = min( 1.0, $pageviews / 500 );
				$freshness = 1.0;
				$meta = [
					'performance'   => $performance,
					'freshness_ts'  => time(),
					'raw'           => [
						'wp_post_id' => $wp_post_id,
						'title'      => $title,
					],
				];
				$score = self::score_candidate( [ 'demand' => 0.5, 'performance' => $performance, 'freshness' => $freshness ] );

				$templates = [
					'Continuare: ' . $title . ' — checklist + când NU funcționează',
					$title . ' în 15 minute: pași + greșeli',
				];
				foreach ( $templates as $seed ) {
					$res = TopicBank::upsert_candidate( [
						'seed'       => $seed,
						'category'   => $category,
						'kind'       => 'seo',
						'source'     => 'analytics',
						'expires_at' => null,
						'meta'       => $meta,
						'score'      => $score,
					] );
					if ( (int) ( $res['id'] ?? 0 ) > 0 ) {
						if ( ! empty( $res['created'] ) ) {
							$inserted++;
						} else {
							$updated++;
						}
						$candidates[] = [ 'id' => $res['id'], 'seed' => $seed, 'score' => $score, 'kind' => 'seo' ];
					}
				}
			}

			usort( $candidates, function ( $a, $b ) {
				return ( (int) ( $b['score'] ?? 0 ) ) <=> ( (int) ( $a['score'] ?? 0 ) );
			} );
			$top10 = array_slice( $candidates, 0, 10 );
			Logger::log( 0, 'autopilot', 'refresh done inserted=' . $inserted . ' updated=' . $updated . ' skipped=' . $skipped . ' top10=' . wp_json_encode( array_map( function ( $x ) {
				return [ 'id' => $x['id'], 'score' => $x['score'], 'kind' => $x['kind'] ];
			}, $top10 ) ), 'info' );
		} finally {
			delete_transient( self::LOCK_KEY );
		}
	}

	/**
	 * Score 0..100 from demand, performance, freshness using autopilot_weights.
	 */
	private static function score_candidate( array $signals ) {
		$weights = Settings::get( 'autopilot_weights', [ 'demand' => 0.45, 'performance' => 0.35, 'freshness' => 0.20 ] );
		if ( ! is_array( $weights ) ) {
			$weights = [ 'demand' => 0.45, 'performance' => 0.35, 'freshness' => 0.20 ];
		}
		$w_d = (float) ( $weights['demand'] ?? 0.45 );
		$w_p = (float) ( $weights['performance'] ?? 0.35 );
		$w_f = (float) ( $weights['freshness'] ?? 0.20 );
		$d = (float) ( $signals['demand'] ?? 0.5 );
		$p = (float) ( $signals['performance'] ?? 0 );
		$f = (float) ( $signals['freshness'] ?? 0.5 );
		$score = ( $d * $w_d + $p * $w_p + $f * $w_f ) * 100;
		return max( 0, min( 100, (int) round( $score ) ) );
	}
}
