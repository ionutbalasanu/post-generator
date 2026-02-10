<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Analytics;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TrackController {

	public static function register() {
		register_rest_route( \PG\PostsGenerator\Rest\Routes::NAMESPACE, '/track', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'track' ],
				'permission_callback' => '__return_true',
				'args'                => [
					'wp_post_id'       => [ 'type' => 'integer', 'required' => true ],
					'engaged_seconds'  => [ 'type' => 'integer', 'default' => 0 ],
				],
			],
		] );
	}

	public static function track( \WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'wp_post_id' );
		$engaged = (int) $request->get_param( 'engaged_seconds' );
		if ( ! $post_id ) {
			return new \WP_Error( 'invalid', 'wp_post_id required', [ 'status' => 400 ] );
		}
		Analytics::record_pageview( $post_id, $engaged );
		return rest_ensure_response( [ 'ok' => true ] );
	}
}
