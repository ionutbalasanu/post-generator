<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Queue\Uniqueness;
use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\TopicBank;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/settings', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'update' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/reset-similarity', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'reset_similarity' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/title-stats', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'title_stats' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
	}

	public static function get( \WP_REST_Request $request ) {
		return rest_ensure_response( Settings::get_all( true ) );
	}

	public static function update( \WP_REST_Request $request ) {
		$body = $request->get_json_params() ?: $request->get_body_params();
		if ( ! is_array( $body ) ) {
			return new \WP_Error( 'invalid', 'Invalid body', [ 'status' => 400 ] );
		}
		$updated = Settings::update_from_array( $body );
		TopicBank::ensure_categories_exist();
		return rest_ensure_response( array_merge( $updated, [ 'masked' => true ] ) );
	}

	public static function reset_similarity( \WP_REST_Request $request ) {
		$result = Uniqueness::reset_similarity_history();
		return rest_ensure_response( $result );
	}

	public static function title_stats( \WP_REST_Request $request ) {
		$history = get_option( 'pg_title_history', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$howto_count = 0;
		foreach ( $history as $entry ) {
			if ( ! empty( $entry['is_howto_like'] ) || ! empty( $entry['is_howto_prefix'] ) ) {
				$howto_count++;
			}
		}
		$total = count( $history );
		$ratio = $total > 0 ? round( $howto_count / $total, 2 ) : 0;
		return rest_ensure_response( [
			'total_titles' => $total,
			'howto_count'  => $howto_count,
			'howto_ratio'  => $ratio,
			'max_ratio'    => (float) Settings::get( 'pg_howto_title_max_ratio', 0.35 ),
		] );
	}
}
