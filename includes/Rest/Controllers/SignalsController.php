<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\SignalFetcher;
use PG\PostsGenerator\Signals\SignalSourcesRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SignalsController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/signals', [
			[
				'methods'             => 'GET',
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'callback'            => [ __CLASS__, 'list_signals' ],
				'args'                => [
					'limit' => [
						'type'    => 'integer',
						'default' => 100,
						'minimum' => 1,
						'maximum' => 500,
					],
				],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/signals/fetch', [
			'methods'             => 'POST',
			'permission_callback' => [ Routes::class, 'permission_admin' ],
			'callback'            => [ __CLASS__, 'fetch_now' ],
		] );
		register_rest_route( Routes::NAMESPACE, '/signals/sources', [
			[
				'methods'             => 'GET',
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'callback'            => [ __CLASS__, 'get_sources' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'callback'            => [ __CLASS__, 'save_sources' ],
				'args'                => [
					'sources' => [
						'type'    => 'string',
						'default' => '',
					],
				],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/signals/sources/(?P<id>\d+)', [
			[
				'methods'             => 'PATCH',
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'callback'            => [ __CLASS__, 'update_source' ],
				'args'                => [
					'id'      => [ 'type' => 'integer', 'required' => true ],
					'enabled' => [ 'type' => 'integer', 'minimum' => 0, 'maximum' => 1 ],
					'weight'  => [ 'type' => 'integer', 'minimum' => 0 ],
				],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'callback'            => [ __CLASS__, 'delete_source' ],
				'args'                => [ 'id' => [ 'type' => 'integer', 'required' => true ] ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/signals/sources/add', [
			'methods'             => 'POST',
			'permission_callback' => [ Routes::class, 'permission_admin' ],
			'callback'            => [ __CLASS__, 'add_source' ],
			'args'                => [
				'url' => [ 'type' => 'string', 'required' => true ],
			],
		] );
	}

	/**
	 * GET /signals — last N signals + sources list (from DB).
	 */
	public static function list_signals( \WP_REST_Request $request ) {
		$limit = (int) $request->get_param( 'limit' );
		$signals = SignalFetcher::get_recent( $limit );
		$source_list = SignalSourcesRepository::get_all( false );
		$sources = array_column( $source_list, 'url' );
		return rest_ensure_response( [
			'signals'     => $signals,
			'sources'     => $sources,
			'source_list' => $source_list,
		] );
	}

	/**
	 * POST /signals/fetch — run fetch now.
	 */
	public static function fetch_now( \WP_REST_Request $request ) {
		$result = SignalFetcher::fetch_all();
		return rest_ensure_response( array_merge( [ 'ok' => true ], $result ) );
	}

	/**
	 * GET /signals/sources — list of source rows from DB.
	 */
	public static function get_sources( \WP_REST_Request $request ) {
		$sources = SignalSourcesRepository::get_all( false );
		return rest_ensure_response( [
			'sources' => $sources,
		] );
	}

	/**
	 * POST /signals/sources — save sources from text (one URL per line). Replaces all rows in DB.
	 */
	public static function save_sources( \WP_REST_Request $request ) {
		$body = $request->get_json_params() ?: $request->get_body_params();
		$text = isset( $body['sources'] ) ? (string) $body['sources'] : '';
		$lines = array_filter( array_map( 'trim', explode( "\n", $text ) ) );
		$urls = [];
		foreach ( $lines as $line ) {
			if ( $line !== '' ) {
				$urls[] = strpos( $line, 'http' ) === 0 ? $line : 'https://' . $line;
			}
		}
		$result = SignalSourcesRepository::replace_all( $urls );
		return rest_ensure_response( [ 'ok' => true, 'count' => $result['inserted'], 'deleted' => $result['deleted'] ] );
	}

	/**
	 * PATCH /signals/sources/:id — update enabled or weight.
	 */
	public static function update_source( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		$row = SignalSourcesRepository::get_by_id( $id );
		if ( ! $row ) {
			return new \WP_REST_Response( [ 'code' => 'not_found', 'message' => 'Source not found' ], 404 );
		}
		$data = [];
		if ( $request->has_param( 'enabled' ) ) {
			$data['enabled'] = (int) $request['enabled'];
		}
		if ( $request->has_param( 'weight' ) ) {
			$data['weight'] = (int) $request['weight'];
		}
		if ( empty( $data ) ) {
			return rest_ensure_response( [ 'ok' => true ] );
		}
		SignalSourcesRepository::update( $id, $data );
		return rest_ensure_response( [ 'ok' => true ] );
	}

	/**
	 * DELETE /signals/sources/:id
	 */
	public static function delete_source( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		$row = SignalSourcesRepository::get_by_id( $id );
		if ( ! $row ) {
			return new \WP_REST_Response( [ 'code' => 'not_found', 'message' => 'Source not found' ], 404 );
		}
		SignalSourcesRepository::delete( $id );
		return rest_ensure_response( [ 'ok' => true ] );
	}

	/**
	 * POST /signals/sources/add — add one URL.
	 */
	public static function add_source( \WP_REST_Request $request ) {
		$url = trim( (string) $request['url'] );
		if ( $url === '' ) {
			return new \WP_REST_Response( [ 'code' => 'invalid', 'message' => 'URL required' ], 400 );
		}
		if ( strpos( $url, 'http' ) !== 0 ) {
			$url = 'https://' . $url;
		}
		$id = SignalSourcesRepository::insert( $url, 1, 100, '' );
		return rest_ensure_response( [ 'ok' => true, 'id' => $id ] );
	}
}
