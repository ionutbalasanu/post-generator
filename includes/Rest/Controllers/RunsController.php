<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\Logger;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\Signals\TopicPicker;
use PG\PostsGenerator\Queue\RunRepository;
use PG\PostsGenerator\Queue\Scheduler;
use PG\PostsGenerator\Queue\Steps;

if ( ! defined( 'ABSPATH' ) ) {
		exit;
}

class RunsController {

	public static function register() {
		register_rest_route( Routes::NAMESPACE, '/runs', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'list_runs' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'status' => [ 'type' => 'string', 'required' => false ],
				],
			],
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'create' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'subject'     => [ 'type' => 'string' ],
					'category'   => [ 'type' => 'string' ],
					'format'      => [ 'type' => 'string', 'default' => 'article' ],
					'scheduleAt' => [ 'type' => 'string', 'required' => false ],
				],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/runs/(?P<id>\d+)', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'get' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/runs/(?P<id>\d+)/advance', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'advance' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/runs/create-from-candidate', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'create_from_candidate' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'candidate_id' => [ 'type' => 'integer', 'required' => false ],
				],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/runs/(?P<id>\d+)/retry', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'retry' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/runs/(?P<id>\d+)/debug', [
			[
				'methods'             => 'GET',
				'callback'            => [ __CLASS__, 'debug_view' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
	}

	public static function list_runs( \WP_REST_Request $request ) {
		$status = $request->get_param( 'status' );
		$runs = RunRepository::get_all( $status, 50 );
		return rest_ensure_response( [ 'runs' => $runs ] );
	}

	public static function get( \WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$run = RunRepository::get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'not_found', 'Run not found', [ 'status' => 404 ] );
		}
		// Enrich with observability fields.
		$run['current_step_started_at'] = $run['updated_at'] ?? null;
		$run['last_error'] = ! empty( $run['error'] ) ? mb_substr( $run['error'], 0, 500 ) : null;
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$run['layout_profile'] = $payload['layout_profile'] ?? null;
		$run['risk_flags'] = $payload['risk_flags'] ?? [];
		$run['section_set'] = $payload['section_set'] ?? [];
		// Last LLM response snippet for debug.
		$content = $payload['content'] ?? '';
		$run['last_llm_response_snippet'] = is_string( $content ) ? mb_substr( $content, 0, 500 ) : null;
		return rest_ensure_response( $run );
	}

	/**
	 * Runs at most one "next due" step synchronously (with per-run lock). Returns updated run.
	 */
	public static function advance( \WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$run = RunRepository::get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'not_found', 'Run not found', [ 'status' => 404 ] );
		}
		$status = $run['status'] ?? '';
		$step   = $run['step'] ?? 'build_spec';
		Logger::log( $id, 'advance', "advance called status=$status step=" . ( $step ?: '(null)' ), 'info' );
		// #region agent log
		$debug_path = defined( 'WP_CONTENT_DIR' ) ? dirname( WP_CONTENT_DIR ) . '/.cursor/debug.log' : '';
		if ( $debug_path ) {
			$dir = dirname( $debug_path );
			if ( ! is_dir( $dir ) ) {
				@mkdir( $dir, 0755, true );
			}
			$payload = [ 'id' => 'log_' . uniqid(), 'timestamp' => (int) ( microtime( true ) * 1000 ), 'location' => 'RunsController.php::advance', 'message' => 'advance called', 'data' => [ 'run_id' => $id, 'status' => $status, 'step' => $step, 'step_is_null' => ! isset( $run['step'] ) || $run['step'] === null ], 'hypothesisId' => 'A' ];
			@file_put_contents( $debug_path, wp_json_encode( $payload ) . "\n", FILE_APPEND | LOCK_EX );
		}
		// #endregion
		// Terminal statuses: do not run any step; stop advance to avoid infinite loop.
		if ( in_array( $status, [ 'done', 'failed', 'blocked', 'needs_manual_review' ], true ) ) {
			return rest_ensure_response( $run );
		}
		// Lock is handled inside Steps::run_step(); do not acquire here to avoid self-block.
		Steps::run_step( $id, $step );
		return rest_ensure_response( RunRepository::get( $id ) );
	}

	/**
	 * Run one run to completion (repeatedly advance until status is done or failed).
	 *
	 * @param int $run_id Run ID.
	 * @param int $max_seconds Max wall-clock seconds.
	 * @return array Run row.
	 */
	public static function run_to_completion( $run_id, $max_seconds = 600 ) {
		$run = RunRepository::get( $run_id );
		if ( ! $run ) {
			return $run;
		}
		$start = time();
		$max_iterations = 350;
		$iterations = 0;
		while ( true ) {
			$status = $run['status'] ?? '';
			if ( in_array( $status, [ 'done', 'failed', 'blocked', 'needs_manual_review' ], true ) ) {
				return $run;
			}
			if ( $iterations >= $max_iterations || ( $max_seconds > 0 && ( time() - $start ) >= $max_seconds ) ) {
				return $run;
			}
			$step = $run['step'] ?? 'step_choose_topic';
			Steps::run_step( $run_id, $step );
			$run = RunRepository::get( $run_id );
			$iterations++;
		}
	}

	/**
	 * Create one run with given payload (subject, category, template_slug, subtopic, exclude_subtopics, batch_used_templates) and run to completion.
	 *
	 * @param string   $subject Subject line.
	 * @param string   $category Category slug.
	 * @param string   $format Format.
	 * @param array    $batch_payload Optional keys: template_slug, subtopic, exclude_subtopics, batch_used_templates.
	 * @return array{ok: bool, post_id: int|null, title: string, error: string|null}
	 */
	public static function create_and_run_one( $subject, $category, $format = 'article', $batch_payload = [] ) {
		$out = [ 'ok' => false, 'post_id' => null, 'title' => '', 'error' => null ];
		$subject = is_string( $subject ) ? trim( $subject ) : '';
		$run_id = RunRepository::create( null, $subject !== '' ? $subject : null, 'manual', null );
		if ( ! $run_id || (int) $run_id === 0 ) {
			$out['error'] = __( 'Could not create run', 'posts-generator' );
			return $out;
		}
		$payload = array_merge( [ 'category' => $category ?: 'curatenie', 'format' => $format ], $batch_payload );
		RunRepository::update_step( $run_id, 'step_choose_topic', $payload, null, null );
		Steps::run_step( $run_id, 'step_choose_topic' );
		$run = self::run_to_completion( $run_id, 600 );
		$status = $run['status'] ?? '';
		$out['ok'] = ( $status === 'done' );
		$out['post_id'] = isset( $run['wp_post_id'] ) ? (int) $run['wp_post_id'] : null;
		$pl = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$out['title'] = (string) ( $pl['title'] ?? $pl['brief']['title'] ?? get_the_title( $out['post_id'] ?: 0 ) ?: '' );
		if ( $status === 'failed' && ! empty( $run['error'] ) ) {
			$out['error'] = $run['error'];
		}
		return $out;
	}

	public static function create( \WP_REST_Request $request ) {
		$subject = $request->get_param( 'subject' );
		$subject = is_string( $subject ) ? trim( $subject ) : '';
		$category = $request->get_param( 'category' );
		$format = $request->get_param( 'format' ) ?: 'article';
		$schedule_at = $request->get_param( 'scheduleAt' );
		$run_id = RunRepository::create( null, $subject !== '' ? $subject : null, 'manual', $schedule_at );
		if ( ! $run_id || (int) $run_id === 0 ) {
			Logger::log( 0, 'create', 'RunRepository::create failed (no insert_id)', 'error' );
			return new \WP_Error( 'db_error', 'Could not create run', [ 'status' => 500 ] );
		}
		$payload = [ 'category' => $category ?: 'curatenie', 'format' => $format ];
		RunRepository::update_step( $run_id, 'step_choose_topic', $payload, null, null );
		Steps::run_step( $run_id, 'step_choose_topic' );
		return rest_ensure_response( [ 'runId' => $run_id ] );
	}

	const BATCH_LOCK_TRANSIENT = 'pg_batch_in_progress';
	const BATCH_LOCK_TTL       = 600;

	/**
	 * WP AJAX: generate 3 posts from top candidates (mix 70/30 SEO/social), run to completion.
	 */
	public static function ajax_generate_batch() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json( [ 'ok' => false, 'results' => [], 'message' => 'Unauthorized' ] );
		}
		check_ajax_referer( 'posts_generator_batch', 'nonce' );
		if ( get_transient( self::BATCH_LOCK_TRANSIENT ) ) {
			wp_send_json( [ 'ok' => false, 'results' => [], 'message' => __( 'Un batch rulează deja. Așteptați sau reîncărcați.', 'posts-generator' ) ] );
		}
		set_transient( self::BATCH_LOCK_TRANSIENT, '1', self::BATCH_LOCK_TTL );
		@set_time_limit( 0 );
		$results = [];
		for ( $index = 1; $index <= 3; $index++ ) {
			try {
				$candidate = TopicPicker::pick();
				if ( ! $candidate || empty( $candidate['id'] ) ) {
					$results[] = [ 'index' => $index, 'ok' => false, 'post_id' => null, 'title' => '', 'error' => __( 'No active candidate in Topic Pool. Add signal sources and run Topic Forge.', 'posts-generator' ) ];
					continue;
				}
				$run_id = RunRepository::create_from_candidate( (int) $candidate['id'], 'manual', null );
				if ( ! $run_id ) {
					$results[] = [ 'index' => $index, 'ok' => false, 'post_id' => null, 'title' => '', 'error' => __( 'Could not create run from candidate.', 'posts-generator' ) ];
					continue;
				}
				$run = self::run_to_completion( $run_id, 600 );
				$status = $run['status'] ?? '';
				$pl = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
				$title = (string) ( $pl['title'] ?? $pl['brief']['title'] ?? get_the_title( isset( $run['wp_post_id'] ) ? (int) $run['wp_post_id'] : 0 ) ?: '' );
				$results[] = [
					'index'   => $index,
					'ok'      => $status === 'done',
					'post_id' => isset( $run['wp_post_id'] ) ? (int) $run['wp_post_id'] : null,
					'title'   => $title,
					'error'   => $status === 'failed' && ! empty( $run['error'] ) ? $run['error'] : null,
				];
			} catch ( \Throwable $e ) {
				$results[] = [
					'index'   => $index,
					'ok'      => false,
					'post_id' => null,
					'title'   => '',
					'error'   => $e->getMessage(),
				];
			}
		}
		delete_transient( self::BATCH_LOCK_TRANSIENT );
		wp_send_json( [ 'ok' => true, 'results' => $results ] );
	}

	/**
	 * Debug view: returns prompts/outputs per step stored in payload.debug.
	 */
	public static function debug_view( \WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$run = RunRepository::get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'not_found', 'Run not found', [ 'status' => 404 ] );
		}
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$debug = $payload['debug'] ?? [];
		$steps_done = $payload['steps_done'] ?? [];
		$qa_report = $payload['qa_report'] ?? [];
		return rest_ensure_response( [
			'run_id'      => $id,
			'status'      => $run['status'] ?? '',
			'step'        => $run['step'] ?? '',
			'steps_done'  => $steps_done,
			'qa_report'   => $qa_report,
			'debug_steps' => $debug,
			'optional_modules' => $payload['optional_modules'] ?? [],
			'component_budget' => $payload['component_budget'] ?? null,
			'fact_safety_issues' => $payload['fact_safety_issues'] ?? [],
		] );
	}

	public static function create_from_candidate( \WP_REST_Request $request ) {
		$candidate_id = (int) $request->get_param( 'candidate_id' );
		if ( $candidate_id <= 0 ) {
			$picked = TopicPicker::pick();
			$candidate_id = ( $picked && ! empty( $picked['id'] ) ) ? (int) $picked['id'] : 0;
		}
		if ( $candidate_id <= 0 ) {
			return new \WP_Error( 'no_candidate', 'No active candidate in Topic Pool. Add signal sources and run Topic Forge.', [ 'status' => 404 ] );
		}
		$run_id = RunRepository::create_from_candidate( $candidate_id, 'manual', null );
		if ( ! $run_id ) {
			return new \WP_Error( 'invalid', 'Candidate not found or not active', [ 'status' => 404 ] );
		}
		Scheduler::schedule_step( $run_id, 'build_spec', time() );
		Steps::run_step( $run_id, 'build_spec' );
		return rest_ensure_response( [ 'runId' => $run_id ] );
	}

	public static function retry( \WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$run = RunRepository::get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'not_found', 'Run not found', [ 'status' => 404 ] );
		}
		RunRepository::set_status( $id, 'pending', null );
		RunRepository::clear_wp_post_id( $id );
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		unset( $payload['steps_done'], $payload['qa_issues'], $payload['qa_report'], $payload['fix_attempts'] );
		RunRepository::update_step( $id, 'build_spec', $payload, null, null );
		Steps::run_step( $id, 'build_spec' );
		return rest_ensure_response( [ 'runId' => $id ] );
	}
}
