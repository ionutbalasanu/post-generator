<?php
namespace PG\PostsGenerator;

use PG\PostsGenerator\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Analytics {

	public static function record_pageview( $wp_post_id, $engaged_seconds = 0 ) {
		if ( ! Settings::get( 'site_analytics_enabled', true ) ) {
			return;
		}
		global $wpdb;
		$table = DB::get_table( 'analytics_daily' );
		$date = current_time( 'Y-m-d' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, pageviews, avg_engaged_seconds FROM $table WHERE date = %s AND wp_post_id = %d",
			$date,
			$wp_post_id
		), ARRAY_A );
		if ( $row ) {
			$new_pv = (int) $row['pageviews'] + 1;
			$old_avg = (float) $row['avg_engaged_seconds'];
			$new_avg = ( ( $old_avg * ( $new_pv - 1 ) ) + $engaged_seconds ) / $new_pv;
			$wpdb->update( $table, [
				'pageviews'           => $new_pv,
				'avg_engaged_seconds' => (int) round( $new_avg ),
			], [ 'id' => $row['id'] ], [ '%d', '%d' ], [ '%d' ] );
		} else {
			$wpdb->insert( $table, [
				'date'                => $date,
				'wp_post_id'          => $wp_post_id,
				'pageviews'           => 1,
				'avg_engaged_seconds' => (int) $engaged_seconds,
			], [ '%s', '%d', '%d', '%d' ] );
		}
	}

	public static function update_fb_insights( $wp_post_id, $date, $reach, $engagement, $clicks ) {
		global $wpdb;
		$table = DB::get_table( 'analytics_daily' );
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id FROM $table WHERE date = %s AND wp_post_id = %d",
			$date,
			$wp_post_id
		), ARRAY_A );
		if ( $row ) {
			$wpdb->update( $table, [
				'fb_reach'      => (int) $reach,
				'fb_engagement' => (int) $engagement,
				'fb_clicks'     => (int) $clicks,
			], [ 'id' => $row['id'] ], [ '%d', '%d', '%d' ], [ '%d' ] );
		} else {
			$wpdb->insert( $table, [
				'date'          => $date,
				'wp_post_id'    => $wp_post_id,
				'pageviews'     => 0,
				'fb_reach'      => (int) $reach,
				'fb_engagement' => (int) $engagement,
				'fb_clicks'     => (int) $clicks,
			], [ '%s', '%d', '%d', '%d', '%d', '%d' ] );
		}
	}

	public static function get_overview( $days = 30 ) {
		global $wpdb;
		$table = DB::get_table( 'analytics_daily' );
		$since = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT SUM(pageviews) as total_pageviews, SUM(fb_reach) as total_fb_reach, SUM(fb_engagement) as total_fb_engagement FROM $table WHERE date >= %s",
			$since
		), ARRAY_A );
		return [
			'total_pageviews'   => (int) ( $r['total_pageviews'] ?? 0 ),
			'total_fb_reach'    => (int) ( $r['total_fb_reach'] ?? 0 ),
			'total_fb_engagement' => (int) ( $r['total_fb_engagement'] ?? 0 ),
			'days'              => $days,
		];
	}

	public static function get_top_posts( $days = 30, $limit = 20 ) {
		global $wpdb;
		$table = DB::get_table( 'analytics_daily' );
		$since = gmdate( 'Y-m-d', strtotime( "-{$days} days" ) );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT wp_post_id, SUM(pageviews) as pageviews, AVG(avg_engaged_seconds) as avg_engaged FROM $table WHERE date >= %s GROUP BY wp_post_id ORDER BY pageviews DESC LIMIT %d",
			$since,
			$limit
		), ARRAY_A );
	}

	public static function get_by_hour( $days = 30 ) {
		global $wpdb;
		$runs = DB::get_table( 'runs' );
		$since = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT HOUR(scheduled_at) as hour, COUNT(*) as cnt FROM $runs WHERE scheduled_at >= %s AND status = 'done' GROUP BY HOUR(scheduled_at) ORDER BY hour",
			$since
		), ARRAY_A );
	}

	/**
	 * Median engagement (sum of fb_engagement per post over last 30 days).
	 */
	public static function get_median_engagement_last_30_days() {
		global $wpdb;
		$table = DB::get_table( 'analytics_daily' );
		$since = gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT wp_post_id, SUM(fb_engagement) as total FROM $table WHERE date >= %s GROUP BY wp_post_id",
			$since
		), ARRAY_A );
		if ( empty( $rows ) ) {
			return 0;
		}
		$totals = array_map( function ( $r ) { return (int) $r['total']; }, $rows );
		sort( $totals, SORT_NUMERIC );
		$n = count( $totals );
		$mid = (int) floor( $n / 2 );
		return $n % 2 === 0 ? ( ( $totals[ $mid - 1 ] + $totals[ $mid ] ) / 2 ) : $totals[ $mid ];
	}

	/**
	 * Total fb_engagement for a post in the last 30 days (after today's update is applied).
	 */
	public static function get_post_engagement_last_30_days( $wp_post_id ) {
		global $wpdb;
		$table = DB::get_table( 'analytics_daily' );
		$since = gmdate( 'Y-m-d', strtotime( '-30 days' ) );
		$v = $wpdb->get_var( $wpdb->prepare(
			"SELECT SUM(fb_engagement) FROM $table WHERE date >= %s AND wp_post_id = %d",
			$since,
			$wp_post_id
		) );
		return (int) $v;
	}

	/**
	 * Update topic score: increase if post engagement above median, decrease if below. Log for transparency.
	 */
	public static function update_topic_score_from_engagement( $topic_id, $wp_post_id, $today_engagement ) {
		$median = self::get_median_engagement_last_30_days();
		$post_total = self::get_post_engagement_last_30_days( $wp_post_id );
		$topic = TopicBank::get_by_id( $topic_id );
		if ( ! $topic || ! isset( $topic['score'] ) ) {
			return;
		}
		$current = (int) $topic['score'];
		$delta = 0;
		if ( $median > 0 ) {
			if ( $post_total >= $median ) {
				$delta = 1;
			} else {
				$delta = -1;
			}
		}
		$new_score = max( -10, min( 10, $current + $delta ) );
		TopicBank::update( $topic_id, [ 'score' => $new_score ] );
		Logger::log( $topic_id, 'collect_insights', "Topic score: $current -> $new_score (median=$median, post_total=$post_total)", 'info' );
	}
}
