<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\Logger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LogsController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/logs', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'list_logs' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'run_id' => [ 'type' => 'integer', 'required' => false ],
					'limit'  => [ 'type' => 'integer', 'default' => 100 ],
				],
			],
		] );
	}

	public static function list_logs( \WP_REST_Request $request ) {
		$run_id = $request->get_param( 'run_id' );
		$limit = (int) $request->get_param( 'limit' ) ?: 100;
		$logs = Logger::get_logs( $run_id, $limit );
		return rest_ensure_response( [ 'logs' => $logs ] );
	}
}
