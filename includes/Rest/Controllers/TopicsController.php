<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\TopicBank;
use PG\PostsGenerator\Signals\TopicsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TopicsController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/generate-ideas', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'generate_ideas' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'category'    => [ 'type' => 'string', 'default' => 'actualitate' ],
					'subcategory' => [ 'type' => 'string', 'default' => '' ],
					'max'         => [ 'type' => 'integer', 'default' => 100 ],
				],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/idea-categories', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'idea_categories' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/topics', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'list_topics' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'create' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'seed'     => [ 'type' => 'string' ],
					'category' => [ 'type' => 'string' ],
					'tags'     => [ 'type' => 'string', 'default' => '' ],
					'format'   => [ 'type' => 'string', 'default' => 'article' ],
				],
			],
			[
				'methods'             => 'PUT',
				'callback'            => [ __CLASS__, 'update' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'id' => [ 'type' => 'integer', 'required' => true ],
				],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/topics/import-default', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'import_default' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/topics/(?P<id>\d+)/block', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'block' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/topics/(?P<id>\d+)/unblock', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'unblock' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/topics/delete-used', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'delete_used' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
	}

	public static function generate_ideas( \WP_REST_Request $request ) {
		return rest_ensure_response( [ 'ideas' => [] ] );
	}

	public static function idea_categories( \WP_REST_Request $request ) {
		return rest_ensure_response( [ 'categories' => [] ] );
	}

	public static function list_topics( \WP_REST_Request $request ) {
		$status = $request->get_param( 'status' );
		$limit = (int) $request->get_param( 'limit' ) ?: 200;
		$topics = TopicsRepository::get_all( $status, $limit );
		return rest_ensure_response( [ 'topics' => $topics ] );
	}

	public static function create( \WP_REST_Request $request ) {
		$seed = $request->get_param( 'seed' );
		$category = $request->get_param( 'category' ) ?: \PG\PostsGenerator\Settings::get( 'pg_category_fallback', 'actualitate' );
		$tags = $request->get_param( 'tags' ) ?: '';
		if ( empty( $seed ) ) {
			return new \WP_Error( 'invalid', 'Seed or title required', [ 'status' => 400 ] );
		}
		$id = TopicsRepository::insert_candidate( [
			'title'    => $seed,
			'seed'     => $seed,
			'category' => $category,
			'primary_keyword' => $seed,
		] );
		return rest_ensure_response( [ 'id' => $id ] );
	}

	public static function update( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		$body = $request->get_json_params() ?: [];
		TopicsRepository::update( $id, $body );
		return rest_ensure_response( [ 'ok' => true ] );
	}

	public static function import_default( \WP_REST_Request $request ) {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/default-topics.json' : '';
		$total = 0;
		if ( $path !== '' && file_exists( $path ) ) {
			$json = file_get_contents( $path );
			$data = json_decode( (string) $json, true );
			if ( ! empty( $data['topics'] ) && is_array( $data['topics'] ) ) {
				foreach ( $data['topics'] as $topic ) {
					$seed = is_string( $topic ) ? $topic : ( $topic['seed'] ?? $topic['title'] ?? '' );
					if ( is_string( $seed ) && trim( $seed ) !== '' ) {
						$total++;
					}
				}
			}
		}
		$imported = (int) TopicBank::seed_from_assets_merge();
		$skipped = max( 0, $total - $imported );
		return rest_ensure_response( [
			'ok'       => true,
			'imported' => $imported,
			'skipped'  => $skipped,
			'total'    => $total,
		] );
	}

	public static function block( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		TopicsRepository::set_status( $id, 'blocked' );
		return rest_ensure_response( [ 'ok' => true ] );
	}

	public static function unblock( \WP_REST_Request $request ) {
		$id = (int) $request['id'];
		TopicsRepository::set_status( $id, 'active' );
		return rest_ensure_response( [ 'ok' => true ] );
	}

	public static function delete_used( \WP_REST_Request $request ) {
		$deleted = TopicsRepository::delete_used();
		return rest_ensure_response(
			[
				'ok'      => true,
				'deleted' => (int) $deleted,
			]
		);
	}
}
