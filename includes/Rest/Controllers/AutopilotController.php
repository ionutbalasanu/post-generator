<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Autopilot;
use PG\PostsGenerator\Signals\TopicForge;
use PG\PostsGenerator\SignalFetcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AutopilotController {

	public static function register() {
		register_rest_route( \PG\PostsGenerator\Rest\Routes::NAMESPACE, '/autopilot/refresh', [
			'methods'             => 'POST',
			'permission_callback' => [ \PG\PostsGenerator\Rest\Routes::class, 'permission_admin' ],
			'callback'            => [ __CLASS__, 'refresh' ],
		] );
		register_rest_route( \PG\PostsGenerator\Rest\Routes::NAMESPACE, '/autopilot/fetch-signals', [
			'methods'             => 'POST',
			'permission_callback' => [ \PG\PostsGenerator\Rest\Routes::class, 'permission_admin' ],
			'callback'            => [ __CLASS__, 'fetch_signals' ],
		] );
		register_rest_route( \PG\PostsGenerator\Rest\Routes::NAMESPACE, '/autopilot/build-candidates', [
			'methods'             => 'POST',
			'permission_callback' => [ \PG\PostsGenerator\Rest\Routes::class, 'permission_admin' ],
			'callback'            => [ __CLASS__, 'build_candidates' ],
		] );
	}

	public static function refresh( $request ) {
		Autopilot::refresh();
		return new \WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function fetch_signals( $request ) {
		$result = SignalFetcher::fetch_all();
		return new \WP_REST_Response( array_merge( [ 'ok' => true ], $result ), 200 );
	}

	public static function build_candidates( $request ) {
		$result = TopicForge::forge_from_signals();
		return new \WP_REST_Response( array_merge( [ 'ok' => true ], $result ), 200 );
	}
}
