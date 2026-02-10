<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\Analytics;
use PG\PostsGenerator\Queue\RunRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StatsController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/stats/overview', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'overview' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [ 'days' => [ 'type' => 'integer', 'default' => 30 ] ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/stats/posts', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'posts' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [ 'days' => [ 'type' => 'integer', 'default' => 30 ], 'limit' => [ 'type' => 'integer', 'default' => 20 ] ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/stats/hours', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'hours' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [ 'days' => [ 'type' => 'integer', 'default' => 30 ] ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/stats/formats', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'formats' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
	}

	public static function overview( \WP_REST_Request $request ) {
		$days = (int) $request->get_param( 'days' ) ?: 30;
		return rest_ensure_response( Analytics::get_overview( $days ) );
	}

	public static function posts( \WP_REST_Request $request ) {
		$days = (int) $request->get_param( 'days' ) ?: 30;
		$limit = (int) $request->get_param( 'limit' ) ?: 20;
		$rows = Analytics::get_top_posts( $days, $limit );
		foreach ( $rows as &$r ) {
			$r['title'] = get_the_title( $r['wp_post_id'] );
		}
		return rest_ensure_response( [ 'posts' => $rows ] );
	}

	public static function hours( \WP_REST_Request $request ) {
		$days = (int) $request->get_param( 'days' ) ?: 30;
		return rest_ensure_response( [ 'hours' => Analytics::get_by_hour( $days ) ] );
	}

	public static function formats( \WP_REST_Request $request ) {
		global $wpdb;
		$runs = \PG\PostsGenerator\DB::get_table( 'runs' );
		$topics = \PG\PostsGenerator\DB::get_table( 'topics' );
		$rows = $wpdb->get_results( "SELECT t.format, COUNT(*) as cnt FROM $runs r LEFT JOIN $topics t ON r.topic_id = t.id WHERE r.status = 'done' GROUP BY t.format", ARRAY_A );
		return rest_ensure_response( [ 'formats' => $rows ?: [] ] );
	}
}
