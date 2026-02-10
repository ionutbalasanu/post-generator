<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\DB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VoiceController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/voice', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'list_voice' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'create' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'text'   => [ 'type' => 'string' ],
					'tags'   => [ 'type' => 'string', 'default' => '' ],
					'weight' => [ 'type' => 'integer', 'default' => 100 ],
				],
			],
			[
				'methods'             => 'PUT',
				'callback'            => [ __CLASS__, 'update' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [ 'id' => [ 'type' => 'integer', 'required' => true ] ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/voice/(?P<id>\d+)/toggle', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'toggle' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
	}

	public static function list_voice( \WP_REST_Request $request ) {
		global $wpdb;
		$table = DB::get_table( 'voice' );
		$rows = $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC", ARRAY_A );
		return rest_ensure_response( [ 'items' => $rows ] );
	}

	public static function create( \WP_REST_Request $request ) {
		global $wpdb;
		$table = DB::get_table( 'voice' );
		$text = $request->get_param( 'text' );
		$tags = $request->get_param( 'tags' ) ?: '';
		$weight = (int) $request->get_param( 'weight' ) ?: 100;
		if ( empty( $text ) ) {
			return new \WP_Error( 'invalid', 'Text required', [ 'status' => 400 ] );
		}
		$wpdb->insert( $table, [ 'text' => $text, 'tags' => $tags, 'weight' => $weight, 'enabled' => 1 ], [ '%s', '%s', '%d', '%d' ] );
		return rest_ensure_response( [ 'id' => $wpdb->insert_id ] );
	}

	public static function update( \WP_REST_Request $request ) {
		global $wpdb;
		$table = DB::get_table( 'voice' );
		$id = (int) $request['id'];
		$body = $request->get_json_params() ?: [];
		$allowed = [ 'text', 'tags', 'weight' ];
		$data = [];
		foreach ( $allowed as $k ) {
			if ( array_key_exists( $k, $body ) ) {
				$data[ $k ] = $body[ $k ];
			}
		}
		if ( ! empty( $data ) ) {
			$wpdb->update( $table, $data, [ 'id' => $id ], [ '%s', '%s', '%d' ], [ '%d' ] );
		}
		return rest_ensure_response( [ 'ok' => true ] );
	}

	public static function toggle( \WP_REST_Request $request ) {
		global $wpdb;
		$table = DB::get_table( 'voice' );
		$id = (int) $request['id'];
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT enabled FROM $table WHERE id = %d", $id ), ARRAY_A );
		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Not found', [ 'status' => 404 ] );
		}
		$new = $row['enabled'] ? 0 : 1;
		$wpdb->update( $table, [ 'enabled' => $new ], [ 'id' => $id ], [ '%d' ], [ '%d' ] );
		return rest_ensure_response( [ 'enabled' => (bool) $new ] );
	}
}
