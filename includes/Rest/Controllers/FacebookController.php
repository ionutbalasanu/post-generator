<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\Providers\Facebook;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FacebookController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/facebook/test-post', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'test_post' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/facebook/refresh-insights', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'refresh_insights' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [ 'post_id' => [ 'type' => 'integer' ] ],
			],
		] );
	}

	public static function test_post( \WP_REST_Request $request ) {
		$result = Facebook::test_post();
		return rest_ensure_response( $result );
	}

	public static function refresh_insights( \WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		if ( ! $post_id ) {
			return new \WP_Error( 'invalid', 'post_id required', [ 'status' => 400 ] );
		}
		global $wpdb;
		$map = \PG\PostsGenerator\DB::get_table( 'post_map' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT fb_post_id FROM $map WHERE wp_post_id = %d ORDER BY id DESC LIMIT 1", $post_id ), ARRAY_A );
		if ( ! $row || empty( $row['fb_post_id'] ) ) {
			return rest_ensure_response( [ 'ok' => false, 'message' => 'No FB post for this WP post' ] );
		}
		$insights = Facebook::get_post_insights( $row['fb_post_id'] );
		if ( $insights ) {
			\PG\PostsGenerator\Analytics::update_fb_insights( $post_id, current_time( 'Y-m-d' ), $insights['reach'], $insights['engagement'], $insights['clicks'] );
		}
		return rest_ensure_response( [ 'ok' => true ] );
	}
}
