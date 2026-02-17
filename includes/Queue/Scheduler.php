<?php
namespace PG\PostsGenerator\Queue;

use PG\PostsGenerator\Autopilot;
use PG\PostsGenerator\DB;
use PG\PostsGenerator\Logger;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\SignalFetcher;
use PG\PostsGenerator\Signals\TopicForge;
use PG\PostsGenerator\Signals\TopicPicker;
use PG\PostsGenerator\Signals\TopicsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Scheduler {

	const HOOK_DAILY_PLAN = 'pg_daily_plan';
	const HOOK_BACKFILL_PLAN = 'pg_backfill_plan';
	const HOOK_FINGERPRINT_BACKFILL = 'pg_fingerprint_backfill';
	const HOOK_AUTOPILOT_REFRESH = 'pg_autopilot_refresh';
	const HOOK_FETCH_SIGNALS = 'pg_fetch_signals';
	const HOOK_BUILD_CANDIDATES = 'pg_build_candidates';
	const HOOK_RUN_STEP   = 'pg_run_step';
	const CRON_EVERY_30_MIN = 'pg_every_30_minutes';
	const CRON_AUTOPILOT  = 'pg_autopilot_interval';
	const CRON_FETCH_SIGNALS = 'pg_fetch_signals_interval';
	const CRON_BUILD_CANDIDATES = 'pg_build_candidates_interval';
	const GROUP           = 'posts-generator';

	public static function init() {
		add_action( self::HOOK_DAILY_PLAN, [ __CLASS__, 'run_daily_plan' ] );
		add_action( self::HOOK_BACKFILL_PLAN, [ __CLASS__, 'run_backfill_plan' ] );
		add_action( self::HOOK_FINGERPRINT_BACKFILL, [ __CLASS__, 'run_fingerprint_backfill' ] );
		add_action( self::HOOK_AUTOPILOT_REFRESH, [ Autopilot::class, 'refresh' ] );
		add_action( self::HOOK_FETCH_SIGNALS, [ SignalFetcher::class, 'fetch_all' ] );
		add_action( self::HOOK_BUILD_CANDIDATES, [ TopicForge::class, 'forge_from_signals' ] );
		add_action( self::HOOK_RUN_STEP, [ __CLASS__, 'run_step_callback' ], 10, 2 );
		add_action( 'init', [ __CLASS__, 'maybe_progress_manual_pending_run' ], 20 );
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			add_filter( 'cron_schedules', [ __CLASS__, 'register_cron_schedules' ] );
			add_action( 'init', [ __CLASS__, 'maybe_run_cron' ] );
		}
		self::schedule_daily_plan_if_not();
		self::schedule_backfill_plan_if_not();
		self::schedule_fingerprint_backfill_if_not();
		self::schedule_autopilot_if_not();
		self::schedule_fetch_signals_if_not();
		self::schedule_build_candidates_if_not();
	}

	public static function maybe_progress_manual_pending_run() {
		// Request-driven fallback when cron/queue runner is unreliable.
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		if ( wp_doing_ajax() ) {
			return;
		}
		$lock_key = 'pg_manual_runner_fallback_lock';
		if ( ! self::acquire_manual_runner_lock( $lock_key, 15 ) ) {
			return;
		}
		try {
			$runs = RunRepository::get_all( 'pending', 25 );
			if ( ! empty( $runs ) && is_array( $runs ) ) {
				foreach ( $runs as $run ) {
					$run_id = (int) ( $run['id'] ?? 0 );
					if ( $run_id <= 0 ) {
						continue;
					}
					$mode = (string) ( $run['mode'] ?? '' );
					$scheduled_at = isset( $run['scheduled_at'] ) ? trim( (string) $run['scheduled_at'] ) : '';
					$is_manual_immediate = ( $mode === 'manual' && $scheduled_at === '' );
					if ( ! $is_manual_immediate ) {
						continue;
					}
					$step = (string) ( $run['step'] ?? '' );
					if ( $step === '' ) {
						continue;
					}
					$cooldown_key = 'pg_manual_runner_tick_' . $run_id . '_' . md5( $step );
					if ( get_transient( $cooldown_key ) ) {
						continue;
					}
					set_transient( $cooldown_key, 1, 4 );
					$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
					if ( ! empty( $payload['_in_progress'] ) ) {
						continue;
					}
					Logger::log( $run_id, 'manual_runner', 'fallback advancing step=' . $step, 'info' );
					Steps::run_step( $run_id, $step );
					// Process only one run per request.
					break;
				}
			}
		} catch ( \Throwable $e ) {
			Logger::log( 0, 'manual_runner', 'fallback error: ' . $e->getMessage(), 'warning' );
		}
		self::release_manual_runner_lock( $lock_key );
	}

	private static function acquire_manual_runner_lock( $lock_key, $stale_after_seconds = 15 ) {
		$now = time();
		$existing = (int) get_option( $lock_key, 0 );
		if ( $existing > 0 && ( $now - $existing ) < $stale_after_seconds ) {
			return false;
		}
		if ( $existing > 0 && ( $now - $existing ) >= $stale_after_seconds ) {
			delete_option( $lock_key );
		}
		return (bool) add_option( $lock_key, (string) $now, '', false );
	}

	private static function release_manual_runner_lock( $lock_key ) {
		delete_option( $lock_key );
	}

	public static function run_step_callback( $run_id, $step ) {
		// #region agent log
		$path = defined( 'WP_CONTENT_DIR' ) ? dirname( WP_CONTENT_DIR ) . '/.cursor/debug.log' : '';
		if ( $path ) {
			@file_put_contents( $path, wp_json_encode( [ 'timestamp' => (int) ( microtime( true ) * 1000 ), 'location' => 'Scheduler::run_step_callback', 'message' => 'cron_ran', 'data' => [ 'run_id' => (int) $run_id, 'step' => $step ], 'hypothesisId' => 'H1' ] ) . "\n", FILE_APPEND | LOCK_EX );
		}
		// #endregion
		try {
			Steps::run_step( (int) $run_id, $step );
		} catch ( \Throwable $e ) {
			\PG\PostsGenerator\Logger::log( (int) $run_id, 'cron_callback', 'run_step threw ' . get_class( $e ) . ': ' . $e->getMessage(), 'error' );
		}
	}

	public static function run_daily_plan() {
		if ( (bool) Settings::get( 'autopilot_enabled', true ) ) {
			$min_pool = (int) Settings::get( 'autopilot_min_active_pool', 80 );
			if ( TopicsRepository::count_active( 'active' ) < $min_pool ) {
				Logger::log( 0, 'daily_plan', 'pool_below_min running signal_fetch + topic_forge', 'info' );
				SignalFetcher::fetch_all();
				TopicForge::forge_from_signals();
			}
		}
		$now     = new \DateTime( 'now', wp_timezone() );
		$today   = $now->format( 'Y-m-d' );
		$weekday = (int) $now->format( 'N' );
		$is_weekend = $weekday >= 6;
		$times = $is_weekend ? Settings::get( 'schedule_weekend_times', [ '09:30', '14:00' ] ) : Settings::get( 'schedule_weekday_times', [ '07:45', '12:20' ] );
		$categories = \PG\PostsGenerator\TopicBank::get_available_category_slugs();
		$per_day = (int) Settings::get( 'posts_per_day', 2 );
		$slots = array_slice( $times, 0, $per_day );
		foreach ( $slots as $time ) {
			$slot_dt = $today . ' ' . $time . ':00';
			$cat = $categories[ array_rand( $categories ) ];
			$candidate = TopicPicker::pick();
			if ( ! $candidate || empty( $candidate['id'] ) ) {
				Logger::log( 0, 'daily_plan', 'skip_no_topic slot=' . $slot_dt . ' category=' . $cat, 'warning' );
				continue;
			}
			$run_id = RunRepository::create_from_candidate( (int) $candidate['id'], 'scheduled', $slot_dt );
			if ( $run_id ) {
				$due = strtotime( $slot_dt ) - 3600;
				self::schedule_step( $run_id, 'build_spec', max( time(), $due ) );
			}
		}
	}

	public static function schedule_daily_plan_if_not() {
		$time = Settings::get( 'plan_job_time', '02:30' );
		$parts = explode( ':', $time );
		$hour = (int) ( $parts[0] ?? 2 );
		$min = (int) ( $parts[1] ?? 30 );
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_DAILY_PLAN ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			$next = strtotime( "today $hour:$min" );
			if ( $next <= time() ) {
				$next = strtotime( "tomorrow $hour:$min" );
			}
			as_schedule_recurring_action( $next, DAY_IN_SECONDS, self::HOOK_DAILY_PLAN, [], self::GROUP );
		} else {
			$timestamp = strtotime( "today $hour:$min" );
			if ( $timestamp <= time() ) {
				$timestamp = strtotime( "tomorrow $hour:$min" );
			}
			if ( ! wp_next_scheduled( self::HOOK_DAILY_PLAN ) ) {
				wp_schedule_event( $timestamp, 'daily', self::HOOK_DAILY_PLAN );
			}
		}
	}

	public static function schedule_backfill_plan_if_not() {
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_BACKFILL_PLAN ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( time() + 60, 30 * MINUTE_IN_SECONDS, self::HOOK_BACKFILL_PLAN, [], self::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_BACKFILL_PLAN ) ) {
			wp_schedule_event( time() + 60, self::CRON_EVERY_30_MIN, self::HOOK_BACKFILL_PLAN );
		}
	}

	public static function schedule_fingerprint_backfill_if_not() {
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_FINGERPRINT_BACKFILL ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( time() + 120, DAY_IN_SECONDS, self::HOOK_FINGERPRINT_BACKFILL, [], self::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_FINGERPRINT_BACKFILL ) ) {
			wp_schedule_event( time() + 120, 'daily', self::HOOK_FINGERPRINT_BACKFILL );
		}
	}

	public static function schedule_autopilot_if_not() {
		$hours = max( 1, (int) Settings::get( 'autopilot_refresh_hours', 6 ) );
		$interval = $hours * HOUR_IN_SECONDS;
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_AUTOPILOT_REFRESH ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( time() + 300, $interval, self::HOOK_AUTOPILOT_REFRESH, [], self::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_AUTOPILOT_REFRESH ) ) {
			wp_schedule_event( time() + 300, self::CRON_AUTOPILOT, self::HOOK_AUTOPILOT_REFRESH );
		}
	}

	public static function schedule_fetch_signals_if_not() {
		$minutes = max( 5, (int) Settings::get( 'pg_signal_fetch_interval_minutes', 60 ) );
		$interval = $minutes * MINUTE_IN_SECONDS;
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_FETCH_SIGNALS ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( time() + 60, $interval, self::HOOK_FETCH_SIGNALS, [], self::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_FETCH_SIGNALS ) ) {
			wp_schedule_event( time() + 60, self::CRON_FETCH_SIGNALS, self::HOOK_FETCH_SIGNALS );
		}
	}

	public static function schedule_build_candidates_if_not() {
		$minutes = max( 15, (int) Settings::get( 'candidate_build_interval_minutes', 120 ) );
		$interval = $minutes * MINUTE_IN_SECONDS;
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::HOOK_BUILD_CANDIDATES ) ) {
			return;
		}
		if ( function_exists( 'as_schedule_recurring_action' ) ) {
			as_schedule_recurring_action( time() + 120, $interval, self::HOOK_BUILD_CANDIDATES, [], self::GROUP );
			return;
		}
		if ( ! wp_next_scheduled( self::HOOK_BUILD_CANDIDATES ) ) {
			wp_schedule_event( time() + 120, self::CRON_BUILD_CANDIDATES, self::HOOK_BUILD_CANDIDATES );
		}
	}

	public static function register_cron_schedules( $schedules ) {
		if ( ! isset( $schedules[ self::CRON_EVERY_30_MIN ] ) ) {
			$schedules[ self::CRON_EVERY_30_MIN ] = [
				'interval' => 30 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 30 Minutes', 'posts-generator' ),
			];
		}
		$autopilot_hours = max( 1, (int) Settings::get( 'autopilot_refresh_hours', 6 ) );
		if ( ! isset( $schedules[ self::CRON_AUTOPILOT ] ) ) {
			$schedules[ self::CRON_AUTOPILOT ] = [
				'interval' => $autopilot_hours * HOUR_IN_SECONDS,
				'display'  => sprintf( __( 'Every %d Hours (Autopilot)', 'posts-generator' ), $autopilot_hours ),
			];
		}
		$signal_minutes = max( 5, (int) Settings::get( 'pg_signal_fetch_interval_minutes', 60 ) );
		if ( ! isset( $schedules[ self::CRON_FETCH_SIGNALS ] ) ) {
			$schedules[ self::CRON_FETCH_SIGNALS ] = [
				'interval' => $signal_minutes * MINUTE_IN_SECONDS,
				'display'  => sprintf( __( 'Every %d Minutes (Signals)', 'posts-generator' ), $signal_minutes ),
			];
		}
		$candidate_minutes = max( 15, (int) Settings::get( 'candidate_build_interval_minutes', 120 ) );
		if ( ! isset( $schedules[ self::CRON_BUILD_CANDIDATES ] ) ) {
			$schedules[ self::CRON_BUILD_CANDIDATES ] = [
				'interval' => $candidate_minutes * MINUTE_IN_SECONDS,
				'display'  => sprintf( __( 'Every %d Minutes (Candidates)', 'posts-generator' ), $candidate_minutes ),
			];
		}
		return $schedules;
	}

	public static function unschedule_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_DAILY_PLAN );
			as_unschedule_all_actions( self::HOOK_BACKFILL_PLAN );
			as_unschedule_all_actions( self::HOOK_FINGERPRINT_BACKFILL );
			as_unschedule_all_actions( self::HOOK_AUTOPILOT_REFRESH );
			as_unschedule_all_actions( self::HOOK_FETCH_SIGNALS );
			as_unschedule_all_actions( self::HOOK_BUILD_CANDIDATES );
			as_unschedule_all_actions( self::HOOK_RUN_STEP );
		}
		wp_clear_scheduled_hook( self::HOOK_DAILY_PLAN );
		wp_clear_scheduled_hook( self::HOOK_BACKFILL_PLAN );
		wp_clear_scheduled_hook( self::HOOK_FINGERPRINT_BACKFILL );
		wp_clear_scheduled_hook( self::HOOK_AUTOPILOT_REFRESH );
		wp_clear_scheduled_hook( self::HOOK_FETCH_SIGNALS );
		wp_clear_scheduled_hook( self::HOOK_BUILD_CANDIDATES );
		wp_clear_scheduled_hook( self::HOOK_RUN_STEP );
	}

	public static function unschedule_run_step_actions() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK_RUN_STEP );
		}
		wp_clear_scheduled_hook( self::HOOK_RUN_STEP );
		delete_transient( 'pg_batch_in_progress' );
		delete_transient( 'pg_manual_runner_fallback_lock' );
		delete_transient( 'pg_cron_lock' );
		delete_option( 'pg_manual_runner_fallback_lock' );
	}

	public static function schedule_step( $run_id, $step, $timestamp = null ) {
		$timestamp = $timestamp ?: time();
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( $timestamp, self::HOOK_RUN_STEP, [ $run_id, $step ], self::GROUP );
		} else {
			wp_schedule_single_event( $timestamp, self::HOOK_RUN_STEP, [ $run_id, $step ] );
		}
	}

	public static function maybe_run_cron() {
		if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
			return;
		}
		if ( get_transient( 'pg_cron_lock' ) ) {
			return;
		}
		set_transient( 'pg_cron_lock', 1, 30 );
		$timestamp = wp_next_scheduled( self::HOOK_RUN_STEP );
		if ( $timestamp && $timestamp <= time() ) {
			$run_id = null;
			$step = null;
			$crons = _get_cron_array();
			foreach ( $crons as $ts => $hooks ) {
				if ( $ts > time() ) {
					break;
				}
				if ( isset( $hooks[ self::HOOK_RUN_STEP ] ) ) {
					foreach ( $hooks[ self::HOOK_RUN_STEP ] as $key => $data ) {
						$run_id = $data['args'][0] ?? null;
						$step = $data['args'][1] ?? null;
						wp_unschedule_event( $ts, self::HOOK_RUN_STEP, $data['args'] );
						break 2;
					}
				}
			}
			if ( $run_id !== null && $step !== null ) {
				Steps::run_step( (int) $run_id, $step );
			}
		}
		delete_transient( 'pg_cron_lock' );
	}

	public static function run_backfill_plan() {
		if ( (bool) Settings::get( 'autopilot_enabled', true ) ) {
			$min_pool = (int) Settings::get( 'autopilot_min_active_pool', 80 );
			if ( TopicsRepository::count_active( 'active' ) < $min_pool ) {
				Logger::log( 0, 'backfill', 'pool_below_min running signal_fetch + topic_forge', 'info' );
				SignalFetcher::fetch_all();
				TopicForge::forge_from_signals();
			}
		}
		$now = new \DateTime( 'now', wp_timezone() );
		$window_end = ( clone $now )->modify( '+24 hours' );
		$slots = self::build_slots_between( $now, $window_end );
		foreach ( $slots as $slot_dt ) {
			$slot_ts = $slot_dt->getTimestamp();
			if ( $slot_ts <= ( time() + 3600 ) ) {
				Logger::log( 0, 'backfill', 'backfill_skip_too_close slot=' . $slot_dt->format( 'Y-m-d H:i:s' ), 'info' );
				continue;
			}
			$slot_ymd_hm = $slot_dt->format( 'Y-m-d H:i' );
			if ( self::has_valid_run_for_slot( $slot_ymd_hm ) ) {
				Logger::log( 0, 'backfill', 'backfill_skip_existing slot=' . $slot_ymd_hm, 'info' );
				continue;
			}
			$categories = \PG\PostsGenerator\TopicBank::get_available_category_slugs();
			$cat = $categories[ array_rand( $categories ) ];
			$candidate = TopicPicker::pick();
			if ( ! $candidate || empty( $candidate['id'] ) ) {
				Logger::log( 0, 'backfill', 'backfill_skip_no_topic slot=' . $slot_ymd_hm . ' category=' . $cat, 'warning' );
				continue;
			}
			$slot_mysql = $slot_dt->format( 'Y-m-d H:i:s' );
			$run_id = RunRepository::create_from_candidate( (int) $candidate['id'], 'scheduled', $slot_mysql );
			if ( ! $run_id ) {
				Logger::log( 0, 'backfill', 'backfill_create_failed slot=' . $slot_ymd_hm, 'error' );
				continue;
			}
			$brief_due = $slot_ts - 3600;
			if ( $brief_due <= time() ) {
				$brief_due = time();
			}
			self::schedule_step( $run_id, 'build_spec', $brief_due );
			Logger::log( $run_id, 'backfill', 'backfill_created slot=' . $slot_mysql . ' candidate_id=' . (int) $candidate['id'], 'info' );
		}
	}

	private static function build_slots_between( \DateTime $from, \DateTime $to ) {
		$slots = [];
		$cursor = new \DateTime( $from->format( 'Y-m-d 00:00:00' ), wp_timezone() );
		$last = new \DateTime( $to->format( 'Y-m-d 23:59:59' ), wp_timezone() );
		while ( $cursor <= $last ) {
			$weekday = (int) $cursor->format( 'N' );
			$is_weekend = $weekday >= 6;
			$times = $is_weekend ? Settings::get( 'schedule_weekend_times', [ '09:30', '14:00' ] ) : Settings::get( 'schedule_weekday_times', [ '07:45', '12:20' ] );
			$per_day = (int) Settings::get( 'posts_per_day', 2 );
			$times = array_slice( (array) $times, 0, max( 0, $per_day ) );
			foreach ( $times as $time ) {
				$slot = \DateTime::createFromFormat( 'Y-m-d H:i:s', $cursor->format( 'Y-m-d' ) . ' ' . $time . ':00', wp_timezone() );
				if ( ! $slot ) {
					continue;
				}
				if ( $slot <= $from || $slot > $to ) {
					continue;
				}
				$slots[] = $slot;
			}
			$cursor->modify( '+1 day' );
		}
		usort( $slots, function( $a, $b ) {
			return $a->getTimestamp() <=> $b->getTimestamp();
		} );
		return $slots;
	}

	private static function has_valid_run_for_slot( $slot_ymd_hm ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table WHERE DATE_FORMAT(scheduled_at, '%%Y-%%m-%%d %%H:%%i') = %s AND status <> 'failed'",
			$slot_ymd_hm
		) );
		return $count > 0;
	}

	public static function run_fingerprint_backfill() {
		if ( ! class_exists( '\PG\PostsGenerator\Queue\Steps' ) ) {
			return;
		}
		$days = max( 1, (int) Settings::get( 'pg_fingerprint_backfill_days', 60 ) );
		$batch = max( 1, (int) Settings::get( 'pg_fingerprint_backfill_batch', 50 ) );
		$done = Steps::backfill_post_fingerprints( $days, $batch );
		Logger::log( 0, 'fingerprint_backfill', 'processed=' . (int) $done['processed'] . ' remaining=' . (int) $done['remaining'], 'info' );
		if ( (int) $done['remaining'] > 0 ) {
			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + 300, self::HOOK_FINGERPRINT_BACKFILL, [], self::GROUP );
			} else {
				wp_schedule_single_event( time() + 300, self::HOOK_FINGERPRINT_BACKFILL );
			}
		}
	}
}
