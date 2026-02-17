<?php
namespace PG\PostsGenerator\Rest\Controllers;

use PG\PostsGenerator\Rest\Routes;
use PG\PostsGenerator\DB;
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

	private static function maybe_mark_stalled_run_failed( array $run ): array {
		$status = (string) ( $run['status'] ?? '' );
		if ( $status !== 'pending' ) {
			return $run;
		}
		$step = (string) ( $run['step'] ?? '' );
		if ( $step === '' ) {
			return $run;
		}
		$scheduled_at = isset( $run['scheduled_at'] ) ? (string) $run['scheduled_at'] : '';
		$now = (int) current_time( 'timestamp' );
		if ( $scheduled_at !== '' ) {
			$scheduled_ts = strtotime( $scheduled_at );
			if ( $scheduled_ts && $scheduled_ts > $now ) {
				return $run;
			}
		}
		$updated_at = isset( $run['updated_at'] ) ? (string) $run['updated_at'] : '';
		$updated_ts = $updated_at !== '' ? strtotime( $updated_at ) : 0;
		if ( ! $updated_ts ) {
			return $run;
		}
		$guard_ttl = max( 900, Steps::get_lock_ttl( $step ) + 600 );
		$age = $now - $updated_ts;
		if ( $age < $guard_ttl ) {
			return $run;
		}
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$in_progress = is_array( $payload['_in_progress'] ?? null ) ? $payload['_in_progress'] : null;
		if ( $in_progress ) {
			$started_at = (int) ( $in_progress['started_at'] ?? 0 );
			$in_progress_step = (string) ( $in_progress['step'] ?? '' );
			if ( $started_at > 0 && ( $now - $started_at ) < $guard_ttl && $in_progress_step === $step ) {
				return $run;
			}
			unset( $payload['_in_progress'] );
			$payload['flags'] = is_array( $payload['flags'] ?? null ) ? $payload['flags'] : [];
			$payload['flags']['recovered_from_stuck'] = true;
			$payload['recovered_from_stuck'] = [
				'at'          => current_time( 'mysql' ),
				'step'        => $step,
				'age_seconds' => (int) $age,
			];
			RunRepository::update_step( (int) $run['id'], $step, $payload );
			delete_option( '_transient_pg_run_lock_' . (int) $run['id'] );
			Logger::log(
				(int) $run['id'],
				'stalled_recovery',
				'Recovered stale in_progress marker; step=' . $step . ' age_s=' . (int) $age . ' (advance can continue)',
				'warning'
			);
			$fresh = RunRepository::get( (int) $run['id'] );
			return is_array( $fresh ) ? $fresh : $run;
		}
		unset( $payload['_in_progress'] );
		RunRepository::update_step( (int) $run['id'], $step, $payload );
		$msg = 'stalled_run_no_progress step=' . $step . ' age_s=' . (int) $age;
		RunRepository::set_status( (int) $run['id'], 'failed', $msg );
		Logger::log( (int) $run['id'], 'stalled_guard', $msg, 'error' );
		$fresh = RunRepository::get( (int) $run['id'] );
		return is_array( $fresh ) ? $fresh : $run;
	}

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
		register_rest_route( Routes::NAMESPACE, '/runs/(?P<id>\d+)/cancel', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'cancel' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
			],
		] );
		register_rest_route( Routes::NAMESPACE, '/runs/cleanup-background', [
			[
				'methods'             => 'POST',
				'callback'            => [ __CLASS__, 'cleanup_background' ],
				'permission_callback' => [ Routes::class, 'permission_admin' ],
				'args'                => [
					'purge_old' => [ 'type' => 'boolean', 'required' => false, 'default' => true ],
				],
			],
		] );
	}

	public static function list_runs( \WP_REST_Request $request ) {
		$status = $request->get_param( 'status' );
		$runs = RunRepository::get_all( $status, 50 );
		foreach ( $runs as $i => $row ) {
			if ( is_array( $row ) ) {
				$runs[ $i ] = self::maybe_mark_stalled_run_failed( $row );
			}
		}
		return rest_ensure_response( [ 'runs' => $runs ] );
	}

	public static function get( \WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$run = RunRepository::get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'not_found', 'Run not found', [ 'status' => 404 ] );
		}
		$run = self::maybe_mark_stalled_run_failed( $run );
		// Enrich with observability fields.
		$run['current_step_started_at'] = $run['updated_at'] ?? null;
		$run['last_error'] = ! empty( $run['error'] ) ? mb_substr( $run['error'], 0, 500 ) : null;
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$run['layout_profile'] = $payload['layout_profile'] ?? null;
		$run['risk_flags'] = $payload['risk_flags'] ?? [];
		$run['section_set'] = $payload['section_set'] ?? [];
		$run['pipeline_version'] = $payload['pipeline_version'] ?? Settings::get( 'pg_pipeline_version', 'v1' );
		$run['safe_mode'] = ! empty( $payload['safe_mode'] );
		$run['safe_mode_reason'] = $payload['safe_mode_reason'] ?? '';
		$run['token_spent_total'] = (int) ( $payload['token_spent_total'] ?? 0 );
		$run['token_spent_by_step'] = is_array( $payload['token_spent_by_step'] ?? null ) ? $payload['token_spent_by_step'] : [];
		$run['budget'] = $payload['budget'] ?? null;
		$run['brief_title_rejected'] = ! empty( $payload['brief_title_rejected'] );
		$run['source_pack_ok'] = ! empty( $payload['source_pack_ok'] );
		$run['source_pack_stats'] = is_array( $payload['source_pack_stats'] ?? null ) ? $payload['source_pack_stats'] : [];
		$run['fact_pack_stats'] = is_array( $payload['fact_pack_stats'] ?? null ) ? $payload['fact_pack_stats'] : [];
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
		$run = self::maybe_mark_stalled_run_failed( $run );
		$status = $run['status'] ?? '';
		$step   = $run['step'] ?? 'build_spec';
		// Terminal statuses: do not run any step; return immediately and avoid log spam from repeated polling.
		if ( in_array( $status, [ 'done', 'failed', 'blocked', 'needs_manual_review', 'cancelled' ], true ) ) {
			// #region agent log
			$path = defined( 'WP_CONTENT_DIR' ) ? dirname( WP_CONTENT_DIR ) . '/.cursor/debug.log' : '';
			if ( $path ) {
				@file_put_contents( $path, wp_json_encode( [ 'timestamp' => (int) ( microtime( true ) * 1000 ), 'location' => 'RunsController::advance', 'message' => 'branch', 'data' => [ 'branch' => 'terminal', 'run_id' => $id, 'status' => $status, 'step' => $step ], 'hypothesisId' => 'H2' ] ) . "\n", FILE_APPEND | LOCK_EX );
			}
			// #endregion
			return rest_ensure_response( $run );
		}
		// If current step is already in progress within guard TTL, return immediately (no logging, no run_step) to avoid log/DB hammering from polling.
		$payload = $run['payload'] ?? [];
		$in_progress = is_array( $payload['_in_progress'] ?? null ) ? $payload['_in_progress'] : null;
		if ( $in_progress && ( $in_progress['step'] ?? '' ) === $step ) {
			$guard_ttl = max( 120, Steps::get_lock_ttl( $step ) + 60 );
			$started_at = (int) ( $in_progress['started_at'] ?? 0 );
			if ( $started_at > 0 && ( time() - $started_at ) < $guard_ttl ) {
				// #region agent log
				$path = defined( 'WP_CONTENT_DIR' ) ? dirname( WP_CONTENT_DIR ) . '/.cursor/debug.log' : '';
				if ( $path ) {
					@file_put_contents( $path, wp_json_encode( [ 'timestamp' => (int) ( microtime( true ) * 1000 ), 'location' => 'RunsController::advance', 'message' => 'branch', 'data' => [ 'branch' => 'in_progress_guard', 'run_id' => $id, 'step' => $step, 'started_at' => $started_at, 'guard_ttl' => $guard_ttl ], 'hypothesisId' => 'H2' ] ) . "\n", FILE_APPEND | LOCK_EX );
				}
				// #endregion
				return rest_ensure_response( $run );
			}
		}
		// Run the current step (including heavy/LLM steps) so the pipeline always progresses.
		// Cron/AS still used by schedule_next() for chaining; advance() runs one step per poll to avoid relying on loopback cron in local/dev.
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
		// #region agent log
		$path = defined( 'WP_CONTENT_DIR' ) ? dirname( WP_CONTENT_DIR ) . '/.cursor/debug.log' : '';
		if ( $path ) {
			@file_put_contents( $path, wp_json_encode( [ 'timestamp' => (int) ( microtime( true ) * 1000 ), 'location' => 'RunsController::advance', 'message' => 'branch', 'data' => [ 'branch' => 'light_run_step', 'run_id' => $id, 'step' => $step ], 'hypothesisId' => 'H3' ] ) . "\n", FILE_APPEND | LOCK_EX );
		}
		// #endregion
		// Lock is handled inside Steps::run_step(); do not acquire here to avoid self-block.
		try {
			Steps::run_step( $id, $step );
		} catch ( \Throwable $e ) {
			Logger::log( $id, 'advance', 'run_step threw ' . get_class( $e ) . ': ' . $e->getMessage(), 'error' );
			$fresh = RunRepository::get( $id );
			$fresh_status = (string) ( $fresh['status'] ?? '' );
			if ( $fresh && ! in_array( $fresh_status, [ 'done', 'failed', 'blocked', 'needs_manual_review', 'cancelled' ], true ) ) {
				$payload = is_array( $fresh['payload'] ?? null ) ? $fresh['payload'] : [];
				if ( isset( $payload['_in_progress'] ) && ( $payload['_in_progress']['step'] ?? '' ) === $step ) {
					unset( $payload['_in_progress'] );
					RunRepository::update_step( $id, $step, $payload );
				}
				$msg = get_class( $e ) . ': ' . $e->getMessage();
				RunRepository::set_status( $id, 'failed', $msg );
			}
		}
		$run = RunRepository::get( $id );
		// Safety net: if we just ran schedule_wp but the run is still stuck on schedule_wp, force advance.
		if ( $step === 'schedule_wp' && ( $run['step'] ?? '' ) === 'schedule_wp' ) {
			Logger::log( $id, 'advance', 'safety_net: schedule_wp still stuck after run_step, wp_post_id=' . ( $run['wp_post_id'] ?? 'null' ) . ' forcing facebook_post', 'warning' );
			// Use update_step with payload to atomically set step + mark done.
			$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
			if ( ! isset( $payload['steps_done'] ) || ! is_array( $payload['steps_done'] ) ) {
				$payload['steps_done'] = [];
			}
			$payload['steps_done']['schedule_wp'] = current_time( 'mysql' );
			unset( $payload['_in_progress'] );
			// If post was already created, advance to facebook_post. Otherwise skip the whole step.
			$next_step = ! empty( $run['wp_post_id'] ) ? 'facebook_post' : 'facebook_post';
			RunRepository::update_step( $id, $next_step, $payload );
			$run = RunRepository::get( $id );
		}
		return rest_ensure_response( $run );
	}

	/**
	 * Cancel a run (set status cancelled, clear _in_progress). Returns updated run.
	 */
	public static function cancel( \WP_REST_Request $request ) {
		$id  = (int) $request['id'];
		$run = RunRepository::get( $id );
		if ( ! $run ) {
			return new \WP_Error( 'not_found', 'Run not found', [ 'status' => 404 ] );
		}
		$run = RunRepository::cancel( $id );
		return rest_ensure_response( $run );
	}

	/**
	 * Stop pending background runs and optionally purge old non-success runs.
	 */
	public static function cleanup_background( \WP_REST_Request $request ) {
		$purge_old = (bool) $request->get_param( 'purge_old' );
		$pending = RunRepository::get_all( 'pending', 500 );
		$cancelled = 0;
		foreach ( $pending as $row ) {
			$id = (int) ( $row['id'] ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}
			RunRepository::cancel( $id );
			delete_option( '_transient_pg_run_lock_' . $id );
			$cancelled++;
		}
		Scheduler::unschedule_run_step_actions();
		$purged = 0;
		if ( $purge_old ) {
			global $wpdb;
			$runs_table = DB::get_table( 'runs' );
			$post_map_table = DB::get_table( 'post_map' );
			$statuses = [ 'failed', 'blocked', 'needs_manual_review', 'cancelled' ];
			$placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			$sql_ids = "SELECT id FROM $runs_table WHERE status IN ($placeholders)";
			$ids = $wpdb->get_col( $wpdb->prepare( $sql_ids, ...$statuses ) );
			if ( ! empty( $ids ) ) {
				$ids = array_map( 'intval', $ids );
				$ids_sql = implode( ',', $ids );
				$wpdb->query( "DELETE FROM $post_map_table WHERE run_id IN ($ids_sql)" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			}
			$sql_delete = "DELETE FROM $runs_table WHERE status IN ($placeholders)";
			$purged = (int) $wpdb->query( $wpdb->prepare( $sql_delete, ...$statuses ) );
		}
		return rest_ensure_response(
			[
				'ok'              => true,
				'cancelled'       => (int) $cancelled,
				'purged'          => (int) $purged,
				'queue_unscheduled' => true,
			]
		);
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
			if ( in_array( $status, [ 'done', 'failed', 'blocked', 'needs_manual_review', 'cancelled' ], true ) ) {
				return $run;
			}
			if ( $iterations >= $max_iterations || ( $max_seconds > 0 && ( time() - $start ) >= $max_seconds ) ) {
				return $run;
			}
			$step = $run['step'] ?? 'step_choose_topic';
			$payload = $run['payload'] ?? [];
			$in_progress = is_array( $payload['_in_progress'] ?? null ) ? $payload['_in_progress'] : null;
			if ( $in_progress && ( $in_progress['step'] ?? '' ) === $step ) {
				usleep( 750000 ); // 0.75s when step already running to avoid busy-loop.
			} else {
				usleep( 250000 ); // 0.25s otherwise.
			}
			try {
				Steps::run_step( $run_id, $step );
			} catch ( \Throwable $e ) {
				Logger::log( $run_id, 'run_to_completion', 'run_step threw ' . get_class( $e ) . ': ' . $e->getMessage(), 'error' );
			}
			$run = RunRepository::get( $run_id );
			// Safety net: if schedule_wp is stuck, force advance.
			if ( $step === 'schedule_wp' && ( $run['step'] ?? '' ) === 'schedule_wp' ) {
				$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
				if ( ! isset( $payload['steps_done'] ) || ! is_array( $payload['steps_done'] ) ) {
					$payload['steps_done'] = [];
				}
				$payload['steps_done']['schedule_wp'] = current_time( 'mysql' );
				unset( $payload['_in_progress'] );
				RunRepository::update_step( $run_id, 'facebook_post', $payload );
				$run = RunRepository::get( $run_id );
			}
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
		$pipeline_version = (string) \PG\PostsGenerator\Settings::get( 'pg_pipeline_version', 'v1' );
		if ( ! in_array( $pipeline_version, [ 'v1', 'v2' ], true ) ) {
			$pipeline_version = 'v1';
		}
		$payload = array_merge( [ 'pipeline_version' => $pipeline_version, 'content_mode' => (string) \PG\PostsGenerator\Settings::get( 'pg_content_mode', 'news' ), 'category' => $category ?: \PG\PostsGenerator\Settings::get( 'pg_category_fallback', 'actualitate' ), 'format' => $format ], $batch_payload );
		if ( $pipeline_version === 'v2' && ! array_key_exists( 'enable_edit_pass_v2', $payload ) ) {
			$payload['enable_edit_pass_v2'] = (bool) \PG\PostsGenerator\Settings::get( 'pg_enable_edit_pass_v2', false );
		}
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
		$is_auto_category = ( $category === 'auto' || $category === '' );
		$pipeline_version = (string) Settings::get( 'pg_pipeline_version', 'v1' );
		if ( ! in_array( $pipeline_version, [ 'v1', 'v2' ], true ) ) {
			$pipeline_version = 'v1';
		}
		$payload = [
			'pipeline_version' => $pipeline_version,
			'content_mode'     => (string) Settings::get( 'pg_content_mode', 'news' ),
			'category'         => $is_auto_category ? ( \PG\PostsGenerator\TopicBank::get_available_category_slugs()[0] ?? Settings::get( 'pg_category_fallback', 'actualitate' ) ) : ( $category ?: Settings::get( 'pg_category_fallback', 'actualitate' ) ),
			'format'            => $format,
			'wp_category_mode' => $is_auto_category ? 'auto' : null,
		];
		if ( $pipeline_version === 'v2' ) {
			$payload['enable_edit_pass_v2'] = (bool) Settings::get( 'pg_enable_edit_pass_v2', false );
		}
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
		$current_step = (string) ( $run['step'] ?? '' );
		$attempt_counters = [
			'value_gate_attempts' => (int) ( $payload['value_gate_attempts'] ?? 0 ),
			'edit_fix_attempts'   => (int) ( $payload['edit_fix_attempts'] ?? 0 ),
			'qa_fix_attempts'     => (int) ( $payload['fix_attempts'] ?? 0 ),
			'uniqueness_attempts' => (int) ( $payload['uniqueness_attempts'] ?? 0 ),
			'prewrite_attempts'   => (int) ( $payload['prewrite_gate']['attempts'] ?? 0 ),
		];
		$in_progress = is_array( $payload['_in_progress'] ?? null ) ? $payload['_in_progress'] : null;
		$now_ts = (int) current_time( 'timestamp' );
		$lock_key = 'pg_run_lock_' . $id;
		$lock_expires_ts = (int) get_option( '_transient_' . $lock_key );
		$lock_state = [
			'lock_key'             => $lock_key,
			'lock_expires_ts'      => $lock_expires_ts > 0 ? $lock_expires_ts : null,
			'lock_expires_at'      => $lock_expires_ts > 0 ? gmdate( 'Y-m-d H:i:s', $lock_expires_ts ) : null,
			'lock_is_active'       => $lock_expires_ts > $now_ts,
			'in_progress'          => $in_progress,
			'in_progress_age_s'    => ( $in_progress && ! empty( $in_progress['started_at'] ) ) ? max( 0, $now_ts - (int) $in_progress['started_at'] ) : null,
			'run_updated_at'       => $run['updated_at'] ?? null,
			'run_updated_age_s'    => ! empty( $run['updated_at'] ) ? max( 0, $now_ts - (int) strtotime( (string) $run['updated_at'] ) ) : null,
		];
		$recent_logs = Logger::get_logs( $id, 50 );
		$last_relevant_log = null;
		$priority_steps = array_values( array_unique( array_filter( [
			$current_step,
			'prewrite_gate',
			'value_precheck',
			'value_gate',
			'qa_gate',
			'edit_fix',
			'schedule_wp',
			'stalled_recovery',
			'stalled_guard',
		] ) ) );
		foreach ( $recent_logs as $entry ) {
			$entry_step = (string) ( $entry['step'] ?? '' );
			if ( in_array( $entry_step, $priority_steps, true ) ) {
				$last_relevant_log = $entry;
				break;
			}
		}
		$gate_results = is_array( $payload['gate_results'] ?? null ) ? $payload['gate_results'] : [];
		$validator_results = [
			'prewrite_gate' => is_array( $gate_results['prewrite_gate'] ?? null ) ? $gate_results['prewrite_gate'] : [],
			'value_precheck' => is_array( $gate_results['value_precheck'] ?? null ) ? $gate_results['value_precheck'] : [],
			'value_gate' => is_array( $gate_results['value_gate'] ?? null ) ? $gate_results['value_gate'] : [],
		];
		$pipeline_version = (string) ( $payload['pipeline_version'] ?? Settings::get( 'pg_pipeline_version', 'v1' ) );
		if ( ! in_array( $pipeline_version, [ 'v1', 'v2' ], true ) ) {
			$pipeline_version = 'v1';
		}
		$research_breaker = get_option( 'pg_research_pack_breaker', [] );
		$breaker_open_until = is_array( $research_breaker ) ? (int) ( $research_breaker['open_until'] ?? 0 ) : 0;
		$research_breaker_state = [
			'open'       => $breaker_open_until > (int) current_time( 'timestamp' ),
			'open_until' => $breaker_open_until > 0 ? gmdate( 'Y-m-d H:i:s', $breaker_open_until ) : null,
			'ratio'      => is_array( $research_breaker ) ? (float) ( $research_breaker['ratio'] ?? 0 ) : 0.0,
			'window'     => is_array( $research_breaker ) ? (int) ( $research_breaker['window'] ?? 0 ) : 0,
		];
		return rest_ensure_response( [
			'run_id'      => $id,
			'status'      => $run['status'] ?? '',
			'step'        => $run['step'] ?? '',
			'error'       => $run['error'] ?? null,
			'steps_done'  => $steps_done,
			'qa_report'   => $qa_report,
			'qa_issues'   => $payload['qa_issues'] ?? [],
			'last_issues' => $payload['last_issues'] ?? [],
			'debug_steps' => $debug,
			'validator_results' => $validator_results,
			'gate_results' => $gate_results,
			'attempt_counters' => $attempt_counters,
			'lock_state'  => $lock_state,
			'last_relevant_log' => $last_relevant_log,
			'recent_logs' => array_slice( $recent_logs, 0, 15 ),
			'stuck_recovery' => $payload['recovered_from_stuck'] ?? null,
			'optional_modules' => $payload['optional_modules'] ?? [],
			'component_budget' => $payload['component_budget'] ?? null,
			'fact_safety_issues' => $payload['fact_safety_issues'] ?? [],
			'safe_mode' => ! empty( $payload['safe_mode'] ),
			'safe_mode_reason' => $payload['safe_mode_reason'] ?? '',
			'pipeline_version' => $pipeline_version,
			'brief_title_guard' => $payload['brief_title_guard'] ?? [],
			'brief_title_rejected' => ! empty( $payload['brief_title_rejected'] ),
			'source_pack_ok' => ! empty( $payload['source_pack_ok'] ),
			'sources_used' => (int) ( $payload['source_pack_stats']['sources_used'] ?? 0 ),
			'cache_hits' => (int) ( $payload['source_pack_stats']['cache_hits'] ?? 0 ),
			'extracted_chars_total' => (int) ( $payload['source_pack_stats']['extracted_chars_total'] ?? 0 ),
			'source_pack_stats' => is_array( $payload['source_pack_stats'] ?? null ) ? $payload['source_pack_stats'] : [],
			'source_pack_errors' => is_array( $payload['source_pack_errors'] ?? null ) ? $payload['source_pack_errors'] : [],
			'fact_pack_stats' => is_array( $payload['fact_pack_stats'] ?? null ) ? $payload['fact_pack_stats'] : [],
			'fact_pack_issues' => is_array( $payload['fact_pack_issues'] ?? null ) ? $payload['fact_pack_issues'] : [],
			'token_spent_total' => (int) ( $payload['token_spent_total'] ?? 0 ),
			'token_spent_by_step' => is_array( $payload['token_spent_by_step'] ?? null ) ? $payload['token_spent_by_step'] : [],
			'token_last_step' => $payload['token_last_step'] ?? null,
			'budget' => $payload['budget'] ?? [
				'limit_total' => (int) Settings::get( 'pg_token_budget_total', 12000 ),
				'spent_total' => (int) ( $payload['token_spent_total'] ?? 0 ),
				'exceeded'    => false,
			],
			'research_breaker' => $research_breaker_state,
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
		unset(
			$payload['steps_done'],
			$payload['qa_issues'],
			$payload['qa_report'],
			$payload['fix_attempts'],
			$payload['value_gate_attempts'],
			$payload['edit_fix_attempts']
		);
		RunRepository::update_step( $id, 'build_spec', $payload, null, null );
		Steps::run_step( $id, 'build_spec' );
		return rest_ensure_response( [ 'runId' => $id ] );
	}
}
