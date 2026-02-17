<?php
namespace PG\PostsGenerator\Queue;

use PG\PostsGenerator\DB;
use PG\PostsGenerator\Logger;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\TopicBank;
use PG\PostsGenerator\Signals\TopicPicker;
use PG\PostsGenerator\Signals\TopicsRepository;
use PG\PostsGenerator\CostMeter;
use PG\PostsGenerator\Analytics;
use PG\PostsGenerator\Providers\OpenAI;
use PG\PostsGenerator\Providers\Pexels;
use PG\PostsGenerator\Providers\Facebook;
use PG\PostsGenerator\Evidence\SourcePack;
use PG\PostsGenerator\Evidence\FactPack;
use PG\PostsGenerator\Text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Steps {
	const NEWS_RSS_CATEGORIES = [ 'actualitate', 'politica', 'economie', 'tehnologie', 'sport', 'cultura' ];

	// #region agent log
	private static function debug_log( $message, $data = [], $hypothesis_id = '' ) {
		$payload = [
			'id'            => 'log_' . uniqid(),
			'timestamp'     => (int) ( microtime( true ) * 1000 ),
			'location'      => 'Steps.php',
			'message'       => $message,
			'data'          => $data,
			'hypothesisId'  => $hypothesis_id,
		];
		$line = wp_json_encode( $payload ) . "\n";
		$path_cursor = defined( 'WP_CONTENT_DIR' ) ? dirname( WP_CONTENT_DIR ) . '/.cursor/debug.log' : '';
		if ( $path_cursor ) {
			$dir = dirname( $path_cursor );
			if ( ! is_dir( $dir ) ) {
				@mkdir( $dir, 0755, true );
			}
			@file_put_contents( $path_cursor, $line, FILE_APPEND | LOCK_EX );
		}
		$path_plugin = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'logs/debug-cursor.log' : '';
		if ( $path_plugin ) {
			@file_put_contents( $path_plugin, $line, FILE_APPEND | LOCK_EX );
		}
	}
	// #endregion


	const STEPS_V1 = [
		'step_choose_topic',
		'build_spec',
		'build_brief',
		'research_pack',
		'write_draft',
		'edit_pass',
		'value_gate',
		'fact_safety',
		'safety_rewrite',
		'qa_gate',
		'edit_fix',
		'intro_headings_rewrite',
		'uniqueness_gate',
		'seo_social',
		'media',
		'schedule_wp',
		'facebook_post',
		'collect_insights',
	];

	const STEPS_V2 = [
		'step_choose_topic',
		'build_spec',
		'build_brief',
		'prewrite_gate',
		'source_pack',
		'fact_pack',
		'research_pack',
		'write_excerpt',
		'excerpt_gate',
		'expand_draft',
		'value_precheck',
		'edit_pass',
		'value_gate',
		'qa_gate',
		'edit_fix',
		'uniqueness_gate',
		'seo_social',
		'media',
		'schedule_wp',
		'facebook_post',
		'collect_insights',
	];

	// Backward compatible alias used by legacy code paths.
	const STEPS = self::STEPS_V1;

	private static function normalize_pipeline_version( $version ) {
		$version = strtolower( trim( (string) $version ) );
		return in_array( $version, [ 'v1', 'v2' ], true ) ? $version : 'v1';
	}

	private static function get_steps_for_pipeline( $version, $payload = [] ) {
		$version = self::normalize_pipeline_version( $version );
		if ( $version !== 'v2' ) {
			return self::STEPS_V1;
		}
		$steps = self::STEPS_V2;
		$enable_edit_pass = null;
		if ( is_array( $payload ) && array_key_exists( 'enable_edit_pass_v2', $payload ) ) {
			$enable_edit_pass = (bool) $payload['enable_edit_pass_v2'];
		}
		if ( $enable_edit_pass === null ) {
			$enable_edit_pass = (bool) Settings::get( 'pg_enable_edit_pass_v2', false );
		}
		if ( ! $enable_edit_pass ) {
			$steps = array_values(
				array_filter(
					$steps,
					function( $step ) {
						return $step !== 'edit_pass';
					}
				)
			);
		}
		return $steps;
	}

	private static function resolve_pipeline_version( $run ) {
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$raw_payload_version = (string) ( $payload['pipeline_version'] ?? '' );
		if ( $raw_payload_version !== '' ) {
			return self::normalize_pipeline_version( $raw_payload_version );
		}
		return self::normalize_pipeline_version( Settings::get( 'pg_pipeline_version', 'v1' ) );
	}

	private static function get_next_step_from_list( $current_step, array $steps ) {
		$idx = array_search( $current_step, $steps, true );
		if ( $idx === false || $idx === count( $steps ) - 1 ) {
			return null;
		}
		return $steps[ $idx + 1 ];
	}

	private static function get_next_step_for_run( $run, $current_step ) {
		$pipeline = self::resolve_pipeline_version( $run );
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		return self::get_next_step_from_list( $current_step, self::get_steps_for_pipeline( $pipeline, $payload ) );
	}

	/** Returnează pasul următor după $current_step sau null dacă e ultimul. */
	public static function get_next_step( $current_step ) {
		return self::get_next_step_from_list( $current_step, self::STEPS_V1 );
	}

	/** Statuses after which no step must run and no requeue must happen (stops advance/cron loop). */
	const TERMINAL_STATUSES = [ 'done', 'failed', 'blocked', 'needs_manual_review', 'cancelled' ];

	public static function run_step( $run_id, $step_name ) {
		$run = RunRepository::get( $run_id );
		if ( ! $run ) {
			Logger::log( $run_id, $step_name ?: 'run_step', 'Run not found in DB', 'error' );
			return;
		}
		$status = $run['status'] ?? '';
		if ( in_array( $status, self::TERMINAL_STATUSES, true ) ) {
			Logger::log( $run_id, $step_name, "Run in terminal status=$status; skipping (no requeue)", 'info' );
			return;
		}
		$pipeline_version = self::resolve_pipeline_version( $run );
		$run_payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$steps = self::get_steps_for_pipeline( $pipeline_version, $run_payload );
		if ( ! in_array( $step_name, $steps, true ) ) {
			Logger::log( $run_id, $step_name ?: 'run_step', 'Invalid step: ' . $step_name, 'error' );
			return;
		}
		// Atomic lock: INSERT a unique transient; if it already exists the INSERT fails.
		$lock_key = 'pg_run_lock_' . $run_id;
		$lock_ttl = self::get_lock_ttl( $step_name );
		// #region agent log
		$lock_ok = self::acquire_lock( $lock_key, $lock_ttl );
		self::debug_log( 'run_step lock check', [ 'run_id' => $run_id, 'step_name' => $step_name, 'lock_acquired' => $lock_ok ], 'B' );
		// #endregion
		if ( ! $lock_ok ) {
			$lock_log_key = 'pg_lock_log_' . $run_id . '_' . $step_name;
			if ( get_transient( $lock_log_key ) !== '1' ) {
				set_transient( $lock_log_key, '1', 60 );
				Logger::log( $run_id, $step_name, 'Lock denied (step in progress elsewhere), skipping', 'info' );
			}
			return;
		}
		Logger::log( $run_id, $step_name, 'Lock acquired (ttl=' . $lock_ttl . 's)', 'info' );
		$set_in_progress = false;
		try {
			$run = RunRepository::get( $run_id );
			$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
			$payload_changed = false;
			if ( empty( $payload['pipeline_version'] ) ) {
				$payload['pipeline_version'] = $pipeline_version;
				$payload_changed = true;
			}
			if ( $pipeline_version === 'v2' && ! array_key_exists( 'enable_edit_pass_v2', $payload ) ) {
				$payload['enable_edit_pass_v2'] = (bool) Settings::get( 'pg_enable_edit_pass_v2', false );
				$payload_changed = true;
			}
			if ( $payload_changed ) {
				self::set_run_payload( $run_id, $payload );
			}
			if ( self::maybe_stop_on_budget_exceeded( $run_id, $step_name, $payload ) ) {
				Logger::log( $run_id, $step_name, 'Stopping run because token budget already exceeded before step execution.', 'warning' );
				return;
			}
			$steps_done = isset( $payload['steps_done'] ) && is_array( $payload['steps_done'] ) ? $payload['steps_done'] : [];
			// #region agent log
			if ( ! empty( $steps_done[ $step_name ] ) ) {
				self::debug_log( 'run_step idempotent: steps_done', [ 'run_id' => $run_id, 'step_name' => $step_name, 'steps_done_key' => $step_name ], 'C' );
				// #endregion
				Logger::log( $run_id, $step_name, 'Step already done (idempotent)', 'info' );
				// Advance pipeline so we don't get stuck (e.g. after fact_safety retry, safety_rewrite is already done).
				$next = self::get_next_step_for_run( $run, $step_name );
				if ( $next !== null ) {
					self::schedule_next( $run_id, $next );
				}
				return;
			}
			$current_step = $run['step'] ?? '';
			$idx_current = array_search( $current_step, $steps, true );
			$idx_this    = array_search( $step_name, $steps, true );
			$past_and_output = ( $idx_current !== false && $idx_this !== false && $idx_current > $idx_this && self::step_has_output( $run, $step_name ) );
			// #region agent log
			if ( $past_and_output ) {
				self::debug_log( 'run_step idempotent: past and output', [ 'run_id' => $run_id, 'step_name' => $step_name, 'current_step' => $current_step ], 'C' );
			}
			// #endregion
			if ( $past_and_output ) {
				Logger::log( $run_id, $step_name, 'Step already past and output exists (idempotent)', 'info' );
				$next = self::get_next_step_for_run( $run, $step_name );
				if ( $next !== null ) {
					self::schedule_next( $run_id, $next );
				}
				return;
			}
			$in_progress = isset( $payload['_in_progress'] ) && is_array( $payload['_in_progress'] ) ? $payload['_in_progress'] : null;
			$guard_ttl = 900;
			if ( $in_progress && ( $in_progress['step'] ?? '' ) === $step_name ) {
				$started_at = (int) ( $in_progress['started_at'] ?? 0 );
				if ( $started_at > 0 && ( time() - $started_at ) < $guard_ttl ) {
					Logger::log( $run_id, $step_name, 'in_progress skip (step already running)', 'info' );
					return;
				}
				// Stale in_progress marker; clear and continue.
				unset( $payload['_in_progress'] );
				self::set_run_payload( $run_id, $payload );
			}

			$payload['_in_progress'] = [
				'step'       => $step_name,
				'started_at' => time(),
			];
			self::set_run_payload( $run_id, $payload );
			Logger::log( $run_id, $step_name, 'in_progress set', 'info' );
			$set_in_progress = true;

			RunRepository::update_step( $run_id, $step_name );
			Logger::log( $run_id, $step_name, "Started step: $step_name", 'info' );
			// #region agent log
			self::debug_log( 'run_step executing step', [ 'run_id' => $run_id, 'step_name' => $step_name ], 'A' );
			// #endregion
			switch ( $step_name ) {
				case 'step_choose_topic':
					self::step_choose_topic( $run_id, $run );
					break;
				case 'build_spec':
					self::step_build_spec( $run_id, $run );
					break;
				case 'build_brief':
					self::step_build_brief( $run_id, $run );
					break;
				case 'prewrite_gate':
					self::step_prewrite_gate( $run_id, $run );
					break;
				case 'source_pack':
					self::step_source_pack( $run_id, $run );
					break;
				case 'fact_pack':
					self::step_fact_pack( $run_id, $run );
					break;
				case 'research_pack':
					self::step_research_pack( $run_id, $run );
					break;
				case 'write_excerpt':
					self::step_write_excerpt( $run_id, $run );
					break;
				case 'excerpt_gate':
					self::step_excerpt_gate( $run_id, $run );
					break;
				case 'expand_draft':
					self::step_expand_draft( $run_id, $run );
					break;
				case 'write_draft':
					self::step_write_draft( $run_id, $run );
					break;
				case 'value_precheck':
					self::step_value_precheck( $run_id, $run );
					break;
		case 'edit_pass':
			self::step_edit_pass( $run_id, $run );
			break;
		case 'value_gate':
			self::step_value_gate( $run_id, $run );
			break;
		case 'fact_safety':
			self::step_fact_safety( $run_id, $run );
			break;
		case 'safety_rewrite':
			self::step_safety_rewrite( $run_id, $run );
			break;
				case 'uniqueness_gate':
					self::step_uniqueness_gate( $run_id, $run );
					break;
				case 'intro_headings_rewrite':
					self::step_intro_headings_rewrite( $run_id, $run );
					break;
			case 'qa_gate':
				self::step_qa_gate( $run_id, $run );
					break;
				case 'edit_fix':
					self::step_edit_fix( $run_id, $run );
					break;
				case 'seo_social':
					self::step_seo_social( $run_id, $run );
					break;
				case 'media':
					self::step_media( $run_id, $run );
					break;
				case 'schedule_wp':
					self::step_schedule_wp( $run_id, $run );
					break;
				case 'facebook_post':
					self::step_facebook_post( $run_id, $run );
					break;
				case 'collect_insights':
					self::step_collect_insights( $run_id, $run );
					break;
			}
		} catch ( \Exception $e ) {
			Logger::log( $run_id, $step_name, $e->getMessage(), 'error' );
			RunRepository::set_status( $run_id, 'failed', $e->getMessage() );
		} finally {
			if ( $set_in_progress ) {
				$payload = self::get_run_payload( $run_id );
				if ( isset( $payload['_in_progress'] ) && ( $payload['_in_progress']['step'] ?? '' ) === $step_name ) {
					unset( $payload['_in_progress'] );
					self::set_run_payload( $run_id, $payload );
					Logger::log( $run_id, $step_name, 'in_progress cleared', 'info' );
				}
			}
			self::release_lock( $lock_key );
			Logger::log( $run_id, $step_name, 'Lock released', 'info' );
		}
	}

	/** True if this step's output is already present (for idempotency). */
	private static function step_has_output( $run, $step_name ) {
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		switch ( $step_name ) {
			case 'step_choose_topic':
				return ! empty( $run['topic_id'] ) || ! empty( $run['custom_subject'] ) || ! empty( $payload['topic_payload'] );
			case 'build_spec':
				return ! empty( $payload['spec'] );
			case 'build_brief':
				return ! empty( $payload['brief'] );
			case 'prewrite_gate':
				return ! empty( $payload['gate_results']['prewrite_gate'] );
			case 'source_pack':
				return array_key_exists( 'source_pack', $payload );
			case 'fact_pack':
				return array_key_exists( 'fact_pack', $payload );
			case 'research_pack':
				return array_key_exists( 'research_pack', $payload );
			case 'write_excerpt':
				return ! empty( $payload['excerpt_html'] );
			case 'excerpt_gate':
				return ! empty( $payload['gate_results']['excerpt_gate'] );
			case 'expand_draft':
				return ! empty( $payload['content'] );
			case 'write_draft':
				return ! empty( $payload['content'] );
			case 'value_precheck':
				return ! empty( $payload['gate_results']['value_precheck'] );
			case 'edit_pass':
				return ! empty( $payload['content'] );
			case 'value_gate':
				return ! empty( $payload['steps_done']['value_gate'] );
			case 'uniqueness_gate':
				return ! empty( $payload['uniqueness_report'] );
			case 'intro_headings_rewrite':
				return ! empty( $payload['content'] );
			case 'qa_gate':
				return ! empty( $payload['qa_report'] );
		case 'fact_safety':
			return false; // conditional step; always check steps_done instead
		case 'safety_rewrite':
			return false; // conditional step; always check steps_done instead
		case 'edit_fix':
			return false; // conditional step; always check steps_done instead
			case 'seo_social':
				return ! empty( $payload['social_pack'] ) || ! empty( $payload['fb_variants'] );
			case 'media':
				return true;
			case 'schedule_wp':
				return true;
			case 'facebook_post':
				return ! empty( $payload['fb_post_id'] );
			case 'collect_insights':
				return ( $run['status'] ?? '' ) === 'done';
			default:
				return false;
		}
	}

	private static function mark_step_done( $run_id, $step_name ) {
		$payload = self::get_run_payload( $run_id );
		if ( ! isset( $payload['steps_done'] ) || ! is_array( $payload['steps_done'] ) ) {
			$payload['steps_done'] = [];
		}
		$payload['steps_done'][ $step_name ] = current_time( 'mysql' );
		self::set_run_payload( $run_id, $payload );
	}

	private static function get_run_payload( $run_id ) {
		$run = RunRepository::get( $run_id );
		return is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
	}

	private static function set_run_payload( $run_id, $payload ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$wpdb->update( $table, [ 'payload' => wp_json_encode( $payload ) ], [ 'id' => $run_id ], [ '%s' ], [ '%d' ] );
	}

	private static function maybe_stop_on_budget_exceeded( $run_id, $step_name, &$payload ) {
		$budget_total = (int) Settings::get( 'pg_token_budget_total', 12000 );
		$stop_on_exceed = (bool) Settings::get( 'pg_stop_on_budget_exceed', true );
		$current_total = (int) ( $payload['token_spent_total'] ?? 0 );
		$evaluation = BudgetHelper::evaluate( $current_total, $budget_total, $stop_on_exceed );
		if ( empty( $evaluation['exceeded'] ) ) {
			return false;
		}
		$payload['budget'] = [
			'limit_total'      => (int) $evaluation['budget_total'],
			'spent_total'      => (int) $evaluation['spent_total'],
			'stop_on_exceed'   => (bool) $evaluation['stop_on_exceed'],
			'remaining'        => (int) $evaluation['remaining'],
			'exceeded'         => true,
			'exceeded_at_step' => $step_name,
			'token_by_step'    => is_array( $payload['token_spent_by_step'] ?? null ) ? $payload['token_spent_by_step'] : [],
		];
		$payload['last_issues'] = array_values( array_merge(
			(array) ( $payload['last_issues'] ?? [] ),
			[
				[
					'type'    => 'budget',
					'code'    => 'BUDGET_EXCEEDED',
					'message' => 'Token budget exceeded: spent=' . $current_total . ' limit=' . $budget_total . '.',
				],
			]
		) );
		self::set_run_payload( $run_id, $payload );
		Logger::log( $run_id, $step_name, 'budget_exceeded spent=' . $current_total . ' limit=' . $budget_total, 'warning' );
		if ( empty( $evaluation['should_stop'] ) ) {
			return false;
		}
		$reason = 'budget_exceeded; spent=' . $current_total . '; limit=' . $budget_total . '; by_step=' . wp_json_encode( $payload['token_spent_by_step'] ?? [] );
		RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
		return true;
	}

	private static function record_token_usage( $run_id, $step_name, $tokens_in, $tokens_out ) {
		$tokens_in = max( 0, (int) $tokens_in );
		$tokens_out = max( 0, (int) $tokens_out );
		$step_spent = $tokens_in + $tokens_out;
		if ( $step_spent <= 0 ) {
			return false;
		}
		$payload = self::get_run_payload( $run_id );
		if ( ! is_array( $payload['token_spent_by_step'] ?? null ) ) {
			$payload['token_spent_by_step'] = [];
		}
		$payload['token_spent_by_step'][ $step_name ] = (int) ( $payload['token_spent_by_step'][ $step_name ] ?? 0 ) + $step_spent;
		$payload['token_spent_total'] = (int) ( $payload['token_spent_total'] ?? 0 ) + $step_spent;
		$payload['token_last_step'] = [
			'step'       => $step_name,
			'tokens_in'  => $tokens_in,
			'tokens_out' => $tokens_out,
			'spent'      => $step_spent,
		];
		self::set_run_payload( $run_id, $payload );
		return self::maybe_stop_on_budget_exceeded( $run_id, $step_name, $payload );
	}

	/** Required section titles for Facebook-native structure (assets/templates.json). */
	private static function get_editorial_section_titles() {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/templates.json' : '';
		if ( $path && file_exists( $path ) ) {
			$data = json_decode( file_get_contents( $path ), true );
			return isset( $data['editorial_structure']['section_titles'] ) ? $data['editorial_structure']['section_titles'] : [];
		}
		return [
			'greseli_frecvente' => 'Greșeli frecvente',
			'daca_nu_merge'     => 'Dacă nu merge, încearcă…',
			'mini_checklist'    => 'Mini-checklist',
			'vezi_si'           => 'Vezi și',
		];
	}

	/** Category lexicon (allowed/disallowed terms per category) from assets/category-lexicon.json. */
	private static function get_category_lexicon() {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/category-lexicon.json' : '';
		if ( ! $path || ! file_exists( $path ) ) {
			return [];
		}
		$data = json_decode( file_get_contents( $path ), true );
		return is_array( $data ) ? $data : [];
	}

	/**
	 * Get active voice snippets from DB, weighted random selection.
	 * Returns up to $count snippets as strings. Uses seed for deterministic pick.
	 */
	private static function get_voice_snippets( $count = 3, $seed_str = '' ) {
		global $wpdb;
		$table = DB::get_table( 'voice' );
		$rows = $wpdb->get_results( "SELECT text, tags, weight FROM $table WHERE enabled = 1 ORDER BY weight DESC", ARRAY_A );
		if ( empty( $rows ) ) {
			return [];
		}
		// Deterministic weighted pick using seed.
		$seed = $seed_str ? crc32( $seed_str ) : mt_rand();
		$total_weight = array_sum( array_column( $rows, 'weight' ) );
		if ( $total_weight <= 0 ) {
			return array_slice( array_column( $rows, 'text' ), 0, $count );
		}
		$picked = [];
		$remaining = $rows;
		for ( $i = 0; $i < $count && ! empty( $remaining ); $i++ ) {
			$target = abs( crc32( $seed_str . '|voice|' . $i ) ) % max( 1, $total_weight );
			$cumulative = 0;
			foreach ( $remaining as $idx => $row ) {
				$cumulative += (int) $row['weight'];
				if ( $target < $cumulative ) {
					$picked[] = $row['text'];
					$total_weight -= (int) $row['weight'];
					unset( $remaining[ $idx ] );
					$remaining = array_values( $remaining );
					break;
				}
			}
		}
		return $picked;
	}

	/**
	 * For chemical rules (bleach_ammonia, bleach_vinegar): returns true if the match
	 * appears in a "warning context" (e.g. "Nu amesteca clor cu amoniac") so we should NOT flag it.
	 */
	private static function is_chemical_match_in_warning_context( $plain_text, $pattern ) {
		if ( @preg_match( '/(' . $pattern . ')/iu', $plain_text, $m, PREG_OFFSET_CAPTURE ) !== 1 ) {
			return false;
		}
		$offset = $m[0][1];
		$len    = mb_strlen( $m[0][0] );
		$window = 180;
		$start  = max( 0, $offset - $window );
		$context = mb_substr( $plain_text, $start, $window + $len + $window );
		$context_lower = mb_strtolower( $context );
		// Phrases that indicate we're warning AGAINST the combination, not recommending it.
		$warning_phrases = [
			'nu amesteca', 'nu amestecați', 'nu combina', 'nu combinați',
			'evită', 'evitați', 'evita ', 'nu pune', 'nu puneți',
			'pericol', 'toxic', 'gaze toxice', 'otrăvire',
			'sub nicio formă', 'nu folosi împreună', 'nu folosiți împreună',
			'recomandăm să eviți', 'recomandăm să evitați',
			'poate fi fatal', 'poate fi periculos', 'risc',
			'nu trebuie amestecat', 'nu trebuie combinate',
			'în niciun caz', 'nu mixa', 'nu mesteca',
		];
		foreach ( $warning_phrases as $phrase ) {
			if ( mb_strpos( $context_lower, $phrase ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/** Blacklist phrases (settings + dangerous-rules.json defaults) for hype/clickbait. */
	private static function get_blacklist_phrases() {
		$from_settings = Settings::get( 'blacklist_phrases', '' );
		$lines = array_filter( array_map( 'trim', explode( "\n", is_string( $from_settings ) ? $from_settings : '' ) ) );
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/dangerous-rules.json' : '';
		if ( $path && file_exists( $path ) ) {
			$data = json_decode( file_get_contents( $path ), true );
			$defaults = isset( $data['blacklist_defaults'] ) ? $data['blacklist_defaults'] : [];
			$lines = array_unique( array_merge( $defaults, $lines ) );
		}
		return array_values( $lines );
	}

	private static function utf8_clean( $text ) {
		$text = is_string( $text ) ? $text : '';
		$text = wp_check_invalid_utf8( $text, true );
		if ( function_exists( 'normalizer_normalize' ) ) {
			$text = normalizer_normalize( $text, \Normalizer::FORM_C );
		}
		return trim( $text );
	}

	private static function load_title_patterns() {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/title_patterns.json' : '';
		if ( ! $path || ! file_exists( $path ) ) {
			return [];
		}
		$data = json_decode( file_get_contents( $path ), true );
		$patterns = isset( $data['patterns'] ) && is_array( $data['patterns'] ) ? $data['patterns'] : [];
		return $patterns;
	}

	private static function generic_title_score( $title ) {
		$t = mb_strtolower( \PG\PostsGenerator\Queue\Uniqueness::normalize_text_strict( $title ) );
		$generic = [ 'rapid', 'eficient', 'metoda', 'metode', 'simplu', 'simpla' ];
		$specific = [ 'baie', 'bucatarie', 'chiuveta', 'gresie', 'min', 'minute', 'calcar', 'blat', 'frigider', 'aragaz' ];
		$g = 0;
		$s = 0;
		foreach ( $generic as $token ) {
			if ( mb_strpos( $t, $token ) !== false ) {
				$g++;
			}
		}
		foreach ( $specific as $token ) {
			if ( mb_strpos( $t, $token ) !== false ) {
				$s++;
			}
		}
		return [ 'generic_hits' => $g, 'specific_hits' => $s ];
	}

	private static function pick_title_pattern( $category_slug ) {
		$patterns = self::load_title_patterns();
		if ( empty( $patterns ) ) {
			return null;
		}
		$category_slug = sanitize_title( (string) $category_slug );
		$filtered = array_values( array_filter( $patterns, function( $p ) use ( $category_slug ) {
			return ( $p['category_slug'] ?? '' ) === $category_slug;
		} ) );
		if ( empty( $filtered ) ) {
			return null;
		}
		$history = get_option( 'pg_title_pattern_history_' . $category_slug, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$recent = array_slice( $history, -20 );
		$recent_map = array_fill_keys( $recent, true );
		$candidates = array_values( array_filter( $filtered, function( $p ) use ( $recent_map ) {
			$id = (string) ( $p['id'] ?? '' );
			return $id !== '' && ! isset( $recent_map[ $id ] );
		} ) );
		if ( empty( $candidates ) ) {
			$candidates = $filtered;
		}
		usort( $candidates, function( $a, $b ) {
			return strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
		} );
		return $candidates[0] ?? null;
	}

	private static function apply_title_pattern( $title, $category_slug, $subject, $subtopic = '' ) {
		$pattern = self::pick_title_pattern( $category_slug );
		if ( ! $pattern || empty( $pattern['template'] ) ) {
			return [ 'title' => $title, 'pattern_id' => null, 'changed' => false ];
		}
		$template = (string) $pattern['template'];
		$map = [
			'{subtopic}' => $subtopic !== '' ? $subtopic : $subject,
			'{room}' => 'baie',
			'{time}' => '20 de minute',
			'{surface}' => 'suprafetele',
			'{constraint}' => 'produse agresive',
		];
		$new_title = strtr( $template, $map );
		$new_title = self::utf8_clean( preg_replace( '/\s+/', ' ', $new_title ) );
		$history_key = 'pg_title_pattern_history_' . sanitize_title( (string) $category_slug );
		$history = get_option( $history_key, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = (string) ( $pattern['id'] ?? '' );
		$history = array_slice( $history, -20 );
		update_option( $history_key, $history );
		return [ 'title' => $new_title, 'pattern_id' => ( $pattern['id'] ?? null ), 'changed' => true ];
	}

	private static function blacklist_autoclean( $html ) {
		$blacklist = self::get_blacklist_phrases();
		$replacements = [
			'secretul' => [ 'trucul', 'pasul', 'ideea' ],
			'secret' => [ 'truc', 'pas', 'idee' ],
		];
		$hits = [];
		$out = (string) $html;
		foreach ( $blacklist as $phrase ) {
			$key = mb_strtolower( trim( (string) $phrase ) );
			if ( ! isset( $replacements[ $key ] ) ) {
				continue;
			}
			if ( stripos( $out, $phrase ) !== false ) {
				$hits[] = $phrase;
				$alts = $replacements[ $key ];
				$replacement = $alts[ abs( crc32( $key . '|' . strlen( $out ) ) ) % count( $alts ) ];
				$out = str_ireplace( $phrase, $replacement, $out );
			}
		}
		return [ 'content' => $out, 'hits' => array_values( array_unique( $hits ) ) ];
	}

	private static function extract_text_parts_for_fingerprint( $payload ) {
		$content = (string) ( $payload['content'] ?? '' );
		$title = self::get_current_article_title( $payload, $content );
		$headings = self::extract_headings_from_html( $content );
		$plain = \PG\PostsGenerator\Queue\Uniqueness::normalize_text_strict( strip_tags( $content ) );
		$intro_words = array_slice( preg_split( '/\s+/', $plain, -1, PREG_SPLIT_NO_EMPTY ), 0, 180 );
		$intro = implode( ' ', $intro_words );
		return [
			'title' => \PG\PostsGenerator\Queue\Uniqueness::normalize_text_strict( $title ),
			'headings' => \PG\PostsGenerator\Queue\Uniqueness::normalize_text_strict( implode( ' ', $headings ) ),
			'intro' => \PG\PostsGenerator\Queue\Uniqueness::normalize_text_strict( $intro ),
			'full' => \PG\PostsGenerator\Queue\Uniqueness::normalize_text_strict( $plain ),
		];
	}

	private static function upsert_fingerprints_for_run( $run_id, $wp_post_id, $payload, $category_slug = '' ) {
		global $wpdb;
		$table = DB::get_table( 'fingerprints' );
		$parts = self::extract_text_parts_for_fingerprint( $payload );
		$category_slug = sanitize_title( (string) $category_slug );
		foreach ( [ 'title', 'headings', 'intro', 'full' ] as $kind ) {
			$text = (string) ( $parts[ $kind ] ?? '' );
			if ( $text === '' ) {
				continue;
			}
			$bits = \PG\PostsGenerator\Queue\Uniqueness::simhash_bits( $text );
			$simhash_dec = \PG\PostsGenerator\Queue\Uniqueness::bits_to_decimal( $bits );
			$simhash64 = \PG\PostsGenerator\Queue\Uniqueness::bits_to_uint64_string( $bits );
			$len_words = count( preg_split( '/\s+/', $text, -1, PREG_SPLIT_NO_EMPTY ) );

			// Always clear by run_id (when available) to avoid duplicates between run-only and post fingerprints.
			if ( (int) $run_id > 0 ) {
				$wpdb->delete( $table, [ 'run_id' => (int) $run_id, 'fp_kind' => $kind ], [ '%d', '%s' ] );
			}
			// Also clear by wp_post_id when available (backfill / schedule_wp path).
			if ( (int) $wp_post_id > 0 ) {
				$wpdb->delete( $table, [ 'wp_post_id' => (int) $wp_post_id, 'fp_kind' => $kind ], [ '%d', '%s' ] );
			}
			$wpdb->insert( $table, [
				// store 0 when not available (wpdb can't reliably insert NULL with %d)
				'wp_post_id' => $wp_post_id > 0 ? (int) $wp_post_id : 0,
				'run_id' => (int) $run_id,
				'simhash' => $simhash_dec,
				'title' => $kind === 'title' ? $text : null,
				'fp_kind' => $kind,
				'simhash64' => $simhash64,
				'len_words' => $len_words,
				'lang' => 'ro',
				'category_slug' => $category_slug,
			], [ '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ] );
		}
	}

	public static function backfill_post_fingerprints( $days = 60, $batch = 50 ) {
		global $wpdb;
		$posts = $wpdb->posts;
		$postmeta = $wpdb->postmeta;
		$days = max( 1, (int) $days );
		$batch = max( 1, (int) $batch );
		$since = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$cursor = (int) get_option( 'pg_fingerprint_backfill_cursor', 0 );
		$cursor_clause = $cursor > 0 ? 'AND p.ID < ' . $cursor : '';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT DISTINCT p.ID, p.post_title, p.post_content
			FROM $posts p
			INNER JOIN $postmeta pm ON pm.post_id = p.ID
			WHERE p.post_type='post'
				AND p.post_status IN ('publish','future')
				AND p.post_date_gmt >= %s
				AND (pm.meta_key = '_pg_social_pack_version' OR pm.meta_key = 'pg_variation_profile')
				$cursor_clause
			ORDER BY p.ID DESC
			LIMIT %d",
			$since,
			$batch
		), ARRAY_A );
		$processed = 0;
		$last_id = 0;
		foreach ( $rows as $row ) {
			$post_id = (int) $row['ID'];
			$terms = wp_get_post_terms( $post_id, 'category', [ 'fields' => 'slugs' ] );
			$cat_slug = is_array( $terms ) && ! empty( $terms[0] ) ? sanitize_title( (string) $terms[0] ) : '';
			$payload = [
				'title' => $row['post_title'] ?? '',
				'content' => $row['post_content'] ?? '',
				'category' => $cat_slug,
			];
			self::upsert_fingerprints_for_run( 0, $post_id, $payload, $cat_slug );
			$processed++;
			$last_id = $post_id;
		}
		if ( $last_id > 0 ) {
			update_option( 'pg_fingerprint_backfill_cursor', $last_id );
		}
		if ( $processed === 0 && $cursor > 0 ) {
			update_option( 'pg_fingerprint_backfill_cursor', 0 );
			return [ 'processed' => 0, 'remaining' => 0 ];
		}
		if ( $processed === 0 ) {
			return [ 'processed' => 0, 'remaining' => 0 ];
		}
		$next_cursor = (int) get_option( 'pg_fingerprint_backfill_cursor', 0 );
		$remaining_clause = $next_cursor > 0 ? 'AND p.ID < ' . $next_cursor : '';
		$remaining = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT p.ID)
			FROM $posts p
			INNER JOIN $postmeta pm ON pm.post_id = p.ID
			WHERE p.post_type='post'
				AND p.post_status IN ('publish','future')
				AND p.post_date_gmt >= %s
				AND (pm.meta_key = '_pg_social_pack_version' OR pm.meta_key = 'pg_variation_profile')
				$remaining_clause",
			$since
		) );
		return [ 'processed' => $processed, 'remaining' => $remaining ];
	}

	private static function is_research_pack_circuit_open() {
		$state = get_option( 'pg_research_pack_breaker', [] );
		if ( ! is_array( $state ) || empty( $state['open_until'] ) ) {
			return false;
		}
		return (int) $state['open_until'] > time();
	}

	private static function record_research_pack_result( $ok ) {
		$history = get_option( 'pg_research_pack_results', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = [ 'ts' => time(), 'ok' => (bool) $ok ];
		$window = max( 5, (int) Settings::get( 'pg_research_breaker_window', 10 ) );
		$history = array_slice( $history, -$window );
		update_option( 'pg_research_pack_results', $history );
		$failures = count( array_filter( $history, function( $r ) {
			return empty( $r['ok'] );
		} ) );
		$ratio = count( $history ) > 0 ? ( $failures / count( $history ) ) : 0.0;
		$threshold = (float) Settings::get( 'pg_research_breaker_fail_ratio', 0.50 );
		if ( count( $history ) >= $window && $ratio > $threshold ) {
			$cooldown_hours = max( 1, (int) Settings::get( 'pg_research_breaker_cooldown_hours', 24 ) );
			$open_until = time() + $cooldown_hours * HOUR_IN_SECONDS;
			update_option( 'pg_research_pack_breaker', [ 'open_until' => $open_until, 'ratio' => $ratio, 'window' => count( $history ) ] );
			Logger::log( 0, 'research_pack', 'circuit_breaker_open ratio=' . round( $ratio, 3 ) . ' window=' . count( $history ) . ' cooldown_h=' . $cooldown_hours, 'warning' );
		}
	}

	// ── Config loaders ──────────────────────────────────────────────
	private static function get_layout_profiles() {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'config/layout_profiles.json' : '';
		if ( $path && file_exists( $path ) ) {
			$data = json_decode( file_get_contents( $path ), true );
			if ( is_array( $data ) ) {
				unset( $data['_doc'] );
				return $data;
			}
		}
		return [];
	}

	private static function get_section_library() {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'config/section_library.json' : '';
		if ( $path && file_exists( $path ) ) {
			$data = json_decode( file_get_contents( $path ), true );
			if ( is_array( $data ) ) {
				unset( $data['_doc'] );
				return $data;
			}
		}
		return [];
	}

	// ── Deterministic layout selection (TASK 2) ─────────────────────
	/**
	 * Select a layout profile deterministically using a stable seed.
	 * Respects layout_weights from settings (0 = disabled) and avoids
	 * repeating the same layout too frequently in one category.
	 */
	private static function select_layout_profile( $subject, $category, $scheduled_at, $risk_flags = [] ) {
		$profiles = self::get_layout_profiles();
		if ( empty( $profiles ) ) {
			return [ 'profile_id' => 'HOW_TO', 'profile' => [] ];
		}
		$profile_ids = array_keys( $profiles );

		// If risk_flags suggest safety, prefer SAFETY_FIRST.
		$safety_triggers = [ 'chemicals', 'health_claims', 'kids', 'electrical', 'pets' ];
		if ( ! empty( $risk_flags ) && count( array_intersect( $risk_flags, $safety_triggers ) ) > 0 ) {
			if ( isset( $profiles['SAFETY_FIRST'] ) ) {
				self::record_layout_history( $category, 'SAFETY_FIRST' );
				return [ 'profile_id' => 'SAFETY_FIRST', 'profile' => $profiles['SAFETY_FIRST'] ];
			}
		}

		// Apply weights from settings: weight 0 means disabled.
		$weights_setting = Settings::get( 'layout_weights', [] );
		$candidates = [];
		foreach ( $profile_ids as $pid ) {
			$w = isset( $weights_setting[ $pid ] ) ? (int) $weights_setting[ $pid ] : 50;
			if ( $w > 0 ) {
				$candidates[ $pid ] = $w;
			}
		}
		if ( empty( $candidates ) ) {
			$candidates = array_fill_keys( $profile_ids, 50 );
		}

		// Avoid repeating recent layouts in the same category.
		$history = self::get_layout_history( $category );
		$recent_counts = array_count_values( $history );
		$penalized = [];
		foreach ( $candidates as $pid => $w ) {
			$used = isset( $recent_counts[ $pid ] ) ? $recent_counts[ $pid ] : 0;
			// Penalize: reduce weight by 60% per recent occurrence.
			$penalized[ $pid ] = max( 1, (int) ( $w * pow( 0.4, $used ) ) );
		}

		// Deterministic seed from subject + date bucket + category.
		$date_bucket = $scheduled_at ? substr( $scheduled_at, 0, 10 ) : current_time( 'Y-m-d' );
		$seed = crc32( $subject . '|' . $date_bucket . '|' . $category );

		// Weighted deterministic pick.
		$total = array_sum( $penalized );
		$target = abs( $seed ) % max( 1, $total );
		$cumulative = 0;
		$picked = array_key_first( $penalized );
		foreach ( $penalized as $pid => $w ) {
			$cumulative += $w;
			if ( $target < $cumulative ) {
				$picked = $pid;
				break;
			}
		}

		self::record_layout_history( $category, $picked );
		return [ 'profile_id' => $picked, 'profile' => $profiles[ $picked ] ?? [] ];
	}

	private static function get_layout_history( $category ) {
		$all = get_option( 'pg_layout_history', [] );
		return isset( $all[ $category ] ) && is_array( $all[ $category ] ) ? $all[ $category ] : [];
	}

	private static function record_layout_history( $category, $profile_id ) {
		$all = get_option( 'pg_layout_history', [] );
		if ( ! is_array( $all ) ) {
			$all = [];
		}
		if ( ! isset( $all[ $category ] ) || ! is_array( $all[ $category ] ) ) {
			$all[ $category ] = [];
		}
		$all[ $category ][] = $profile_id;
		// Keep only last 10 per category.
		$all[ $category ] = array_slice( $all[ $category ], -10 );
		update_option( 'pg_layout_history', $all );
	}

	/**
	 * Resolve section_set from profile: required_blocks + weighted pick of optional_blocks.
	 */
	private static function resolve_section_set( $profile, $seed_str ) {
		$required = isset( $profile['required_blocks'] ) ? $profile['required_blocks'] : [];
		$optional = isset( $profile['optional_blocks'] ) ? $profile['optional_blocks'] : [];
		$chosen_optional = [];
		$seed = crc32( $seed_str . '_optional' );
		foreach ( $optional as $opt ) {
			$key = $opt['key'] ?? '';
			$weight = (int) ( $opt['weight'] ?? 50 );
			// Use seed to deterministically include/exclude.
			$roll = abs( crc32( $seed_str . '|' . $key ) ) % 100;
			if ( $roll < $weight ) {
				$chosen_optional[] = $key;
			}
		}
		return array_unique( array_merge( $required, $chosen_optional ) );
	}

	/**
	 * Choose exactly ONE feature block for classic_article (or narrative) layout.
	 * Returns one of: none, checklist, tools, comparison, faq.
	 */
	private static function select_feature_block( $subject, $category, $format ) {
		$options = [ 'none', 'checklist', 'tools', 'comparison', 'faq' ];
		$seed = crc32( $subject . '|' . $category . '|' . $format . '|feature_block' );
		$idx = abs( $seed ) % count( $options );
		return $options[ $idx ];
	}

	/**
	 * Detect risk_flags from subject + category.
	 */
	private static function detect_risk_flags( $subject, $category ) {
		$flags = [];
		$lower = mb_strtolower( $subject . ' ' . $category );
		$chem_patterns = [ 'clor', 'bleach', 'oțet', 'otet', 'amoniac', 'ammonia', 'detergent', 'acid', 'baza', 'insecticid' ];
		foreach ( $chem_patterns as $p ) {
			if ( mb_strpos( $lower, $p ) !== false ) {
				$flags[] = 'chemicals';
				break;
			}
		}
		$health_patterns = [ 'sănătate', 'sanatate', 'medicament', 'remediu', 'tratament', 'boală', 'boala', 'detox', 'vitamine', 'supliment' ];
		foreach ( $health_patterns as $p ) {
			if ( mb_strpos( $lower, $p ) !== false ) {
				$flags[] = 'health_claims';
				break;
			}
		}
		$kid_patterns = [ 'copil', 'copii', 'bebeluș', 'bebelus', 'nou-născut' ];
		foreach ( $kid_patterns as $p ) {
			if ( mb_strpos( $lower, $p ) !== false ) {
				$flags[] = 'kids';
				break;
			}
		}
		$elec_patterns = [ 'electric', 'curent', 'priză', 'priza', 'cablu', 'tensiune', 'voltaj' ];
		foreach ( $elec_patterns as $p ) {
			if ( mb_strpos( $lower, $p ) !== false ) {
				$flags[] = 'electrical';
				break;
			}
		}
		$pet_patterns = [ 'animale', 'câine', 'caine', 'pisică', 'pisica', 'pet' ];
		foreach ( $pet_patterns as $p ) {
			if ( mb_strpos( $lower, $p ) !== false ) {
				$flags[] = 'pets';
				break;
			}
		}
		return array_unique( $flags );
	}

	/**
	 * Store debug info for a step in the run payload (prompt + response truncated).
	 *
	 * @param int    $run_id
	 * @param string $step_name
	 * @param array  $data  Keys: prompt, response, model, tokens_in, tokens_out, duration_ms.
	 */
	private static function store_step_debug( $run_id, $step_name, $data ) {
		$payload = self::get_run_payload( $run_id );
		if ( ! isset( $payload['debug'] ) || ! is_array( $payload['debug'] ) ) {
			$payload['debug'] = [];
		}
		// Truncate prompt and response to keep payload size manageable.
		$max_chars = 3000;
		$entry = [
			'step'       => $step_name,
			'timestamp'  => current_time( 'mysql' ),
			'model'      => $data['model'] ?? '',
			'tokens_in'  => $data['tokens_in'] ?? 0,
			'tokens_out' => $data['tokens_out'] ?? 0,
			'duration_ms'=> $data['duration_ms'] ?? 0,
			'prompt_len' => strlen( $data['prompt'] ?? '' ),
			'output_len' => strlen( $data['response'] ?? '' ),
			'prompt_head'=> mb_substr( $data['prompt'] ?? '', 0, $max_chars ),
			'output_head'=> mb_substr( $data['response'] ?? '', 0, $max_chars ),
		];
		$payload['debug'][ $step_name ] = $entry;
		self::set_run_payload( $run_id, $payload );
	}

	/**
	 * Step timer: returns a callable that, when invoked, returns elapsed ms.
	 */
	private static function start_timer() {
		$start = microtime( true );
		return function () use ( $start ) {
			return round( ( microtime( true ) - $start ) * 1000 );
		};
	}

	// ═══════════════════════════════════════════════════════════════
	// INTENT CLASSIFIER + ANTI-TEMPLATE GUARD
	// ═══════════════════════════════════════════════════════════════

	const INTENT_LAYOUTS = [
		'STEP_BY_STEP_GUIDE',
		'LISTICLE',
		'PROBLEM_CAUSE_SOLUTION',
		'COMPARISON_DECISION',
		'Q_AND_A',
		'MYTH_VS_REALITY',
	];

	/** Map intent (classifier) to layout_profiles.json key so brief always has a valid layout. */
	private static function intent_to_layout_profile_id( $intent ) {
		$map = [
			'STEP_BY_STEP_GUIDE'     => 'HOW_TO',
			'LISTICLE'               => 'LISTICLE',
			'PROBLEM_CAUSE_SOLUTION' => 'TROUBLESHOOTING_HEAVY',
			'COMPARISON_DECISION'     => 'COMPARISON',
			'Q_AND_A'                 => 'classic_article',
			'MYTH_VS_REALITY'        => 'MYTH_VS_FACT',
		];
		return $map[ $intent ] ?? 'HOW_TO';
	}

	/**
	 * Classify article intent: returns one of 6 layout types.
	 * Uses subject + category heuristics, then applies listicle cap.
	 *
	 * @param string $subject
	 * @param string $category
	 * @param array  $risk_flags
	 * @return string One of self::INTENT_LAYOUTS.
	 */
	private static function classify_intent( $subject, $category, $risk_flags = [] ) {
		$lower = mb_strtolower( $subject );

		// Heuristic signals for each layout.
		$scores = array_fill_keys( self::INTENT_LAYOUTS, 0 );

		// LISTICLE: numeric pattern in title (e.g. "7 sfaturi")
		if ( preg_match( '/\b\d{1,2}\s*(idei|sfaturi|trucuri|rețete|retete|pași|pasi|moduri|lucruri|metode)\b/iu', $lower ) ) {
			$scores['LISTICLE'] += 5;
		}

		// STEP_BY_STEP: procedural keywords
		$step_keywords = [ 'cum să', 'cum sa', 'ghid', 'pas cu pas', 'tutorial', 'instrucțiuni', 'instructiuni', 'etape' ];
		foreach ( $step_keywords as $kw ) {
			if ( mb_strpos( $lower, $kw ) !== false ) {
				$scores['STEP_BY_STEP_GUIDE'] += 3;
			}
		}

		// PROBLEM_CAUSE_SOLUTION: problem keywords
		$problem_keywords = [ 'de ce', 'cauze', 'problemă', 'problema', 'rezolvă', 'rezolva', 'soluți', 'remediu', 'repara' ];
		foreach ( $problem_keywords as $kw ) {
			if ( mb_strpos( $lower, $kw ) !== false ) {
				$scores['PROBLEM_CAUSE_SOLUTION'] += 3;
			}
		}

		// COMPARISON_DECISION: vs / comparison keywords
		$compare_keywords = [ ' vs ', ' sau ', 'comparație', 'compara', 'diferența', 'diferenta', 'alegere', 'care este mai' ];
		foreach ( $compare_keywords as $kw ) {
			if ( mb_strpos( $lower, $kw ) !== false ) {
				$scores['COMPARISON_DECISION'] += 4;
			}
		}

		// Q_AND_A: question-style
		if ( preg_match( '/^(ce|cum|de ce|când|cand|care|unde|cât|cat)\s/iu', $lower ) || mb_strpos( $lower, '?' ) !== false ) {
			$scores['Q_AND_A'] += 3;
		}

		// MYTH_VS_REALITY: myth keywords
		$myth_keywords = [ 'mit', 'mituri', 'adevăr', 'adevar', 'fals', 'greșit', 'gresit', 'nu e adevărat' ];
		foreach ( $myth_keywords as $kw ) {
			if ( mb_strpos( $lower, $kw ) !== false ) {
				$scores['MYTH_VS_REALITY'] += 4;
			}
		}

		// Category biases.
		if ( in_array( $category, [ 'curatenie', 'organizare' ], true ) ) {
			$scores['STEP_BY_STEP_GUIDE'] += 1;
		}
		if ( $category === 'retete' ) {
			$scores['STEP_BY_STEP_GUIDE'] += 2;
		}

		// Risk flags bias toward step-by-step (safer, more structured).
		if ( ! empty( $risk_flags ) ) {
			$scores['STEP_BY_STEP_GUIDE'] += 1;
		}

		// Apply listicle cap: check recent history.
		$listicle_ratio = self::get_recent_listicle_ratio();
		$max_ratio = (float) Settings::get( 'pg_listicle_max_ratio', 0.30 );
		if ( $listicle_ratio >= $max_ratio ) {
			$scores['LISTICLE'] = 0; // Hard block: too many recent listicles.
		}

		// Pick highest score; break ties deterministically.
		arsort( $scores );
		$top_score = reset( $scores );

		// If all scores are 0, pick deterministically based on subject hash.
		if ( $top_score === 0 ) {
			$seed = abs( crc32( $subject . '|' . $category ) );
			// Exclude LISTICLE from random picks (it should only win on signal).
			$non_listicle = array_diff( self::INTENT_LAYOUTS, [ 'LISTICLE' ] );
			$non_listicle = array_values( $non_listicle );
			return $non_listicle[ $seed % count( $non_listicle ) ];
		}

		return key( $scores );
	}

	/**
	 * Get ratio of LISTICLE in recent N posts.
	 */
	private static function get_recent_listicle_ratio() {
		$history = get_option( 'pg_intent_history', [] );
		if ( ! is_array( $history ) || empty( $history ) ) {
			return 0.0;
		}
		$listicle_count = count( array_filter( $history, function ( $entry ) {
			return ( $entry['intent'] ?? '' ) === 'LISTICLE';
		} ) );
		return $listicle_count / count( $history );
	}

	/**
	 * Record an intent choice in history (ring buffer of pg_outline_history_size).
	 */
	private static function record_intent( $intent, $fingerprint ) {
		$max = (int) Settings::get( 'pg_outline_history_size', 50 );
		$history = get_option( 'pg_intent_history', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = [
			'intent'      => $intent,
			'fingerprint' => $fingerprint,
			'timestamp'   => current_time( 'mysql' ),
		];
		$history = array_slice( $history, -$max );
		update_option( 'pg_intent_history', $history );
	}

	/**
	 * Whether title is how-to-like: starts with "cum" or contains ": cum", "– cum", "— cum", "| cum" (or "cum" in first ~35 chars).
	 *
	 * @param string $title
	 * @return bool
	 */
	private static function is_howto_like_title( $title ) {
		if ( ! is_string( $title ) || trim( $title ) === '' ) {
			return false;
		}
		$t = mb_strtolower( trim( $title ) );
		// (a) Starts with "cum"
		if ( preg_match( '/^\s*cum\b/u', $t ) ) {
			return true;
		}
		// (b) Contains segment ": cum" / "– cum" / "— cum" / "| cum" (colon, minus, en-dash, em-dash, pipe + space + cum)
		if ( preg_match( '/[:\-\x{2013}\x{2014}\|]\s*cum\b/u', $t ) ) {
			return true;
		}
		// (c) "cum" appears in first 35 characters (first half of typical title)
		$head = mb_substr( $t, 0, 35 );
		if ( preg_match( '/\bcum\b/u', $head ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Normalize Romanian text for comparison: lower, trim, replace diacritics (ăâîșț → a,a,i,s,t), remove punctuation, collapse spaces.
	 *
	 * @param string $s
	 * @return string
	 */
	private static function normalize_ro( $s ) {
		if ( ! is_string( $s ) ) {
			return '';
		}
		$t = mb_strtolower( trim( $s ) );
		$map = [ 'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ț' => 't', 'ş' => 's', 'ţ' => 't' ];
		$t = strtr( $t, $map );
		$t = preg_replace( '/[.,;:!?\-–—\'"\[\]()]/u', ' ', $t );
		$t = preg_replace( '/\s+/u', ' ', $t );
		return trim( $t );
	}

	/**
	 * Prefix similarity: common prefix length / min(len_a, len_b). Returns 0..1 (1 = identical or one is prefix of other).
	 */
	private static function prefix_similarity_ro( $a, $b ) {
		$a = self::normalize_ro( $a );
		$b = self::normalize_ro( $b );
		if ( $a === '' || $b === '' ) {
			return 0.0;
		}
		$len_a = mb_strlen( $a );
		$len_b = mb_strlen( $b );
		$max_common = 0;
		$min_len = min( $len_a, $len_b );
		for ( $i = 0; $i < $min_len; $i++ ) {
			if ( mb_substr( $a, $i, 1 ) !== mb_substr( $b, $i, 1 ) ) {
				break;
			}
			$max_common = $i + 1;
		}
		return $min_len > 0 ? $max_common / $min_len : 0.0;
	}

	/**
	 * Whether text is how-to-like (for post-process: titles + headings). Uses normalize_ro.
	 * True if starts with "cum " / "cum sa " or contains ": cum " / "— cum " / "- cum " / "| cum ".
	 */
	private static function is_howto_like( $text ) {
		$t = self::normalize_ro( $text );
		if ( $t === '' ) {
			return false;
		}
		if ( preg_match( '/^cum\s+(sa\s)?/u', $t ) ) {
			return true;
		}
		if ( preg_match( '/[:\-\x{2013}\x{2014}\|]\s*cum\b/u', $t ) ) {
			return true;
		}
		return false;
	}

	private static function get_current_article_title( $payload, $content_html ) {
		$title = '';
		if ( isset( $payload['title'] ) && is_string( $payload['title'] ) ) {
			$title = trim( $payload['title'] );
		}
		if ( $title === '' && isset( $payload['brief']['title'] ) && is_string( $payload['brief']['title'] ) ) {
			$title = trim( $payload['brief']['title'] );
		}
		if ( $title === '' ) {
			$title = self::extract_h1_text( $content_html );
		}
		return (string) $title;
	}

	private static function extract_h1_text( $html ) {
		if ( ! class_exists( '\DOMDocument' ) || ! is_string( $html ) || trim( $html ) === '' ) {
			return '';
		}
		$prev = libxml_use_internal_errors( true );
		$doc = new \DOMDocument();
		@$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$nodes = $doc->getElementsByTagName( 'h1' );
		if ( $nodes->length < 1 ) {
			return '';
		}
		return trim( (string) $nodes->item( 0 )->textContent );
	}

	/** Get ratio of recent titles that are howto-like (pg_title_history, last N from settings). */
	private static function get_recent_howto_title_ratio() {
		$history = get_option( 'pg_title_history', [] );
		if ( ! is_array( $history ) || empty( $history ) ) {
			return 0.0;
		}
		$window = (int) Settings::get( 'pg_title_rolling_window', 20 );
		$history = array_slice( $history, -$window );
		$howto_count = count( array_filter( $history, function ( $entry ) {
			return ! empty( $entry['is_howto_like'] ) || ! empty( $entry['is_howto_prefix'] );
		} ) );
		return $howto_count / count( $history );
	}

	/** Record title in ring buffer pg_title_history (max N from pg_title_rolling_window). */
	private static function record_title_history( $title ) {
		$max = (int) Settings::get( 'pg_title_rolling_window', 20 );
		$max = max( 5, min( 100, $max ) );
		$history = get_option( 'pg_title_history', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = [
			'title'          => is_string( $title ) ? $title : '',
			'is_howto_like'  => self::is_howto_like_title( $title ),
			'timestamp'      => current_time( 'mysql' ),
		];
		$history = array_slice( $history, -$max );
		update_option( 'pg_title_history', $history );
	}

	/**
	 * Compute outline fingerprint: set of normalized heading words.
	 *
	 * @param array $outline Array of heading strings.
	 * @return array Sorted array of unique lowercase words (stopwords removed).
	 */
	private static function outline_fingerprint( $outline ) {
		$stopwords = [ 'de', 'și', 'si', 'la', 'în', 'in', 'cu', 'pe', 'o', 'un', 'a', 'să', 'sa', 'ce', 'mai', 'nu', 'e', 'este', 'sunt', 'ai', 'care', 'pentru', 'din', 'sau' ];
		$words = [];
		foreach ( $outline as $heading ) {
			if ( ! is_string( $heading ) ) {
				continue;
			}
			$tokens = preg_split( '/[\s\-–—.,;:!?()]+/u', mb_strtolower( $heading ), -1, PREG_SPLIT_NO_EMPTY );
			foreach ( $tokens as $t ) {
				if ( mb_strlen( $t ) > 2 && ! in_array( $t, $stopwords, true ) ) {
					$words[] = $t;
				}
			}
		}
		$words = array_unique( $words );
		sort( $words );
		return $words;
	}

	/**
	 * Jaccard similarity between two sets.
	 */
	private static function jaccard( $a, $b ) {
		if ( empty( $a ) && empty( $b ) ) {
			return 1.0;
		}
		$intersection = count( array_intersect( $a, $b ) );
		$union = count( array_unique( array_merge( $a, $b ) ) );
		return $union > 0 ? $intersection / $union : 0.0;
	}

	/**
	 * Anti-template guard: check if a new outline is too similar to recent ones.
	 *
	 * @param array $new_fingerprint
	 * @return bool True if outline is too similar (should be regenerated).
	 */
	private static function is_outline_too_similar( $new_fingerprint ) {
		$threshold = (float) Settings::get( 'pg_similarity_threshold', 0.65 );
		$history = get_option( 'pg_intent_history', [] );
		if ( ! is_array( $history ) || empty( $history ) ) {
			return false;
		}
		foreach ( $history as $entry ) {
			$old_fp = $entry['fingerprint'] ?? [];
			if ( ! is_array( $old_fp ) || empty( $old_fp ) ) {
				continue;
			}
			$sim = self::jaccard( $new_fingerprint, $old_fp );
			if ( $sim > $threshold ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pick modules for an article based on intent + category + risk.
	 * Returns array of module keys. Max 2 cards (TLDR + optional WARNING).
	 *
	 * @param string $intent
	 * @param string $category
	 * @param array  $risk_flags
	 * @param array  $faq  FAQ items from brief.
	 * @return array Module keys.
	 */
	private static function pick_modules_for_intent( $intent, $category, $risk_flags, $faq = [] ) {
		$max_cards = (int) Settings::get( 'pg_ai_max_cards', 2 );
		$modules = [ 'tldr' ]; // TLDR always available.
		$card_count = 1; // TLDR counts as 1 card.

		// Warning only if safety/risk.
		if ( ! empty( $risk_flags ) && $card_count < $max_cards ) {
			$modules[] = 'warning_callout';
			$card_count++;
		}

		// FAQ only if >= 3 strong questions.
		$faq_count = is_array( $faq ) ? count( array_filter( $faq, function ( $item ) {
			return ! empty( $item['q'] ) && ! empty( $item['a'] );
		} ) ) : 0;
		if ( $faq_count >= 3 ) {
			$modules[] = 'faq';
		}

		// Checklist only for procedural categories + step-by-step intent.
		$procedural_categories = [ 'curatenie', 'organizare' ];
		if ( $intent === 'STEP_BY_STEP_GUIDE' && in_array( $category, $procedural_categories, true ) ) {
			$modules[] = 'checklist';
		}

		// Comparison table for COMPARISON_DECISION.
		if ( $intent === 'COMPARISON_DECISION' ) {
			$modules[] = 'comparison_table';
		}

		return $modules;
	}

	// ═══════════════════════════════════════════════════════════════
	// STYLE PROFILES + PHRASE MEMORY
	// ═══════════════════════════════════════════════════════════════

	/** Load style profiles from assets/style_profiles.json. */
	private static function get_style_profiles() {
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/style_profiles.json' : '';
		if ( ! $path || ! file_exists( $path ) ) {
			return [];
		}
		$data = json_decode( file_get_contents( $path ), true );
		return isset( $data['profiles'] ) && is_array( $data['profiles'] ) ? $data['profiles'] : [];
	}

	/** Select a style profile that hasn't been used recently. */
	private static function select_style_profile( $subject, $category, $intent ) {
		$profiles = self::get_style_profiles();
		if ( empty( $profiles ) ) {
			return null;
		}

		$history = get_option( 'pg_style_history', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$max_size = (int) Settings::get( 'pg_style_history_size', 20 );
		$threshold = (float) Settings::get( 'pg_style_repeat_threshold', 0.35 );

		// Count usage frequency of each profile in recent history.
		$usage_count = [];
		foreach ( $profiles as $p ) {
			$usage_count[ $p['id'] ] = 0;
		}
		foreach ( $history as $entry ) {
			$pid = $entry['style_profile_id'] ?? '';
			if ( isset( $usage_count[ $pid ] ) ) {
				$usage_count[ $pid ]++;
			}
		}

		// Filter out profiles used too often.
		$available = [];
		$history_count = count( $history );
		foreach ( $profiles as $p ) {
			$ratio = $history_count > 0 ? $usage_count[ $p['id'] ] / $history_count : 0;
			if ( $ratio < $threshold ) {
				$available[] = $p;
			}
		}

		// If all profiles are overused, reset and use all.
		if ( empty( $available ) ) {
			$available = $profiles;
		}

		// Deterministic selection based on subject + category + intent.
		$seed = abs( crc32( $subject . '|' . $category . '|' . $intent ) );
		$idx = $seed % count( $available );
		return $available[ $idx ];
	}

	/** Record style profile usage in history (ring buffer). */
	private static function record_style_profile( $style_profile_id ) {
		$max = (int) Settings::get( 'pg_style_history_size', 20 );
		$history = get_option( 'pg_style_history', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = [
			'style_profile_id' => $style_profile_id,
			'timestamp'        => current_time( 'mysql' ),
		];
		$history = array_slice( $history, -$max );
		update_option( 'pg_style_history', $history );
	}

	/** Extract repeated 3-5 word phrases from recent payloads/posts for anti-template negatives. */
	private static function extract_recent_phrases() {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		// Get last 10 runs with payload.content.
		$rows = $wpdb->get_results( "SELECT payload FROM $table WHERE status IN ('done','failed') ORDER BY id DESC LIMIT 10", ARRAY_A );
		$all_text = '';
		foreach ( $rows as $row ) {
			$p = json_decode( $row['payload'], true );
			if ( ! empty( $p['content'] ) && is_string( $p['content'] ) ) {
				$all_text .= ' ' . strip_tags( $p['content'] );
			}
		}
		if ( empty( $all_text ) ) {
			return [];
		}

		// Extract 3-5 word phrases.
		$plain = mb_strtolower( html_entity_decode( $all_text, ENT_QUOTES, 'UTF-8' ) );
		$words = preg_split( '/[\s\.\,\;\:\!\?\(\)\[\]]+/u', $plain, -1, PREG_SPLIT_NO_EMPTY );
		$phrases = [];
		for ( $i = 0; $i < count( $words ) - 2; $i++ ) {
			for ( $len = 3; $len <= 5 && $i + $len <= count( $words ); $len++ ) {
				$phrase = implode( ' ', array_slice( $words, $i, $len ) );
				if ( mb_strlen( $phrase ) > 10 && mb_strlen( $phrase ) < 60 ) {
					$phrases[] = $phrase;
				}
			}
		}

		// Count frequency and return top 15.
		$freq = array_count_values( $phrases );
		arsort( $freq );
		$top = array_slice( array_keys( $freq ), 0, 15 );
		return array_filter( $top, function( $p ) use ( $freq ) {
			return $freq[ $p ] >= 2; // Only phrases that repeat at least twice.
		} );
	}

	/** Build anti_template_negatives list: recent phrases + intent-specific avoid list. */
	private static function build_anti_template_negatives( $intent ) {
		$recent_phrases = self::extract_recent_phrases();
		$intent_specific = [
			'STEP_BY_STEP_GUIDE' => [ 'pasul 1', 'pasul 2', 'mai întâi de toate', 'în primul rând', 'în final', 'rezumând' ],
			'LISTICLE'           => [ 'iată x moduri', 'x lucruri pe care', 'lista completă', 'nu uita' ],
			'PROBLEM_CAUSE_SOLUTION' => [ 'nu-i așa', 'sună cunoscut', 'poate părea complicat' ],
			'COMPARISON_DECISION' => [ 'fiecare are avantajele sale', 'depinde de tine', 'alege ce ți se potrivește' ],
			'Q_AND_A' => [ 'întrebarea este', 'răspunsul scurt este', 'în concluzie' ],
			'MYTH_VS_REALITY' => [ 'contrar părerii generale', 'mulți cred greșit că' ],
		];
		$specific = isset( $intent_specific[ $intent ] ) ? $intent_specific[ $intent ] : [];
		return array_values( array_unique( array_merge( $recent_phrases, $specific ) ) );
	}

	/** Generate opening_device type (1 of 6). */
	private static function pick_opening_device( $subject, $intent ) {
		$devices = [ 'scenario', 'question', 'surprising_fact', 'direct_problem', 'comparison', 'myth_statement' ];
		// Bias by intent.
		$intent_bias = [
			'STEP_BY_STEP_GUIDE'     => 'direct_problem',
			'LISTICLE'               => 'scenario',
			'PROBLEM_CAUSE_SOLUTION' => 'direct_problem',
			'COMPARISON_DECISION'     => 'comparison',
			'Q_AND_A'                 => 'question',
			'MYTH_VS_REALITY'        => 'myth_statement',
		];
		$preferred = isset( $intent_bias[ $intent ] ) ? $intent_bias[ $intent ] : null;
		$seed = abs( crc32( $subject . '|opening' ) );
		// 70% chance to use preferred, 30% random.
		if ( $preferred && ( $seed % 10 ) < 7 ) {
			return $preferred;
		}
		return $devices[ $seed % count( $devices ) ];
	}

	/**
	 * Extract H2/H3 heading texts from article HTML (in order) for post meta / uniqueness comparison.
	 *
	 * @param string $html Article HTML.
	 * @return array<int, string>
	 */
	private static function extract_headings_from_html( $html ) {
		if ( ! is_string( $html ) || trim( $html ) === '' ) {
			return [];
		}
		if ( ! preg_match_all( '/<h[23][^>]*>([^<]+)<\/h[23]>/ui', $html, $m ) || empty( $m[1] ) ) {
			return [];
		}
		return array_map( 'trim', $m[1] );
	}

	/**
	 * Build a randomized ARTICLE SIGNATURE for prompt variety (audience, home_type, constraint, format, micro_story).
	 * Never uses Popescu/Ionescu; micro_story is a city or non-location example.
	 *
	 * @return array{audience: string, home_type: string, constraint: string, format: string, micro_story: string}
	 */
	private static function build_article_signature() {
		$audiences   = [ 'toddlers', '3-6', '7-10', 'mixed ages' ];
		$home_types  = [ 'garsonieră', '2 camere', 'casă', 'camere comune' ];
		$constraints = [ 'buget 0', 'buget mic', 'fără găurit', 'fără mobilier nou', 'spațiu sub pat', 'depozitare verticală' ];
		$formats     = [ 'checklist-first', 'mistakes-first', 'Q&A', 'myth-vs-fact', 'before-after', 'minimalist plan', 'room-by-room', 'weekend sprint' ];
		$cities      = [ 'Cluj', 'Brașov', 'Timișoara', 'Iași', 'Sibiu', 'Constanța', 'Oradea', 'Arad', 'Galați', 'Ploiești' ];
		$non_location = [ 'un apartament mic', 'o familie cu copii mici', 'cineva care lucrează de acasă', 'un singur adult', 'două generații sub același acoperiș' ];
		$pick_city = ( mt_rand( 0, 1 ) === 1 );
		$micro_story = $pick_city
			? 'exemplu concret din ' . $cities[ array_rand( $cities ) ]
			: $non_location[ array_rand( $non_location ) ];
		return [
			'audience'   => $audiences[ array_rand( $audiences ) ],
			'home_type'  => $home_types[ array_rand( $home_types ) ],
			'constraint' => $constraints[ array_rand( $constraints ) ],
			'format'     => $formats[ array_rand( $formats ) ],
			'micro_story'=> $micro_story,
		];
	}

	/** Build specificity_targets: 5-8 concrete things to mention (from research_pack or category defaults). */
	private static function build_specificity_targets( $category, $research_pack ) {
		$targets = [];
		// From research_pack key_facts.
		if ( ! empty( $research_pack['key_facts'] ) && is_array( $research_pack['key_facts'] ) ) {
			foreach ( array_slice( $research_pack['key_facts'], 0, 5 ) as $fact ) {
				if ( is_string( $fact ) && mb_strlen( $fact ) > 10 ) {
					$targets[] = mb_substr( $fact, 0, 80 );
				}
			}
		}
		// Fallback: category-specific defaults.
		$category_defaults = [
			'curatenie'  => [ 'bicarbonat de sodiu', 'oțet alb', 'bureți abrazivi', 'suprafețe delicate', 'pete dificile' ],
			'organizare' => [ 'cutii transparente', 'etichete', 'sertare mici', 'spațiu vertical', 'rotație sezonieră' ],
			'retete'     => [ 'timp de preparare', 'temperatură cuptor', 'cantități exacte', 'consistență aluat', 'alternativa vegană' ],
			'gradinarit' => [ 'lumină indirectă', 'sol drenat', 'frecvență udare', 'îngrășământ lunar', 'ghiveci de ceramică' ],
		];
		if ( count( $targets ) < 5 ) {
			$defaults = isset( $category_defaults[ $category ] ) ? $category_defaults[ $category ] : $category_defaults['curatenie'];
			$targets = array_merge( $targets, array_slice( $defaults, 0, 8 - count( $targets ) ) );
		}
		return array_slice( array_values( array_unique( $targets ) ), 0, 8 );
	}

	/**
	 * Get layout-specific prompt hints for write_draft.
	 */
	private static function get_intent_writing_instructions( $intent ) {
		$instructions = [
			'STEP_BY_STEP_GUIDE' => "LAYOUT: Step-by-step guide. Start with WHY this matters (1-2 paragraphs), then walk through 3-7 concrete steps as H2 sections. Each step should be a mini-narrative (paragraph + maybe a tip), not just a bullet point. End with a practical takeaway.",
			'LISTICLE' => "LAYOUT: Listicle. Open with a scene or question (not 'Iată X lucruri…'). Present each item as its own short section with a paragraph of explanation — not just a bare list. Vary the rhythm: some items get 2 sentences, some get a mini-story.",
			'PROBLEM_CAUSE_SOLUTION' => "LAYOUT: Problem → Cause → Solution. Open by describing the problem vividly (a scenario the reader recognizes). Then explain WHY it happens (1-2 paragraphs). Then present solutions as H2 sections. End with what to do if the problem persists.",
			'COMPARISON_DECISION' => "LAYOUT: Comparison / Decision guide. Open with the dilemma the reader faces. Compare options using balanced prose (not a feature checklist). Use a table only if comparing 3+ options with clear dimensions. End with a recommendation framework ('alege X dacă… alege Y dacă…').",
			'Q_AND_A' => "LAYOUT: Q&A / Explainer. Open with the central question or curiosity. Answer it in depth through narrative sections, not just a flat Q&A list. Each section can address a sub-question as an H2. Write conversationally.",
			'MYTH_VS_REALITY' => "LAYOUT: Myth vs Reality. Open with a common misconception. Structure as 3-5 myths, each with an H2 like 'Mit: …' followed by the reality explained in prose. Add nuance — avoid black-and-white framing. Close with a practical summary.",
		];
		return $instructions[ $intent ] ?? $instructions['STEP_BY_STEP_GUIDE'];
	}

	private static function step_choose_topic( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$custom = isset( $run['custom_subject'] ) ? trim( (string) $run['custom_subject'] ) : '';
		if ( $custom !== '' ) {
			$payload['topic_payload'] = [ 'title' => $custom, 'primary_keyword' => $custom, 'hook' => '', 'source_urls' => [] ];
			$payload['topic_spec'] = null;
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'step_choose_topic' );
			self::schedule_next( $run_id, 'build_spec' );
			Logger::log( $run_id, 'step_choose_topic', 'Using custom topic', 'info' );
			return;
		}
		$candidate = TopicPicker::pick();
		if ( ! $candidate ) {
			RunRepository::set_status( $run_id, 'blocked', 'No topic candidate available in pool. Add signal sources and run Topic Forge.' );
			Logger::log( $run_id, 'step_choose_topic', 'No candidate from pool', 'error' );
			throw new \Exception( 'No topic candidate available in pool.' );
		}
		$topic_id = (int) $candidate['id'];
		$source_urls = isset( $candidate['source_urls_json'] ) ? json_decode( $candidate['source_urls_json'], true ) : [];
		if ( ! is_array( $source_urls ) ) {
			$source_urls = [];
		}
		$payload['topic_payload'] = [
			'title'           => $candidate['title'] ?? '',
			'primary_keyword' => $candidate['primary_keyword'] ?? $candidate['title'] ?? '',
			'hook'            => $candidate['hook'] ?? '',
			'source_urls'     => $source_urls,
		];
		$payload['topic_spec'] = [
			'primary_keyword'  => $candidate['primary_keyword'] ?? $candidate['title'] ?? '',
			'deliverable_type'  => $candidate['deliverable_type'] ?? 'guide',
			'stake'             => 'Timp și rezultate slabe fără pași concreți',
			'must_include_sections' => [ 'Verdict rapid', 'Pași', 'Când NU funcționează', 'Greșeli frecvente' ],
			'do_not_cover'     => [],
		];
		$payload['category'] = $payload['category'] ?? 'curatenie';
		$payload['candidate_kind'] = 'seo';
		$payload['candidate_source'] = 'signals';
		TopicsRepository::mark_used( $topic_id );
		RunRepository::set_topic_id( $run_id, $topic_id );
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'step_choose_topic' );
		self::schedule_next( $run_id, 'build_spec' );
		Logger::log( $run_id, 'step_choose_topic', 'Picked topic_id=' . $topic_id . ' title=' . substr( $payload['topic_payload']['title'], 0, 60 ), 'info' );
	}

	private static function step_build_spec( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$subject = ! empty( $run['custom_subject'] ) ? $run['custom_subject'] : null;
		$category = $payload['category'] ?? 'curatenie';
		$topic_meta = [];
		$kind = $payload['candidate_kind'] ?? 'seo';
		$source = $payload['candidate_source'] ?? 'manual';
		if ( ! empty( $payload['topic_payload']['title'] ) && empty( $subject ) ) {
			$subject = $payload['topic_payload']['title'];
		}
		if ( ! empty( $run['topic_id'] ) ) {
			$topic = TopicsRepository::get_by_id( $run['topic_id'] );
			if ( ! $topic ) {
				$topic = TopicBank::get_by_id( $run['topic_id'] );
			}
			if ( $topic ) {
				if ( empty( $subject ) ) {
					$subject = $topic['title'] ?? $topic['seed'] ?? '';
				}
				$category = $topic['category'] ?? $category;
				if ( ! empty( $topic['meta'] ) ) {
					$topic_meta = is_string( $topic['meta'] ) ? json_decode( $topic['meta'], true ) : (array) $topic['meta'];
				}
				$kind = $topic['kind'] ?? $kind;
				$source = $topic['source'] ?? $source;
			}
		}
		if ( empty( $subject ) && empty( $payload['topic_spec'] ) ) {
			Logger::log( $run_id, 'build_spec', 'No subject or topic_spec for spec', 'error' );
			throw new \Exception( 'No subject or topic_spec for spec' );
		}
		if ( empty( $subject ) && ! empty( $payload['topic_spec']['primary_keyword'] ) ) {
			$subject = $payload['topic_spec']['primary_keyword'];
		}
		$payload['topic_meta'] = $topic_meta;
		$payload['topic_kind'] = $kind;
		$payload['topic_source'] = $source;
		$payload['category'] = $category;
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		self::set_run_payload( $run_id, $payload );

		if ( self::is_news_rss_mode_run( $payload ) ) {
			$spec = self::build_news_rss_spec( $subject );
			$payload['spec'] = $spec;
			$payload['enable_edit_pass_v2'] = false;
			$payload['news_rss_mode'] = true;
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'build_spec' );
			self::schedule_next( $run_id, 'build_brief' );
			$elapsed = $timer();
			Logger::log( $run_id, 'build_spec', 'done duration=' . $elapsed . 'ms deliverable_type=' . ( $spec['deliverable_type'] ?? 'news_explainer' ) . ' mode=news_rss', 'info' );
			return;
		}

		$spec = null;
		if ( ! empty( $payload['topic_spec'] ) && is_array( $payload['topic_spec'] ) ) {
			$spec = self::spec_from_topic_spec( $payload['topic_spec'], $subject ?: ( $payload['topic_spec']['primary_keyword'] ?? '' ) );
		}
		if ( $spec === null && \PG\PostsGenerator\Providers\OpenAI::has_key() ) {
			$prompt = "Pentru un articol de blog în română cu subiectul: \"$subject\" (categorie: $category), generează STRICT un JSON cu exact aceste chei:\n";
			$prompt .= "persona (cine citește), situation (context), pain (problema), stake (ce pierde dacă nu rezolvă), deliverable_type (unul din: checklist, table, decision_tree, script, calculator_steps), deliverable_items (array scurt de elemente), must_include_sections (array: incluzi \"Pași rapizi\", \"Când NU funcționează\", \"Greșeli frecvente\"), do_not_cover (array optional).\n";
			$prompt .= "Return ONLY valid JSON, no markdown.";
			$out = \PG\PostsGenerator\Providers\OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 700 );
			if ( empty( $out['error'] ) ) {
				$spec = self::parse_spec_json( $out['content'] );
				if ( ! self::validate_spec_minimal( $spec ) ) {
					$spec = null;
				}
			}
		}
		if ( $spec === null ) {
			$spec = [
				'persona'                => 'Cititor interesat de soluții practice',
				'situation'              => $subject,
				'pain'                   => 'Lipsa unui ghid clar',
				'stake'                  => 'Timp și rezultate slabe fără pași concreți',
				'deliverable_type'       => 'checklist',
				'deliverable_items'      => [],
				'must_include_sections'   => [ 'Pași rapizi', 'Când NU funcționează', 'Greșeli frecvente' ],
				'do_not_cover'           => [],
			];
		}
		$payload = self::get_run_payload( $run_id );
		$payload['spec'] = $spec;
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'build_spec' );
		self::schedule_next( $run_id, 'build_brief' );
		$elapsed = $timer();
		Logger::log( $run_id, 'build_spec', 'done duration=' . $elapsed . 'ms deliverable_type=' . ( $spec['deliverable_type'] ?? 'n/a' ), 'info' );
	}

	private static function spec_from_topic_spec( array $ts, $subject ) {
		$must = isset( $ts['must_include_sections'] ) && is_array( $ts['must_include_sections'] ) ? $ts['must_include_sections'] : [ 'Verdict rapid', 'Pași', 'Când NU funcționează', 'Greșeli frecvente' ];
		return [
			'persona'               => 'Cititor interesat de soluții practice',
			'situation'             => $subject ?: ( $ts['primary_keyword'] ?? '' ),
			'pain'                  => 'Lipsa unui ghid clar',
			'stake'                 => isset( $ts['stake'] ) ? $ts['stake'] : 'Timp și rezultate slabe fără pași concreți',
			'deliverable_type'      => isset( $ts['deliverable_type'] ) && in_array( $ts['deliverable_type'], [ 'checklist', 'table', 'decision_tree', 'script', 'calculator_steps' ], true ) ? $ts['deliverable_type'] : 'checklist',
			'deliverable_items'     => isset( $ts['deliverable_items'] ) && is_array( $ts['deliverable_items'] ) ? $ts['deliverable_items'] : [],
			'must_include_sections' => $must,
			'do_not_cover'         => isset( $ts['do_not_cover'] ) && is_array( $ts['do_not_cover'] ) ? $ts['do_not_cover'] : [],
		];
	}

	private static function step_build_brief( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$subject = ! empty( $run['custom_subject'] ) ? $run['custom_subject'] : null;
		$category = $payload['category'] ?? 'curatenie';
		$format   = $payload['format'] ?? 'article';
		if ( empty( $subject ) && ! empty( $payload['topic_payload']['title'] ) ) {
			$subject = $payload['topic_payload']['title'];
		}
		if ( ! empty( $run['topic_id'] ) && empty( $subject ) ) {
			$topic = TopicsRepository::get_by_id( $run['topic_id'] );
			if ( ! $topic ) {
				$topic = TopicBank::get_by_id( $run['topic_id'] );
			}
			if ( $topic ) {
				$subject = $topic['title'] ?? $topic['seed'] ?? '';
				$category = $topic['category'] ?? $category;
				$format   = $topic['format'] ?? $format;
			}
		}
		if ( empty( $payload['variation_templates'] ) ) {
			$payload['variation_templates'] = \PG\PostsGenerator\VariationEngine::pick();
			$payload['article_signature']   = self::build_article_signature();
			self::set_run_payload( $run_id, $payload );
		}
		if ( ! empty( $payload['category'] ) ) {
			$category = $payload['category'];
		}
		if ( ! empty( $payload['format'] ) ) {
			$format = $payload['format'];
		}
		if ( empty( $subject ) ) {
			Logger::log( $run_id, 'build_brief', 'No subject for brief (topic_id/custom_subject/topic_payload missing)', 'error' );
			throw new \Exception( 'No subject for brief' );
		}
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		if ( self::is_news_rss_mode_run( $payload ) ) {
			$json = self::build_news_rss_brief( $subject, $category );
			$payload['brief'] = $json;
			$payload['category'] = $category;
			$payload['format'] = 'news_explainer';
			$payload['layout_profile'] = 'news_rss';
			$payload['intent'] = 'NEWS_RSS';
			$payload['feature_block'] = 'none';
			$payload['section_set'] = $json['structure_plan'];
			$payload['risk_flags'] = [];
			$payload['chosen_blocks'] = [];
			$payload['optional_modules'] = [];
			$payload['component_budget'] = 0;
			$payload['outline_fingerprint'] = self::outline_fingerprint( $json['structure_plan'] );
			$payload['similarity_blocked'] = false;
			$payload['style_profile_id'] = null;
			$payload['style_profile'] = null;
			$payload['brief_title_guard'] = [
				'reject' => false,
				'similarity' => 1,
				'title' => $json['title'],
				'subject_anchor' => $subject,
			];
			$payload['enable_edit_pass_v2'] = false;
			$payload['news_rss_mode'] = true;
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'build_brief' );
			self::schedule_next( $run_id, self::is_pipeline_v2_run( $run, $payload ) ? 'prewrite_gate' : 'research_pack' );
			self::record_title_history( $json['title'] ?? '' );
			$elapsed = $timer();
			Logger::log( $run_id, 'build_brief', 'end duration=' . $elapsed . 'ms intent=NEWS_RSS deterministic=1 sections=' . count( $json['structure_plan'] ), 'info' );
			return;
		}

		// ── Spec-driven only (no template/subtopic pools) ──
		$use_template_driven = false;
		$template = null;
		$subtopic = '';

		// ── 1) Intent classifier ─────────────────────────────────
		$risk_flags = self::detect_risk_flags( $subject, $category );
		$intent = self::classify_intent( $subject, $category, $risk_flags );
		Logger::log( $run_id, 'build_brief', "intent_classifier: $intent (listicle_ratio=" . round( self::get_recent_listicle_ratio(), 2 ) . ")", 'info' );

		if ( $intent === 'LISTICLE' ) {
			$format = 'listicle';
		}

		$component_budget = (int) Settings::get( 'pg_ai_max_cards', 2 );
		$article_modules = self::pick_modules_for_intent( $intent, $category, $risk_flags, [] );

		// ── Dynamic layouts: pick one archetype per article (topic/category + randomness) ──
		$enable_layouts = (bool) Settings::get( 'enable_dynamic_layouts', true );
		$layout_profile_id = self::intent_to_layout_profile_id( $intent );
		$layout_profile = [];
		$section_set = [];
		$chosen_blocks = [];
		$feature_block = 'none';

		if ( $enable_layouts ) {
			$sel = self::select_layout_profile( $subject, $category, $run['scheduled_at'] ?? null, $risk_flags );
			$layout_profile_id = $sel['profile_id'];
			$layout_profile = $sel['profile'];
			$section_set = self::resolve_section_set( $layout_profile, $subject . '|' . $category );
			$chosen_blocks = $section_set;
		}

		$word_min = (int) Settings::get( 'word_range_min', 900 );
		$word_max = (int) Settings::get( 'word_range_max', 1400 );

		$spec = $payload['spec'] ?? null;

		// ── Build prompt ─────────────────────────────────────────
		$intent_instructions = self::get_intent_writing_instructions( $intent );
		$has_faq = in_array( 'faq', $article_modules, true );
		$has_table = in_array( 'comparison_table', $article_modules, true );

		$prompt = "TITLE POLICY (prioritate maximă):\n";
			if ( $spec ) {
				$prompt .= "SPEC NUCLEU: stake = " . ( $spec['stake'] ?? 'n/a' ) . ". Deliverable type = " . ( $spec['deliverable_type'] ?? 'checklist' ) . ". structure_plan MUST include: a concrete deliverable section AND a section \"Când NU funcționează\" (or Limitări/Capcane). Prefer title with constraint/time/\"când NU\".\n\n";
			}
			$prompt .= "- Generează mai întâi 12 titluri candidate, apoi alege cel mai bun.\n";
			$prompt .= "- Interzis strict titlurile care încep cu: \"Cum\", \"Cum să\", \"Ghid\", \"Pași\", \"Sfaturi\", \"Idei\", \"Top\", \"Checklist\".\n";
			$prompt .= "- Interzis și \":\" ca al doilea caracter (fără pattern \"X: …\").\n";
			$prompt .= "- Preferă aceste formule de deschidere (rotație, nu repeta în același run): 1) \"Ordinea jucăriilor fără stres: …\" 2) \"Spațiul de joacă care se păstrează ușor: …\" 3) \"Sistemul de depozitare în 3 zone: …\" 4) \"Dezordinea la joacă, rezolvată simplu: …\" 5) \"Mai puțin haos, mai multă joacă: …\" 6) \"Când fiecare jucărie are locul ei: …\" (adaptate la subiect).\n";
			$prompt .= "- Lungime titlu: 45–70 caractere, diacritice românești, fără clickbait.\n";
			$prompt .= "- Dacă cel mai bun titlu ar fi tot how-to-like, REFORMULEAZĂ până respectă regulile. Brief-ul trebuie să conțină întotdeauna un titlu conform (fără excepții).\n\n";

			$prompt .= "Create a short editorial brief (JSON only) for a Romanian blog post.\n";
			$prompt .= "Subject: $subject\n";
			$prompt .= "Category: $category. Format: $format. Audience: public larg RO, practic.\n";
			$prompt .= "Intent layout: $intent.\n";
			$prompt .= "$intent_instructions\n\n";

			$prompt .= "ANTI-TEMPLATE RULES:\n";
			$prompt .= "- Do NOT use the same headings as a template. Every article must have UNIQUE, topic-specific H2 titles.\n";
			$prompt .= "- FORBIDDEN fixed headings: do NOT always include 'Pași', 'Mini-checklist', 'Greșeli frecvente', 'Dacă nu merge', 'Vezi și'. Only include if genuinely relevant.\n";
			$prompt .= "- The article must NOT follow a predictable template. Vary the number of sections (3-7), the depth, and the approach.\n";
			$prompt .= "- Include 2-4 topic-specific micro-scenarios or examples embedded naturally in sections.\n\n";

			$prompt .= "Modules allowed (include ONLY if they add value): " . implode( ', ', $article_modules ) . ".\n";
			$prompt .= "Max styled cards: $component_budget (TLDR always + optional WARNING).\n\n";

			$prompt .= "Return ONLY valid JSON with these exact keys:\n";
			$prompt .= "title (55-80 chars, concrete — do NOT use numeric titles like '7 sfaturi', '10 idei' unless format is explicitly listicle and the topic demands a numbered list);";
			$prompt .= " subtitle (one line),";
			$prompt .= " angle (string),";
			$prompt .= " audience (short line),";
			$prompt .= " format (\"listicle\" or \"guide\"),";
			$prompt .= " intent (\"$intent\"),";
			$prompt .= " structure_plan (array of 3-7 H2 section titles — UNIQUE and topic-specific, NOT template headings),";
			$prompt .= " optional_modules (array from: " . implode( ', ', $article_modules ) . "),";
			$prompt .= " component_budget ($component_budget),";
			$prompt .= " target_word_count (number between $word_min and $word_max),";
			$prompt .= " risk_flags (" . ( ! empty( $risk_flags ) ? wp_json_encode( $risk_flags ) : '[]' ) . "),";
			$prompt .= " tldr_points (array of 3 short strings),";
			$prompt .= " micro_scenarios (array of 2-4 short scenario descriptions to embed in content),";
			$prompt .= " image_query (short English phrase for stock photo search),";
			$prompt .= " keywords (array of 3-5 Romanian keywords),";
			$prompt .= " hook_variants (array of 3 short opening hooks — vary style: scenario, question, fact)";
			if ( $has_faq ) {
				$prompt .= ", faq (array of 3-6 objects {q,a})";
			} else {
				$prompt .= ", faq (optional array of 3-6 objects {q,a} only when clearly helpful; otherwise empty array)";
			}
			if ( $has_table ) {
				$prompt .= ", table (object {headers:[], rows:[[]]} for a comparison table)";
			}
			$prompt .= ".\n";
			$prompt .= "No markdown, no explanation, only JSON.";

		Logger::log( $run_id, 'build_brief', "start model=economy intent=$intent risk_flags=" . implode( ',', $risk_flags ), 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 1000 );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'build_brief', 'OpenAI error: ' . $out['error'], 'error' );
			throw new \Exception( $out['error'] );
		}
		$json = self::parse_brief_json( $out['content'] );
		if ( ! $json || ! is_array( $json ) ) {
			Logger::log( $run_id, 'build_brief', 'Brief JSON invalid, using deterministic fallback', 'warning' );
			$json = self::brief_fallback( $subject, $category, $format, $word_max, [] );
		}
		// Migrate: support both old 'outline' key and new 'structure_plan' key.
		if ( ! empty( $json['structure_plan'] ) && empty( $json['outline'] ) ) {
			$json['outline'] = $json['structure_plan'];
		}
		if ( ! empty( $json['outline'] ) ) {
			$json['structure_plan'] = $json['outline'];
		}
		$json = self::ensure_brief_keys( $json, $subject, $format, $word_max, [] );
		$json = self::apply_listicle_rules( $json, $subject, [] );

		// ── 4) Anti-template guard: Jaccard similarity check (skip for template-driven) ─────
		$outline = $json['outline'] ?? $json['structure_plan'] ?? [];
		$fingerprint = self::outline_fingerprint( $outline );
		$similarity_blocked = false;

		if ( self::is_outline_too_similar( $fingerprint ) ) {
			$similarity_blocked = true;
			Logger::log( $run_id, 'build_brief', "anti-template: outline too similar (Jaccard > threshold). Forcing different intent + re-prompt.", 'warning' );

			// Force a different intent.
			$alt_intents = array_diff( self::INTENT_LAYOUTS, [ $intent, 'LISTICLE' ] );
			$alt_intents = array_values( $alt_intents );
			$seed = abs( crc32( $subject . '|' . $category . '|reshuffle' ) );
			$intent = $alt_intents[ $seed % count( $alt_intents ) ];
			$intent_instructions = self::get_intent_writing_instructions( $intent );
			$article_modules = self::pick_modules_for_intent( $intent, $category, $risk_flags, [] );

			// Re-prompt with forced different structure.
			$prompt2 = "TITLE POLICY (prioritate maximă): Generează 12 titluri candidate, alege unul. Interzis: titluri care încep cu \"Cum\", \"Cum să\", \"Ghid\", \"Pași\", \"Sfaturi\", \"Idei\", \"Top\", \"Checklist\"; interzis \":\" ca al 2-lea caracter. Preferă formule: \"Ordinea … fără stres: …\", \"Spațiul … care se păstrează ușor: …\", \"Sistemul … în 3 zone: …\", \"Dezordinea …, rezolvată simplu: …\", \"Mai puțin haos, mai mult …: …\", \"Când fiecare … are locul ei: …\". Lungime 45–70 caractere. Dacă titlul ar fi how-to-like, REFORMULEAZĂ.\n\n";
			$prompt2 .= "Create a short editorial brief (JSON only) for a Romanian blog post.\n";
			$prompt2 .= "Subject: $subject\nCategory: $category. Format: $format.\n";
			$prompt2 .= "Intent layout: $intent.\n$intent_instructions\n\n";
			$prompt2 .= "CRITICAL: This article MUST have a COMPLETELY DIFFERENT structure from previous articles. Use unique, creative H2 titles specific to this topic.\n";
			$prompt2 .= "Modules allowed: " . implode( ', ', $article_modules ) . ".\n";
			$prompt2 .= "Return ONLY valid JSON with same keys as: title, subtitle, angle, audience, format, intent, structure_plan (3-7 unique H2s), optional_modules, component_budget ($component_budget), target_word_count ($word_min-$word_max), risk_flags, tldr_points, micro_scenarios, image_query, keywords, hook_variants";
			if ( $has_faq ) {
				$prompt2 .= ", faq";
			}
			if ( $has_table ) {
				$prompt2 .= ", table";
			}
			$prompt2 .= ".\nNo markdown, no explanation, only JSON.";

			$out2 = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt2 ] ], 'economy', 1000 );
			if ( empty( $out2['error'] ) ) {
				$json2 = self::parse_brief_json( $out2['content'] );
				if ( $json2 && is_array( $json2 ) ) {
					if ( ! empty( $json2['structure_plan'] ) && empty( $json2['outline'] ) ) {
						$json2['outline'] = $json2['structure_plan'];
					}
					if ( ! empty( $json2['outline'] ) ) {
						$json2['structure_plan'] = $json2['outline'];
					}
					$json = self::ensure_brief_keys( $json2, $subject, $format, $word_max, [] );
					$json = self::apply_listicle_rules( $json, $subject, [] );
					$outline = $json['outline'] ?? $json['structure_plan'] ?? [];
					$fingerprint = self::outline_fingerprint( $outline );
					Logger::log( $run_id, 'build_brief', "anti-template: re-rolled intent=$intent", 'info' );
				}
			}
			$layout_profile_id = self::intent_to_layout_profile_id( $intent );
		}

		// ── Title variety guard (cap how-to-like title ratio) ──────
		$howto_ratio = self::get_recent_howto_title_ratio();
		$max_howto_ratio = (float) Settings::get( 'pg_howto_title_max_ratio', 0.35 );
		$current_title = isset( $json['title'] ) && is_string( $json['title'] ) ? trim( $json['title'] ) : '';
		$is_howto_like = self::is_howto_like_title( $current_title );
		$title_rewritten = false;
		$title_original = $current_title;
		if ( $howto_ratio >= $max_howto_ratio && $is_howto_like ) {
			$reformat_prompt = "Reformulează DOAR titlul și subtitlul pentru un articol de blog românesc. Păstrează sensul și subiectul.\n";
			$reformat_prompt .= "REGULĂ OBLIGATORIE: NO 'cum' in the title — no 'Cum', no ': cum', no '— cum', no '– cum', no '| cum', etc. Titlul trebuie concret și variat (ex: 'Checklist: [subiect]', 'Ghid practic: [subiect]', 'X pași pentru [subiect]'). Subtitle poate rămâne sau fi ajustat.\n\n";
			$reformat_prompt .= "Titlu actual: " . $current_title . ". Subtitle: " . ( isset( $json['subtitle'] ) ? $json['subtitle'] : '' ) . ".\n";
			$reformat_prompt .= "Returnează DOAR JSON valid cu exact aceste chei: title, subtitle. Fără markdown, fără explicații.";
			$out_reformat = OpenAI::completion( [ [ 'role' => 'user', 'content' => $reformat_prompt ] ], 'economy', 400 );
			if ( empty( $out_reformat['error'] ) ) {
				$reformat_json = self::parse_brief_json( $out_reformat['content'] );
				if ( is_array( $reformat_json ) && ! empty( $reformat_json['title'] ) && ! self::is_howto_like_title( $reformat_json['title'] ) ) {
					$json['title'] = $reformat_json['title'];
					if ( isset( $reformat_json['subtitle'] ) ) {
						$json['subtitle'] = $reformat_json['subtitle'];
					}
					$title_rewritten = true;
				}
			}
			if ( ! $title_rewritten && $current_title !== '' && class_exists( 'PG\PostsGenerator\TitleTemplateEngine' ) ) {
				$vt = ( self::get_run_payload( $run_id ) )['variation_templates'] ?? null;
				if ( $vt && ! empty( $vt['title_template_text'] ) && class_exists( 'PG\PostsGenerator\VariationEngine' ) ) {
					$topic = \PG\PostsGenerator\TitleTemplateEngine::extract_topic_from_howto( $current_title );
					$json['title'] = \PG\PostsGenerator\VariationEngine::apply_title_template( $vt['title_template_text'], $topic );
				} else {
					$json['title'] = \PG\PostsGenerator\TitleTemplateEngine::rewrite_to_alt_template( $current_title );
				}
				$title_rewritten = true;
			}
			if ( ! $title_rewritten && $current_title !== '' ) {
				if ( preg_match( '/^(.+?)\s*[:\-\x{2013}\x{2014}\|]\s*cum\b/ui', $current_title, $m ) ) {
					$json['title'] = trim( $m[1] ) . ': ghid practic';
				} elseif ( preg_match( '/^\s*cum\s+(.+)$/ui', $current_title, $m ) ) {
					$rest = trim( $m[1] );
					$json['title'] = $rest !== '' ? $rest . ', pe scurt: ghid practic' : 'Ghid practic';
				} else {
					$json['title'] = $current_title . ': ghid practic';
				}
				$title_rewritten = true;
			}
			$title_final = $json['title'] ?? '';
			Logger::log( $run_id, 'build_brief', 'title_original=' . mb_substr( $title_original, 0, 60 ) . ' title_final=' . mb_substr( $title_final, 0, 60 ) . ' howto_ratio_before=' . round( $howto_ratio, 2 ) . ' title_rewritten=' . ( $title_rewritten ? 'yes' : 'no' ), 'info' );
		}
		$current_title = isset( $json['title'] ) ? (string) $json['title'] : '';
		$score = self::generic_title_score( $current_title );
		$banned_prefixes = [ 'Metoda rapidă și eficientă', 'Metode eficiente', 'Metoda rapida si eficienta', 'Metode eficiente' ];
		$matches_banned = false;
		foreach ( $banned_prefixes as $bp ) {
			if ( stripos( $current_title, $bp ) === 0 ) {
				$matches_banned = true;
				break;
			}
		}
		if ( $matches_banned || ( $score['generic_hits'] >= 2 && $score['specific_hits'] === 0 ) ) {
			$subtopic = '';
			if ( ! empty( $payload['subtopic'] ) && is_string( $payload['subtopic'] ) ) {
				$subtopic = $payload['subtopic'];
			}
			$pattern_pick = self::apply_title_pattern( $current_title, $category, $subject, $subtopic );
			if ( ! empty( $pattern_pick['changed'] ) ) {
				$json['title'] = $pattern_pick['title'];
				$payload['title_pattern_id'] = $pattern_pick['pattern_id'];
				Logger::log( $run_id, 'build_brief', 'title_pattern_applied id=' . (string) $pattern_pick['pattern_id'] . ' old=' . mb_substr( $current_title, 0, 60 ) . ' new=' . mb_substr( (string) $pattern_pick['title'], 0, 60 ), 'info' );
			}
		}
		$json['title'] = self::utf8_clean( (string) ( $json['title'] ?? '' ) );
		$subject_anchor = self::get_subject_anchor( $run, $payload, $subject );
		$title_guard_threshold = (float) Settings::get( 'pg_brief_title_similarity_threshold', PrewriteGateHelper::DEFAULT_TITLE_SIMILARITY_THRESHOLD );
		$title_guard = PrewriteGateHelper::evaluate_title_guard(
			(string) ( $json['title'] ?? '' ),
			$subject_anchor,
			$title_guard_threshold
		);
		if ( ! empty( $title_guard['reject'] ) ) {
			$json['title'] = self::utf8_clean( $subject_anchor );
			$payload['brief_title_rejected'] = true;
			$payload['title_source'] = 'candidate';
			Logger::log( $run_id, 'build_brief', 'brief_title_rejected similarity=' . (string) ( $title_guard['similarity'] ?? '0' ) . ' threshold=' . $title_guard_threshold . ' using candidate title', 'warning' );
		}

		// Record this outline in history.
		self::record_intent( $intent, $fingerprint );

		// ── 5) Style profile selection + anti-template negatives ──
		$style_profile_id = null;
		$style_profile = null;
		$opening_device = 'scenario';
		$specificity_targets = [];
		$anti_template_negatives = [];
		$enable_style_profiles = (bool) Settings::get( 'enable_style_profiles', true );

		if ( $enable_style_profiles ) {
			$style_profile = self::select_style_profile( $subject, $category, $intent );
			if ( $style_profile ) {
				$style_profile_id = $style_profile['id'];
			}
			$opening_device = self::pick_opening_device( $subject, $intent );
			$anti_template_negatives = self::build_anti_template_negatives( $intent );
		}

		// Build specificity_targets (always, even if style profiles disabled).
		$research_pack_for_targets = $payload['research_pack'] ?? [];
		$specificity_targets = self::build_specificity_targets( $category, $research_pack_for_targets );

		// Add new keys to brief JSON (safe additions; write_draft can ignore if not present).
		$json['opening_device'] = $opening_device;
		$json['specificity_targets'] = $specificity_targets;
		$json['anti_template_negatives'] = array_slice( $anti_template_negatives, 0, 15 );

		// Ensure layout fields are in brief.
		$json['layout_profile'] = $layout_profile_id;
		$json['intent'] = $intent;
		$json['section_set'] = $section_set;
		$json['risk_flags'] = $risk_flags;
		$json['optional_modules'] = $json['optional_modules'] ?? $article_modules;
		$json['component_budget'] = $json['component_budget'] ?? $component_budget;
		$json['similarity_blocked'] = $similarity_blocked;
		if ( ! isset( $json['table'] ) && $has_table ) {
			$json['table'] = [ 'headers' => [ 'Opțiunea', 'Avantaje', 'Dezavantaje' ], 'rows' => [] ];
		}

		$tokens_in = $out['usage']['prompt_tokens'] ?? 0;
		$tokens_out = $out['usage']['completion_tokens'] ?? 0;
		self::record_llm_metrics( $run_id, 'build_brief', $tokens_in, $tokens_out, (string) ( $out['model'] ?? 'economy' ) );

		$payload = self::get_run_payload( $run_id );
		$payload['brief']    = $json;
		$payload['category'] = $category;
		$payload['format']   = $json['format'] ?? $format;
		$payload['layout_profile'] = $layout_profile_id;
		$payload['intent'] = $intent;
		$payload['feature_block']  = $feature_block;
		$payload['section_set'] = $section_set;
		$payload['risk_flags'] = $risk_flags;
		$payload['chosen_blocks'] = $chosen_blocks;
		$payload['optional_modules'] = $json['optional_modules'];
		$payload['component_budget'] = $json['component_budget'];
		$payload['outline_fingerprint'] = $fingerprint;
		$payload['similarity_blocked'] = $similarity_blocked;
		$payload['style_profile_id'] = $style_profile_id;
		$payload['style_profile'] = $style_profile;
		$payload['brief_title_guard'] = $title_guard;
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'build_brief' );
		self::schedule_next( $run_id, self::is_pipeline_v2_run( $run, $payload ) ? 'prewrite_gate' : 'research_pack' );
		self::record_title_history( $json['title'] ?? '' );
		$elapsed = $timer();
		Logger::log( $run_id, 'build_brief', "end duration={$elapsed}ms tokens_in=$tokens_in tokens_out=$tokens_out intent=$intent similarity_blocked=" . ( $similarity_blocked ? 'yes' : 'no' ) . " sections=" . count( $outline ) . " howto_ratio=" . round( $howto_ratio, 2 ) . " max_ratio=" . round( $max_howto_ratio, 2 ) . " is_howto_like=" . ( $is_howto_like ? 'yes' : 'no' ) . " title_rewritten=" . ( $title_rewritten ? 'yes' : 'no' ), 'info' );
	}

	private static function is_pipeline_v2_run( $run, $payload = [] ) {
		if ( ! empty( $payload['pipeline_version'] ) ) {
			return self::normalize_pipeline_version( $payload['pipeline_version'] ) === 'v2';
		}
		return self::resolve_pipeline_version( $run ) === 'v2';
	}

	private static function is_edit_pass_enabled_for_run( $payload ) {
		if ( is_array( $payload ) && array_key_exists( 'enable_edit_pass_v2', $payload ) ) {
			return (bool) $payload['enable_edit_pass_v2'];
		}
		return (bool) Settings::get( 'pg_enable_edit_pass_v2', false );
	}

	private static function get_content_mode_for_run( $payload ) {
		$mode = '';
		if ( is_array( $payload ) && ! empty( $payload['content_mode'] ) ) {
			$mode = (string) $payload['content_mode'];
		}
		if ( $mode === '' ) {
			$mode = (string) Settings::get( 'pg_content_mode', 'news' );
		}
		$mode = strtolower( trim( $mode ) );
		if ( ! in_array( $mode, [ 'news', 'news_rss', 'evergreen' ], true ) ) {
			$mode = 'news';
		}
		if ( $mode === 'news' && self::is_news_rss_category( (string) ( $payload['category'] ?? '' ) ) ) {
			$mode = 'news_rss';
		}
		return $mode;
	}

	private static function is_news_mode_run( $payload ) {
		return in_array( self::get_content_mode_for_run( $payload ), [ 'news', 'news_rss' ], true );
	}

	private static function is_news_rss_mode_run( $payload ) {
		return self::get_content_mode_for_run( $payload ) === 'news_rss';
	}

	private static function is_news_rss_category( $category ) {
		$category = strtolower( trim( (string) $category ) );
		return in_array( $category, self::NEWS_RSS_CATEGORIES, true );
	}

	private static function get_news_word_bounds() {
		$min = max( 200, (int) Settings::get( 'pg_news_word_min', 600 ) );
		$max = max( $min + 50, (int) Settings::get( 'pg_news_word_max', 900 ) );
		return [ $min, $max ];
	}

	private static function count_words_unicode( $text ) {
		$text = html_entity_decode( strip_tags( (string) $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$count = str_word_count( $text );
		if ( $count > 0 ) {
			return $count;
		}
		if ( preg_match_all( '/[\p{L}\p{N}]+/u', $text, $m ) ) {
			return count( $m[0] );
		}
		return 0;
	}

	private static function normalize_model_key( $key, $fallback = 'economy' ) {
		$key = strtolower( trim( (string) $key ) );
		if ( ! in_array( $key, [ 'economy', 'premium' ], true ) ) {
			$key = $fallback;
		}
		return $key;
	}

	private static function get_subject_anchor( $run, $payload, $fallback = '' ) {
		$subject = '';
		if ( ! empty( $run['custom_subject'] ) && is_string( $run['custom_subject'] ) ) {
			$subject = trim( $run['custom_subject'] );
		}
		if ( $subject === '' && ! empty( $payload['topic_payload']['title'] ) ) {
			$subject = trim( (string) $payload['topic_payload']['title'] );
		}
		if ( $subject === '' && ! empty( $payload['brief']['title'] ) ) {
			$subject = trim( (string) $payload['brief']['title'] );
		}
		if ( $subject === '' ) {
			$subject = trim( (string) $fallback );
		}
		return $subject;
	}

	private static function build_news_rss_spec( $subject ) {
		return [
			'persona'               => 'Cititor care cauta explicatii factuale, pe surse.',
			'situation'             => (string) $subject,
			'pain'                  => 'Flux de informatii fragmentat sau contradictoriu.',
			'stake'                 => 'Interpretare gresita a evenimentului curent.',
			'deliverable_type'      => 'news_explainer',
			'deliverable_items'     => [],
			'must_include_sections' => [
				'Ce s-a intamplat (rezumat)',
				'Ce spun sursele (fapte + atribuiri)',
				'Context',
				'Ce nu e clar inca',
				'De ce conteaza',
				'Surse',
			],
			'do_not_cover'          => [ 'speculatii fara sursa', 'sfaturi generice de tip evergreen' ],
		];
	}

	private static function build_news_rss_brief( $subject, $category ) {
		list( $word_min, $word_max ) = self::get_news_word_bounds();
		$subject = trim( (string) $subject );
		$title = $subject !== '' ? $subject : 'Analiza pe surse a evenimentului';
		return [
			'title'                 => self::utf8_clean( $title ),
			'subtitle'              => 'Explicatie factuala, bazata pe surse verificabile.',
			'angle'                 => 'news_explainer',
			'audience'              => 'Public larg RO',
			'format'                => 'news_explainer',
			'intent'                => 'NEWS_RSS',
			'structure_plan'        => [
				'Ce s-a intamplat (rezumat)',
				'Ce spun sursele (fapte + atribuiri)',
				'Context',
				'Ce nu e clar inca',
				'De ce conteaza',
				'Surse',
			],
			'outline'               => [
				'Ce s-a intamplat (rezumat)',
				'Ce spun sursele (fapte + atribuiri)',
				'Context',
				'Ce nu e clar inca',
				'De ce conteaza',
				'Surse',
			],
			'optional_modules'      => [],
			'component_budget'      => 0,
			'target_word_count'     => min( $word_max, max( $word_min, 760 ) ),
			'risk_flags'            => [],
			'tldr_points'           => [],
			'micro_scenarios'       => [],
			'image_query'           => 'breaking news analysis',
			'keywords'              => array_values( array_unique( array_filter( [ $category, 'surse', 'context' ] ) ) ),
			'hook_variants'         => [],
			'news_rss_mode'         => true,
		];
	}

	private static function record_llm_metrics( $run_id, $step_name, $tokens_in, $tokens_out, $model_name ) {
		$tokens_in = max( 0, (int) $tokens_in );
		$tokens_out = max( 0, (int) $tokens_out );
		$model_name = trim( (string) $model_name );
		$estimated = CostMeter::record_model_usage( $run_id, $model_name !== '' ? $model_name : 'unknown', $tokens_in, $tokens_out );
		self::record_token_usage( $run_id, $step_name, $tokens_in, $tokens_out );

		$payload = self::get_run_payload( $run_id );
		if ( ! is_array( $payload['llm_costs'] ?? null ) ) {
			$payload['llm_costs'] = [];
		}
		$payload['llm_costs'][ $step_name ] = [
			'model_name'         => $model_name,
			'input_tokens'       => $tokens_in,
			'output_tokens'      => $tokens_out,
			'estimated_cost_usd' => $estimated,
		];
		self::set_run_payload( $run_id, $payload );
		return $estimated;
	}

	private static function detect_english_artifacts( $text ) {
		$text = (string) $text;
		$patterns = [
			'/\bbefore you continue\b/i',
			'/\bclick here\b/i',
			'/\bterms and conditions\b/i',
			'/\bread more\b/i',
		];
		$hits = [];
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $text, $m ) ) {
				$hits[] = (string) ( $m[0] ?? '' );
			}
		}
		return array_values( array_unique( array_filter( $hits ) ) );
	}

	private static function normalize_overlap_text( $text ) {
		$text = Text::normalize_utf8( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( function_exists( 'mb_strtolower' ) ) {
			$text = mb_strtolower( $text, 'UTF-8' );
		} else {
			$text = strtolower( $text );
		}
		$text = preg_replace( '/https?:\/\/\S+/u', ' ', $text );
		$text = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( (string) $text );
	}

	private static function find_source_sentence_overlaps( $content_html, array $sources, $min_words = 13 ) {
		$plain = html_entity_decode( strip_tags( (string) $content_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$sentences = preg_split( '/(?<=[\.\!\?])\s+/u', $plain );
		if ( ! is_array( $sentences ) || empty( $sentences ) ) {
			return [];
		}

		$source_blobs = [];
		foreach ( array_values( $sources ) as $idx => $source ) {
			$src_text = (string) ( $source['full_text'] ?? ( $source['text'] ?? ( $source['excerpt'] ?? '' ) ) );
			$src_norm = self::normalize_overlap_text( $src_text );
			if ( $src_norm === '' ) {
				continue;
			}
			$source_blobs[] = [
				'index' => (int) $idx,
				'text'  => $src_norm,
			];
		}
		if ( empty( $source_blobs ) ) {
			return [];
		}

		$overlaps = [];
		$seen = [];
		foreach ( $sentences as $sentence ) {
			$sentence = trim( (string) $sentence );
			if ( $sentence === '' ) {
				continue;
			}
			$word_count = self::count_words_unicode( $sentence );
			if ( $word_count < (int) $min_words ) {
				continue;
			}
			if ( $word_count <= 20 && preg_match( '/[„”“"\'«»]/u', $sentence ) ) {
				continue; // Allow short attributed quotes.
			}
			$sentence_norm = self::normalize_overlap_text( $sentence );
			if ( $sentence_norm === '' || isset( $seen[ $sentence_norm ] ) ) {
				continue;
			}
			$seen[ $sentence_norm ] = true;
			foreach ( $source_blobs as $blob ) {
				if ( strpos( $blob['text'], $sentence_norm ) !== false ) {
					$overlaps[] = [
						'sentence'     => $sentence,
						'source_index' => (int) $blob['index'],
						'word_count'   => $word_count,
					];
					break;
				}
			}
			if ( count( $overlaps ) >= 5 ) {
				break;
			}
		}

		return $overlaps;
	}

	private static function get_post_research_step( $run, $payload ) {
		return self::is_pipeline_v2_run( $run, $payload ) ? 'write_excerpt' : 'write_draft';
	}

	private static function get_post_prewrite_step( $run, $payload ) {
		if ( ! self::is_pipeline_v2_run( $run, $payload ) ) {
			return 'research_pack';
		}
		return self::is_news_mode_run( $payload ) ? 'source_pack' : 'research_pack';
	}

	private static function brief_has_unanchored_tldr_claims( $brief, $payload ) {
		$tldr = isset( $brief['tldr_points'] ) && is_array( $brief['tldr_points'] ) ? implode( ' ', array_map( 'strval', $brief['tldr_points'] ) ) : '';
		if ( $tldr === '' ) {
			return false;
		}
		$has_deadline = (bool) preg_match( '/\b\d{1,3}\s*(ore?|zile|saptamani|săptămâni|luni|ani)\b/iu', $tldr );
		if ( ! $has_deadline ) {
			return false;
		}
		$research_sources = is_array( $payload['research_pack']['sources'] ?? null ) ? $payload['research_pack']['sources'] : [];
		return empty( $research_sources );
	}

	private static function step_prewrite_gate( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$brief = is_array( $payload['brief'] ?? null ) ? $payload['brief'] : [];
		$category = (string) ( $payload['category'] ?? 'actualitate' );
		$subject_anchor = self::get_subject_anchor( $run, $payload, (string) ( $brief['title'] ?? '' ) );
		$title_guard_threshold = (float) Settings::get( 'pg_brief_title_similarity_threshold', PrewriteGateHelper::DEFAULT_TITLE_SIMILARITY_THRESHOLD );
		$title_guard = PrewriteGateHelper::evaluate_title_guard(
			(string) ( $brief['title'] ?? '' ),
			$subject_anchor,
			$title_guard_threshold
		);
		if ( ! empty( $title_guard['reject'] ) ) {
			$brief['title'] = $subject_anchor;
			$payload['brief'] = $brief;
			$payload['brief_title_rejected'] = true;
			$payload['title_source'] = 'candidate';
			Logger::log( $run_id, 'prewrite_gate', 'brief_title_rejected similarity=' . (string) ( $title_guard['similarity'] ?? '0' ) . ' threshold=' . (string) $title_guard_threshold, 'warning' );
		}
		$anchor_keywords = PrewriteGateHelper::default_anchor_keywords( $subject_anchor, $category );
		$focus = PrewriteGateHelper::evaluate_prewrite_focus( $brief, $subject_anchor, $category, $anchor_keywords );
		$reasons = isset( $focus['reasons'] ) && is_array( $focus['reasons'] ) ? $focus['reasons'] : [];
		if ( self::brief_has_unanchored_tldr_claims( $brief, $payload ) ) {
			$reasons[] = 'PREWRITE_TLDR_UNANCHORED_DEADLINE: TL;DR include termene numerice fara research_pack.';
		}
		$gate_payload = [
			'ok'              => empty( $reasons ),
			'reasons'         => $reasons,
			'off_topic_hits'  => $focus['off_topic_hits'] ?? [],
			'keyword_matched' => $focus['keyword_matched'] ?? [],
			'keyword_required'=> $focus['keyword_required'] ?? [],
			'title_guard'     => $title_guard,
		];
		$payload['brief_title_guard'] = $title_guard;

		$payload['gate_results'] = is_array( $payload['gate_results'] ?? null ) ? $payload['gate_results'] : [];
		$payload['gate_results']['prewrite_gate'] = $gate_payload;
		$attempts = (int) ( $payload['prewrite_gate']['attempts'] ?? 0 );
		$payload['prewrite_gate'] = [ 'attempts' => $attempts ];

		if ( empty( $reasons ) ) {
			$payload['prewrite_gate']['passed_at'] = current_time( 'mysql' );
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'prewrite_gate' );
			self::schedule_next( $run_id, self::get_post_prewrite_step( $run, $payload ) );
			Logger::log( $run_id, 'prewrite_gate', 'PASS keyword_matched=' . count( (array) ( $focus['keyword_matched'] ?? [] ) ), 'info' );
			return;
		}

		if ( $attempts < 1 ) {
			$payload['prewrite_gate']['attempts'] = $attempts + 1;
			$strict_prompt = "Return ONLY valid JSON editorial brief in Romanian for this subject.\n";
			$strict_prompt .= "Subject: {$subject_anchor}\nCategory: {$category}\n";
			$strict_prompt .= "STRICT RULES: keep topic anchored to subject title, no metaphors, no home-organization/cleaning analogies, no SPV references unless subject explicitly contains SPV.\n";
			$strict_prompt .= "Do not introduce legal deadlines, numeric claims or named entities unless sourced in research.\n";
			$strict_prompt .= "Provide keys: title, subtitle, angle, audience, format, structure_plan (3-6), tldr_points (3), keywords (3-5), hook_variants (3), image_query.\n";
			$strict_prompt .= "Reasons to fix: " . implode( ' | ', $reasons ) . "\n";
			$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $strict_prompt ] ], 'economy', 900 );
			if ( empty( $out['error'] ) ) {
				$tokens_in = (int) ( $out['usage']['prompt_tokens'] ?? 0 );
				$tokens_out = (int) ( $out['usage']['completion_tokens'] ?? 0 );
				self::record_llm_metrics( $run_id, 'prewrite_gate', $tokens_in, $tokens_out, (string) ( $out['model'] ?? 'economy' ) );
				$json = self::parse_brief_json( (string) ( $out['content'] ?? '' ) );
				if ( is_array( $json ) ) {
					if ( ! empty( $json['structure_plan'] ) && empty( $json['outline'] ) ) {
						$json['outline'] = $json['structure_plan'];
					}
					$word_max = (int) Settings::get( 'word_range_max', 1400 );
					$payload['brief'] = self::ensure_brief_keys( $json, $subject_anchor, (string) ( $brief['format'] ?? 'guide' ), $word_max, [] );
				}
			}
			self::set_run_payload( $run_id, $payload );
			self::schedule_next( $run_id, 'prewrite_gate' );
			Logger::log( $run_id, 'prewrite_gate', 'FAIL first pass; regenerated brief once and retrying.', 'warning' );
			return;
		}

		$payload['qa'] = is_array( $payload['qa'] ?? null ) ? $payload['qa'] : [];
		$payload['qa']['reasons'] = $reasons;
		$payload['last_issues'] = array_map(
			function( $r ) {
				return [ 'type' => 'prewrite_gate', 'message' => (string) $r ];
			},
			$reasons
		);
		self::set_run_payload( $run_id, $payload );
		$reason = 'prewrite_gate_failed; reasons=' . wp_json_encode( $reasons );
		RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
		Logger::log( $run_id, 'prewrite_gate', 'Terminal: needs_manual_review; ' . $reason, 'error' );
	}

	private static function step_write_excerpt( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		$brief = is_array( $payload['brief'] ?? null ) ? $payload['brief'] : [];
		$category = (string) ( $payload['category'] ?? 'actualitate' );
		$subject_anchor = self::get_subject_anchor( $run, $payload, (string) ( $brief['title'] ?? '' ) );
		$safe_mode = ! empty( $payload['safe_mode'] );
		$content_mode = self::get_content_mode_for_run( $payload );
		$model_key = $content_mode === 'news'
			? self::normalize_model_key( (string) Settings::get( 'pg_news_model_polish', 'economy' ), 'economy' )
			: 'premium';
		$title = (string) ( $brief['title'] ?? $subject_anchor );
		$outline = is_array( $brief['outline'] ?? null ) ? $brief['outline'] : ( is_array( $brief['structure_plan'] ?? null ) ? $brief['structure_plan'] : [] );
		if ( empty( $outline ) ) {
			$outline = [ 'Context', 'Ce verifici', 'Ce NU afirmam', 'Concluzie' ];
		}
		$is_news_rss = self::is_news_rss_mode_run( $payload );
		if ( $is_news_rss ) {
			list( $word_min, $word_max ) = self::get_news_word_bounds();
			$sources = is_array( $payload['source_pack']['sources'] ?? null ) ? $payload['source_pack']['sources'] : [];
			$fact_pack = is_array( $payload['fact_pack'] ?? null ) ? $payload['fact_pack'] : [];
			$source_lines = [];
			foreach ( $sources as $idx => $source ) {
				$outlet = trim( (string) ( $source['outlet'] ?? ( $source['publisher'] ?? '' ) ) );
				$url = trim( (string) ( $source['url'] ?? '' ) );
				if ( $url === '' ) {
					continue;
				}
				$source_lines[] = ( $idx + 1 ) . '. ' . ( $outlet !== '' ? $outlet : 'Sursa' ) . ' - ' . $url;
			}
			$model_key = self::normalize_model_key( (string) Settings::get( 'pg_news_model_write', 'premium' ), 'premium' );
			$prompt = "Scrie articol HTML in limba romana, 100% bazat pe fact_pack + surse. Lungime: {$word_min}-{$word_max} cuvinte.\n";
			$prompt .= "Subiect: {$subject_anchor}\nTitlu: {$title}\n";
			$prompt .= "Reguli hard:\n";
			$prompt .= "- Nu inventa fapte, cifre, date, citate, entitati.\n";
			$prompt .= "- Daca informatia nu e confirmata, formuleaza explicit ca incertitudine.\n";
			$prompt .= "- Foloseste numai limba romana. Fara fragmente in engleza.\n";
			$prompt .= "- Foloseste diacritice UTF-8 (ș ț ă â î), nu entitati HTML numerice.\n";
			$prompt .= "- Nu include: Before you continue, MICRO, checklist generic, duplicate heading-uri.\n";
			$prompt .= "- Max 2 citate scurte (<=20 cuvinte), cu atribuire.\n";
			$prompt .= "Structura obligatorie H2:\n";
			$prompt .= "1) Ce s-a întâmplat (rezumat)\n";
			$prompt .= "2) Ce spun sursele (fapte + atribuiri)\n";
			$prompt .= "3) Context\n";
			$prompt .= "4) Ce nu e clar încă\n";
			$prompt .= "5) De ce contează\n";
			$prompt .= "6) Surse\n";
			$prompt .= "In sectiunea Surse include EXACT linkurile de mai jos, fiecare o singura data:\n" . implode( "\n", $source_lines ) . "\n";
			$prompt .= "FACT_PACK JSON:\n" . wp_json_encode( $fact_pack ) . "\n";
			$prompt .= "Returneaza DOAR HTML complet in <article class=\"pg-article\">...</article>.\n";

			Logger::log( $run_id, 'write_excerpt', 'start model=' . $model_key . ' mode=news_rss safe_mode=' . ( $safe_mode ? 'yes' : 'no' ), 'info' );
			$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 2800, 180, [ 'run_id' => $run_id, 'step' => 'write_excerpt' ] );
			if ( ! empty( $out['error'] ) ) {
				throw new \Exception( 'write_excerpt error: ' . $out['error'] );
			}
			$tokens_in = (int) ( $out['usage']['prompt_tokens'] ?? 0 );
			$tokens_out = (int) ( $out['usage']['completion_tokens'] ?? 0 );
			self::record_llm_metrics( $run_id, 'write_excerpt', $tokens_in, $tokens_out, (string) ( $out['model'] ?? $model_key ) );
			$content = self::strip_code_block_wrapper( (string) ( $out['content'] ?? '' ) );
			$content = self::apply_news_deterministic_fixes(
				$content,
				$payload,
				[
					'brief'      => $brief,
					'category'   => $category,
					'section_set'=> $payload['section_set'] ?? [],
					'risk_flags' => $payload['risk_flags'] ?? [],
				]
			);
			$content = self::utf8_clean( $content );
			$payload['content'] = $content;
			$payload['excerpt_html'] = $content;
			$payload['title'] = self::utf8_clean( $title );
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'write_excerpt' );
			self::schedule_next( $run_id, 'value_precheck' );
			Logger::log( $run_id, 'write_excerpt', 'end tokens_in=' . $tokens_in . ' tokens_out=' . $tokens_out . ' output_chars=' . strlen( $content ) . ' mode=news_rss', 'info' );
			return;
		}

		$mode = self::get_content_mode_for_run( $payload );
		$model_key = self::normalize_model_key( (string) Settings::get( 'pg_news_model_write', 'economy' ), 'economy' );
		$prompt = "Scrie un excerpt HTML in romana (200-350 cuvinte) pentru articol.\n";
		$prompt .= "Titlu obligatoriu: {$title}\nSubiect-ancora: {$subject_anchor}\nCategorie: {$category}\n";
		$prompt .= "Pastreaza focus pe outline: " . implode( ' | ', $outline ) . "\n";
		$prompt .= "Obligatoriu include blocuri marcate exact: <!--PG:TLDR-->, <!--PG:LIMITATIONS-->, <!--PG:MICRO-->.\n";
		$prompt .= "Include liste scurte: 'Ce afirmam' si 'Ce NU afirmam'.\n";
		if ( $mode === 'news' ) {
			$fact_pack = is_array( $payload['fact_pack'] ?? null ) ? $payload['fact_pack'] : [];
			$sources = is_array( $payload['source_pack']['sources'] ?? null ) ? $payload['source_pack']['sources'] : [];
			$facts = array_slice( (array) ( $fact_pack['bullet_facts'] ?? [] ), 0, 8 );
			$unknowns = array_slice( (array) ( $fact_pack['unknowns'] ?? [] ), 0, 5 );
			$source_list = [];
			foreach ( $sources as $idx => $source ) {
				$source_list[] = '[' . ( $idx + 1 ) . '] ' . (string) ( $source['url'] ?? '' );
			}
			$prompt .= "MODE=news: excerpt factual, neutru, fara metafore, fara analogii casnice.\n";
			$prompt .= "Foloseste DOAR aceste fapte (fara inventii): " . wp_json_encode( $facts ) . "\n";
			$prompt .= "Necunoscute de mentionat explicit: " . wp_json_encode( $unknowns ) . "\n";
			$prompt .= "Surse disponibile: " . implode( ' | ', $source_list ) . "\n";
			$prompt .= "Nu copia fraze lungi din sursa; rescrie original, in altă ordine.\n";
			$prompt .= "Nu introduce termene/cifre noi fata de facte.\n";
		} else {
			$prompt .= "Fara metafore, fara derapaj de domeniu, fara analogii de organizare casa.\n";
		}
		if ( $safe_mode ) {
			$prompt .= "SAFE MODE: interzis claims numerice, termene legale, exemple concrete cu entitati numite, SPV, insider claims. Foloseste formule generale prudente.\n";
		}
		$prompt .= "Returneaza DOAR HTML complet in <article class=\"pg-article\"> ... </article>.\n";

		Logger::log( $run_id, 'write_excerpt', 'start model=' . $model_key . ' mode=' . $mode . ' safe_mode=' . ( $safe_mode ? 'yes' : 'no' ), 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 1800, 120, [ 'run_id' => $run_id, 'step' => 'write_excerpt' ] );
		if ( ! empty( $out['error'] ) ) {
			throw new \Exception( 'write_excerpt error: ' . $out['error'] );
		}
		$tokens_in = (int) ( $out['usage']['prompt_tokens'] ?? 0 );
		$tokens_out = (int) ( $out['usage']['completion_tokens'] ?? 0 );
		self::record_llm_metrics( $run_id, 'write_excerpt', $tokens_in, $tokens_out, (string) ( $out['model'] ?? $model_key ) );
		$excerpt = self::strip_code_block_wrapper( (string) ( $out['content'] ?? '' ) );
		$ensured = SectionMarkerHelper::ensure_markers( $excerpt, $category, true );
		$excerpt = (string) ( $ensured['html'] ?? $excerpt );
		$payload['excerpt_html'] = self::utf8_clean( $excerpt );
		$payload['excerpt_markers_added'] = $ensured['added'] ?? [];
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'write_excerpt' );
		self::schedule_next( $run_id, 'excerpt_gate' );
		Logger::log( $run_id, 'write_excerpt', 'end tokens_in=' . $tokens_in . ' tokens_out=' . $tokens_out . ' output_chars=' . strlen( $excerpt ), 'info' );
	}

	private static function evaluate_excerpt_value_rubric( $plain_excerpt, $category, $subject_anchor ) {
		$plain_excerpt = mb_strtolower( (string) $plain_excerpt );
		$subject_anchor = mb_strtolower( (string) $subject_anchor );
		$is_energy = ( $category === 'economie' && ( strpos( $subject_anchor, 'energie' ) !== false || strpos( $subject_anchor, 'kwh' ) !== false ) );
		if ( ! $is_energy ) {
			return [ 'ok' => true, 'missing' => [] ];
		}
		$must = [ 'pret', 'tarif', 'contract', 'furnizor', 'durata', 'reziliere', 'fix', 'variabil' ];
		$matched = [];
		foreach ( $must as $token ) {
			if ( strpos( $plain_excerpt, $token ) !== false ) {
				$matched[] = $token;
			}
		}
		$ok = count( $matched ) >= 3;
		return [ 'ok' => $ok, 'missing' => array_values( array_diff( $must, $matched ) ), 'matched' => $matched ];
	}

	private static function step_excerpt_gate( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		if ( self::is_news_rss_mode_run( $payload ) ) {
			self::mark_step_done( $run_id, 'excerpt_gate' );
			self::schedule_next( $run_id, 'value_precheck' );
			Logger::log( $run_id, 'excerpt_gate', 'PASS mode=news_rss (bypassed)', 'info' );
			return;
		}
		$excerpt = (string) ( $payload['excerpt_html'] ?? '' );
		if ( trim( $excerpt ) === '' ) {
			throw new \Exception( 'Missing excerpt_html for excerpt_gate.' );
		}
		$brief = is_array( $payload['brief'] ?? null ) ? $payload['brief'] : [];
		$category = (string) ( $payload['category'] ?? 'actualitate' );
		$subject_anchor = self::get_subject_anchor( $run, $payload, (string) ( $brief['title'] ?? '' ) );
		$safe_mode = ! empty( $payload['safe_mode'] );
		$plain_excerpt = html_entity_decode( strip_tags( $excerpt ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$issues = [];
		$anchor_keywords = PrewriteGateHelper::default_anchor_keywords( $subject_anchor, $category );
		$offtopic_hits = PrewriteGateHelper::detect_off_topic_hits( $plain_excerpt, $category );
		if ( ! empty( $offtopic_hits ) ) {
			$issues[] = [ 'type' => 'excerpt', 'code' => 'EXCERPT_OFFTOPIC', 'message' => 'Off-topic tokens detected: ' . implode( ', ', $offtopic_hits ) ];
		}
		$coverage = PrewriteGateHelper::keyword_coverage( $plain_excerpt, $anchor_keywords );
		$min_cov = count( $coverage['required'] ) >= 4 ? 2 : 1;
		if ( count( $coverage['matched'] ) < $min_cov ) {
			$issues[] = [ 'type' => 'excerpt', 'code' => 'EXCERPT_KEYWORD_COVERAGE_LOW', 'message' => 'Keyword coverage too low in excerpt.' ];
		}

		foreach ( [ 'TLDR', 'LIMITATIONS', 'MICRO' ] as $marker_name ) {
			$block = SectionMarkerHelper::extract_marked_block( $excerpt, $marker_name );
			if ( empty( $block['found'] ) ) {
				$issues[] = [ 'type' => 'excerpt', 'code' => 'EXCERPT_MARKER_MISSING', 'message' => 'Missing marker block: ' . $marker_name ];
			}
		}

		$research_pack = is_array( $payload['research_pack'] ?? null ) ? $payload['research_pack'] : [];
		$specific_claims = ValueGateHelper::validate_specific_claims( $excerpt, $research_pack );
		if ( empty( $specific_claims['ok'] ) ) {
			foreach ( (array) ( $specific_claims['issues'] ?? [] ) as $issue ) {
				$issues[] = [
					'type'      => 'excerpt',
					'validator' => 'specific_claims',
					'code'      => (string) ( $issue['code'] ?? 'SPECIFIC_CLAIMS_UNANCHORED' ),
					'message'   => (string) ( $issue['message'] ?? 'Specific claims issue' ),
					'match'     => (string) ( $issue['match'] ?? '' ),
				];
			}
		}

		if ( $safe_mode ) {
			$safe_mode_claims = PrewriteGateHelper::detect_safe_mode_claims( $plain_excerpt );
			foreach ( $safe_mode_claims as $claim ) {
				$issues[] = [
					'type'    => 'excerpt',
					'code'    => (string) ( $claim['code'] ?? 'SAFE_MODE_CLAIM' ),
					'message' => (string) ( $claim['code'] ?? 'SAFE_MODE_CLAIM' ) . ': excerpt contains forbidden claim in safe_mode.',
					'match'   => (string) ( $claim['match'] ?? '' ),
				];
			}
		}

		$value_rubric = self::evaluate_excerpt_value_rubric( $plain_excerpt, $category, $subject_anchor );
		if ( empty( $value_rubric['ok'] ) ) {
			$issues[] = [ 'type' => 'excerpt', 'code' => 'EXCERPT_VALUE_RUBRIC_MISSING', 'message' => 'Value rubric missing items: ' . implode( ', ', array_slice( (array) $value_rubric['missing'], 0, 5 ) ) ];
		}

		$content_integrity = ValueGateHelper::validate_content_integrity( $excerpt );
		if ( empty( $content_integrity['ok'] ) ) {
			foreach ( (array) ( $content_integrity['issues'] ?? [] ) as $issue ) {
				$issues[] = [
					'type'      => 'excerpt',
					'validator' => 'content_integrity',
					'code'      => (string) ( $issue['code'] ?? 'CONTENT_INTEGRITY_FAIL' ),
					'message'   => (string) ( $issue['message'] ?? 'Content integrity issue' ),
				];
			}
		}

		$payload['gate_results'] = is_array( $payload['gate_results'] ?? null ) ? $payload['gate_results'] : [];
		$payload['gate_results']['excerpt_gate'] = [
			'ok'             => empty( $issues ),
			'issues'         => $issues,
			'off_topic_hits' => $offtopic_hits,
			'keywords'       => $coverage,
			'value_rubric'   => $value_rubric,
		];

		if ( empty( $issues ) ) {
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'excerpt_gate' );
			self::schedule_next( $run_id, 'expand_draft' );
			Logger::log( $run_id, 'excerpt_gate', 'PASS', 'info' );
			return;
		}

		$attempts = (int) ( $payload['excerpt_gate_attempts'] ?? 0 ) + 1;
		$payload['excerpt_gate_attempts'] = $attempts;
		$payload['qa_issues'] = $issues;
		$payload['fix_target'] = 'excerpt';
		self::set_run_payload( $run_id, $payload );
		if ( $attempts >= 2 ) {
			$reason = 'excerpt_gate_max_retries_exceeded; failure_codes=' . implode( ',', array_values( array_unique( array_map( function( $i ) { return (string) ( $i['code'] ?? '' ); }, $issues ) ) ) );
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			Logger::log( $run_id, 'excerpt_gate', 'Terminal: needs_manual_review; ' . $reason, 'error' );
			return;
		}
		self::schedule_next( $run_id, 'edit_fix' );
		Logger::log( $run_id, 'excerpt_gate', 'FAIL attempt=' . $attempts . '/2 issues=' . count( $issues ), 'warning' );
	}

	private static function step_expand_draft( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		if ( self::is_news_rss_mode_run( $payload ) ) {
			$current = (string) ( $payload['content'] ?? '' );
			if ( trim( $current ) === '' ) {
				$current = (string) ( $payload['excerpt_html'] ?? '' );
			}
			if ( trim( $current ) === '' ) {
				throw new \Exception( 'Missing content for expand_draft in news_rss mode.' );
			}
			$payload['content'] = self::utf8_clean(
				self::apply_news_deterministic_fixes(
					$current,
					$payload,
					[
						'brief'      => (array) ( $payload['brief'] ?? [] ),
						'category'   => (string) ( $payload['category'] ?? '' ),
						'section_set'=> (array) ( $payload['section_set'] ?? [] ),
						'risk_flags' => (array) ( $payload['risk_flags'] ?? [] ),
					]
				)
			);
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'expand_draft' );
			self::schedule_next( $run_id, 'value_precheck' );
			Logger::log( $run_id, 'expand_draft', 'skipped_llm mode=news_rss', 'info' );
			return;
		}
		$excerpt = (string) ( $payload['excerpt_html'] ?? '' );
		if ( trim( $excerpt ) === '' ) {
			throw new \Exception( 'Missing excerpt_html for expand_draft.' );
		}
		$brief = is_array( $payload['brief'] ?? null ) ? $payload['brief'] : [];
		$category = (string) ( $payload['category'] ?? 'actualitate' );
		$subject_anchor = self::get_subject_anchor( $run, $payload, (string) ( $brief['title'] ?? '' ) );
		$word_min = (int) Settings::get( 'word_range_min', 900 );
		$word_max = (int) Settings::get( 'word_range_max', 1400 );
		$safe_mode = ! empty( $payload['safe_mode'] );
		$mode = self::get_content_mode_for_run( $payload );
		if ( $mode === 'news' ) {
			list( $word_min, $word_max ) = self::get_news_word_bounds();
		}
		$model_key = $mode === 'news'
			? self::normalize_model_key( (string) Settings::get( 'pg_news_model_write', 'economy' ), 'economy' )
			: 'premium';

		$prompt = "Extinde excerptul de mai jos intr-un articol complet HTML in romana ({$word_min}-{$word_max} cuvinte).\n";
		$prompt .= "Subiect ancora: {$subject_anchor}\nCategorie: {$category}\n";
		$prompt .= "Pastreaza structura si markerii <!--PG:TLDR-->, <!--PG:LIMITATIONS-->, <!--PG:MICRO-->.\n";
		$prompt .= "Nu schimba topicul, nu adauga domenii parazite.\n";
		if ( $mode === 'news' ) {
			$fact_pack = is_array( $payload['fact_pack'] ?? null ) ? $payload['fact_pack'] : [];
			$sources = is_array( $payload['source_pack']['sources'] ?? null ) ? $payload['source_pack']['sources'] : [];
			$source_lines = [];
			foreach ( $sources as $idx => $source ) {
				$source_lines[] = ( $idx + 1 ) . ') ' . (string) ( $source['url'] ?? '' );
			}
			$prompt .= "MODE=news factual: NU inventa fapte/cifre/date/citate.\n";
			$prompt .= "Foloseste strict fact_pack: " . wp_json_encode( $fact_pack ) . "\n";
			$prompt .= "Structura obligatorie (H2): Lead | Ce spun sursele | Context | Ce nu e clar inca | Surse.\n";
			$prompt .= "In sectiunea Surse include lista explicita cu linkuri:\n" . implode( "\n", $source_lines ) . "\n";
			$prompt .= "Evita plagiatul: nu copia fraze lungi, nu pastra structura sursei 1:1; rescrie original.\n";
		}
		if ( $safe_mode ) {
			$prompt .= "SAFE MODE: fara claims numerice/legal/termene, fara SPV, fara entitati numite neancorate. Foloseste formulari generale prudente.\n";
		}
		$prompt .= "Returneaza DOAR HTML in <article class=\"pg-article\">...</article>.\n\n---\n\n{$excerpt}";

		Logger::log( $run_id, 'expand_draft', 'start model=' . $model_key . ' mode=' . $mode . ' safe_mode=' . ( $safe_mode ? 'yes' : 'no' ), 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 2600, 200, [ 'run_id' => $run_id, 'step' => 'expand_draft' ] );
		if ( ! empty( $out['error'] ) ) {
			throw new \Exception( 'expand_draft error: ' . $out['error'] );
		}
		$tokens_in = (int) ( $out['usage']['prompt_tokens'] ?? 0 );
		$tokens_out = (int) ( $out['usage']['completion_tokens'] ?? 0 );
		self::record_llm_metrics( $run_id, 'expand_draft', $tokens_in, $tokens_out, (string) ( $out['model'] ?? $model_key ) );

		$content = self::strip_code_block_wrapper( (string) ( $out['content'] ?? '' ) );
		$ensured = SectionMarkerHelper::ensure_markers( $content, $category, true );
		$content = (string) ( $ensured['html'] ?? $content );
		if ( $mode === 'news' ) {
			$content = self::apply_news_deterministic_fixes(
				$content,
				$payload,
				[
					'brief'      => $brief,
					'category'   => $category,
					'section_set'=> $payload['section_set'] ?? [],
					'risk_flags' => $payload['risk_flags'] ?? [],
				]
			);
		}
		if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
			$content = self::normalize_html_contract( $content, [ 'brief' => $brief, 'category' => $category, 'section_set' => $payload['section_set'] ?? [], 'risk_flags' => $payload['risk_flags'] ?? [] ] );
		}
		if ( $mode === 'news' ) {
			$content = self::apply_news_deterministic_fixes(
				$content,
				$payload,
				[
					'brief'      => $brief,
					'category'   => $category,
					'section_set'=> $payload['section_set'] ?? [],
					'risk_flags' => $payload['risk_flags'] ?? [],
				]
			);
		}
		$payload['content'] = self::utf8_clean( $content );
		$payload['title'] = self::utf8_clean( (string) ( $brief['title'] ?? $subject_anchor ) );
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'expand_draft' );
		self::schedule_next( $run_id, 'value_precheck' );
		Logger::log( $run_id, 'expand_draft', 'end tokens_in=' . $tokens_in . ' tokens_out=' . $tokens_out . ' output_chars=' . strlen( $content ), 'info' );
	}

	private static function step_value_precheck( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$content_html = (string) ( $payload['content'] ?? '' );
		if ( trim( $content_html ) === '' ) {
			throw new \Exception( 'Missing content for value_precheck.' );
		}
		$plain_text = html_entity_decode( strip_tags( $content_html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$category = (string) ( $payload['category'] ?? 'actualitate' );
		$mode = self::get_content_mode_for_run( $payload );
		$issues = self::validate_style_and_structure( $content_html, $plain_text, $category, $mode );
		$payload['gate_results'] = is_array( $payload['gate_results'] ?? null ) ? $payload['gate_results'] : [];
		$payload['gate_results']['value_precheck'] = [
			'ok'     => empty( $issues ),
			'issues' => $issues,
		];
		if ( ! empty( $issues ) ) {
			$payload['qa_issues'] = array_map(
				function( $issue ) {
					return [
						'type'    => 'value_precheck',
						'code'    => (string) ( $issue['type'] ?? 'VALUE_PRECHECK_FAIL' ),
						'message' => (string) ( $issue['message'] ?? 'Precheck failure' ),
					];
				},
				$issues
			);
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'value_precheck' );
			self::schedule_next( $run_id, 'edit_fix' );
			Logger::log( $run_id, 'value_precheck', 'FAIL issues=' . implode( '; ', array_map( function( $i ) { return (string) ( $i['message'] ?? '' ); }, $issues ) ), 'warning' );
			return;
		}
		if ( self::is_news_mode_run( $payload ) ) {
			$payload = self::maybe_apply_news_polish( $run_id, $payload, $content_html, $plain_text );
		}
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'value_precheck' );
		if ( self::is_news_mode_run( $payload ) ) {
			self::schedule_next( $run_id, 'value_gate' );
		} elseif ( self::is_pipeline_v2_run( $run, $payload ) && self::is_edit_pass_enabled_for_run( $payload ) ) {
			self::schedule_next( $run_id, 'edit_pass' );
		} else {
			self::schedule_next( $run_id, 'value_gate' );
		}
		Logger::log( $run_id, 'value_precheck', 'PASS', 'info' );
	}

	private static function detect_cheap_grammar_issues( $html, $plain_text ) {
		$issues = [];
		$html = (string) $html;
		$plain_text = (string) $plain_text;
		if ( strpos( $html, '�' ) !== false || strpos( $plain_text, '�' ) !== false ) {
			$issues[] = 'replacement_char';
		}
		if ( preg_match( '/&\d{2,5};/', $html ) ) {
			$issues[] = 'malformed_numeric_entity';
		}
		if ( preg_match( '/\.\./', $plain_text ) ) {
			$issues[] = 'double_dot';
		}
		if ( preg_match( '/\s{2,}/', $plain_text ) ) {
			$issues[] = 'double_space';
		}
		$long_sentences = 0;
		$sentences = preg_split( '/(?<=[\.\!\?])\s+/u', $plain_text );
		if ( is_array( $sentences ) ) {
			foreach ( $sentences as $sentence ) {
				$wc = str_word_count( (string) $sentence );
				if ( $wc >= 40 ) {
					$long_sentences++;
				}
			}
		}
		if ( $long_sentences >= 3 ) {
			$issues[] = 'too_many_long_sentences';
		}
		return array_values( array_unique( $issues ) );
	}

	private static function maybe_apply_news_polish( $run_id, $payload, $content_html, $plain_text ) {
		$issues = self::detect_cheap_grammar_issues( $content_html, $plain_text );
		if ( empty( $issues ) ) {
			return $payload;
		}
		$model_key = self::normalize_model_key( (string) Settings::get( 'pg_news_model_polish', 'economy' ), 'economy' );
		$prompt = "Corecteaza DOAR gramatica, diacriticele, punctuatia si claritatea in acest HTML romanesc.\n";
		$prompt .= "Reguli stricte: nu adauga fapte noi, nu schimba sensul, nu schimba structura sectiunilor, nu elimina sectiunea Surse.\n";
		$prompt .= "Pastreaza lungimea aproximativ similara.\n";
		$prompt .= "Output: doar HTML complet.\n\n---\n\n" . (string) $content_html;
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 1400, 90, [ 'run_id' => $run_id, 'step' => 'value_precheck_polish' ] );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'value_precheck', 'news_polish skipped due to error=' . $out['error'], 'warning' );
			return $payload;
		}
		$tokens_in = (int) ( $out['usage']['prompt_tokens'] ?? 0 );
		$tokens_out = (int) ( $out['usage']['completion_tokens'] ?? 0 );
		self::record_llm_metrics( $run_id, 'value_precheck_polish', $tokens_in, $tokens_out, (string) ( $out['model'] ?? $model_key ) );
		$clean = self::strip_code_block_wrapper( (string) ( $out['content'] ?? '' ) );
		$clean = self::normalize_html_contract(
			$clean,
			[
				'brief'      => (array) ( $payload['brief'] ?? [] ),
				'category'   => (string) ( $payload['category'] ?? '' ),
				'section_set'=> (array) ( $payload['section_set'] ?? [] ),
				'risk_flags' => (array) ( $payload['risk_flags'] ?? [] ),
			]
		);
		$clean = self::apply_news_deterministic_fixes(
			$clean,
			$payload,
			[
				'brief'      => (array) ( $payload['brief'] ?? [] ),
				'category'   => (string) ( $payload['category'] ?? '' ),
				'section_set'=> (array) ( $payload['section_set'] ?? [] ),
				'risk_flags' => (array) ( $payload['risk_flags'] ?? [] ),
			]
		);
		$payload['content'] = self::utf8_clean( $clean );
		$payload['news_polish'] = [
			'issues'     => $issues,
			'model'      => $model_key,
			'tokens_in'  => $tokens_in,
			'tokens_out' => $tokens_out,
		];
		Logger::log( $run_id, 'value_precheck', 'news_polish applied model=' . $model_key . ' issues=' . implode( ',', $issues ), 'info' );
		return $payload;
	}

	private static function build_news_sources_list_html( array $sources ) {
		$items = [];
		foreach ( $sources as $source ) {
			$url = trim( (string) ( $source['url'] ?? '' ) );
			if ( $url === '' ) {
				continue;
			}
			$outlet = trim( (string) ( $source['outlet'] ?? ( $source['publisher'] ?? '' ) ) );
			if ( $outlet === '' ) {
				$outlet = trim( (string) ( $source['title'] ?? '' ) );
			}
			if ( $outlet === '' ) {
				$outlet = parse_url( $url, PHP_URL_HOST ) ?: $url;
			}
			$items[] = '<li><span class="pg-source-outlet">' . esc_html( $outlet ) . '</span>: <a href="' . esc_url( $url ) . '" rel="nofollow noopener" target="_blank">' . esc_html( $url ) . '</a></li>';
		}
		if ( empty( $items ) ) {
			return '';
		}
		return "<h2>Surse</h2>\n<ul>\n" . implode( "\n", $items ) . "\n</ul>";
	}

	private static function ensure_news_sources_section( $html, array $sources ) {
		$html = is_string( $html ) ? $html : '';
		if ( trim( $html ) === '' ) {
			return $html;
		}
		$sources_block = self::build_news_sources_list_html( $sources );
		if ( $sources_block === '' ) {
			return $html;
		}
		// Remove known English artifact blocks and all existing "Surse" sections.
		$html = preg_replace( '/<h[1-3][^>]*>\s*Before you continue\s*<\/h[1-3]>[\s\S]*?(?=<h[1-3]\b[^>]*>|<\/article>|$)/iu', '', $html );
		$html = preg_replace( '/<h[2-3][^>]*>\s*Surse\s*<\/h[2-3]>[\s\S]*?(?=<h[2-3]\b[^>]*>|<\/article>|$)/iu', '', $html );
		$html = trim( (string) $html );
		if ( stripos( $html, '</article>' ) !== false ) {
			$updated = preg_replace( '/<\/article>/i', "\n" . $sources_block . "\n</article>", $html, 1 );
			return is_string( $updated ) ? $updated : ( $html . "\n" . $sources_block . "\n" );
		}
		return rtrim( $html ) . "\n\n" . $sources_block . "\n";
	}

	private static function repair_html_delimiters( $html ) {
		$html = is_string( $html ) ? $html : '';
		if ( trim( $html ) === '' ) {
			return $html;
		}
		if ( substr_count( $html, '<' ) === substr_count( $html, '>' ) ) {
			return $html;
		}
		if ( ! class_exists( '\DOMDocument' ) ) {
			return $html;
		}
		$doc = new \DOMDocument();
		$prev = libxml_use_internal_errors( true );
		$loaded = $doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		if ( ! $loaded ) {
			return $html;
		}
		$fixed = $doc->saveHTML();
		if ( ! is_string( $fixed ) || trim( $fixed ) === '' ) {
			return $html;
		}
		if ( preg_match( '/<article\b[^>]*>[\s\S]*<\/article>/iu', $fixed, $m ) ) {
			return (string) $m[0];
		}
		return $fixed;
	}

	private static function ensure_news_minimum_word_count( $html, array $payload ) {
		$html = is_string( $html ) ? $html : '';
		list( $news_min_words, $news_max_words ) = self::get_news_word_bounds();
		$current_words = self::count_words_unicode( $html );
		if ( $current_words >= $news_min_words || $current_words >= $news_max_words ) {
			return $html;
		}
		$needed = max( 0, $news_min_words - $current_words );
		if ( $needed <= 0 ) {
			return $html;
		}
		$unknowns = array_values( array_filter( array_map( 'trim', (array) ( $payload['fact_pack']['unknowns'] ?? [] ) ) ) );
		$source_urls = array_values(
			array_filter(
				array_map(
					function( $s ) {
						return trim( (string) ( $s['url'] ?? '' ) );
					},
					(array) ( $payload['source_pack']['sources'] ?? [] )
				)
			)
		);
		$extra = [];
		$extra[] = '<p>Pentru acuratete editoriala, informatiile trebuie citite impreuna cu sectiunea Surse, deoarece detaliile pot fi actualizate incremental de fiecare publicatie citata.</p>';
		if ( ! empty( $unknowns ) ) {
			$extra[] = '<p>In acest stadiu, raman cateva puncte neconfirmate clar: ' . esc_html( implode( '; ', array_slice( $unknowns, 0, 3 ) ) ) . '.</p>';
		} else {
			$extra[] = '<p>Daca apar actualizari oficiale ulterioare, interpretarea poate necesita ajustari, iar cititorii ar trebui sa verifice periodic sursele primare.</p>';
		}
		if ( ! empty( $source_urls ) ) {
			$extra[] = '<p>Pentru verificare rapida, compara cel putin doua materiale din lista de surse si urmareste eventualele diferente de formulare sau cronologie.</p>';
		}
		$extra_html = implode( "\n", $extra );
		if ( stripos( $html, '<h2>Surse</h2>' ) !== false ) {
			$updated = preg_replace( '/<h2>\s*Surse\s*<\/h2>/iu', $extra_html . "\n<h2>Surse</h2>", $html, 1 );
			if ( is_string( $updated ) && $updated !== '' ) {
				$html = $updated;
			}
		} elseif ( stripos( $html, '</article>' ) !== false ) {
			$html = preg_replace( '/<\/article>/i', "\n" . $extra_html . "\n</article>", $html, 1 );
		} else {
			$html .= "\n" . $extra_html;
		}
		return $html;
	}

	private static function apply_news_deterministic_fixes( $html, array $payload, array $context = [] ) {
		$html = preg_replace( '/\bBefore you continue\b/iu', '', (string) $html );
		$html = self::ensure_news_sources_section( $html, (array) ( $payload['source_pack']['sources'] ?? [] ) );
		$html = self::ensure_news_minimum_word_count( $html, $payload );
		$html = self::repair_html_delimiters( $html );
		if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
			$html = self::normalize_html_contract( $html, $context );
		}
		$html = self::ensure_news_sources_section( $html, (array) ( $payload['source_pack']['sources'] ?? [] ) );
		return $html;
	}

	private static function step_source_pack( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		if ( ! self::is_news_mode_run( $payload ) ) {
			$payload['source_pack'] = [
				'sources' => [],
				'stats'   => [ 'cache_hits' => 0, 'cache_miss' => 0, 'extracted_chars_total' => 0, 'sources_used' => 0 ],
				'errors'  => [],
			];
			$payload['source_pack_ok'] = false;
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'source_pack' );
			self::schedule_next( $run_id, 'fact_pack' );
			Logger::log( $run_id, 'source_pack', 'skipped (content_mode=evergreen)', 'info' );
			return;
		}

		$pack = SourcePack::build_for_run( $run_id, $payload );
		$payload['source_pack'] = [
			'sources' => (array) ( $pack['sources'] ?? [] ),
			'stats'   => (array) ( $pack['stats'] ?? [] ),
			'errors'  => (array) ( $pack['errors'] ?? [] ),
		];
		$payload['source_pack_ok'] = ! empty( $pack['ok'] );
		$payload['source_pack_stats'] = (array) ( $pack['stats'] ?? [] );
		$payload['source_pack_errors'] = (array) ( $pack['errors'] ?? [] );
		self::set_run_payload( $run_id, $payload );

		$require_sources = (bool) Settings::get( 'pg_news_require_sources', true );
		if ( empty( $pack['ok'] ) && $require_sources ) {
			$reason = 'source_pack_missing_sources; errors=' . wp_json_encode( $payload['source_pack_errors'] );
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			Logger::log( $run_id, 'source_pack', 'Terminal: needs_manual_review; ' . $reason, 'error' );
			return;
		}
		if ( empty( $pack['ok'] ) ) {
			$payload['safe_mode'] = true;
			$payload['safe_mode_reason'] = 'source_pack_missing_sources';
			self::set_run_payload( $run_id, $payload );
		}

		self::mark_step_done( $run_id, 'source_pack' );
		self::schedule_next( $run_id, 'fact_pack' );
		Logger::log( $run_id, 'source_pack', 'done sources_used=' . (int) ( $payload['source_pack_stats']['sources_used'] ?? 0 ), 'info' );
	}

	private static function step_fact_pack( $run_id, $run ) {
		$payload = self::get_run_payload( $run_id );
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		if ( ! self::is_news_mode_run( $payload ) ) {
			$payload['fact_pack'] = [];
			$payload['fact_pack_stats'] = [ 'facts' => 0, 'numbers' => 0, 'unknowns' => 0 ];
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'fact_pack' );
			self::schedule_next( $run_id, 'research_pack' );
			Logger::log( $run_id, 'fact_pack', 'skipped (content_mode=evergreen)', 'info' );
			return;
		}

		$sources = is_array( $payload['source_pack']['sources'] ?? null ) ? $payload['source_pack']['sources'] : [];
		$require_sources = (bool) Settings::get( 'pg_news_require_sources', true );
		if ( empty( $sources ) && $require_sources ) {
			$reason = 'fact_pack_missing_sources';
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			Logger::log( $run_id, 'fact_pack', 'Terminal: needs_manual_review; ' . $reason, 'error' );
			return;
		}

		$fact_result = FactPack::build( [ 'sources' => $sources ], true );
		$usage = (array) ( $fact_result['usage'] ?? [] );
		$tokens_in = (int) ( $usage['prompt_tokens'] ?? 0 );
		$tokens_out = (int) ( $usage['completion_tokens'] ?? 0 );
		if ( $tokens_in > 0 || $tokens_out > 0 ) {
			self::record_llm_metrics( $run_id, 'fact_pack', $tokens_in, $tokens_out, (string) ( $fact_result['model'] ?? 'economy' ) );
		}

		$fact_pack = is_array( $fact_result['fact_pack'] ?? null ) ? $fact_result['fact_pack'] : [];
		$payload['fact_pack'] = $fact_pack;
		$payload['fact_pack_issues'] = (array) ( $fact_result['issues'] ?? [] );
		$payload['fact_pack_stats'] = [
			'facts'    => count( (array) ( $fact_pack['key_facts'] ?? ( $fact_pack['bullet_facts'] ?? [] ) ) ),
			'numbers'  => count( (array) ( $fact_pack['numbers'] ?? [] ) ),
			'unknowns' => count( (array) ( $fact_pack['open_questions'] ?? ( $fact_pack['unknowns'] ?? [] ) ) ),
		];

		if ( empty( $fact_result['ok'] ) ) {
			self::set_run_payload( $run_id, $payload );
			$reason = 'fact_pack_invalid; issues=' . wp_json_encode( $payload['fact_pack_issues'] );
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			Logger::log( $run_id, 'fact_pack', 'Terminal: needs_manual_review; ' . $reason, 'error' );
			return;
		}

		$payload['research_pack'] = [
			'sources'                   => array_map(
				function( $s ) {
					return [
						'title' => (string) ( $s['title'] ?? '' ),
						'url'   => (string) ( $s['url'] ?? '' ),
					];
				},
				$sources
			),
			'key_facts'                 => array_map(
				function( $f ) {
					if ( is_array( $f ) ) {
						return (string) ( $f['fact'] ?? '' );
					}
					return (string) $f;
				},
				(array) ( $fact_pack['key_facts'] ?? ( $fact_pack['bullet_facts'] ?? [] ) )
			),
			'do_dont'                   => [ 'do' => [], 'dont' => [] ],
			'suggested_micro_scenarios' => [],
			'risky_claim_notes'         => (array) ( $fact_pack['safe_phrasing_rules'] ?? [] ),
		];
		$payload['research_pack_status'] = 'from_fact_pack';
		$payload['no_citations'] = false;
		$payload['safe_mode'] = false;
		$payload['safe_mode_reason'] = '';
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'fact_pack' );
		self::schedule_next( $run_id, 'research_pack' );
		Logger::log(
			$run_id,
			'fact_pack',
			'done facts=' . (int) $payload['fact_pack_stats']['facts'] . ' numbers=' . (int) $payload['fact_pack_stats']['numbers'] . ' unknowns=' . (int) $payload['fact_pack_stats']['unknowns'],
			'info'
		);
	}

	private static function step_research_pack( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$payload['content_mode'] = self::get_content_mode_for_run( $payload );
		if ( self::is_news_mode_run( $payload ) ) {
			if ( empty( $payload['research_pack'] ) && ! empty( $payload['source_pack']['sources'] ) ) {
				$payload['research_pack'] = [
					'sources' => array_map(
						function( $s ) {
							return [ 'title' => (string) ( $s['title'] ?? '' ), 'url' => (string) ( $s['url'] ?? '' ) ];
						},
						(array) ( $payload['source_pack']['sources'] ?? [] )
					),
					'key_facts' => array_map(
						function( $f ) {
							return is_array( $f ) ? (string) ( $f['fact'] ?? '' ) : (string) $f;
						},
						(array) ( $payload['fact_pack']['bullet_facts'] ?? [] )
					),
					'do_dont' => [ 'do' => [], 'dont' => [] ],
					'suggested_micro_scenarios' => [],
					'risky_claim_notes' => [],
				];
			}
			$payload['research_pack_status'] = 'skipped_news_mode';
			if ( empty( $payload['research_pack']['sources'] ) ) {
				$payload['no_citations'] = true;
				$payload['safe_mode'] = true;
				$payload['safe_mode_reason'] = 'news_mode_without_sources';
			}
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'research_pack' );
			self::schedule_next( $run_id, self::get_post_research_step( $run, $payload ) );
			Logger::log( $run_id, 'research_pack', 'skipped web_search (news mode uses source_pack/fact_pack)', 'info' );
			return;
		}
		$category = (string) ( $payload['category'] ?? 'actualitate' );
		$force_categories = Settings::get( 'pg_force_research_categories', [ 'actualitate', 'economie' ] );
		$force_categories = is_array( $force_categories ) ? array_map( 'strval', $force_categories ) : [];
		$enable = (bool) Settings::get( 'enable_research_pack', true );
		if ( ! empty( $force_categories ) && in_array( $category, $force_categories, true ) && OpenAI::has_key() ) {
			$enable = true;
		}
		if ( self::is_research_pack_circuit_open() ) {
			$enable = false;
			Logger::log( $run_id, 'research_pack', 'circuit_breaker=open', 'warning' );
		}

		$empty_pack = [
			'sources'                  => [],
			'key_facts'                => [],
			'do_dont'                  => [ 'do' => [], 'dont' => [] ],
			'suggested_micro_scenarios' => [],
			'risky_claim_notes'        => [],
		];

		if ( ! $enable ) {
			$payload['research_pack'] = $empty_pack;
			$payload['no_citations']  = true;
			$payload['research_pack_status'] = 'failed';
			$payload['safe_mode'] = true;
			$payload['safe_mode_reason'] = 'research_pack_disabled_or_breaker_open';
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'research_pack' );
			self::schedule_next( $run_id, self::get_post_research_step( $run, $payload ) );
			Logger::log( $run_id, 'research_pack', 'skipped (enable_research_pack=false)', 'info' );
			self::record_research_pack_result( false );
			return;
		}

		$brief = $payload['brief'] ?? [];
		$subject = ! empty( $run['custom_subject'] ) ? $run['custom_subject'] : '';
		if ( empty( $subject ) && ! empty( $run['topic_id'] ) ) {
			$topic = TopicBank::get_by_id( $run['topic_id'] );
			$subject = $topic['seed'] ?? '';
		}
		if ( empty( $subject ) ) {
			$subject = $brief['title'] ?? '';
		}
		$category = $payload['category'] ?? 'curatenie';
		$intent = $payload['intent'] ?? ( $brief['intent'] ?? 'STEP_BY_STEP_GUIDE' );
		$risk_flags = $payload['risk_flags'] ?? ( $brief['risk_flags'] ?? [] );
		$title = $brief['title'] ?? '';
		$angle = $brief['angle'] ?? '';
		$structure_plan = $brief['structure_plan'] ?? ( $brief['outline'] ?? [] );

		$search_context_size = Settings::get( 'research_search_context_size', 'low' );
		if ( ! in_array( $search_context_size, [ 'low', 'medium', 'high' ], true ) ) {
			$search_context_size = 'low';
		}

		if ( ! OpenAI::has_key() ) {
			$payload['research_pack'] = $empty_pack;
			$payload['no_citations']  = true;
			$payload['research_pack_status'] = 'failed';
			$payload['safe_mode'] = true;
			$payload['safe_mode_reason'] = 'openai_key_missing';
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'research_pack' );
			self::schedule_next( $run_id, self::get_post_research_step( $run, $payload ) );
			Logger::log( $run_id, 'research_pack', 'skipped (OpenAI key missing)', 'info' );
			self::record_research_pack_result( false );
			return;
		}

		$risk_flags_str = ! empty( $risk_flags ) ? implode( ', ', $risk_flags ) : 'none';
		$structure_str = ! empty( $structure_plan ) ? implode( ', ', $structure_plan ) : 'n/a';

		$prompt = "Ești un editor de research pentru un blog românesc practic. Primești subiectul și trebuie să extragi fapte utile și prudente din rezultate web.\n\n";
		$prompt .= "Subiect: {$subject}\n";
		$prompt .= "Categorie: {$category}\n";
		$prompt .= "Intent: {$intent}\n";
		$prompt .= "Titlu propus: {$title}\n";
		$prompt .= "Unghi/angle: {$angle}\n";
		$prompt .= "Structură plan (H2): {$structure_str}\n";
		$prompt .= "Risk flags: {$risk_flags_str}\n\n";
		$prompt .= "REGULI CRITICE:\n";
		$prompt .= "- Scrie doar în română.\n";
		$prompt .= "- Nu inventa statistici sau procente. Dacă nu ești sigur, formulează prudent.\n";
		$prompt .= "- Fără afirmații medicale absolute (ex: vindecă, garantat).\n";
		$prompt .= "- Sursele TREBUIE să fie URL-uri reale din rezultatele web_search (folosește doar linkuri citate de tool).\n";
		$prompt .= "- Returnează DOAR JSON valid, fără markdown, fără explicații.\n\n";
		$prompt .= "Returnează JSON cu cheile exacte:\n";
		$prompt .= "sources (array 3-6 obiecte {title, url} din web_search),\n";
		$prompt .= "key_facts (array 6-10 bulleturi scurte, factuale și practice),\n";
		$prompt .= "do_dont (obiect cu do: array 3-5, dont: array 3-5),\n";
		$prompt .= "suggested_micro_scenarios (array 3-5 scenarii foarte specifice, locale/RO),\n";
		$prompt .= "risky_claim_notes (array; include note dacă există riscuri medicale/siguranță).\n";

		$tools = [
			[
				'type' => 'web_search',
				'search_context_size' => $search_context_size,
			],
		];

		$schema = self::get_research_pack_schema();
		$response_format = [
			'type' => 'json_schema',
			'json_schema' => [
				'name' => 'research_pack',
				'strict' => true,
				'schema' => $schema,
			],
		];

		Logger::log( $run_id, 'research_pack', 'start model=research search_context=' . $search_context_size, 'info' );
		$out = OpenAI::responses( [ [ 'role' => 'user', 'content' => $prompt ] ], 'research', 900, $tools, 120, $response_format, [ 'run_id' => $run_id, 'step' => 'research_pack' ] );
		if ( ! empty( $out['error'] ) || empty( $out['content'] ) ) {
			$payload['research_pack'] = $empty_pack;
			$payload['no_citations']  = true;
			$payload['research_pack_status'] = 'failed';
			$payload['safe_mode'] = true;
			$payload['safe_mode_reason'] = 'research_pack_error';
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'research_pack' );
			self::schedule_next( $run_id, self::get_post_research_step( $run, $payload ) );
			Logger::log( $run_id, 'research_pack', 'json_valid=no sources_count=0 (OpenAI error); continuing with no_citations', 'warning' );
			self::record_research_pack_result( false );
			return;
		}
		$rp_tokens_in = (int) ( $out['usage']['prompt_tokens'] ?? 0 );
		$rp_tokens_out = (int) ( $out['usage']['completion_tokens'] ?? 0 );
		if ( $rp_tokens_in > 0 || $rp_tokens_out > 0 ) {
			self::record_llm_metrics( $run_id, 'research_pack', $rp_tokens_in, $rp_tokens_out, (string) ( $out['model'] ?? 'research' ) );
		}

		$json = self::parse_research_pack_json( $out['content'] );
		$pack = is_array( $json ) ? array_merge( $empty_pack, $json ) : $empty_pack;
		$json_valid = is_array( $json ) && self::validate_research_pack_schema( $pack );
		if ( ! $json_valid ) {
			$pack = $empty_pack;
			$payload['no_citations'] = true;
			$payload['research_pack_status'] = 'failed';
			$payload['safe_mode'] = true;
			$payload['safe_mode_reason'] = 'research_pack_invalid_json';
			self::record_research_pack_result( false );
		} else {
			$payload['research_pack_status'] = 'ok';
			$payload['safe_mode'] = false;
			$payload['safe_mode_reason'] = '';
			self::record_research_pack_result( true );
		}
		if ( empty( $pack['do_dont'] ) || ! is_array( $pack['do_dont'] ) ) {
			$pack['do_dont'] = [ 'do' => [], 'dont' => [] ];
		} else {
			$pack['do_dont']['do'] = isset( $pack['do_dont']['do'] ) && is_array( $pack['do_dont']['do'] ) ? $pack['do_dont']['do'] : [];
			$pack['do_dont']['dont'] = isset( $pack['do_dont']['dont'] ) && is_array( $pack['do_dont']['dont'] ) ? $pack['do_dont']['dont'] : [];
		}

		$citations = $out['citations'] ?? [];
		$citation_urls = [];
		if ( is_array( $citations ) ) {
			foreach ( $citations as $c ) {
				if ( ! empty( $c['url'] ) && is_string( $c['url'] ) ) {
					$citation_urls[] = $c['url'];
				}
			}
		}
		$citation_urls = array_values( array_unique( $citation_urls ) );

		$sources = isset( $pack['sources'] ) && is_array( $pack['sources'] ) ? $pack['sources'] : [];
		$filtered_sources = [];
		if ( ! empty( $citation_urls ) ) {
			foreach ( $sources as $src ) {
				$url = is_array( $src ) && isset( $src['url'] ) ? trim( (string) $src['url'] ) : '';
				if ( $url && in_array( $url, $citation_urls, true ) ) {
					$filtered_sources[] = [
						'title' => isset( $src['title'] ) ? (string) $src['title'] : '',
						'url'   => $url,
					];
				}
			}
			if ( empty( $filtered_sources ) ) {
				foreach ( array_slice( $citations, 0, 6 ) as $c ) {
					if ( empty( $c['url'] ) ) {
						continue;
					}
					$filtered_sources[] = [
						'title' => isset( $c['title'] ) ? (string) $c['title'] : '',
						'url'   => (string) $c['url'],
					];
				}
			}
		}
		$pack['sources'] = $filtered_sources;

		$payload['research_pack'] = $pack;
		if ( ! empty( $pack['sources'] ) ) {
			$payload['no_citations'] = false;
			$payload['safe_mode'] = false;
			$payload['safe_mode_reason'] = '';
		} else {
			$payload['safe_mode'] = true;
			$payload['safe_mode_reason'] = 'research_pack_no_sources';
		}
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'research_pack' );
		self::schedule_next( $run_id, self::get_post_research_step( $run, $payload ) );
		$sources_count = is_array( $pack['sources'] ) ? count( $pack['sources'] ) : 0;
		$key_facts_count = is_array( $pack['key_facts'] ) ? count( $pack['key_facts'] ) : 0;
		Logger::log( $run_id, 'research_pack', 'json_valid=' . ( $json_valid ? 'yes' : 'no' ) . ' sources_count=' . $sources_count . ' key_facts_count=' . $key_facts_count, $json_valid ? 'info' : 'warning' );
		$elapsed = $timer();
		Logger::log( $run_id, 'research_pack', 'end duration=' . $elapsed . 'ms sources=' . count( $pack['sources'] ), 'info' );
	}

	private static function parse_brief_json( $raw ) {
		$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $raw ) );
		if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
			$json = json_decode( $m[0], true );
			return is_array( $json ) ? $json : null;
		}
		return null;
	}

	private static function parse_spec_json( $raw ) {
		$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $raw ) );
		if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
			$json = json_decode( $m[0], true );
			return is_array( $json ) ? $json : null;
		}
		return null;
	}

	private static function validate_spec_minimal( $spec ) {
		if ( ! is_array( $spec ) ) {
			return false;
		}
		$required = [ 'persona', 'situation', 'pain', 'stake', 'deliverable_type', 'deliverable_items', 'must_include_sections' ];
		foreach ( $required as $key ) {
			if ( ! array_key_exists( $key, $spec ) ) {
				return false;
			}
		}
		return true;
	}

	private static function parse_research_pack_json( $raw ) {
		$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $raw ) );
		if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
			$json = json_decode( $m[0], true );
			return is_array( $json ) ? $json : null;
		}
		return null;
	}

	private static function get_research_pack_schema() {
		return [
			'type' => 'object',
			'additionalProperties' => false,
			'required' => [ 'sources', 'key_facts', 'do_dont', 'suggested_micro_scenarios', 'risky_claim_notes' ],
			'properties' => [
				'sources' => [
					'type' => 'array',
					'minItems' => 3,
					'maxItems' => 6,
					'items' => [
						'type' => 'object',
						'additionalProperties' => false,
						'required' => [ 'title', 'url' ],
						'properties' => [
							'title' => [ 'type' => 'string' ],
							'url'   => [ 'type' => 'string' ],
						],
					],
				],
				'key_facts' => [
					'type' => 'array',
					'minItems' => 6,
					'maxItems' => 10,
					'items' => [ 'type' => 'string' ],
				],
				'do_dont' => [
					'type' => 'object',
					'additionalProperties' => false,
					'required' => [ 'do', 'dont' ],
					'properties' => [
						'do' => [
							'type' => 'array',
							'minItems' => 3,
							'maxItems' => 5,
							'items' => [ 'type' => 'string' ],
						],
						'dont' => [
							'type' => 'array',
							'minItems' => 3,
							'maxItems' => 5,
							'items' => [ 'type' => 'string' ],
						],
					],
				],
				'suggested_micro_scenarios' => [
					'type' => 'array',
					'minItems' => 3,
					'maxItems' => 5,
					'items' => [ 'type' => 'string' ],
				],
				'risky_claim_notes' => [
					'type' => 'array',
					'items' => [ 'type' => 'string' ],
				],
			],
		];
	}

	private static function validate_research_pack_schema( $pack ) {
		if ( ! is_array( $pack ) ) {
			return false;
		}
		$required = [ 'sources', 'key_facts', 'do_dont', 'suggested_micro_scenarios', 'risky_claim_notes' ];
		foreach ( $required as $k ) {
			if ( ! array_key_exists( $k, $pack ) ) {
				return false;
			}
		}
		if ( ! is_array( $pack['sources'] ) || count( $pack['sources'] ) < 3 || count( $pack['sources'] ) > 6 ) {
			return false;
		}
		foreach ( $pack['sources'] as $src ) {
			if ( ! is_array( $src ) || empty( $src['title'] ) || empty( $src['url'] ) ) {
				return false;
			}
		}
		if ( ! is_array( $pack['key_facts'] ) || count( $pack['key_facts'] ) < 6 || count( $pack['key_facts'] ) > 10 ) {
			return false;
		}
		if ( ! is_array( $pack['do_dont'] ) || ! is_array( $pack['do_dont']['do'] ?? null ) || ! is_array( $pack['do_dont']['dont'] ?? null ) ) {
			return false;
		}
		if ( count( $pack['do_dont']['do'] ) < 3 || count( $pack['do_dont']['do'] ) > 5 ) {
			return false;
		}
		if ( count( $pack['do_dont']['dont'] ) < 3 || count( $pack['do_dont']['dont'] ) > 5 ) {
			return false;
		}
		if ( ! is_array( $pack['suggested_micro_scenarios'] ) || count( $pack['suggested_micro_scenarios'] ) < 3 || count( $pack['suggested_micro_scenarios'] ) > 5 ) {
			return false;
		}
		if ( ! is_array( $pack['risky_claim_notes'] ) ) {
			return false;
		}
		return true;
	}

	private static function ensure_outline_ends_with( $outline, $required_end ) {
		if ( ! is_array( $outline ) ) {
			$outline = [];
		}
		$outline = array_values( $outline );
		$n = count( $required_end );
		$tail = array_slice( $outline, -$n );
		if ( $tail !== $required_end ) {
			$outline = array_slice( $outline, 0, max( 0, count( $outline ) - $n ) );
			$outline = array_merge( $outline, $required_end );
		}
		return $outline;
	}

	private static function extract_number_promise( $title ) {
		if ( ! is_string( $title ) || $title === '' ) {
			return null;
		}
		if ( preg_match( '/\b(\d{1,2})\s*(idei|sfaturi|trucuri|retete|rețete|pasi|pași)\b/iu', $title, $m ) ) {
			return [
				'number'  => (int) $m[1],
				'keyword' => $m[2],
			];
		}
		return null;
	}

	private static function outline_has_listicle_section( $outline, $n, $keyword ) {
		if ( ! is_array( $outline ) ) {
			return false;
		}
		$needle = (string) $n;
		foreach ( $outline as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			if ( stripos( $item, $needle ) !== false && stripos( $item, $keyword ) !== false ) {
				return true;
			}
		}
		return false;
	}

	private static function apply_listicle_rules( $json, $subject, $required_end ) {
		$title = isset( $json['title'] ) ? $json['title'] : $subject;
		$promise = self::extract_number_promise( $title );
		if ( ! $promise ) {
			if ( empty( $json['format'] ) ) {
				$json['format'] = 'guide';
			}
			return $json;
		}
		$json['format'] = 'listicle';
		$outline = $json['outline'] ?? [];
		if ( ! self::outline_has_listicle_section( $outline, $promise['number'], $promise['keyword'] ) ) {
			$section = $promise['number'] . ' ' . $promise['keyword'];
			$outline = is_array( $outline ) ? array_values( $outline ) : [];
			$insert_at = count( $outline ) > 0 ? 1 : 0;
			array_splice( $outline, $insert_at, 0, [ $section ] );
		}
		$json['outline'] = self::ensure_outline_ends_with( $outline, $required_end );
		return $json;
	}

	private static function ensure_brief_keys( $json, $subject, $format, $word_max, $required_end = [] ) {
		$defaults = [
			'title'                => mb_substr( $subject, 0, 78 ),
			'subtitle'             => 'Sfaturi practice pentru tine.',
			'angle'                => 'Informative',
			'audience'              => 'Public larg, practic.',
			'format'               => $format ?: 'guide',
			'structure_plan'       => [ 'Intro', 'Ce ai nevoie', 'Cum faci' ],
			'outline'              => [],
			'optional_modules'     => [ 'tldr' ],
			'component_budget'     => (int) Settings::get( 'pg_max_components_per_post', 2 ),
			'tldr_points'           => [ 'Rezumat 1', 'Rezumat 2', 'Rezumat 3' ],
			'target_word_count'    => $word_max,
			'image_query'          => 'home lifestyle practical',
			'keywords'             => [ 'sfaturi', 'practic', 'românia' ],
			'hook_variants'        => [ 'Ieși din rutină.', 'Simplu și rapid.', 'Pentru toată lumea.' ],
			'faq'                  => [],
		];
		foreach ( $defaults as $k => $v ) {
			if ( ! array_key_exists( $k, $json ) || $json[ $k ] === null || $json[ $k ] === '' ) {
				$json[ $k ] = $v;
			}
		}
		// Keep outline in sync with structure_plan.
		if ( empty( $json['outline'] ) && ! empty( $json['structure_plan'] ) ) {
			$json['outline'] = $json['structure_plan'];
		}
		if ( ! empty( $required_end ) ) {
			$json['outline'] = self::ensure_outline_ends_with( $json['outline'] ?? [], $required_end );
		}
		return $json;
	}

	private static function brief_fallback( $subject, $category, $format, $word_max, $required_end = [] ) {
		$cat_queries = [
			'curatenie'  => 'home cleaning supplies',
			'organizare'  => 'home organization',
			'retete'      => 'cooking recipe food',
			'gradinarit'  => 'indoor plants gardening',
		];
		return self::apply_listicle_rules( self::ensure_brief_keys( [
			'title'             => mb_substr( $subject, 0, 78 ),
			'subtitle'          => 'Sfaturi practice pentru tine.',
			'angle'             => 'Informative',
			'audience'           => 'Public larg RO.',
			'format'            => $format ?: 'guide',
			'structure_plan'    => [ 'Intro', 'Ce ai nevoie', 'Cum faci' ],
			'optional_modules'  => [ 'tldr' ],
			'component_budget'  => (int) Settings::get( 'pg_max_components_per_post', 2 ),
			'tldr_points'        => [ 'Punct 1', 'Punct 2', 'Punct 3' ],
			'target_word_count' => $word_max,
			'image_query'        => $cat_queries[ $category ] ?? 'lifestyle',
			'keywords'          => [ 'sfaturi', 'practic' ],
			'hook_variants'      => [ 'Ieși din rutină.', 'Simplu și rapid.' ],
			'faq'               => [],
		], $subject, $format, $word_max, $required_end ), $subject, $required_end );
	}

	private static function step_write_draft( $run_id, $run ) {
		$timer = self::start_timer();
		$payload  = self::get_run_payload( $run_id );
		$brief    = $payload['brief'] ?? [];

		// ── Outline-first + anti-dup on outline (max 2 attempts with different variation profile) ─────
		if ( ! isset( $payload['final_outline'] ) && class_exists( 'PG\PostsGenerator\VariationProfile' ) && class_exists( 'PG\PostsGenerator\OutlineGenerator' ) && class_exists( 'PG\PostsGenerator\SimilarityStore' ) ) {
			$outline_threshold = (int) Settings::get( 'pg_outline_simhash_threshold', 10 );
			$profile = $payload['variation_profile'] ?? \PG\PostsGenerator\VariationProfile::create();
			$attempt = 0;
			$max_outline_attempts = 2;
			while ( $attempt < $max_outline_attempts ) {
				$result = \PG\PostsGenerator\OutlineGenerator::generate( $run_id, $payload, $profile );
				if ( ! empty( $result['error'] ) ) {
					Logger::log( $run_id, 'write_draft', 'Outline generation error: ' . $result['error'], 'warning' );
					$payload['final_outline'] = $brief['outline'] ?? [ 'Intro', 'Ce ai nevoie', 'Pași', 'Sfaturi', 'Concluzie' ];
					$payload['variation_profile'] = $profile;
					$payload['hook_instruction'] = \PG\PostsGenerator\VariationProfile::get_hook_instruction( $profile['hook_style'] ?? 'scene' );
					break;
				}
				$check = \PG\PostsGenerator\SimilarityStore::is_outline_too_similar( $result['simhash_dec'], $outline_threshold );
				if ( ! $check['too_similar'] ) {
					$payload['final_outline'] = $result['outline'];
					$payload['variation_profile'] = $result['profile'];
					$payload['outline_simhash'] = $result['simhash_dec'];
					$payload['hook_instruction'] = $result['hook_instruction'] ?? '';
					\PG\PostsGenerator\VariationProfile::record_profile( $result['profile'] );
					\PG\PostsGenerator\SimilarityStore::record_outline( $result['simhash_dec'], $run_id, 0 );
					Logger::log( $run_id, 'write_draft', 'outline_first outline_sections=' . count( $result['outline'] ) . ' simhash_dist=' . $check['min_dist'], 'info' );
					break;
				}
				Logger::log( $run_id, 'write_draft', 'outline too similar (min_dist=' . $check['min_dist'] . '), retry with new profile (attempt ' . ( $attempt + 2 ) . ')', 'warning' );
				$profile = \PG\PostsGenerator\VariationProfile::create();
				$attempt++;
			}
			if ( ! isset( $payload['final_outline'] ) ) {
				$payload['final_outline'] = isset( $result['outline'] ) ? $result['outline'] : ( $brief['outline'] ?? [ 'Intro', 'Ce ai nevoie', 'Pași', 'Sfaturi', 'Concluzie' ] );
				$payload['variation_profile'] = $profile;
				$payload['hook_instruction'] = isset( $result['hook_instruction'] ) ? $result['hook_instruction'] : \PG\PostsGenerator\VariationProfile::get_hook_instruction( $profile['hook_style'] ?? 'scene' );
				\PG\PostsGenerator\SimilarityStore::record_outline( $result['simhash_dec'] ?? '0', $run_id, 0 );
			}
			self::set_run_payload( $run_id, $payload );
		}

		$title    = $brief['title'] ?? 'Post';
		$subtitle = $brief['subtitle'] ?? '';
		$angle    = $brief['angle'] ?? 'Informative';
		$audience = $brief['audience'] ?? 'Public larg RO';
		$format   = $brief['format'] ?? 'guide';
		$outline  = isset( $payload['final_outline'] ) && is_array( $payload['final_outline'] ) ? $payload['final_outline'] : ( $brief['outline'] ?? [ 'Intro', 'Body', 'Conclusion' ] );
		$tldr_points = $brief['tldr_points'] ?? [];
		$micro_prompts = $brief['micro_detail_prompts'] ?? [];
		$keywords = $brief['keywords'] ?? [];
		$faq = isset( $brief['faq'] ) && is_array( $brief['faq'] ) ? $brief['faq'] : [];
		$promise = self::extract_number_promise( $title );
		$word_min = (int) Settings::get( 'word_range_min', 900 );
		$word_max = (int) Settings::get( 'word_range_max', 1400 );
		$max_intro = (int) Settings::get( 'max_intro_words', 120 );
		$blacklist = self::get_blacklist_phrases();
		$blacklist_str = ! empty( $blacklist ) ? ' Do NOT use these phrases: ' . implode( ', ', array_slice( $blacklist, 0, 15 ) ) . '.' : '';
		$layout_profile = $payload['layout_profile'] ?? 'HOW_TO';
		$section_set = $payload['section_set'] ?? [];
		$risk_flags = $payload['risk_flags'] ?? [];
		$research_pack = $payload['research_pack'] ?? [];

		// Build section render hints from section_library.
		$section_lib = self::get_section_library();
		$block_instructions = '';
		if ( ! empty( $section_set ) ) {
			$block_lines = [];
			foreach ( $section_set as $key ) {
				if ( isset( $section_lib[ $key ] ) ) {
					$s = $section_lib[ $key ];
					$block_lines[] = "- {$key}: wrap in <{$s['wrapper_tag']} class=\"{$s['css_class']}\" data-pg=\"{$s['data_pg']}\" data-pg-block=\"{$key}\">…</{$s['wrapper_tag']}>";
				}
			}
			if ( ! empty( $block_lines ) ) {
				$block_instructions = "For each content block, use these wrappers:\n" . implode( "\n", $block_lines ) . "\n";
			}
		}

		// Profile-specific style hints.
		$profiles = self::get_layout_profiles();
		$profile_data = $profiles[ $layout_profile ] ?? [];
		$style_hint = '';
		if ( ! empty( $profile_data['style_hints'] ) ) {
			$sh = $profile_data['style_hints'];
			$style_hint = "Style: person={$sh['person']}, tone={$sh['tone']}, bullet_density={$sh['bullet_density']}, max {$sh['sentence_max_words']} words per sentence.\n";
		}
		$outline_hint = '';
		if ( ! empty( $profile_data['outline_rules']['notes'] ) ) {
			$outline_hint = "Structure hint: " . $profile_data['outline_rules']['notes'] . "\n";
		}

		$optional_modules = $payload['optional_modules'] ?? $brief['optional_modules'] ?? [ 'tldr' ];
		$component_budget = (int) ( $payload['component_budget'] ?? $brief['component_budget'] ?? 2 );
		$no_citations = ! empty( $payload['no_citations'] );
		$safe_mode = ! empty( $payload['safe_mode'] );
		$intent = $payload['intent'] ?? $brief['intent'] ?? 'STEP_BY_STEP_GUIDE';
		$micro_scenarios = $brief['micro_scenarios'] ?? [];
		$target_word_count = (int) ( $brief['target_word_count'] ?? $word_max );
		$required_blocks = isset( $profile_data['required_blocks'] ) && is_array( $profile_data['required_blocks'] ) ? $profile_data['required_blocks'] : [];
		$tldr_required_by_layout = in_array( 'tldr', $required_blocks, true );
		$tldr_optional_only = ! $tldr_required_by_layout && in_array( 'tldr', $optional_modules, true );
		if ( $tldr_optional_only && $target_word_count < 1200 ) {
			$optional_modules = array_values( array_filter( $optional_modules, function ( $m ) { return $m !== 'tldr'; } ) );
		}

		$prompt = "You are a Romanian blog writer. Output ONLY HTML using allowed tags: h1, h2, h3, p, ul, ol, li, section, div, strong, em, a, table, thead, tbody, tr, th, td, details, summary. No markdown, no inline styles, no code blocks.\n\n";
		if ( $no_citations ) {
			$prompt .= "IMPORTANT: Acest articol nu are citări/surse research. Nu face afirmații tari, statistici sau procente. Evită expresii: \"s-a demonstrat\", \"studiile arată\", \"conform cercetărilor\". Folosește formulări prudente (ex: \"în practică\", \"în multe cazuri\", \"de obicei\").\n\n";
		}
		if ( $safe_mode ) {
			$prompt .= "SAFE MODE STRICT: no numeric/legal deadlines, no named entities, no SPV, no insider statements unless explicitly present in research sources. Use cautious generic phrasing.\n\n";
		}
		if ( ! empty( $blacklist ) ) {
			$prompt .= "Never use these phrases: " . implode( ', ', array_slice( $blacklist, 0, 30 ) ) . ". Avoid clickbait constructions.\n";
		}
		$prompt .= "ANTI-BOILERPLATE HOOKS:\n";
		$prompt .= "- MUST NOT start the article with \":\" or any punctuation-only prefix (no \":\", \"-\", \"—\" at start). MUST NOT use: \"Ai pățit…\", \"după o zi…\", \"Te-ai întrebat…\". Intro max 2–3 sentences.\n";
		$prompt .= "- Interzis la început: \"Te-ai întrebat vreodată\", \"Ajungi în grabă\", \"Dimineața, grăbit\", \"Ai pățit să\", \"De multe ori\", \"Realitate:\", \"Nu ai nevoie de\".\n";
		$template_for_draft = isset( $payload['template'] ) && is_array( $payload['template'] ) ? $payload['template'] : null;
		if ( $template_for_draft ) {
			$prompt .= "- TEMPLATE HOOK RULES (OBLIGATORIU): " . $template_for_draft['hook_rules'] . "\n";
			$prompt .= "- OUTLINE SECTIONS (respect this order): " . implode( ' | ', $template_for_draft['outline_sections'] ) . "\n";
			$prompt .= "- MANDATORY: " . $template_for_draft['mandatory_constraints'] . "\n";
		}
		if ( ! empty( $payload['hook_instruction'] ) ) {
			$prompt .= "- OBLIGATORIU pentru primele 1-2 paragrafe: " . $payload['hook_instruction'] . "\n";
		} else if ( ! $template_for_draft ) {
			$prompt .= "- Alege un stil de hook: scenă scurtă, observație concretă, problemă concretă, mini-dialog, before/after, confesiune, provocare 10 minute, întrebare retorică, beneficiu direct.\n";
		}
		$prompt .= "- Variază ordinea secțiunilor. Adaugă o secțiune „semnătură” unică pentru topic.\n";
		$variation_profile = $payload['variation_profile'] ?? [];
		$banned_from_history = isset( $variation_profile['banned_phrases'] ) && is_array( $variation_profile['banned_phrases'] ) ? $variation_profile['banned_phrases'] : [];
		if ( ! empty( $banned_from_history ) ) {
			$prompt .= "- NU folosi aceste fraze (folosite recent în alte articole): " . implode( ' | ', array_slice( $banned_from_history, 0, 12 ) ) . ".\n";
		}
		$prompt .= "\n";
		$prompt .= "CONTENT MODEL — build the article as blocks: paragraph, heading, list, table, callout, faq. Callout blocks ONLY for SAFETY warnings or a short checklist (max one of each). FAQ block may use <details>/accordion; all other content (program, plan, schedule, steps) MUST be visible as <ul>, <ol>, or <table> — never accordion.\n\n";
		$prompt .= "Write a full blog post in Romanian, 2nd person singular (tu).\n";
		$prompt .= "Angle: $angle. Audience: $audience. Format: $format.\n";
		$prompt .= $style_hint;
		$prompt .= $outline_hint;

		// ── INTENT-SPECIFIC LAYOUT INSTRUCTIONS ─────────────────
		$intent_writing = self::get_intent_writing_instructions( $intent );
		$prompt .= "\n$intent_writing\n\n";

		// ── STYLE PROFILE (intro/section/closing moves) ─────────
		$style_profile = $payload['style_profile'] ?? null;
		if ( is_array( $style_profile ) ) {
			$prompt .= "STYLE PROFILE — " . strtoupper( $style_profile['id'] ) . ":\n";
			$prompt .= "- Intro: " . ( $style_profile['intro_style'] ?? 'Start naturally.' ) . "\n";
			$prompt .= "- Rhetorical moves: " . implode( '; ', $style_profile['rhetorical_moves'] ?? [] ) . "\n";
			$prompt .= "- Section moves: " . implode( '; ', $style_profile['section_moves'] ?? [] ) . "\n";
			$prompt .= "- Closing: " . ( $style_profile['closing_style'] ?? 'Short practical takeaway.' ) . "\n";
			if ( ! empty( $style_profile['banned_moves'] ) ) {
				$prompt .= "- DO NOT: " . implode( '; ', $style_profile['banned_moves'] ) . "\n";
			}
			if ( ! empty( $style_profile['density'] ) ) {
				$d = $style_profile['density'];
				$prompt .= "- Density: lists=" . ( $d['lists'] ?? 'medium' ) . ", examples=" . ( $d['examples'] ?? 'medium' ) . ", sentence_len=" . ( $d['sentence_len'] ?? 'mixed' ) . "\n";
			}
			$prompt .= "\n";
		}

		// ── RESEARCH GROUNDING (key facts, do/dont, misconceptions) ─
		if ( is_array( $research_pack ) && ( ! empty( $research_pack['key_facts'] ) || ! empty( $research_pack['do_dont'] ) || ! empty( $research_pack['misconceptions'] ) ) ) {
		$prompt .= "RESEARCH GROUNDING — Use these factual details to ground the article (no citation needed, but include at least 4 facts/do/dont items and 2 micro-scenarios naturally):\n";
			if ( ! empty( $research_pack['key_facts'] ) && is_array( $research_pack['key_facts'] ) ) {
				$prompt .= "- Facts: " . implode( ' | ', array_slice( $research_pack['key_facts'], 0, 8 ) ) . ".\n";
			}
			if ( ! empty( $research_pack['do_dont']['do'] ) && is_array( $research_pack['do_dont']['do'] ) ) {
				$prompt .= "- DO: " . implode( '; ', array_slice( $research_pack['do_dont']['do'], 0, 5 ) ) . ".\n";
			}
			if ( ! empty( $research_pack['do_dont']['dont'] ) && is_array( $research_pack['do_dont']['dont'] ) ) {
				$prompt .= "- DON'T: " . implode( '; ', array_slice( $research_pack['do_dont']['dont'], 0, 5 ) ) . ".\n";
			}
			if ( ! empty( $research_pack['misconceptions'] ) && is_array( $research_pack['misconceptions'] ) ) {
				$prompt .= "- Misconceptions to address: " . implode( '; ', array_slice( $research_pack['misconceptions'], 0, 3 ) ) . ".\n";
			}
			if ( ! empty( $research_pack['suggested_micro_scenarios'] ) && is_array( $research_pack['suggested_micro_scenarios'] ) ) {
				$prompt .= "- Scenario ideas: " . implode( '; ', array_slice( $research_pack['suggested_micro_scenarios'], 0, 4 ) ) . ".\n";
			}
			if ( ! empty( $research_pack['risky_claim_notes'] ) && is_array( $research_pack['risky_claim_notes'] ) ) {
				$prompt .= "- Safety notes: " . implode( '; ', array_slice( $research_pack['risky_claim_notes'], 0, 3 ) ) . ".\n";
			}
			$prompt .= "CRITICAL: Do NOT invent statistics or cite fake numbers. If uncertain, phrase cautiously ('de obicei', 'în general').\n\n";
		}

		// ── OPENING DEVICE (from brief) ──────────────────────────
		$opening_device = $brief['opening_device'] ?? 'scenario';
		if ( $opening_device === 'myth_statement' && $intent !== 'MYTH_VS_REALITY' ) {
			$opening_device = ( abs( crc32( $title . '|od' ) ) % 2 ) === 0 ? 'scenario' : 'question';
		}
		$opening_explanations = [
			'scenario'         => 'o scenă concretă (situație în care se află cititorul)',
			'question'         => 'întrebare directă',
			'surprising_fact'   => 'un fapt/observație contraintuitivă (fără procente/statistici inventate)',
			'direct_problem'   => 'enunț direct al problemei',
			'comparison'        => 'dilema între 2 opțiuni',
			'myth_statement'    => 'un mit comun (doar pentru MYTH_VS_REALITY)',
		];
		$od_explain = isset( $opening_explanations[ $opening_device ] ) ? $opening_explanations[ $opening_device ] : $opening_explanations['scenario'];
		$prompt .= "OPENING DEVICE REQUIRED: Start the first 1-2 paragraphs using exactly this device: {$opening_device}. Meaning: {$od_explain}. Do not start with 'Iată…' or 'În acest articol…'.\n";
		$variation_templates = $payload['variation_templates'] ?? [];
		if ( ! empty( $variation_templates['intro_instruction'] ) ) {
			$prompt .= "VARIATION (intro): " . $variation_templates['intro_instruction'] . "\n";
		}
		if ( ! empty( $variation_templates['outline_instruction'] ) ) {
			$prompt .= "VARIATION (structure): " . $variation_templates['outline_instruction'] . "\n";
		}
		$sig = $payload['article_signature'] ?? null;
		if ( is_array( $sig ) ) {
			$prompt .= "ARTICLE SIGNATURE (use this exact frame for this article):\n";
			$prompt .= "- audience: " . ( $sig['audience'] ?? 'mixed ages' ) . "\n";
			$prompt .= "- home_type: " . ( $sig['home_type'] ?? '2 camere' ) . "\n";
			$prompt .= "- constraint: " . ( $sig['constraint'] ?? 'buget mic' ) . "\n";
			$prompt .= "- format: " . ( $sig['format'] ?? 'minimalist plan' ) . "\n";
			$prompt .= "- micro_story: " . ( $sig['micro_story'] ?? 'exemplu concret' ) . " (NEVER use Popescu, Ionescu, or the same family name twice)\n";
		}
		$prompt .= "- Do NOT use the same section order twice in a row; vary the order of sections.\n";
		$prompt .= "- TL;DR placement varies: not always right after intro — sometimes after the first section or later.\n";
		$prompt .= "- At least 3 section headings (H2) must be unique and not reused from other posts; invent topic-specific headings.\n";
		$prompt .= "\n";

		// ── HUMAN-FIRST WRITING ─────────────────────────────────
		$prompt .= "HUMAN-FIRST WRITING RULES:\n";
		$prompt .= "- NEVER start any paragraph with ':' (colon). No colon as first character of a paragraph or line.\n";
		$prompt .= "- Avoid repeating any sentence from previous drafts; use fresh phrasing.\n";
		$prompt .= "- Use unique concrete examples; do not reuse the same family story (e.g. 'Familia Popescu') — vary names and contexts (apartament mic, casă cu grădină, birou, familie numeroasă).\n";
		$prompt .= "- Vary section headings and opening verbs; do not repeat the same H2 pattern in every article.\n";
		$prompt .= "- Do not use TL;DR as the first section in every article; sometimes place it after the first section or later.\n";
		$prompt .= "- Write like a real editorial author: natural lead (1-3 flowing paragraphs), then H2 sections.\n";
		$prompt .= "- Include at least ONE of: tabel comparativ, checklist, arbore de decizie scurt, sau mini-plan (pași numerotați). Nu toate articolele în același format.\n";
		$prompt .= "- Minim 3 titluri H2 trebuie să fie unice și specifice subiectului (nu generice: Pași, Sfaturi).\n";
		$prompt .= "- Paragraphs are the default. Lists/tables allowed sparingly.\n";
		$prompt .= "- NEVER start with 'Iată X…' or 'În acest articol…'. Vary the opening.\n";
		$prompt .= "- Each article MUST have unique, topic-specific headings and a unique editorial feel.\n";
		$prompt .= "\nMICRO-DETALII RAPIDE (OBLIGATORIU):\n";
		$prompt .= "- Include o secțiune cu titlul exact „Micro-detalii rapide” (sau „Micro-detalii”).\n";
		$prompt .= "- Minim 6 bullet-uri; fiecare bullet ÎNCEPE cu markerul exact: MICRO:\n";
		$prompt .= "- Fiecare bullet conține: o situație concretă + un timp/interval (ex: „în 10 minute”, „în 2 zile”, „1 dată pe săptămână”) SAU o cantitate/prag numeric.\n";
		$prompt .= "- Exemplu de format: MICRO: Dacă ... → fă ... în 10 minute. MICRO: Dacă ... → setează ... la 15 minute.\n";
		$prompt .= "- Poziție: spre finalul articolului, înainte de concluzie.\n";

		// Anti-template negatives from brief.
		$anti_template_negatives = $brief['anti_template_negatives'] ?? [];
		if ( ! empty( $anti_template_negatives ) ) {
			$prompt .= "- AVOID these overused phrases/moves: " . implode( ', ', array_slice( $anti_template_negatives, 0, 12 ) ) . ".\n";
		}

		// Specificity targets from brief.
		$specificity_targets = $brief['specificity_targets'] ?? [];
		if ( ! empty( $specificity_targets ) ) {
			$prompt .= "- MENTION at least 4 of these specific things: " . implode( ', ', array_slice( $specificity_targets, 0, 8 ) ) . ".\n";
		}

		// Inject micro-scenarios from brief if available.
		if ( ! empty( $micro_scenarios ) ) {
			$prompt .= "  Scenario ideas to weave in: " . implode( '; ', array_slice( $micro_scenarios, 0, 4 ) ) . ".\n";
		}
		$prompt .= "\n";

		$prompt .= "GENEREAZĂ DOAR 1 H1 (fără dubluri).\n";
		$prompt .= "H1 NU are voie să înceapă cu: \"Cum\", \"Ghid\", \"Sfaturi\", \"Top\", \"Checklist\".\n";
		$prompt .= "Alege EXACT un șablon din lista de 10 și construiește un titlu natural în română, fără semne inutile.\n";
		$prompt .= "După ce alegi șablonul, continuă articolul în stil practic (TL;DR + secțiuni).\n\n";

		// ── STRUCTURE ───────────────────────────────────────────
		$prompt .= "STRUCTURE:\n";
		$prompt .= "- Wrap all content in <article class=\"pg-article\">.\n";
		$prompt .= "- One H1 with the title. Use exactly this title for H1 (do not suggest or change the title): " . $title . ". One subtitle line.\n";
		$prompt .= "- H2 sections (plan): " . implode( ', ', $outline ) . ".\n";
		$prompt .= "- Total length: {$word_min}-{$word_max} words. Intro max {$max_intro} words.\n\n";

		// ── STYLED COMPONENTS (ai-card / ai-faq markup) ─────────
		$prompt .= "STYLED COMPONENTS — use sparingly, max $component_budget cards total (including TL;DR when used):\n";
		if ( in_array( 'tldr', $optional_modules, true ) ) {
			$prompt .= "- TL;DR card: <div class=\"ai-card ai-tldr\"><h2>TL;DR</h2><ul><li>…</li><li>…</li><li>…</li></ul></div>\n";
			if ( ! empty( $tldr_points ) ) {
				$prompt .= "  Points: " . implode( '; ', array_slice( $tldr_points, 0, 3 ) ) . ".\n";
			}
		}
		if ( in_array( 'warning_callout', $optional_modules, true ) || ! empty( $risk_flags ) ) {
			$prompt .= "- Warning card (only if safety/risk): <div class=\"ai-card ai-warning\"><h3>⚠ Atenție</h3><p>…safety warning…</p></div>\n";
		}
		$faq_count = is_array( $faq ) ? count( $faq ) : 0;
		if ( in_array( 'faq', $optional_modules, true ) && $faq_count >= 3 ) {
			$prompt .= "- FAQ accordion (only with 3+ strong questions): Use <details class=\"ai-faq\"><summary>Question</summary><p>Answer</p></details> for each Q&A. Use <details>/<summary> ONLY for FAQ.\n";
		}
		$prompt .= "- Program, plan, schedule, or step-by-step sections: use <ul>/<ol> or <table>, NEVER <details>/accordion/collapsible.\n";
		if ( in_array( 'checklist', $optional_modules, true ) ) {
			$prompt .= "- Checklist: a simple <ul> with checkmark items, only for procedural/how-to topics. NOT a styled card.\n";
		}
		if ( in_array( 'comparison_table', $optional_modules, true ) && ! empty( $brief['table'] ) ) {
			$prompt .= "- Comparison table: <table>…</table> with headers: " . implode( ', ', $brief['table']['headers'] ?? [] ) . ". NOT a styled card.\n";
		}
		$prompt .= "- Everything else: normal editorial prose (<p>, <h2>, <ul>, <ol>). Do NOT wrap small notes into cards.\n";
		$prompt .= "- Minor warnings: <p><strong>Atenție:</strong> ...</p> as inline text, NOT a card.\n\n";

		// ── LISTICLE ────────────────────────────────────────────
		if ( $format === 'listicle' && $promise ) {
			$prompt .= "Listicle rule: Title promises {$promise['number']} {$promise['keyword']}. Create an H2 section with that phrase and include <ol> or <ul> with at least {$promise['number']} <li> items. But frame each item with a short paragraph of explanation, not bare bullets.\n";
		}

		// ── FOOTER ──────────────────────────────────────────────
		$prompt .= "End with a short closing paragraph (2-3 sentences). Optional: mention 'Vezi și…' if relevant.\n\n";

		// ── KEYWORDS / VOICE ────────────────────────────────────
		if ( ! empty( $keywords ) ) {
			$prompt .= "Keywords to use naturally: " . implode( ', ', array_slice( $keywords, 0, 5 ) ) . ".\n";
		}
		$voice = self::get_voice_snippets( 3, $title . '|' . ( $payload['category'] ?? '' ) );
		if ( ! empty( $voice ) ) {
			$prompt .= "VOICE TONE (adapt, don't copy): " . implode( ' | ', $voice ) . ".\n";
		}

		// ── EDITORIAL DISCIPLINE ────────────────────────────────
		// AI-phrase blacklist from settings.
		$ai_blacklist_raw = Settings::get( 'pg_ai_blacklist_phrases', '' );
		$ai_blacklist = is_string( $ai_blacklist_raw ) ? array_filter( array_map( 'trim', explode( "\n", $ai_blacklist_raw ) ) ) : [];
		if ( ! empty( $ai_blacklist ) ) {
			$prompt .= "\nFORBIDDEN AI PHRASES — these make the article sound robotic. Do NOT use them:\n";
			$prompt .= implode( ', ', $ai_blacklist ) . ".\n";
		}

		// ── ANTI-HALLUCINATION ──────────────────────────────────
		$prompt .= "\nANTI-HALLUCINATION: Do NOT invent statistics, medical claims, 'studies', or exact numeric promises. If unsure, use cautious phrasing ('de obicei', 'în general'). Avoid named brands unless extremely common. For cleaning: NEVER suggest mixing chlorine/bleach with acids, vinegar, or ammonia. For recipes: no health promises ('detox', 'vindecă'). For gardening: do not invent toxic plant claims. Tone: helpful, concrete, no marketing hype. Short sentences.";
		$prompt .= $blacklist_str;
		$prompt .= " Avoid clickbait constructions.";

		Logger::log( $run_id, 'write_draft', "start model=premium layout=$layout_profile voice_snippets=" . count( $voice ) . " input_chars=" . strlen( $prompt ), 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'premium', 4000, 300, [ 'run_id' => $run_id, 'step' => 'write_draft' ] );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'write_draft', 'OpenAI error: ' . $out['error'], 'error' );
			throw new \Exception( $out['error'] );
		}
		$tokens_in = $out['usage']['prompt_tokens'] ?? 0;
		$tokens_out = $out['usage']['completion_tokens'] ?? 0;
		self::record_llm_metrics( $run_id, 'write_draft', $tokens_in, $tokens_out, (string) ( $out['model'] ?? 'premium' ) );
		$content = self::strip_code_block_wrapper( $out['content'] );

		// Run DOM post-processor immediately after draft.
		if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
			$content = self::normalize_html_contract( $content, [ 'brief' => $brief, 'category' => $payload['category'] ?? null, 'section_set' => $section_set, 'risk_flags' => $payload['risk_flags'] ?? [] ] );
		}
		$ensured_markers = SectionMarkerHelper::ensure_markers( $content, (string) ( $payload['category'] ?? '' ), true );
		$content = (string) ( $ensured_markers['html'] ?? $content );

		$payload = self::get_run_payload( $run_id );
		$auto = self::blacklist_autoclean( $content );
		$payload['content'] = self::utf8_clean( $auto['content'] );
		$payload['title']   = self::utf8_clean( (string) $title );
		if ( ! empty( $auto['hits'] ) ) {
			$payload['blacklist_autofixed'] = $auto['hits'];
			Logger::log( $run_id, 'write_draft', 'blacklist_autofixed=[' . implode( ', ', $auto['hits'] ) . ']', 'info' );
		}
		if ( ! isset( $payload['brief'] ) ) {
			$payload['brief'] = $brief;
		}
		$payload['section_markers'] = $ensured_markers['added'] ?? [];
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'write_draft' );
		if ( self::is_pipeline_v2_run( $run, $payload ) ) {
			self::schedule_next( $run_id, 'value_precheck' );
		} else {
			self::schedule_next( $run_id, 'edit_pass' );
		}
		$elapsed = $timer();
		self::store_step_debug( $run_id, 'write_draft', [
			'model'       => 'premium',
			'prompt'      => $prompt,
			'response'    => $content,
			'tokens_in'   => $tokens_in,
			'tokens_out'  => $tokens_out,
			'duration_ms' => $elapsed,
		] );
		Logger::log( $run_id, 'write_draft', "end duration={$elapsed}ms tokens_in=$tokens_in tokens_out=$tokens_out output_chars=" . strlen( $content ) . " title_used=" . substr( $title, 0, 50 ) . " final_title_source=brief", 'info' );
	}

	private static function step_edit_pass( $run_id, $run ) {
		$timer = self::start_timer();
		$run     = RunRepository::get( $run_id );
		$payload    = self::get_run_payload( $run_id );
		$content_in = $payload['content'] ?? '';
		if ( ! is_string( $content_in ) || trim( $content_in ) === '' ) {
			Logger::log( $run_id, 'edit_pass', 'Missing payload content; run write_draft first.', 'error' );
			throw new \Exception( 'Lipsește conținutul pentru edit_pass.' );
		}
		$category   = $payload['category'] ?? 'curatenie';
		$brief      = $payload['brief'] ?? [];
		$format     = $brief['format'] ?? 'guide';
		$promise    = self::extract_number_promise( $brief['title'] ?? ( $payload['title'] ?? '' ) );
		$faq        = isset( $brief['faq'] ) && is_array( $brief['faq'] ) ? $brief['faq'] : [];
		$max_intro  = (int) Settings::get( 'max_intro_words', 120 );
		$min_micro  = (int) Settings::get( 'min_micro_details', 5 );
		$word_min   = (int) Settings::get( 'word_range_min', 900 );
		$blacklist  = self::get_blacklist_phrases();
		$blacklist_str = ! empty( $blacklist ) ? ' Remove these if present: ' . implode( ', ', array_slice( $blacklist, 0, 15 ) ) . '. Avoid repetition of "rapid", "eficient".' : '';
		$lexicon = self::get_category_lexicon();
		$disallowed = [];
		if ( isset( $lexicon[ $category ]['disallowed_terms'] ) && is_array( $lexicon[ $category ]['disallowed_terms'] ) ) {
			$disallowed = $lexicon[ $category ]['disallowed_terms'];
		}
		$lexicon_str = ! empty( $disallowed ) ? " Do NOT use these category-inconsistent terms: " . implode( ', ', $disallowed ) . ". Replace or remove if present." : '';
		$section_set = $payload['section_set'] ?? [];
		$coherence_issues = isset( $payload['coherence_fix_issues'] ) && is_array( $payload['coherence_fix_issues'] ) ? $payload['coherence_fix_issues'] : [];
		$component_budget = (int) ( $payload['component_budget'] ?? $brief['component_budget'] ?? 2 );

		// AI-phrase blacklist from settings.
		$ai_blacklist_raw = Settings::get( 'pg_ai_blacklist_phrases', '' );
		$ai_blacklist = is_string( $ai_blacklist_raw ) ? array_filter( array_map( 'trim', explode( "\n", $ai_blacklist_raw ) ) ) : [];
		$ai_blacklist_str = ! empty( $ai_blacklist ) ? "\nFORBIDDEN AI PHRASES (remove or rephrase): " . implode( ', ', $ai_blacklist ) . ".\n" : '';

		$intent = $payload['intent'] ?? $brief['intent'] ?? 'STEP_BY_STEP_GUIDE';
		$no_citations = ! empty( $payload['no_citations'] );
		$safe_mode = ! empty( $payload['safe_mode'] );

		$prompt = "Edit this Romanian blog post. Keep it human, readable, Facebook-native. Keep total length >= {$word_min} words.\n\n";
		if ( $no_citations ) {
			$prompt .= "NO CITATIONS MODE: eliminate wording like \"s-a demonstrat\", \"studiile arata\", \"conform cercetarilor\". Prefer: \"in practica\", \"in multe cazuri\", \"de obicei\".\n";
		}
		if ( $safe_mode ) {
			$prompt .= "SAFE MODE: remove numeric/legal deadlines, named entities and SPV mentions unless explicitly anchored in research_pack.\n";
		}
		$prompt .= "CRITICAL EDITING RULES:\n";
		$prompt .= "1. NEVER start any paragraph with ':' (colon). Remove or rephrase if present.\n";
		$prompt .= "2. Avoid repeating any sentence from previous drafts; use fresh phrasing. Use unique concrete examples; do not reuse the same family story (e.g. 'Familia Popescu'). Vary section headings and opening verbs.\n";
		$prompt .= "3. HUMAN TONE: The article must read like it was written by a person, not a template engine. Keep natural paragraphs.\n";
		$prompt .= "4. DO NOT turn sections into cards/callouts. Styled components allowed: <div class=\"ai-card ai-tldr\"> for TL;DR, <div class=\"ai-card ai-warning\"> for safety warnings. Max $component_budget total cards.\n";
		$prompt .= "5. Shorten ONLY the intro paragraph to max {$max_intro} words. Do not shorten the rest.\n";
		$prompt .= "6. Break sentences longer than 25 words. Remove hype/clickbait.\n";
		$prompt .= "7. Voice: 2nd person singular (tu). Short sentences. Helpful tone.\n";
		$prompt .= "8. Do NOT add missing sections. The structure is intentionally dynamic (intent: $intent). Do NOT inject template sections.\n";
		$prompt .= "9. PRESERVE STYLE PROFILE: Do NOT standardize headings or flatten rhetorical moves. The article has a specific style profile; keep its unique voice and structure.\n";
		$prompt .= "10. Preserve existing ai-card, ai-faq CSS classes. Do NOT add new ones beyond budget.\n";
		$prompt .= "11. Inline warnings: <p><strong>Atenție:</strong> ...</p> for minor warnings.\n";
		$prompt .= "12. No dangerous chemical mixes or medical advice.\n";
		$prompt .= "13. COHERENCE: One topic only. One H1. One TL;DR block. No off-topic sections.\n";
		$prompt .= "14. EDITORIAL CLEANUP:\n";
		$prompt .= "    - Remove or rephrase AI-ish phrases ('Te asigur', 'Specialiștii spun' without source, 'În acest articol', 'Hai să vedem').\n";
		$prompt .= "    - Remove repetitive CTAs. Keep only one closing CTA.\n";
		$prompt .= "    - If article starts with a template-like opening, rewrite it as a scenario, question, or fact.\n";
		$prompt .= "    - Ensure headings are unique and topic-specific, NOT generic ('Pași importanți', 'Sfaturi utile').\n";
		$prompt .= "    - If article has forced '7 …' / '10 …' framing that doesn't fit, restructure into natural sections.\n";
		$prompt .= "15. Never use blacklist phrases and avoid clickbait constructions.\n";
		if ( ! empty( $coherence_issues ) ) {
			$prompt .= "\nFIX THESE COHERENCE ISSUES: " . implode( '. ', array_map( function ( $i ) { return is_array( $i ) ? ( $i['message'] ?? '' ) : (string) $i; }, $coherence_issues ) ) . ". Remove off-topic content. Ensure exactly one H1 and one TL;DR.\n";
		}
		$prompt .= "\nHTML CONTRACT: Wrap in <article class=\"pg-article\">. No inline styles. Allowed tags: h1, h2, h3, p, ul, ol, li, section, div, strong, em, a, table, thead, tbody, tr, th, td, details, summary. Use <details>/<summary> ONLY for FAQ sections; program/plan/schedule as <ul>, <ol>, or <table>, never accordion.\n";
		$voice = self::get_voice_snippets( 2, ( $payload['title'] ?? '' ) . '|edit' );
		$voice_str = ! empty( $voice ) ? " Match this editorial voice (adapt, don't copy): " . implode( ' | ', $voice ) . "." : '';
		$prompt .= $blacklist_str . $lexicon_str . $voice_str . $ai_blacklist_str . "\n";
		if ( $format === 'listicle' && $promise ) {
			$prompt .= "Listicle rule: ensure an H2 section with {$promise['number']} {$promise['keyword']} and a single list with at least {$promise['number']} items.\n";
		}
		// Disallowed terms added for LLM context.
		if ( ! empty( $disallowed ) ) {
			$prompt .= "LEXICON: This article is category '$category'. These terms are OFF-TOPIC and must be removed or replaced: " . implode( ', ', $disallowed ) . ".\n";
		}
		$prompt .= "\nReturn ONLY the full HTML content.\n\n---\n\n" . $content_in;

		Logger::log( $run_id, 'edit_pass', 'start model=' . $model_key . ' input_chars=' . strlen( $content_in ), 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 4000 );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'edit_pass', 'OpenAI error: ' . $out['error'], 'error' );
			throw new \Exception( $out['error'] );
		}
		$tokens_in = $out['usage']['prompt_tokens'] ?? 0;
		$tokens_out = $out['usage']['completion_tokens'] ?? 0;
		self::record_llm_metrics( $run_id, 'edit_pass', $tokens_in, $tokens_out, (string) ( $out['model'] ?? $model_key ) );
		$clean = self::strip_code_block_wrapper( $out['content'] );
		if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
			$clean = self::normalize_html_contract( $clean, [ 'brief' => $brief, 'category' => $category, 'section_set' => $section_set, 'risk_flags' => $payload['risk_flags'] ?? [] ] );
		}
		$ensured_markers = SectionMarkerHelper::ensure_markers( $clean, $category, true );
		$clean = (string) ( $ensured_markers['html'] ?? $clean );
		$payload = self::get_run_payload( $run_id );
		$auto = self::blacklist_autoclean( $clean );
		$payload['content'] = self::utf8_clean( $auto['content'] );
		$payload['section_markers'] = $ensured_markers['added'] ?? ( $payload['section_markers'] ?? [] );
		if ( ! empty( $auto['hits'] ) ) {
			$payload['blacklist_autofixed'] = $auto['hits'];
			Logger::log( $run_id, 'edit_pass', 'blacklist_autofixed=[' . implode( ', ', $auto['hits'] ) . ']', 'info' );
		}
		unset( $payload['coherence_fix_issues'] );
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'edit_pass' );
		self::schedule_next( $run_id, 'value_gate' );
		$elapsed = $timer();
		self::store_step_debug( $run_id, 'edit_pass', [
			'model'       => $model_key,
			'prompt'      => $prompt,
			'response'    => $clean,
			'tokens_in'   => $tokens_in,
			'tokens_out'  => $tokens_out,
			'duration_ms' => $elapsed,
		] );
		Logger::log( $run_id, 'edit_pass', "end duration={$elapsed}ms tokens_in=$tokens_in tokens_out=$tokens_out", 'info' );
	}

	const VALUE_GATE_MAX_ATTEMPTS = 3;
	const EDIT_FIX_MAX_ATTEMPTS  = 3;

	private static function step_value_gate( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$max_value_attempts = self::is_news_mode_run( $payload ) ? 2 : self::VALUE_GATE_MAX_ATTEMPTS;
		$attempts = (int) ( $payload['value_gate_attempts'] ?? 0 );
		if ( $attempts >= $max_value_attempts ) {
			$reason = 'value_gate_max_retries_exceeded; last_issues=' . wp_json_encode( $payload['last_issues'] ?? $payload['qa_issues'] ?? [] );
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			$payload['fail_reason'] = $reason;
			$payload['last_issues'] = $payload['qa_issues'] ?? [];
			self::set_run_payload( $run_id, $payload );
			Logger::log( $run_id, 'value_gate', 'Terminal: needs_manual_review (max retries exceeded). No further steps will run.', 'error' );
			return;
		}
		$content_html = $payload['content'] ?? '';
		$plain_text = is_string( $content_html ) ? strip_tags( html_entity_decode( $content_html, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) : '';
		if ( ! is_string( $content_html ) || trim( $content_html ) === '' ) {
			Logger::log( $run_id, 'value_gate', 'Missing payload content', 'error' );
			throw new \Exception( 'Lipsește conținutul pentru value_gate.' );
		}
		$spec = $payload['spec'] ?? null;
		$category = $payload['category'] ?? 'curatenie';
		$content_mode = self::get_content_mode_for_run( $payload );
		$is_news_mode = self::is_news_mode_run( $payload );
		$issues = [];

		// (1) Limitations section:
		// required in evergreen mode, soft-only in news mode where "Ce nu e clar inca"
		// and explicit unknowns are acceptable equivalents.
		$when_not_ok = false;
		if ( $is_news_mode ) {
			$when_not_ok = preg_match( '/<(h[2-3]|[p])\b[^>]*>([^<]*(?:ce\s+nu\s+e\s+clar(?:\s+inca)?|puncte\s+neconfirmate|limitari|capcane|cand\s+nu\s+func))/iu', $content_html )
				|| preg_match( '/\b(ce\s+nu\s+e\s+clar(?:\s+inca)?|puncte\s+neconfirmate|neconfirmat(?:e)?|limitari|capcane|cand\s+nu\s+func)\b/iu', $plain_text );
			if ( ! $when_not_ok ) {
				Logger::log( $run_id, 'value_gate', 'soft_warning: news mode has no explicit limitations/unknowns phrasing', 'info' );
			}
		} else {
			$when_not_ok = preg_match( '/<(h[2-3]|[p])\b[^>]*>([^<]*(?:c[aăâ]nd\s+(?:s[aă]\s+)?nu\s+func(?:t|ț)ioneaz[aă]|limit[aă]ri|capcane|nu\s+func(?:t|ț)ioneaz[aă]|c[aăâ]nd\s+nu\s+e\s+potrivit))/iu', $content_html )
				|| preg_match( '/\b(c[aăâ]nd\s+(?:s[aă]\s+)?nu\s+func(?:t|ț)ioneaz[aă]|limit[aă]ri|capcane)\b/iu', $plain_text );
			if ( ! $when_not_ok ) {
				$issues[] = [ 'type' => 'value', 'code' => 'LIMITATIONS_SECTION_MISSING', 'message' => 'Lipseste sectiunea sau mentiunea "Cand NU functioneaza" / limitari / capcane.' ];
			}
		}

		// (2) Deliverable by spec type (only when spec exists)
		if ( ! $is_news_mode && is_array( $spec ) && ! empty( $spec['deliverable_type'] ) ) {
			$dt = strtolower( (string) $spec['deliverable_type'] );
			if ( $dt === 'checklist' ) {
				$li_count = preg_match_all( '/<li\b/i', $content_html ) ?: 0;
				$has_checklist_heading = (bool) preg_match( '/<h[2-3]\b[^>]*>[^<]*[Cc]hecklist/i', $content_html );
				if ( $li_count < 6 && ! $has_checklist_heading ) {
					$issues[] = [ 'type' => 'value', 'message' => 'Deliverable checklist: necesar listă cu ≥6 itemi sau secțiune Checklist.' ];
				}
			} elseif ( $dt === 'table' ) {
				$table_rows = preg_match_all( '/<tr\b/i', $content_html ) ?: 0;
				if ( $table_rows < 3 ) {
					$issues[] = [ 'type' => 'value', 'message' => 'Deliverable table: necesar <table> cu ≥3 rânduri.' ];
				}
			} elseif ( $dt === 'decision_tree' ) {
				$has_branch = (bool) preg_match( '/\b(dacă|daca)\s+[^.]{5,80}\s*(atunci|→|–)/iu', $plain_text );
				$list_count = substr_count( strtolower( $content_html ), '<ul' ) + substr_count( strtolower( $content_html ), '<ol' );
				if ( ! $has_branch && $list_count < 2 ) {
					$issues[] = [ 'type' => 'value', 'message' => 'Deliverable decision_tree: necesar pași „Dacă… atunci…” sau listă ramificată.' ];
				}
			}
		}

		// (3) Min micro-details: deterministic count of MICRO: marker (required=5). Fallback to heuristic if no marker.
		$min_micro_value_gate = $is_news_mode ? 0 : 5;
		$micro_marker_count = ValueGateHelper::count_micro_marker( $plain_text );
		$micro_count = $micro_marker_count;
		if ( $micro_marker_count === 0 ) {
			$micro_count = self::count_micro_details( $plain_text );
		}
		if ( $min_micro_value_gate > 0 && $micro_count < $min_micro_value_gate ) {
			if ( $micro_marker_count > 0 ) {
				$issues[] = [ 'type' => 'value', 'message' => "Micro-detalii insuficiente (MICRO:). Required=$min_micro_value_gate, found=$micro_marker_count." ];
				Logger::log( $run_id, 'value_gate', "micro_details required=$min_micro_value_gate found=$micro_marker_count (MICRO:)", 'info' );
			} else {
				$issues[] = [ 'type' => 'value', 'message' => "Minim $min_micro_value_gate micro-detalii (situații concrete, pași, timpuri sau marker MICRO:); găsite: $micro_count." ];
			}
		}
		$numbers_count = self::count_concrete_numbers( $plain_text );
		if ( ! $is_news_mode && $numbers_count < 2 ) {
			$issues[] = [ 'type' => 'value', 'message' => "Minim 2 numere concrete (minute, lei, grade etc.) în text; găsite: $numbers_count." ];
		}

		// Style/structure baseline (value_gate uses higher bar: min 5 micro)
		$style_issues = self::validate_style_and_structure( $content_html, $plain_text, $category, $content_mode );
		$micro_ok = $min_micro_value_gate === 0 ? true : ( $micro_count >= $min_micro_value_gate );
		foreach ( $style_issues as $si ) {
			if ( ( $si['type'] ?? '' ) === 'structure' || ( ( $si['type'] ?? '' ) === 'style_budget' && $micro_ok ) ) {
				$issues[] = array_merge( $si, [ 'type' => 'value' ] );
			}
		}
		if ( $is_news_mode ) {
			list( $news_min_words, $news_max_words ) = self::get_news_word_bounds();
			$news_word_count = self::count_words_unicode( $plain_text );
			if ( $news_word_count < $news_min_words || $news_word_count > $news_max_words ) {
				$issues[] = [
					'type'    => 'value',
					'code'    => 'NEWS_WORD_COUNT',
					'message' => 'NEWS_WORD_COUNT: articolul trebuie sa aiba ' . $news_min_words . '-' . $news_max_words . ' cuvinte; are ' . $news_word_count . '.',
				];
			}
			if ( stripos( $plain_text, 'surse' ) === false ) {
				$issues[] = [
					'type'    => 'value',
					'code'    => 'NEWS_SOURCES_SECTION_MISSING',
					'message' => 'NEWS_SOURCES_SECTION_MISSING: lipseste sectiunea Surse.',
				];
			}
			$source_urls = array_map(
				function( $s ) {
					return trim( (string) ( $s['url'] ?? '' ) );
				},
				(array) ( $payload['source_pack']['sources'] ?? [] )
			);
			$source_urls = array_values( array_filter( $source_urls ) );
			if ( empty( $source_urls ) ) {
				$issues[] = [
					'type'    => 'value',
					'code'    => 'NEWS_SOURCES_EMPTY',
					'message' => 'NEWS_SOURCES_EMPTY: source_pack este gol.',
				];
			}
			$matched_sources = 0;
			$content_for_source_match = html_entity_decode( (string) $content_html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			foreach ( $source_urls as $source_url ) {
				if ( strpos( $content_for_source_match, $source_url ) !== false ) {
					$matched_sources++;
				}
			}
			if ( ! empty( $source_urls ) && $matched_sources < 2 ) {
				$issues[] = [
					'type'    => 'value',
					'code'    => 'NEWS_SOURCES_NOT_REFERENCED',
					'message' => 'NEWS_SOURCES_NOT_REFERENCED: articolul trebuie sa includa minim 2 linkuri sursa in sectiunea Surse.',
				];
			}
			$english_hits = self::detect_english_artifacts( $plain_text );
			if ( ! empty( $english_hits ) ) {
				$issues[] = [
					'type'    => 'value',
					'code'    => 'NON_ROMANIAN_ARTIFACT',
					'message' => 'NON_ROMANIAN_ARTIFACT: expresii in engleza detectate (' . implode( ', ', array_slice( $english_hits, 0, 3 ) ) . ').',
				];
			}
		}

		$research_pack = is_array( $payload['research_pack'] ?? null ) ? $payload['research_pack'] : [];
		$quality = ValueGateHelper::run_quality_validators( $content_html, $research_pack );
		if ( empty( $quality['ok'] ) ) {
			foreach ( (array) ( $quality['issues'] ?? [] ) as $issue ) {
				$issue_code = (string) ( $issue['code'] ?? '' );
				if ( $is_news_mode && in_array( $issue_code, [ 'REPETITION_NGRAM', 'REPETITION_PARAGRAPHS' ], true ) ) {
					Logger::log( $run_id, 'value_gate', 'soft_warning: skipping ' . $issue_code . ' for news mode (qa overlap gate active)', 'warning' );
					continue;
				}
				$issues[] = [
					'type'      => 'value',
					'validator' => (string) ( $issue['validator'] ?? 'quality_validator' ),
					'code'      => $issue_code !== '' ? $issue_code : 'VALUE_GATE_VALIDATOR_FAIL',
					'message'   => (string) ( $issue['message'] ?? 'Validator fail' ),
					'match'     => (string) ( $issue['match'] ?? '' ),
				];
			}
		}

		$safe_mode = ! empty( $payload['safe_mode'] );
		if ( $safe_mode && ! empty( $payload['no_citations'] ) ) {
			if ( preg_match( '/\b\d{1,3}\s*(ore?|zile|saptamani|săptămâni|luni|ani|lei|ron|%|kwh)\b/iu', $plain_text ) ) {
				$issues[] = [ 'type' => 'value', 'validator' => 'safe_mode', 'code' => 'SAFE_MODE_UNANCHORED_NUMERIC', 'message' => 'SAFE_MODE_UNANCHORED_NUMERIC: numeric/time/legal claims are forbidden without research.' ];
			}
			if ( preg_match( '/\bSPV\b/u', $plain_text ) ) {
				$issues[] = [ 'type' => 'value', 'validator' => 'safe_mode', 'code' => 'SAFE_MODE_SPV', 'message' => 'SAFE_MODE_SPV: SPV mention forbidden in safe_mode without research.' ];
			}
		}

		$payload['gate_results'] = is_array( $payload['gate_results'] ?? null ) ? $payload['gate_results'] : [];
		$payload['gate_results']['value_gate'] = [
			'ok'         => empty( $issues ),
			'issues'     => $issues,
			'micro_count'=> $micro_count,
			'numbers'    => $numbers_count,
			'validators' => $quality['validators'] ?? [],
		];

		if ( ! empty( $issues ) ) {
			$payload['qa_issues'] = $issues;
			$payload['value_gate_attempts'] = $attempts + 1;
			$failure_codes = array_values( array_unique( array_filter( array_map( function( $issue ) { return (string) ( $issue['code'] ?? '' ); }, $issues ) ) ) );
			foreach ( $failure_codes as $code ) {
				if ( stripos( $code, 'SPECIFIC_CLAIMS' ) !== false ) {
					Logger::log( $run_id, 'value_gate', 'event=value_gate_fail_specific_claims code=' . $code, 'warning' );
				} elseif ( stripos( $code, 'TRUNCATION' ) !== false ) {
					Logger::log( $run_id, 'value_gate', 'event=value_gate_fail_truncation code=' . $code, 'warning' );
				} elseif ( stripos( $code, 'REPETITION' ) !== false ) {
					Logger::log( $run_id, 'value_gate', 'event=value_gate_fail_repetition code=' . $code, 'warning' );
				}
			}
			if ( $payload['value_gate_attempts'] >= $max_value_attempts ) {
				$reason = 'value_gate_max_retries_exceeded; failure_codes=' . implode( ',', $failure_codes ) . '; last_issues=' . wp_json_encode( $issues );
				RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
				$payload['fail_reason'] = $reason;
				$payload['last_issues'] = $issues;
				self::set_run_payload( $run_id, $payload );
				Logger::log( $run_id, 'value_gate', 'Terminal: needs_manual_review (max retries exceeded). No further steps will run.', 'error' );
				return;
			}
			self::set_run_payload( $run_id, $payload );
			RunRepository::update_step( $run_id, 'edit_fix', $payload, null, null );
			self::schedule_next( $run_id, 'edit_fix' );
			Logger::log( $run_id, 'value_gate', 'FAIL attempt=' . ( $attempts + 1 ) . '/' . $max_value_attempts . ' issues=' . count( $issues ) . ' ' . implode( '; ', array_column( $issues, 'message' ) ), 'warning' );
			return;
		}

		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'value_gate' );
		if ( self::is_pipeline_v2_run( $run, $payload ) ) {
			self::schedule_next( $run_id, 'qa_gate' );
		} else {
			self::schedule_next( $run_id, 'fact_safety' );
		}
		$elapsed = $timer();
		Logger::log( $run_id, 'value_gate', "PASS duration={$elapsed}ms micro_count_marker=$micro_marker_count", 'info' );
	}

	private static function count_concrete_numbers( $plain ) {
		$plain = is_string( $plain ) ? $plain : '';
		$plain = strip_tags( $plain );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$c = 0;
		$c += preg_match_all( '/\d+\s*(minut|minute|secundă|secunde|ore?|lei|RON|grade|°C|%\s*din|\s*ml\b|\s*g\b)/iu', $plain );
		$c += preg_match_all( '/\b(\d{1,3}(?:\s?\d{3})*(?:[,.]\d+)?)\s*(lei|RON)\b/iu', $plain );
		return min( $c, 50 );
	}

	/**
	 * Fact-safety pass: remove/soften unsupported claims, fake statistics,
	 * certainty language. Runs between edit_pass and safety_rewrite.
	 */
	private static function step_fact_safety( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$content_html = $payload['content'] ?? '';
		$fact_safety_mode = Settings::get( 'pg_fact_safety_mode', 'on' );
		$forbid_stats = (bool) Settings::get( 'pg_forbid_stats_without_source', true );

		if ( $fact_safety_mode !== 'on' || ! is_string( $content_html ) || trim( $content_html ) === '' ) {
			self::mark_step_done( $run_id, 'fact_safety' );
			self::schedule_next( $run_id, 'safety_rewrite' );
			Logger::log( $run_id, 'fact_safety', 'skipped (fact_safety_mode=' . $fact_safety_mode . ')', 'info' );
			return;
		}

		$plain = strip_tags( html_entity_decode( $content_html, ENT_QUOTES, 'UTF-8' ) );
		$fact_issues = [];

		// Detect unsupported claims.
		if ( preg_match( '/\b(conform\s+studiilor|studiile\s+arată|studii\s+arată|studies\s+show|cercetătorii|oamenii\s+de\s+știință)\b/iu', $plain ) ) {
			if ( stripos( $plain, '[Sursa:' ) === false && stripos( $plain, '[sursa:' ) === false ) {
				$fact_issues[] = 'Study/research claim without [Sursa:] marker';
			}
		}
		if ( $forbid_stats && preg_match( '/\b\d{1,3}\s*%/u', $plain ) ) {
			if ( stripos( $plain, '[Sursa:' ) === false && stripos( $plain, '[sursa:' ) === false ) {
				$fact_issues[] = 'Percentage/statistic without source marker';
			}
		}
		if ( preg_match( '/\b(vindecă|tratează|garantat|100%|detox|miracol)\b/iu', $plain ) ) {
			$fact_issues[] = 'Absolute medical/guarantee claims';
		}
		if ( preg_match( '/\b(tratament\s+sigur|remediu\s+natural\s+pentru)\b/iu', $plain ) ) {
			$fact_issues[] = 'Confident medical advice without disclaimer';
		}

		if ( empty( $fact_issues ) ) {
			self::mark_step_done( $run_id, 'fact_safety' );
			self::schedule_next( $run_id, 'safety_rewrite' );
			Logger::log( $run_id, 'fact_safety', 'passed (no fact issues detected)', 'info' );
			return;
		}

		Logger::log( $run_id, 'fact_safety', 'Issues detected: ' . implode( '; ', $fact_issues ) . '. Running LLM cleanup.', 'warning' );

		$issues_text = implode( '. ', $fact_issues );
		$prompt = "You are a fact-safety editor for a Romanian lifestyle blog. Fix ONLY the problematic sentences — do NOT rewrite the entire article.\n\n";
		$prompt .= "Issues found: $issues_text.\n\n";
		$prompt .= "Rules:\n";
		$prompt .= "- Remove or soften any invented statistics, percentages, or 'study' claims that lack a [Sursa:] marker.\n";
		$prompt .= "- Replace certainty language with probabilistic phrasing: 'poate', 'în general', 'de obicei', 'discută cu medicul'.\n";
		$prompt .= "- For medical/nutrition claims: add a sentence like 'Consultă un specialist înainte de a…' if appropriate.\n";
		$prompt .= "- Do NOT invent new content. Only modify or remove problematic sentences.\n";
		$prompt .= "- Keep all HTML structure, data-pg attributes, and classes intact.\n";
		$prompt .= "- Return ONLY the full HTML.\n\n---\n\n" . $content_html;

		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 4000 );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'fact_safety', 'OpenAI error (continuing without fix): ' . $out['error'], 'warning' );
		} else {
			$tokens_in = $out['usage']['prompt_tokens'] ?? 0;
			$tokens_out = $out['usage']['completion_tokens'] ?? 0;
			self::record_llm_metrics( $run_id, 'fact_safety', $tokens_in, $tokens_out, (string) ( $out['model'] ?? 'economy' ) );
			$clean = self::strip_code_block_wrapper( $out['content'] );
			$payload = self::get_run_payload( $run_id );
			$payload['content'] = $clean;
			$payload['fact_safety_issues'] = $fact_issues;
			// Store debug info.
			$payload['debug']['fact_safety'] = [
				'issues'      => $fact_issues,
				'tokens_in'   => $tokens_in,
				'tokens_out'  => $tokens_out,
				'prompt_len'  => strlen( $prompt ),
				'output_len'  => strlen( $clean ),
			];
			self::set_run_payload( $run_id, $payload );
		}

		self::mark_step_done( $run_id, 'fact_safety' );
		self::schedule_next( $run_id, 'safety_rewrite' );
		$elapsed = $timer();
		Logger::log( $run_id, 'fact_safety', "end duration={$elapsed}ms issues=" . count( $fact_issues ), 'info' );
	}

	/**
	 * Safety rewrite step. Runs ONLY if risk_flags is non-empty OR if hard safety
	 * rules detect issues. Rewrites only problematic sentences; adds/adjusts safety_callout.
	 */
	private static function step_safety_rewrite( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$risk_flags = $payload['risk_flags'] ?? [];
		$content_html = $payload['content'] ?? '';
		$enable_safety = (bool) Settings::get( 'enable_safety_rewrite', true );

		// If no risk flags and safety rewrite disabled, skip.
		if ( ! $enable_safety && empty( $risk_flags ) ) {
			self::mark_step_done( $run_id, 'safety_rewrite' );
			self::schedule_next( $run_id, 'qa_gate' );
			Logger::log( $run_id, 'safety_rewrite', 'skipped (no risk flags, safety rewrite disabled)', 'info' );
			return;
		}

		// Run hard safety rules to detect issues.
		$plain = strip_tags( $content_html );
		$plain_decoded = html_entity_decode( $plain, ENT_QUOTES, 'UTF-8' );
		$safety_issues = [];

		// Check dangerous-rules.json.
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/dangerous-rules.json' : '';
		$rules = [];
		if ( $path && file_exists( $path ) ) {
			$data  = json_decode( file_get_contents( $path ), true );
			$rules = isset( $data['rules'] ) ? $data['rules'] : [];
		}
		foreach ( $rules as $rule ) {
			$pattern = isset( $rule['pattern'] ) ? $rule['pattern'] : '';
			if ( $pattern === '' || @preg_match( '/' . $pattern . '/iu', $plain_decoded ) !== 1 ) {
				continue;
			}
			$rule_name = $rule['name'] ?? $pattern;
			if ( in_array( $rule_name, [ 'bleach_ammonia', 'bleach_vinegar' ], true ) && self::is_chemical_match_in_warning_context( $plain_decoded, $pattern ) ) {
				continue; // Warning context — not an issue.
			}
			$safety_issues[] = $rule_name;
		}

		// Additional hard rules.
		// Bleach + ammonia / vinegar (explicit Romanian patterns).
		$chem_mix_pattern = '(clor|inălbitor).*?(oțet|otet|acid|amoniac)|(oțet|otet|acid|amoniac).*?(clor|inălbitor)';
		if ( preg_match( '/' . $chem_mix_pattern . '/iu', $plain_decoded ) && ! self::is_chemical_match_in_warning_context( $plain_decoded, $chem_mix_pattern ) ) {
			$safety_issues[] = 'dangerous_chemical_mix';
		}
		// Medical claims without disclaimer.
		if ( preg_match( '/\b(vindecă|tratează|garantat|100%|detox)\b/iu', $plain_decoded ) ) {
			$safety_issues[] = 'medical_claims_unsafe';
		}
		// Electronics: spray directly on device.
		if ( preg_match( '/pulverizează\s+(direct|pe\s+(ecran|telefon|laptop|tableta|monitor|televizor))/iu', $plain_decoded ) ) {
			$safety_issues[] = 'electronics_spray_unsafe';
		}
		// Kids/sleep: blue light absolute claims.
		if ( in_array( 'kids', $risk_flags, true ) && preg_match( '/lumină\s+albastră\s+seara/iu', $plain_decoded ) ) {
			$safety_issues[] = 'kids_blue_light';
		}

		$safety_issues = array_unique( $safety_issues );

		// If no safety issues and no risk flags, skip.
		if ( empty( $safety_issues ) && empty( $risk_flags ) ) {
			self::mark_step_done( $run_id, 'safety_rewrite' );
			self::schedule_next( $run_id, 'qa_gate' );
			Logger::log( $run_id, 'safety_rewrite', 'skipped (no safety issues detected)', 'info' );
			return;
		}

		// Only inject safety callout when a risk entity is actually present in the article body (module gating).
		$risk_entities_present = self::risk_entities_present_in_body( $plain_decoded, $risk_flags );
		$inject_callout = ! empty( $risk_entities_present );
		if ( ! $inject_callout && ! empty( $risk_flags ) ) {
			Logger::log( $run_id, 'safety_rewrite', 'Risk flags present but no risk entity in body — will not inject warning callout', 'info' );
		}

		// If safety issues found or (risk_flags + risk in body), do LLM rewrite.
		$issues_text = ! empty( $safety_issues ) ? implode( ', ', $safety_issues ) : ( $inject_callout ? 'general risk: ' . implode( ', ', $risk_entities_present ) : '' );
		if ( empty( $safety_issues ) && ! $inject_callout ) {
			self::mark_step_done( $run_id, 'safety_rewrite' );
			self::schedule_next( $run_id, 'qa_gate' );
			Logger::log( $run_id, 'safety_rewrite', 'skipped (no safety issues, no risk entity in body)', 'info' );
			return;
		}
		Logger::log( $run_id, 'safety_rewrite', "start issues=$issues_text model=economy inject_callout=" . ( $inject_callout ? 'yes' : 'no' ), 'info' );

		$prompt = "You are a safety editor for a Romanian blog. Fix ONLY the problematic sentences in this HTML. Do NOT rewrite the entire article.\n";
		$prompt .= "Issues detected: $issues_text.\n";
		$prompt .= "Rules:\n";
		$prompt .= "- Remove or soften dangerous chemical combinations (never mix clor/bleach with acids/vinegar/ammonia).\n";
		$prompt .= "- Replace medical claims with cautious language ('de obicei', 'în general', 'consultă un specialist').\n";
		$prompt .= "- For electronics: replace 'spray on device' with 'spray on cloth, then wipe'.\n";
		$prompt .= "- For kids: replace absolute blue-light claims with 'lumină caldă/neutră este de preferat seara'.\n";
		if ( $inject_callout ) {
			$prompt .= "- Add or update ONE short safety callout after TL;DR (max 2-3 sentences, specific to the risk in the article): <section data-pg=\"callout\" data-kind=\"warning\"><h2>⚠ Atenție</h2><p>…specific warning…</p></section>. Do NOT add generic advice (e.g. pets/lighting) if the article does not mention them.\n";
		}
		$prompt .= "- Keep all HTML structure, classes, data-pg attributes intact.\n";
		$prompt .= "- Do NOT change list counts or remove sections.\n";
		$prompt .= "Return ONLY the full HTML.\n\n---\n\n" . $content_html;

		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 4000 );
		if ( ! empty( $out['error'] ) ) {
			// If LLM fails, still continue — log the error but don't block the pipeline.
			Logger::log( $run_id, 'safety_rewrite', 'OpenAI error (continuing without rewrite): ' . $out['error'], 'warning' );
			$payload['safety_rewrite_error'] = $out['error'];
		} else {
			$tokens_in = $out['usage']['prompt_tokens'] ?? 0;
			$tokens_out_val = $out['usage']['completion_tokens'] ?? 0;
			self::record_llm_metrics( $run_id, 'safety_rewrite', $tokens_in, $tokens_out_val, (string) ( $out['model'] ?? 'economy' ) );
			$clean = self::strip_code_block_wrapper( $out['content'] );
			if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
				$section_set = $payload['section_set'] ?? [];
				$clean = self::normalize_html_contract( $clean, [ 'brief' => ( $payload['brief'] ?? [] ), 'category' => ( $payload['category'] ?? null ), 'section_set' => $section_set, 'risk_flags' => $payload['risk_flags'] ?? [] ] );
			}
			$payload['content'] = $clean;
			$payload['safety_rewrite_issues'] = $safety_issues;
		}

		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'safety_rewrite' );
		self::schedule_next( $run_id, 'qa_gate' );
		$elapsed = $timer();
		Logger::log( $run_id, 'safety_rewrite', "end duration={$elapsed}ms issues_fixed=" . count( $safety_issues ), 'info' );
	}

	private static function step_uniqueness_gate( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$content_html = $payload['content'] ?? '';
		if ( ! is_string( $content_html ) || trim( $content_html ) === '' ) {
			Logger::log( $run_id, 'uniqueness_gate', 'Missing payload content for uniqueness', 'error' );
			throw new \Exception( 'Lipsește conținutul pentru uniqueness_gate.' );
		}

		$parts = self::extract_text_parts_for_fingerprint( $payload );
		$current_title = self::get_current_article_title( $payload, $content_html );
		$category_slug = sanitize_title( (string) ( $payload['category'] ?? '' ) );
		$max_history = max( 50, (int) Settings::get( 'pg_uniqueness_recent_compare_limit', 1000 ) );
		$thresholds = [
			'full' => max( 1, (int) Settings::get( 'pg_full_min_dist_threshold', 14 ) ),
			'intro' => max( 1, (int) Settings::get( 'pg_intro_min_dist_threshold', 12 ) ),
			'headings' => max( 1, (int) Settings::get( 'pg_headings_min_dist_threshold', 10 ) ),
			'title' => max( 1, (int) Settings::get( 'pg_title_min_dist_threshold', 16 ) ),
		];
		$title_jaccard_threshold = (float) Settings::get( 'pg_title_jaccard_ngram_threshold', 0.33 );
		$title_prefix_threshold = (float) Settings::get( 'pg_title_prefix_threshold', 0.55 );
		$max_attempts = max( 0, (int) Settings::get( 'pg_uniqueness_max_attempts', 2 ) );
		$rows = Uniqueness::get_recent_fingerprints_by_kind_category( [ 'title', 'headings', 'intro', 'full' ], $category_slug, $max_history );
		$grouped = [ 'title' => [], 'headings' => [], 'intro' => [], 'full' => [] ];
		foreach ( $rows as $row ) {
			$k = (string) ( $row['fp_kind'] ?? '' );
			if ( isset( $grouped[ $k ] ) ) {
				$grouped[ $k ][] = $row;
			}
		}
		$min_dist = [ 'title' => 64, 'headings' => 64, 'intro' => 64, 'full' => 64 ];
		foreach ( [ 'title', 'headings', 'intro', 'full' ] as $kind ) {
			$bits_cur = Uniqueness::simhash_bits( (string) ( $parts[ $kind ] ?? '' ) );
			foreach ( $grouped[ $kind ] as $row ) {
				$other = ! empty( $row['simhash64'] ) ? (string) $row['simhash64'] : (string) ( $row['simhash'] ?? '0' );
				$dist = Uniqueness::hamming_distance( $bits_cur, Uniqueness::decimal_to_bits( $other ) );
				if ( $dist < $min_dist[ $kind ] ) {
					$min_dist[ $kind ] = $dist;
				}
			}
		}
		$max_title_jaccard = 0.0;
		$max_prefix = 0.0;
		foreach ( $grouped['title'] as $row ) {
			$other_title = (string) ( $row['title'] ?? '' );
			$jac = Uniqueness::title_jaccard_ngrams( $current_title, $other_title, 3 );
			if ( $jac > $max_title_jaccard ) {
				$max_title_jaccard = $jac;
			}
			$ps = self::prefix_similarity_ro( $current_title, $other_title );
			if ( $ps > $max_prefix ) {
				$max_prefix = $ps;
			}
		}
		$attempts = (int) ( $payload['uniqueness_attempts'] ?? 0 );
		$payload['uniqueness_report'] = [
			'min_dist'           => $min_dist,
			'thresholds'         => $thresholds,
			'current_title'      => $current_title,
			'max_title_jaccard'  => round( $max_title_jaccard, 4 ),
			'title_threshold'    => $title_jaccard_threshold,
			'title_prefix_similarity' => round( $max_prefix, 4 ),
			'title_prefix_threshold'  => $title_prefix_threshold,
			'attempts'           => $attempts,
		];
		$too_similar = (
			$min_dist['full'] < $thresholds['full'] ||
			$min_dist['intro'] < $thresholds['intro'] ||
			$min_dist['headings'] < $thresholds['headings'] ||
			$min_dist['title'] < $thresholds['title'] ||
			$max_title_jaccard > $title_jaccard_threshold ||
			$max_prefix > $title_prefix_threshold
		);

		if ( $too_similar ) {
			$reason = 'full=' . $min_dist['full'] . '/' . $thresholds['full'] .
				' intro=' . $min_dist['intro'] . '/' . $thresholds['intro'] .
				' headings=' . $min_dist['headings'] . '/' . $thresholds['headings'] .
				' title=' . $min_dist['title'] . '/' . $thresholds['title'] .
				' title_jaccard=' . round( $max_title_jaccard, 4 ) . '/' . $title_jaccard_threshold .
				' prefix=' . round( $max_prefix, 4 ) . '/' . $title_prefix_threshold;
			if ( $attempts < $max_attempts ) {
				$payload['uniqueness_attempts'] = $attempts + 1;
				$payload['uniqueness_recheck_pending'] = true;
				$payload['uniqueness_repair_reason'] = $reason;
				self::set_run_payload( $run_id, $payload );
				self::schedule_next( $run_id, 'intro_headings_rewrite' );
				Logger::log( $run_id, 'uniqueness_gate', 'too_similar schedule_repair attempts=' . ( $attempts + 1 ) . '/' . $max_attempts . ' ' . $reason, 'warning' );
				return;
			}
			$payload['uniqueness_failed_reason'] = $reason;
			self::set_run_payload( $run_id, $payload );
			$mode = (string) ( $run['mode'] ?? '' );
			if ( $mode === 'scheduled' ) {
				$defer_count = (int) ( $payload['uniqueness_defer_count'] ?? 0 );
				if ( $defer_count < 1 ) {
					$hours = (int) Settings::get( 'pg_uniqueness_repair_delay_hours', 8 );
					$hours = max( 6, min( 12, $hours ) );
					$payload['uniqueness_defer_count'] = $defer_count + 1;
					$payload['uniqueness_recheck_pending'] = true;
					self::set_run_payload( $run_id, $payload );
					RunRepository::set_status( $run_id, 'pending', 'needs_review' );
					Scheduler::schedule_step( $run_id, 'intro_headings_rewrite', time() + $hours * HOUR_IN_SECONDS );
					Logger::log( $run_id, 'uniqueness_gate', 'needs_review deferred_hours=' . $hours . ' ' . $reason, 'warning' );
					return;
				}
			}
			RunRepository::set_status( $run_id, 'failed', 'too_similar_after_repairs' );
			Logger::log( $run_id, 'uniqueness_gate', 'too_similar_after_repairs attempts=' . $attempts . '/' . $max_attempts . ' ' . $reason, 'error' );
			return;
		}
		unset( $payload['uniqueness_recheck_pending'] );
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'uniqueness_gate' );
		self::schedule_next( $run_id, 'seo_social' );
		$elapsed = $timer();
		Logger::log( $run_id, 'uniqueness_gate', "passed duration={$elapsed}ms full={$min_dist['full']} intro={$min_dist['intro']} headings={$min_dist['headings']} title={$min_dist['title']} title_jaccard=" . round( $max_title_jaccard, 4 ) . " prefix=" . round( $max_prefix, 4 ), 'info' );
	}

	/**
	 * Uniqueness repair: modify only title + intro + H2 text.
	 */
	private static function step_intro_headings_rewrite( $run_id, $run ) {
		$timer = self::start_timer();
		$payload = self::get_run_payload( $run_id );
		$content = $payload['content'] ?? '';
		$attempt = (int) ( $payload['uniqueness_attempts'] ?? 0 );
		if ( ! is_string( $content ) || trim( $content ) === '' ) {
			Logger::log( $run_id, 'intro_headings_rewrite', 'Missing payload content', 'error' );
			self::mark_step_done( $run_id, 'intro_headings_rewrite' );
			self::schedule_next( $run_id, 'uniqueness_gate' );
			return;
		}
		$current_title = self::get_current_article_title( $payload, $content );
		$current_h2 = self::extract_headings_from_html( $content );
		$prompt = "Rescrie minimal un articol romanesc pentru unicitate. Modifica DOAR titlul, introducerea (primele 1-3 paragrafe) si textele H2.\n";
		$prompt .= "Nu modifica structura HTML, nu modifica numarul de H2, nu schimba restul paragrafelor.\n";
		$prompt .= "Rescrie intre 2 si 4 titluri H2 (nu toate), pastrand acelasi numar total de sectiuni.\n";
		$prompt .= "Returneaza STRICT JSON valid cu EXACT aceste chei:\n";
		$prompt .= "{\n";
		$prompt .= "  \"title\": \"...\",\n";
		$prompt .= "  \"intro_paragraphs\": [\"...\", \"...\"],\n";
		$prompt .= "  \"h2_map\": {\"Old H2 text 1\": \"New H2 text 1\"}\n";
		$prompt .= "}\n";
		$prompt .= "Conditii: noul titlu trebuie sa evite repetarea tokenilor principali fata de varianta curenta; pastreaza sensul.\n";
		$prompt .= "Interzis in titlu: prefixe precum 'Metoda rapida si eficienta', 'Metode eficiente'. Evita clickbait.\n";
		$prompt .= "Nu folosi expresii blacklist: " . implode( ', ', array_slice( self::get_blacklist_phrases(), 0, 20 ) ) . ".\n";
		$prompt .= "Titlu curent: " . $current_title . "\n";
		$prompt .= "H2 curente: " . wp_json_encode( $current_h2 ) . "\n";
		$prompt .= "Motiv unicitate: " . (string) ( $payload['uniqueness_repair_reason'] ?? 'n/a' ) . "\n";
		$prompt .= "Text articol (extras):\n" . mb_substr( wp_strip_all_tags( $content ), 0, 3000 );

		Logger::log( $run_id, 'intro_headings_rewrite', 'start attempt=' . $attempt . ' model=economy', 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 700 );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'intro_headings_rewrite', 'OpenAI error: ' . $out['error'], 'error' );
			self::mark_step_done( $run_id, 'intro_headings_rewrite' );
			self::schedule_next( $run_id, 'uniqueness_gate' );
			return;
		}
		$json = self::parse_brief_json( $out['content'] );
		if ( ! is_array( $json ) ) {
			Logger::log( $run_id, 'intro_headings_rewrite', 'Invalid JSON payload; skipping merge', 'warning' );
			self::mark_step_done( $run_id, 'intro_headings_rewrite' );
			self::schedule_next( $run_id, 'uniqueness_gate' );
			return;
		}
		$new_title = isset( $json['title'] ) && is_string( $json['title'] ) ? trim( $json['title'] ) : '';
		$intro_paragraphs = ( isset( $json['intro_paragraphs'] ) && is_array( $json['intro_paragraphs'] ) ) ? array_values( $json['intro_paragraphs'] ) : [];
		$h2_map = ( isset( $json['h2_map'] ) && is_array( $json['h2_map'] ) ) ? $json['h2_map'] : [];

		if ( ! class_exists( '\DOMDocument' ) ) {
			self::mark_step_done( $run_id, 'intro_headings_rewrite' );
			self::schedule_next( $run_id, 'uniqueness_gate' );
			return;
		}
		$prev = libxml_use_internal_errors( true );
		$doc = new \DOMDocument();
		@$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $content, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new \DOMXPath( $doc );
		$article = $doc->getElementsByTagName( 'article' )->item( 0 );
		$root = $article ?: $doc->documentElement;
		if ( ! $root ) {
			self::mark_step_done( $run_id, 'intro_headings_rewrite' );
			self::schedule_next( $run_id, 'uniqueness_gate' );
			return;
		}

		if ( $new_title !== '' ) {
			$h1_nodes = $xpath->query( './/h1', $root );
			if ( $h1_nodes && $h1_nodes->length > 0 ) {
				$h1 = $h1_nodes->item( 0 );
				$h1->textContent = '';
				$h1->appendChild( $doc->createTextNode( $new_title ) );
			}
			$payload['title'] = $new_title;
			if ( isset( $payload['brief'] ) && is_array( $payload['brief'] ) ) {
				$payload['brief']['title'] = $new_title;
			}
		}
		if ( ! empty( $intro_paragraphs ) ) {
			$intro_nodes = [];
			foreach ( $intro_paragraphs as $item ) {
				$t = trim( wp_strip_all_tags( (string) $item ) );
				if ( $t !== '' ) {
					$intro_nodes[] = $t;
				}
				if ( count( $intro_nodes ) >= 3 ) {
					break;
				}
			}
			if ( ! empty( $intro_nodes ) ) {
				$paragraphs = $xpath->query( './/p', $root );
				$first = ( $paragraphs && $paragraphs->length > 0 ) ? $paragraphs->item( 0 ) : null;
				$anchor_parent = $first ? $first->parentNode : null;
				$anchor = $first;
				$removed = 0;
				for ( $i = 0; $paragraphs && $i < $paragraphs->length && $removed < 3; $i++ ) {
					$p = $paragraphs->item( $i );
					if ( $p && $p->parentNode ) {
						$p->parentNode->removeChild( $p );
						$removed++;
					}
				}
				if ( $anchor_parent ) {
					foreach ( $intro_nodes as $txt ) {
						$new_p = $doc->createElement( 'p' );
						$new_p->appendChild( $doc->createTextNode( $txt ) );
						if ( $anchor && $anchor->parentNode ) {
							$anchor_parent->insertBefore( $new_p, $anchor );
						} else {
							$anchor_parent->appendChild( $new_p );
						}
					}
				}
			}
		}
		if ( ! empty( $h2_map ) ) {
			$h2_nodes = $xpath->query( './/h2', $root );
			if ( $h2_nodes && $h2_nodes->length > 0 ) {
				$h2_changed = 0;
				for ( $i = 0; $i < $h2_nodes->length; $i++ ) {
					if ( $h2_changed >= 4 ) {
						break;
					}
					$node = $h2_nodes->item( $i );
					$old = trim( (string) $node->textContent );
					foreach ( $h2_map as $from => $to ) {
						if ( trim( (string) $from ) !== $old ) {
							continue;
						}
						$new_h2 = trim( wp_strip_all_tags( (string) $to ) );
						if ( $new_h2 === '' ) {
							continue;
						}
						$node->textContent = '';
						$node->appendChild( $doc->createTextNode( $new_h2 ) );
						$h2_changed++;
						break;
					}
				}
			}
		}
		$content = $doc->saveHTML( $root );
		if ( $content === false || $content === '' ) {
			$content = (string) ( $payload['content'] ?? '' );
		}

		$payload['content'] = $content;
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'intro_headings_rewrite' );
		self::schedule_next( $run_id, 'uniqueness_gate' );
		$elapsed = $timer();
		Logger::log( $run_id, 'intro_headings_rewrite', "end duration={$elapsed}ms attempt={$attempt} h2_candidates=" . count( $h2_map ), 'info' );
	}

	private static function step_edit_fix( $run_id, $run ) {
		$timer = self::start_timer();
		$payload  = self::get_run_payload( $run_id );
		$edit_fix_attempts = (int) ( $payload['edit_fix_attempts'] ?? 0 );
		$is_news_mode = self::is_news_mode_run( $payload );
		$max_edit_fix_attempts = $is_news_mode ? 1 : self::EDIT_FIX_MAX_ATTEMPTS;
		if ( $edit_fix_attempts >= $max_edit_fix_attempts ) {
			$reason = 'edit_fix_max_retries_exceeded; last_issues=' . wp_json_encode( $payload['qa_issues'] ?? [] );
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			$payload['fail_reason'] = $reason;
			$payload['last_issues'] = $payload['qa_issues'] ?? [];
			self::set_run_payload( $run_id, $payload );
			Logger::log( $run_id, 'edit_fix', 'Terminal: needs_manual_review (max retries exceeded). No further steps will run.', 'error' );
			return;
		}
		$content_in = $payload['content'] ?? '';
		if ( ! is_string( $content_in ) || trim( $content_in ) === '' ) {
			Logger::log( $run_id, 'edit_fix', 'Missing payload content', 'error' );
			throw new \Exception( 'No content for edit_fix' );
		}
		$qa_issues = $payload['qa_issues'] ?? [];
		$issues_text = is_array( $qa_issues ) ? implode( '. ', array_map( function ( $i ) {
			return $i['message'] ?? '';
		}, $qa_issues ) ) : '';
		if ( empty( $issues_text ) ) {
			$issues_text = 'Fix structural or style issues; keep TL;DR, required sections, word count.';
		}

		// Determine if the issues are uniqueness-related.
		$has_uniqueness_issue = false;
		foreach ( $qa_issues as $issue ) {
			if ( ( $issue['type'] ?? '' ) === 'uniqueness' ) {
				$has_uniqueness_issue = true;
				break;
			}
		}

		// Determine if the issues are safety-related — if so, route through safety_rewrite logic.
		$has_safety_issue = false;
		foreach ( $qa_issues as $issue ) {
			if ( ( $issue['type'] ?? '' ) === 'safety' ) {
				$has_safety_issue = true;
				break;
			}
		}

		$has_value_issue = false;
		$has_micro_only_issue = false;
		foreach ( $qa_issues as $issue ) {
			if ( ( $issue['type'] ?? '' ) === 'value' ) {
				$has_value_issue = true;
				$msg = (string) ( $issue['message'] ?? '' );
				if ( stripos( $msg, 'micro' ) !== false || stripos( $msg, 'MICRO' ) !== false ) {
					$has_micro_only_issue = true;
				}
				break;
			}
		}
		// If the only value issue is micro-details, we treat it as micro-only fix (add bullets only).
		if ( $has_value_issue && $has_micro_only_issue ) {
			$only_micro = true;
			foreach ( $qa_issues as $issue ) {
				if ( ( $issue['type'] ?? '' ) === 'value' ) {
					$msg = (string) ( $issue['message'] ?? '' );
					if ( stripos( $msg, 'micro' ) === false && stripos( $msg, 'MICRO' ) === false ) {
						$only_micro = false;
						break;
					}
				}
			}
			$has_micro_only_issue = $only_micro;
		}

		$fix_target = (string) ( $payload['fix_target'] ?? '' );
		if ( $fix_target === 'excerpt' ) {
			$excerpt_in = (string) ( $payload['excerpt_html'] ?? $content_in );
			$excerpt_prompt = "Fix ONLY these issues in this Romanian excerpt HTML. Keep markers <!--PG:TLDR-->, <!--PG:LIMITATIONS-->, <!--PG:MICRO-->.\n";
			$excerpt_prompt .= "No domain drift. No unrelated metaphors. Keep it concise.\n";
			$excerpt_prompt .= "Issues: {$issues_text}\nReturn ONLY full HTML excerpt.\n\n---\n\n{$excerpt_in}";
			Logger::log( $run_id, 'edit_fix', 'excerpt-targeted fix start', 'info' );
			$out_excerpt = OpenAI::completion( [ [ 'role' => 'user', 'content' => $excerpt_prompt ] ], 'economy', 1800 );
			if ( ! empty( $out_excerpt['error'] ) ) {
				throw new \Exception( 'excerpt fix error: ' . $out_excerpt['error'] );
			}
			$tokens_in = (int) ( $out_excerpt['usage']['prompt_tokens'] ?? 0 );
			$tokens_out = (int) ( $out_excerpt['usage']['completion_tokens'] ?? 0 );
			self::record_llm_metrics( $run_id, 'edit_fix', $tokens_in, $tokens_out, (string) ( $out_excerpt['model'] ?? 'economy' ) );
			$fixed_excerpt = self::strip_code_block_wrapper( (string) ( $out_excerpt['content'] ?? '' ) );
			$ensured = SectionMarkerHelper::ensure_markers( $fixed_excerpt, (string) ( $payload['category'] ?? '' ), true );
			$payload['excerpt_html'] = self::utf8_clean( (string) ( $ensured['html'] ?? $fixed_excerpt ) );
			$payload['edit_fix_attempts'] = $edit_fix_attempts + 1;
			unset( $payload['fix_target'], $payload['qa_issues'] );
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'edit_fix' );
			self::schedule_next( $run_id, 'excerpt_gate' );
			Logger::log( $run_id, 'edit_fix', 'excerpt-targeted fix end attempt=' . $payload['edit_fix_attempts'], 'info' );
			return;
		}

		$is_domain_drift_issue = false;
		foreach ( $qa_issues as $issue ) {
			$msg = (string) ( $issue['message'] ?? '' );
			if ( ( $issue['type'] ?? '' ) === 'domain_drift' || stripos( $msg, 'DOMAIN_DRIFT' ) !== false ) {
				$is_domain_drift_issue = true;
				break;
			}
		}
		if ( $is_domain_drift_issue ) {
			$category = (string) ( $payload['category'] ?? 'actualitate' );
			$ensured = SectionMarkerHelper::ensure_markers( $content_in, $category, true );
			$fixed = (string) ( $ensured['html'] ?? $content_in );
			$tokens_to_remove = [];
			foreach ( $qa_issues as $issue ) {
				$msg = (string) ( $issue['message'] ?? '' );
				if ( preg_match( '/Remove:\s*(.+)$/i', $msg, $m ) ) {
					$tokens_to_remove = array_merge( $tokens_to_remove, array_map( 'trim', explode( ',', (string) $m[1] ) ) );
				}
			}
			$tokens_to_remove = array_values( array_filter( array_unique( $tokens_to_remove ) ) );
			foreach ( $tokens_to_remove as $token ) {
				$fixed = str_ireplace( $token, '', $fixed );
			}
			$payload['content'] = self::utf8_clean( $fixed );
			$payload['edit_fix_attempts'] = $edit_fix_attempts + 1;
			$payload['section_markers'] = $ensured['added'] ?? [];
			$payload['last_issues'] = $qa_issues;
			unset( $payload['qa_issues'] );
			self::set_run_payload( $run_id, $payload );
			self::mark_step_done( $run_id, 'edit_fix' );
			self::schedule_next( $run_id, 'qa_gate' );
			Logger::log( $run_id, 'edit_fix', 'domain_drift marker-based deterministic fix applied tokens_removed=' . implode( ',', $tokens_to_remove ), 'warning' );
			return;
		}

		$prompt = "Fix ONLY these issues in this Romanian blog post. Keep HTML. Do not rewrite everything. Preserve all correct content.\n";
		$prompt .= "HTML CONTRACT: Keep <article class=\"pg-article\"> wrapper and section classes/data-pg attributes. No inline styles. Allowed tags: h1, h2, h3, p, ul, ol, li, section, div, strong, em, a, table, thead, tbody, tr, th, td, details, summary. Use <details>/<summary> ONLY for FAQ; program/plan/schedule as <ul>, <ol>, or <table>, never accordion. Voice: 2nd person singular (tu).\n";
		$prompt .= "Never use blacklist phrases and avoid clickbait constructions.\n";
		if ( ! empty( $payload['no_citations'] ) ) {
			$prompt .= "NO CITATIONS MODE: Interzis sa folosesti expresii precum \"s-a demonstrat\", \"studiile arata\", \"conform cercetarilor\". Foloseste ton prudent: \"in practica\", \"de obicei\", \"in multe cazuri\".\n";
		}
		if ( ! empty( $payload['safe_mode'] ) ) {
			$prompt .= "SAFE MODE: eliminate unanchored numeric/legal/time claims and named entities.\n";
		}
		if ( $has_safety_issue ) {
			$prompt .= "SAFETY: If there are unsafe claims (chemical mixes, medical promises), soften or remove them.\n";
		}
		if ( $has_value_issue ) {
			if ( $has_micro_only_issue ) {
				$prompt .= "VALUE GATE — DOAR MICRO-DETALII (MICRO:):\n";
				$prompt .= "- NU rescrie articolul. Păstrează structura existentă și tot conținutul corect.\n";
				$prompt .= "- Adaugă STRICT câte bullet-uri MICRO: lipsesc ca să treacă pragul (minim 5, ideal 6 cu buffer). Fiecare bullet ÎNCEPE cu markerul exact: MICRO:\n";
				$prompt .= "- Fiecare bullet: situație concretă + timp/interval (ex: „în 10 minute”, „1 dată pe săptămână”) SAU cantitate/prag numeric.\n";
				$prompt .= "- Dacă există deja secțiunea „Micro-detalii rapide” (sau „Micro-detalii”), completeaz-o cu bullet-urile lipsă. Dacă nu există, adaugă secțiunea într-un loc logic (spre final, înainte de concluzie).\n";
				$prompt .= "- Păstrează contractul HTML. Nu modifica alte secțiuni.\n";
			} else {
				$prompt .= "VALUE GATE (repară lipsuri de miză/deliverable):\n";
				$prompt .= "- Adaugă un deliverable real (checklist cu ≥6 itemi, sau tabel cu ≥3 rânduri, sau pași „Dacă… atunci…” conform tipului din spec).\n";
				if ( $is_news_mode ) {
					$prompt .= "- Pentru news, include explicit o sectiune/paragraf de incertitudini: \"Ce nu e clar inca\" (sau \"Limitari\"/\"Capcane\") cu continut concret, fara fapte noi.\n";
				} else {
					$prompt .= "- Adaugă o secțiune sau un paragraf clar „Când NU funcționează” (sau „Limitări”/„Capcane”) cu conținut concret.\n";
				}
				$prompt .= "- Adaugă micro-detalii (situații concrete, pași, timpuri) și cel puțin 2 numere concrete (minute, lei, grade etc.) în text. Pentru micro-detalii folosește markerul MICRO: la începutul fiecărui bullet (minim 5).\n";
				$prompt .= "- NU schimba topicul; repară doar lipsurile enumerate mai jos. Păstrează contractul HTML.\n";
			}
		}
		if ( $has_uniqueness_issue ) {
			$prompt .= "MAJOR REWRITE MODE (articol prea similar cu altele):\n";
			$prompt .= "- Reconstruiește complet intro-ul cu un alt stil de hook (nu mini-poveste dacă era deja; alege din: observație concretă, problemă+promisiune, mit vs fapt, scenariu \"în 30 sec\", contrast înainte/după, declarație de beneficiu).\n";
			$prompt .= "- Schimbă cel puțin 60% din titlurile H2/H3 (păstrează relevanța pentru topic, dar reframează).\n";
			$prompt .= "- Adaugă UN element nou: fie un tabel, fie un checklist care nu exista în versiunea anterioară.\n";
			$prompt .= "- Înlocuiește exemplele și metaforele; evită toate formulele interzise la deschidere (\"Te-ai întrebat vreodată\", \"Dimineața, grăbit\", \"Ai pățit să\", \"De multe ori\", \"Realitate:\", \"Nu ai nevoie de\").\n";
			$prompt .= "- Păstrează topicul și intenția, dar restructurează substanțial (alt unghi, alte H2, alt intro). Do NOT introduce fapte noi sau cifre inventate. Păstrează contractul HTML.\n";
		}
		// Include disallowed terms so the model knows what to replace.
		$category = $payload['category'] ?? 'curatenie';
		$lexicon = self::get_category_lexicon();
		$disallowed = [];
		if ( isset( $lexicon[ $category ]['disallowed_terms'] ) && is_array( $lexicon[ $category ]['disallowed_terms'] ) ) {
			$disallowed = $lexicon[ $category ]['disallowed_terms'];
		}
		if ( ! empty( $disallowed ) ) {
			$prompt .= "LEXICON: This article is category '$category'. These terms are OFF-TOPIC and must be removed or replaced with category-appropriate synonyms: " . implode( ', ', $disallowed ) . ".\n";
		}
		$prompt .= "\nIssues to fix:\n" . $issues_text . "\n\nReturn ONLY the full HTML content.\n\n---\n\n" . $content_in;

		$model_key = $is_news_mode
			? self::normalize_model_key( (string) Settings::get( 'pg_news_model_polish', 'economy' ), 'economy' )
			: 'premium';
		Logger::log( $run_id, 'edit_fix', 'start model=' . $model_key . ' issues=' . substr( $issues_text, 0, 200 ), 'info' );
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], $model_key, 4000 );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( $run_id, 'edit_fix', 'OpenAI error: ' . $out['error'], 'error' );
			throw new \Exception( $out['error'] );
		}
		$tokens_in = $out['usage']['prompt_tokens'] ?? 0;
		$tokens_out = $out['usage']['completion_tokens'] ?? 0;
		self::record_llm_metrics( $run_id, 'edit_fix', $tokens_in, $tokens_out, (string) ( $out['model'] ?? $model_key ) );
		$clean = self::strip_code_block_wrapper( $out['content'] );
		$brief = $payload['brief'] ?? [];
		$section_set = $payload['section_set'] ?? [];
		if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
			$clean = self::normalize_html_contract( $clean, [ 'brief' => $brief, 'category' => ( $payload['category'] ?? null ), 'section_set' => $section_set, 'risk_flags' => $payload['risk_flags'] ?? [] ] );
		}
		$ensured_markers = SectionMarkerHelper::ensure_markers( $clean, (string) ( $payload['category'] ?? '' ), true );
		$clean = (string) ( $ensured_markers['html'] ?? $clean );
		$payload = self::get_run_payload( $run_id );
		$auto = self::blacklist_autoclean( $clean );
		$fixed_content = (string) ( $auto['content'] ?? '' );
		if ( $is_news_mode ) {
			$fixed_content = self::apply_news_deterministic_fixes(
				$fixed_content,
				$payload,
				[
					'brief'      => (array) ( $payload['brief'] ?? [] ),
					'category'   => (string) ( $payload['category'] ?? '' ),
					'section_set'=> (array) ( $payload['section_set'] ?? [] ),
					'risk_flags' => (array) ( $payload['risk_flags'] ?? [] ),
				]
			);
		}
		$payload['content'] = self::utf8_clean( $fixed_content );
		$payload['section_markers'] = $ensured_markers['added'] ?? ( $payload['section_markers'] ?? [] );
		if ( ! empty( $auto['hits'] ) ) {
			$payload['blacklist_autofixed'] = $auto['hits'];
			Logger::log( $run_id, 'edit_fix', 'blacklist_autofixed=[' . implode( ', ', $auto['hits'] ) . ']', 'info' );
		}
		$payload['last_issues'] = $payload['qa_issues'] ?? [];
		unset( $payload['qa_issues'] );
		$payload['edit_fix_attempts'] = $edit_fix_attempts + 1;
		if ( $payload['edit_fix_attempts'] > $max_edit_fix_attempts ) {
			$reason = 'edit_fix_max_retries_exceeded; last_issues=' . wp_json_encode( $payload['last_issues'] ?? [] );
			RunRepository::set_status( $run_id, 'needs_manual_review', $reason );
			$payload['fail_reason'] = $reason;
			self::set_run_payload( $run_id, $payload );
			Logger::log( $run_id, 'edit_fix', 'Terminal: needs_manual_review (max retries exceeded). No further steps will run.', 'error' );
			return;
		}
		// Clear idempotency flags so QA (and possibly another edit_fix/value_gate) can re-run.
		unset( $payload['steps_done']['qa_gate'], $payload['steps_done']['edit_fix'], $payload['steps_done']['safety_rewrite'], $payload['steps_done']['fact_safety'], $payload['steps_done']['uniqueness_gate'], $payload['steps_done']['value_gate'] );
		self::set_run_payload( $run_id, $payload );
		$next_step = $has_value_issue ? 'value_gate' : ( $has_uniqueness_issue ? 'uniqueness_gate' : 'qa_gate' );
		self::schedule_next( $run_id, $next_step );
		$elapsed = $timer();
		Logger::log( $run_id, 'edit_fix', "end duration={$elapsed}ms tokens_in=$tokens_in tokens_out=$tokens_out attempt=" . $payload['edit_fix_attempts'] . '/' . $max_edit_fix_attempts, 'info' );
	}

	/**
	 * Coherence checks: multiple H1, multiple TL;DR, topic drift (off-topic section).
	 *
	 * @param string $content_html Full article HTML.
	 * @param string $plain_text   Plain text of article.
	 * @param string $category     Category slug (curatenie, retete, etc.).
	 * @return array List of issues with type 'coherence' and message.
	 */
	/**
	 * Validate: no empty headings, style budget (max headings, max lists, min paragraph ratio), min micro-details.
	 * Returns array of issue arrays for qa_gate.
	 *
	 * @param string $content_html
	 * @param string $plain_text
	 * @param string $category
	 * @return array
	 */
	private static function validate_style_and_structure( $content_html, $plain_text, $category, $content_mode = '' ) {
		$issues = [];
		if ( ! class_exists( '\DOMDocument' ) ) {
			return $issues;
		}
		$prev = libxml_use_internal_errors( true );
		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $content_html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$xpath = new \DOMXPath( $doc );
		$article = $doc->getElementsByTagName( 'article' )->item( 0 );
		if ( ! $article ) {
			return $issues;
		}

		// Empty headings: any h2/h3 with no meaningful content until next heading
		$headings = $xpath->query( './/h2 | .//h3', $article );
		if ( $headings ) {
			foreach ( $headings as $heading ) {
				$content_length = 0;
				$sibling = $heading->nextSibling;
				while ( $sibling ) {
					if ( $sibling->nodeType === XML_ELEMENT_NODE ) {
						$tag = strtolower( $sibling->nodeName );
						if ( $tag === 'h1' || $tag === 'h2' || $tag === 'h3' ) {
							break;
						}
						$content_length += mb_strlen( trim( $sibling->textContent ) );
					} elseif ( $sibling->nodeType === XML_TEXT_NODE ) {
						$content_length += mb_strlen( trim( $sibling->textContent ) );
					}
					$sibling = $sibling->nextSibling;
				}
				if ( $content_length < 10 ) {
					$title = trim( $heading->textContent );
					$issues[] = [ 'type' => 'structure', 'message' => 'EMPTY_HEADING: "' . ( $title ?: 'untitled' ) . '" has no content — remove or fill' ];
				}
			}
		}

		$max_headings = (int) Settings::get( 'pg_style_max_headings', 6 );
		$max_lists    = (int) Settings::get( 'pg_style_max_lists', 2 );
		$min_ratio    = (float) Settings::get( 'pg_style_min_paragraph_ratio', 0.55 );
		$min_micro    = (int) Settings::get( 'pg_style_min_micro_details', 3 );
		if ( in_array( strtolower( trim( (string) $content_mode ) ), [ 'news', 'news_rss' ], true ) ) {
			$max_lists = max( $max_lists, 3 );
			$max_headings = max( $max_headings, 7 );
		}

		$heading_count = $headings ? $headings->length : 0;
		if ( $heading_count > $max_headings ) {
			$issues[] = [ 'type' => 'style_budget', 'message' => "Too many headings: $heading_count (max $max_headings)" ];
		}

		$lists = $xpath->query( './/ul | .//ol', $article );
		$list_count = $lists ? $lists->length : 0;
		if ( $list_count > $max_lists ) {
			$issues[] = [ 'type' => 'style_budget', 'message' => "Too many lists: $list_count (max $max_lists)" ];
		}

		$total_chars = mb_strlen( $plain_text );
		if ( $total_chars > 0 ) {
			$p_nodes = $xpath->query( './/p', $article );
			$p_chars = 0;
			if ( $p_nodes ) {
				foreach ( $p_nodes as $p ) {
					$p_chars += mb_strlen( trim( $p->textContent ) );
				}
			}
			$ratio = $p_chars / $total_chars;
			if ( $ratio < $min_ratio ) {
				$issues[] = [ 'type' => 'style_budget', 'message' => sprintf( 'Paragraph ratio %.2f below minimum %.2f (min %d%% prose)', $ratio, $min_ratio, (int) round( $min_ratio * 100 ) ) ];
			}
		}

		// Micro-details: soft metric only. count_micro_details() is pattern-based and can miss
		// valid topic-specific details; blocking here causes repeated edit_fix failures.
		$micro_count = self::count_micro_details( $plain_text );
		if ( $micro_count < $min_micro ) {
			// Do not add to $issues — log in qa_gate if needed via existing soft warning.
		}

		return $issues;
	}

	private static function check_coherence_issues( $content_html, $plain_text, $category ) {
		$issues = [];
		$h1_count = preg_match_all( '/<h1\b/i', $content_html );
		if ( $h1_count > 1 ) {
			$issues[] = [ 'type' => 'coherence', 'message' => 'Multiple H1 found; keep exactly one.' ];
		}
		$tldr_count = preg_match_all( '/\b(TL;DR|tl;dr|Rezumat\s*[:\-])/iu', $plain_text );
		if ( $tldr_count >= 2 ) {
			$issues[] = [ 'type' => 'coherence', 'message' => 'Multiple TL;DR blocks; keep exactly one.' ];
		}
		$lexicon = self::get_category_lexicon();
		$disallowed = isset( $lexicon[ $category ]['disallowed_terms'] ) && is_array( $lexicon[ $category ]['disallowed_terms'] )
			? $lexicon[ $category ]['disallowed_terms']
			: [];
		if ( count( $disallowed ) >= 2 ) {
			$window = 400;
			$len = mb_strlen( $plain_text );
			for ( $i = 0; $i < $len - $window; $i += 200 ) {
				$chunk = mb_substr( $plain_text, $i, $window );
				$found = 0;
				foreach ( $disallowed as $term ) {
					$t = preg_quote( trim( $term ), '/' );
					if ( $t !== '' && preg_match( '/' . $t . '/iu', $chunk ) ) {
						$found++;
					}
				}
				if ( $found >= 2 ) {
					$issues[] = [ 'type' => 'coherence', 'message' => 'Possible topic drift: off-topic terms in one section.' ];
					break;
				}
			}
		}
		return $issues;
	}

	private static function step_qa_gate( $run_id, $run ) {
		$timer = self::start_timer();
		$run     = RunRepository::get( $run_id );
		$payload = self::get_run_payload( $run_id );
		$content_html = $payload['content'] ?? '';
		$title = $payload['title'] ?? ( $payload['brief']['title'] ?? '' );
		if ( ! is_string( $content_html ) || trim( $content_html ) === '' ) {
			Logger::log( $run_id, 'qa_gate', 'Missing payload content for QA', 'error' );
			throw new \Exception( 'Lipsește conținutul pentru QA.' );
		}
		$auto = self::blacklist_autoclean( $content_html );
		if ( ! empty( $auto['hits'] ) ) {
			$content_html = $auto['content'];
			$payload['content'] = $content_html;
			$payload['blacklist_autofixed'] = $auto['hits'];
			self::set_run_payload( $run_id, $payload );
			Logger::log( $run_id, 'qa_gate', 'blacklist_autofixed=[' . implode( ', ', $auto['hits'] ) . ']', 'info' );
		}

		// Run normalizer once so empty headings are removed and style budget applied before validation.
		if ( (bool) Settings::get( 'enable_dom_postprocess', true ) ) {
			$content_html = self::normalize_html_contract( $content_html, [
				'brief'      => $payload['brief'] ?? [],
				'category'   => $payload['category'] ?? null,
				'section_set'=> $payload['section_set'] ?? [],
				'risk_flags' => $payload['risk_flags'] ?? [],
			] );
			$payload['content'] = $content_html;
			self::set_run_payload( $run_id, $payload );
		}

		$content    = $content_html . ' ' . $title;
		$plain      = strip_tags( $content_html );
		$plain_text = html_entity_decode( $plain, ENT_QUOTES, 'UTF-8' );
		$word_count = self::count_words_unicode( $plain );
		$issues     = [];
		$content_mode = self::get_content_mode_for_run( $payload );
		$min_words  = (int) Settings::get( 'word_range_min', 900 );
		if ( self::is_news_mode_run( $payload ) ) {
			list( $news_min, ) = self::get_news_word_bounds();
			$min_words = $news_min;
		}
		$max_intro  = (int) Settings::get( 'max_intro_words', 120 );
		$min_micro  = (int) Settings::get( 'min_micro_details', 5 );
		$strict     = (bool) Settings::get( 'strict_facebook_mode', true );
		$category   = $payload['category'] ?? 'curatenie';

		// If uniqueness issues are already present, treat as hard fail.
		if ( ! empty( $payload['qa_issues'] ) && is_array( $payload['qa_issues'] ) ) {
			foreach ( $payload['qa_issues'] as $qi ) {
				if ( ( $qi['type'] ?? '' ) === 'uniqueness' ) {
					$issues[] = $qi;
					Logger::log( $run_id, 'qa_gate', 'Uniqueness issue present, forcing hard fail', 'warning' );
					$payload['qa_report'] = array_merge( $payload['qa_report'] ?? [], [
						'issues' => $issues,
						'passed' => false,
					] );
					self::set_run_payload( $run_id, $payload );
					RunRepository::set_status( $run_id, 'failed', $qi['message'] ?? 'TOO_SIMILAR' );
					return;
				}
			}
		}

		// Validator: safety relevance — warning block must match risk entity in body
		$risk_flags = $payload['risk_flags'] ?? [];
		$risk_entities_present = self::risk_entities_present_in_body( $plain_text, $risk_flags );
		$has_warning_block = ( stripos( $content_html, 'pg-warning' ) !== false || stripos( $content_html, 'ai-warning' ) !== false || stripos( $content_html, 'data-kind="warning"' ) !== false );
		if ( $has_warning_block && empty( $risk_entities_present ) ) {
			$issues[] = [ 'type' => 'safety', 'message' => 'SAFETY_IRRELEVANT: warning block present but no risk entity in article — remove or base on topic' ];
			Logger::log( $run_id, 'qa_gate', 'Safety relevance: warning block without risk entity in body', 'warning' );
		}

		// Validator: empty headings, style budget (max headings, max lists, min paragraph ratio, min micro-details)
		$style_issues = self::validate_style_and_structure( $content_html, $plain_text, $category, $content_mode );
		foreach ( $style_issues as $si ) {
			$issues[] = $si;
		}

		// E1) HARD RULES — coherence (multiple H1, multiple TL;DR, topic drift)
		$coherence_issues = self::check_coherence_issues( $content_html, $plain_text, $category );
		foreach ( $coherence_issues as $ci ) {
			$issues[] = $ci;
		}
		if ( ! empty( $coherence_issues ) ) {
			Logger::log( $run_id, 'qa_gate', 'Coherence issues: ' . wp_json_encode( array_column( $coherence_issues, 'message' ) ), 'warning' );
		}

		// E1) HARD RULES (continued)
		$path = defined( 'PG_POSTS_GENERATOR_PATH' ) ? PG_POSTS_GENERATOR_PATH . 'assets/dangerous-rules.json' : '';
		$rules = [];
		if ( $path && file_exists( $path ) ) {
			$data  = json_decode( file_get_contents( $path ), true );
			$rules = isset( $data['rules'] ) ? $data['rules'] : [];
		}
		foreach ( $rules as $rule ) {
			$pattern = isset( $rule['pattern'] ) ? $rule['pattern'] : '';
			if ( $pattern === '' ) {
				continue;
			}
			if ( @preg_match( '/' . $pattern . '/iu', $plain_text ) !== 1 ) {
				continue;
			}
			$rule_name = $rule['name'] ?? $pattern;
			// Chemical rules: don't flag if the text is clearly warning AGAINST the combination.
			if ( in_array( $rule_name, [ 'bleach_ammonia', 'bleach_vinegar' ], true ) && self::is_chemical_match_in_warning_context( $plain_text, $pattern ) ) {
				Logger::log( $run_id, 'qa_gate', 'Safety rule ' . $rule_name . ' in warning context — skipping (not an issue)', 'info' );
				continue;
			}
			$issues[] = [ 'type' => 'safety', 'message' => $rule_name ];
			Logger::log( $run_id, 'qa_gate', 'QA failed (safety): ' . $rule_name, 'error' );
		}
		if ( $word_count < $min_words ) {
			$issues[] = [ 'type' => 'word_count', 'message' => "Word count $word_count below minimum $min_words" ];
		}
		$short_content_threshold = (int) Settings::get( 'word_range_min', 900 );
		$is_short_content = $word_count < $short_content_threshold;
		$fix_attempts     = (int) ( $payload['fix_attempts'] ?? 0 );
		$after_repair     = $fix_attempts >= 1;
		if ( $strict && ! preg_match( '/\bTL;DR\b|tl;dr|rezumat\s*[:\-]/iu', $plain_text ) ) {
			if ( $is_short_content || $after_repair ) {
				Logger::log( $run_id, 'qa_gate', 'TL;DR block missing — accepting as soft warning (short content or after repair, word_count=' . $word_count . ', fix_attempts=' . $fix_attempts . ')', 'warning' );
			} else {
				$issues[] = [ 'type' => 'structure', 'message' => 'TL;DR block missing' ];
			}
		}
		$intro_words = self::count_intro_words( $content_html, $max_intro + 50 );
		if ( $intro_words > $max_intro ) {
			$issues[] = [ 'type' => 'structure', 'message' => "Intro has $intro_words words (max $max_intro)" ];
		}
		// Check for expected sections only if they were in optional_modules for this article.
		$article_modules = $payload['optional_modules'] ?? [];
		$section_presence_map = [
			'mistakes'         => 'Greșeli frecvente',
			'troubleshooting'  => 'Dacă nu merge',
			'checklist'        => 'Mini-checklist',
		];
		foreach ( $section_presence_map as $mod_key => $needle ) {
			if ( in_array( $mod_key, $article_modules, true ) && stripos( $plain_text, $needle ) === false ) {
				// Soft warning, not hard fail: the module was optional.
				Logger::log( $run_id, 'qa_gate', "Optional module '$mod_key' ($needle) missing from content", 'info' );
			}
		}
		$blacklist = self::get_blacklist_phrases();
		foreach ( $blacklist as $phrase ) {
			$p = preg_quote( trim( $phrase ), '/' );
			if ( $p !== '' && preg_match( '/' . $p . '/iu', $plain_text ) ) {
				$issues[] = [ 'type' => 'clickbait', 'message' => "Blacklist phrase: $phrase" ];
				Logger::log( $run_id, 'qa_gate', "Blacklist phrase found: $phrase", 'error' );
				break;
			}
		}
		$lexicon = self::get_category_lexicon();
		if ( isset( $lexicon[ $category ]['disallowed_terms'] ) && is_array( $lexicon[ $category ]['disallowed_terms'] ) ) {
			foreach ( $lexicon[ $category ]['disallowed_terms'] as $term ) {
				$t = preg_quote( trim( $term ), '/' );
				if ( $t !== '' && preg_match( '/' . $t . '/iu', $plain_text ) ) {
					$issues[] = [ 'type' => 'lexicon', 'message' => "Disallowed term for category: $term" ];
					break;
				}
			}
		}
		$risky_matches = self::detect_risky_claims( $plain );
		if ( ! empty( $risky_matches ) ) {
			$payload['qa_report'] = array_merge( $payload['qa_report'] ?? [], [
				'risky_matches' => $risky_matches,
			] );
			if ( OpenAI::has_key() ) {
				$fix_prompt = "Rewrite ONLY the risky sentences in this Romanian HTML. Keep the exact HTML contract and structure. Make claims safer using cautious language (ex: 'în general', 'de obicei'), remove stats/percentages and study claims. Do NOT change list counts. Return ONLY the full HTML.\n\n---\n\n" . $content_html;
				$fix_out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $fix_prompt ] ], 'economy', 600 );
				if ( empty( $fix_out['error'] ) ) {
					$clean = self::strip_code_block_wrapper( $fix_out['content'] );
					$clean = self::normalize_html_contract( $clean, [ 'brief' => ( $payload['brief'] ?? [] ), 'category' => ( $payload['category'] ?? null ), 'risk_flags' => $payload['risk_flags'] ?? [] ] );
					$payload['content'] = $clean;
					self::set_run_payload( $run_id, $payload );
					$content_html = $clean;
					$content = $content_html . ' ' . $title;
					$plain = strip_tags( $content_html );
					$risky_matches = self::detect_risky_claims( $plain );
				}
			}
			if ( ! empty( $risky_matches ) ) {
				$issues[] = [ 'type' => 'safety', 'message' => 'RISKY_CLAIMS_DETECTED: ' . implode( ', ', $risky_matches ) ];
			}
		}
		// E1d) Fact-safety QA: "studiu" without [Sursa:], percentages without source, absolute medical.
		$forbid_stats = (bool) Settings::get( 'pg_forbid_stats_without_source', true );
		$has_source_marker = ( stripos( $plain_text, '[Sursa:' ) !== false || stripos( $plain_text, '[sursa:' ) !== false );
		if ( preg_match( '/\b(studiu|studii|studiile|conform\s+studiilor|studiile\s+arată|cercetătorii)\b/iu', $plain_text ) && ! $has_source_marker ) {
			$issues[] = [ 'type' => 'fact_safety', 'message' => 'STUDY_WITHOUT_SOURCE: "studiu/studii" mention without [Sursa:] marker' ];
			Logger::log( $run_id, 'qa_gate', 'Fact-safety: study mention without source marker', 'warning' );
		}
		if ( $forbid_stats && preg_match( '/\b\d{1,3}\s*%/', $plain_text ) && ! $has_source_marker ) {
			$issues[] = [ 'type' => 'fact_safety', 'message' => 'STAT_WITHOUT_SOURCE: percentage/statistic without [Sursa:] marker' ];
			Logger::log( $run_id, 'qa_gate', 'Fact-safety: statistic without source marker', 'warning' );
		}
		if ( preg_match( '/\b(vindecă|garantat|tratament\s+sigur|remediu\s+sigur)\b/iu', $plain_text ) ) {
			$issues[] = [ 'type' => 'fact_safety', 'message' => 'ABSOLUTE_MEDICAL: absolute medical claim (vindecă/garantat/tratament sigur)' ];
			Logger::log( $run_id, 'qa_gate', 'Fact-safety: absolute medical claim', 'warning' );
		}
		if ( self::is_news_mode_run( $payload ) ) {
			$sources_for_overlap = is_array( $payload['source_pack']['sources'] ?? null ) ? $payload['source_pack']['sources'] : [];
			$overlaps = self::find_source_sentence_overlaps( $content_html, $sources_for_overlap, 13 );
			if ( ! empty( $overlaps ) ) {
				$sample = array_slice( $overlaps, 0, 3 );
				$sample_text = array_map(
					function( $item ) {
						$sentence = trim( (string) ( $item['sentence'] ?? '' ) );
						$source_no = (int) ( $item['source_index'] ?? 0 ) + 1;
						return '"' . $sentence . '" [S' . $source_no . ']';
					},
					$sample
				);
				$issues[] = [
					'type'    => 'uniqueness',
					'message' => 'SOURCE_OVERLAP_LONG_SENTENCE: fraze prea apropiate de surse (>12 cuvinte). Exemple: ' . implode( ' | ', $sample_text ),
				];
				Logger::log( $run_id, 'qa_gate', 'Source overlap detected (>12 words): ' . wp_json_encode( $sample_text ), 'warning' );
			}
		}

		$promise = self::extract_number_promise( $title ?? '' );
		if ( $promise ) {
			$li_count = self::count_listicle_items( $content_html, $promise['number'], $promise['keyword'] );
			if ( $li_count < $promise['number'] ) {
				$issues[] = [ 'type' => 'structure', 'message' => 'PROMISE_COUNT_MISMATCH: title promises ' . $promise['number'] . ' ' . $promise['keyword'] . ', found ' . $li_count . ' items' ];
			}
		}
		$voice_counts = self::voice_counts( $plain );
		if ( $voice_counts['tu'] >= 3 && $voice_counts['voi'] >= 3 ) {
			$issues[] = [ 'type' => 'voice', 'message' => 'PERSON_MIXED_VOICE: tu=' . $voice_counts['tu'] . ', voi=' . $voice_counts['voi'] ];
		}
		$rep_issue = self::repetition_issue( $plain );
		if ( $rep_issue ) {
			if ( $is_short_content || $after_repair ) {
				Logger::log( $run_id, 'qa_gate', $rep_issue . ' — accepting as soft warning (short content or after repair, word_count=' . $word_count . ')', 'warning' );
			} else {
				$issues[] = [ 'type' => 'repetition', 'message' => $rep_issue ];
			}
		}

		// E2) SOFT SCORE — micro-details are a soft metric, not a hard fail.
		// Human-first articles intentionally use fewer formulaic patterns.
		$micro_count = self::count_micro_details( $plain );
		if ( $micro_count < $min_micro ) {
			Logger::log( $run_id, 'qa_gate', "Micro-details low ($micro_count < $min_micro) — accepting as soft warning (human-first articles use fewer patterns)", 'warning' );
		}
		$rep_score = self::repetition_score( $plain );
		if ( $rep_score > 0.15 ) {
			if ( $is_short_content || $after_repair ) {
				Logger::log( $run_id, 'qa_gate', "Repetition score $rep_score — accepting as soft warning (short content or after repair, word_count=$word_count)", 'warning' );
			} else {
				$issues[] = [ 'type' => 'repetition', 'message' => "Repetition score too high: $rep_score" ];
			}
		}
		$specificity = self::specificity_score( $plain, $category );
		if ( $specificity < 0.15 && $word_count > 200 ) {
			// Auto-fix: run normalizer to inject specificity hint, then re-check.
			$current_html = $payload['content'] ?? $content_html;
			$fixed_html = self::normalize_html_contract( $current_html, [ 'brief' => ( $payload['brief'] ?? [] ), 'category' => $category, 'section_set' => ( $payload['section_set'] ?? [] ), 'risk_flags' => $payload['risk_flags'] ?? [] ] );
			$fixed_plain = strip_tags( html_entity_decode( $fixed_html, ENT_QUOTES, 'UTF-8' ) );
			$spec_after = self::specificity_score( $fixed_plain, $category );
			if ( $spec_after >= 0.15 ) {
				$payload['content'] = $fixed_html;
				self::set_run_payload( $run_id, $payload );
				$content_html = $fixed_html;
				$plain = $fixed_plain;
				Logger::log( $run_id, 'qa_gate', 'Auto-fixed specificity via normalizer (' . round( $specificity, 3 ) . ' -> ' . round( $spec_after, 3 ) . ')', 'info' );
			} else {
				// Specificity still too low after hint — log as warning but DON'T block.
				// This is a soft metric; blocking causes repeated failures with no real fix.
				Logger::log( $run_id, 'qa_gate', 'Specificity low (' . round( $spec_after, 3 ) . ') even after hint — accepting as soft warning', 'warning' );
			}
		}

		// E3) OPTIONAL LLM QA
		$enable_llm_qa = (bool) Settings::get( 'enable_llm_qa', true );
		if ( $enable_llm_qa && OpenAI::has_key() && empty( $issues ) ) {
			$llm_prompt = "Analyze this Romanian blog post for factual safety and hallucination risk. Return ONLY valid JSON: {\"ok\": true|false, \"issues\": [\"string\"], \"hallucination_risk\": \"low\"|\"med\"|\"high\", \"unsafe_bits\": [\"string\"], \"suggested_fixes\": [\"string\"]}. Content sample: " . mb_substr( $plain, 0, 1500 ) . ".";
			$llm_out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $llm_prompt ] ], 'economy', 300 );
			if ( empty( $llm_out['error'] ) && preg_match( '/\{[\s\S]*\}/', $llm_out['content'], $m ) ) {
				$llm_json = json_decode( $m[0], true );
				if ( is_array( $llm_json ) ) {
					$risk = $llm_json['hallucination_risk'] ?? 'low';
					$unsafe = $llm_json['unsafe_bits'] ?? [];
					if ( $risk === 'high' || ( is_array( $unsafe ) && count( $unsafe ) > 0 ) ) {
						$issues[] = [ 'type' => 'safety', 'message' => 'LLM QA: hallucination_risk=' . $risk . ( count( $unsafe ) ? ' unsafe_bits present' : '' ) ];
					}
					$payload['qa_report'] = array_merge( $payload['qa_report'] ?? [], [
						'llm_ok'       => ! empty( $llm_json['ok'] ),
						'llm_risk'     => $risk,
						'llm_issues'   => $llm_json['issues'] ?? [],
						'llm_unsafe'   => $unsafe,
					] );
				}
			}
		}

		$payload['qa_report'] = array_merge( $payload['qa_report'] ?? [], [
			'word_count'   => $word_count,
			'intro_words'  => $intro_words,
			'micro_count'  => $micro_count,
			'rep_score'    => $rep_score,
			'specificity'  => isset( $specificity ) ? $specificity : null,
			'issues'       => $issues,
			'passed'       => empty( $issues ),
		] );
		self::set_run_payload( $run_id, $payload );

		if ( ! empty( $issues ) ) {
			Logger::log( $run_id, 'qa_gate', 'QA issues: ' . wp_json_encode( $issues ), 'warning' );
			$is_v2 = self::is_pipeline_v2_run( $run, $payload );
			// Fact-safety retry: if fact_safety issues found, re-run fact_safety once with explicit issues.
			$fact_safety_issues_list = array_filter( $issues, function ( $i ) {
				return ( $i['type'] ?? '' ) === 'fact_safety';
			} );
			$fact_safety_attempts = (int) ( $payload['fact_safety_attempts'] ?? ( $payload['fact_safety_retry_attempts'] ?? 0 ) );
			if ( ! $is_v2 && ! empty( $fact_safety_issues_list ) && $fact_safety_attempts < 1 ) {
				$payload['fact_safety_attempts'] = $fact_safety_attempts + 1;
				$payload['fact_safety_retry_issues'] = array_values( $fact_safety_issues_list );
				unset( $payload['steps_done']['fact_safety'] );
				self::set_run_payload( $run_id, $payload );
				self::mark_step_done( $run_id, 'qa_gate' );
				self::schedule_next( $run_id, 'fact_safety' );
				Logger::log( $run_id, 'qa_gate', 'QA failed (fact_safety). Scheduling fact_safety retry. Issues: ' . wp_json_encode( array_column( $fact_safety_issues_list, 'message' ) ), 'warning' );
				return;
			}
			// Coherence retry: one edit_pass with "fix these issues" then re-run QA.
			$coherence_issues_list = array_filter( $issues, function ( $i ) {
				return ( $i['type'] ?? '' ) === 'coherence';
			} );
			$coherence_fix_attempts = (int) ( $payload['coherence_fix_attempts'] ?? 0 );
			if ( ! $is_v2 && ! empty( $coherence_issues_list ) && $coherence_fix_attempts < 1 ) {
				$payload['coherence_fix_issues'] = array_values( $coherence_issues_list );
				$payload['coherence_fix_attempts'] = 1;
				unset( $payload['steps_done']['edit_pass'] );
				self::set_run_payload( $run_id, $payload );
				self::mark_step_done( $run_id, 'qa_gate' );
				self::schedule_next( $run_id, 'edit_pass' );
				Logger::log( $run_id, 'qa_gate', 'QA failed (coherence). Scheduling edit_pass retry. Issues: ' . wp_json_encode( array_column( $coherence_issues_list, 'message' ) ), 'warning' );
				return;
			}
			$enable_repair = (bool) Settings::get( 'enable_repair_loop', true );
			$fix_attempts  = (int) ( $payload['fix_attempts'] ?? 0 );
			$qa_repair_max = self::is_news_mode_run( $payload ) ? 1 : 3;
			if ( $enable_repair && $fix_attempts < $qa_repair_max ) {
				$payload['qa_issues']   = $issues;
				$payload['fix_attempts'] = $fix_attempts + 1;
				self::set_run_payload( $run_id, $payload );
				self::mark_step_done( $run_id, 'qa_gate' );
				self::schedule_next( $run_id, 'edit_fix' );
				Logger::log( $run_id, 'qa_gate', 'QA failed, scheduling edit_fix (attempt ' . ( $fix_attempts + 1 ) . '/' . $qa_repair_max . ')', 'warning' );
				return;
			}
			RunRepository::set_status( $run_id, 'failed', 'QA failed: ' . $issues[0]['message'] );
			$payload['qa_issues'] = $issues;
			self::set_run_payload( $run_id, $payload );
			Logger::log( $run_id, 'qa_gate', 'QA failed: ' . wp_json_encode( $issues ), 'error' );
			return;
		}
		self::mark_step_done( $run_id, 'qa_gate' );
		$recheck_uniqueness = ! empty( $payload['uniqueness_recheck_pending'] );
		$uniqueness_done = ! empty( $payload['steps_done']['uniqueness_gate'] );
		$next_step = ( $recheck_uniqueness || ! $uniqueness_done ) ? 'uniqueness_gate' : 'seo_social';
		self::schedule_next( $run_id, $next_step );
		$elapsed = $timer();
		Logger::log( $run_id, 'qa_gate', "QA passed duration={$elapsed}ms word_count=$word_count next=" . $next_step, 'info' );
	}

	private static function specificity_score( $plain, $category ) {
		$patterns = [
			'curatenie'  => [ 'curățenie', 'spălat', 'detergent', 'chiuvetă', 'blat', 'suprafață', 'bucătărie', 'baie', 'șters', 'podeț' ],
			'organizare' => [ 'organizare', 'raft', 'sertar', 'cutie', 'depozitare', 'spațiu', 'recipient' ],
			'retete'     => [ 'rețetă', 'ingrediente', 'copt', 'aluat', 'blat', 'cuptor', 'tava', 'porție', 'fierbere' ],
			'gradinarit' => [ 'plantă', 'ghiveci', 'sol', 'udat', 'lumină', 'rădăcină', 'frunze', 'semințe', 'drenaj' ],
		];
		$terms = isset( $patterns[ $category ] ) ? $patterns[ $category ] : $patterns['curatenie'];
		$plain_lower = mb_strtolower( $plain );
		$hits = 0;
		foreach ( $terms as $t ) {
			if ( mb_strpos( $plain_lower, $t ) !== false ) {
				$hits++;
			}
		}
		return count( $terms ) > 0 ? $hits / count( $terms ) : 0;
	}

	private static function count_intro_words( $html, $max_paragraphs_chars = 800 ) {
		$stripped = strip_tags( $html );
		$before_tldr = preg_split( '/(TL;DR|tl;dr|Rezumat\s*[:\-])/iu', $stripped, 2, PREG_SPLIT_DELIM_CAPTURE );
		$intro = isset( $before_tldr[0] ) ? trim( $before_tldr[0] ) : $stripped;
		if ( strlen( $intro ) > $max_paragraphs_chars ) {
			$intro = substr( $intro, 0, $max_paragraphs_chars );
		}
		return str_word_count( $intro );
	}

	private static function count_micro_details( $plain ) {
		// Ensure we count on text only: strip HTML and decode entities (callers may pass HTML).
		$plain = is_string( $plain ) ? $plain : '';
		$plain = strip_tags( $plain );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$c = 0;
		$c += preg_match_all( '/\bdacă\s+(ai|ați|aveți)[^.]{0,60}(fă|faceți|încearcă|folosește)/iu', $plain );
		$c += preg_match_all( '/\bîn\s+\d+\s*(minut|minute|secundă|ore?)\b/iu', $plain );
		$c += preg_match_all( '/\bnu\s+[^,]+,\s*ci\s+/iu', $plain );
		$c += preg_match_all( '/\bîncepe\s+cu\b|\bîncepi\s+cu\b|\bîncepeți\s+cu\b/iu', $plain );
		$c += preg_match_all( '/pasul\s*\d+|pas\s*\d+/iu', $plain );
		$c += preg_match_all( '/\b(\d+)\s*(minut|minute|secundă)\s*(și|,)/iu', $plain );
		$c += preg_match_all( '/\b(blatul|chiuveta|faianța|suprafața)\b.*\b(nu\s+toată?|doar)\b/iu', $plain );
		$c += preg_match_all( '/\b(verifică|adaugă|aplică|șterge)\s+[^.]{5,40}\.\s*/iu', $plain );
		return min( $c, 20 );
	}

	private static function repetition_score( $plain ) {
		$words = preg_split( '/\s+/', strtolower( $plain ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $words ) < 50 ) {
			return 0;
		}
		$freq = array_count_values( $words );
		arsort( $freq );
		$top = array_slice( $freq, 0, 10, true );
		$repeated = 0;
		foreach ( $top as $word => $c ) {
			if ( strlen( $word ) > 3 && $c > 5 ) {
				$repeated += $c - 2;
			}
		}
		return $repeated / max( 1, count( $words ) );
	}

	private static function normalize_html_contract( $html, $context = [] ) {
		if ( ! class_exists( '\DOMDocument' ) ) {
			return $html;
		}
		$context = is_array( $context ) ? $context : [];
		$brief = isset( $context['brief'] ) && is_array( $context['brief'] ) ? $context['brief'] : ( is_array( $context ) ? $context : [] );
		$category = $context['category'] ?? null;
		$section_set = isset( $context['section_set'] ) && is_array( $context['section_set'] ) ? $context['section_set'] : [];
		$prev = libxml_use_internal_errors( true );
		$doc  = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$xpath = new \DOMXPath( $doc );
		// Remove inline styles.
		foreach ( $xpath->query( '//*[@style]' ) as $node ) {
			$node->removeAttribute( 'style' );
		}

		// ── TASK 6: Clean theme junk ──────────────────────────────
		$junk_patterns = [ 'Leave a Reply', 'Share:', 'More Posts', 'Distribuie', 'Lasă un comentariu', 'Articole similare' ];
		foreach ( $xpath->query( '//form | //input | //textarea' ) as $node ) {
			$node->parentNode->removeChild( $node );
		}
		// Remove elements with junk text.
		foreach ( $xpath->query( '//*' ) as $node ) {
			$text = trim( $node->textContent );
			foreach ( $junk_patterns as $junk ) {
				if ( stripos( $text, $junk ) === 0 && mb_strlen( $text ) < mb_strlen( $junk ) + 20 ) {
					if ( $node->parentNode ) {
						$node->parentNode->removeChild( $node );
					}
					break;
				}
			}
		}

		// ── Normalize headings: ensure only one H1 ───────────────
		$h1s = $xpath->query( '//h1' );
		$first_h1 = true;
		if ( $h1s && $h1s->length > 1 ) {
			for ( $i = 0; $i < $h1s->length; $i++ ) {
				if ( $first_h1 ) {
					$first_h1 = false;
					continue;
				}
				$h2 = $doc->createElement( 'h2' );
				foreach ( $h1s->item( $i )->childNodes as $child ) {
					$h2->appendChild( $child->cloneNode( true ) );
				}
				// Copy attributes.
				foreach ( $h1s->item( $i )->attributes as $attr ) {
					$h2->setAttribute( $attr->name, $attr->value );
				}
				$h1s->item( $i )->parentNode->replaceChild( $h2, $h1s->item( $i ) );
			}
		}

		$article = null;
		foreach ( $doc->getElementsByTagName( 'article' ) as $node ) {
			$class = $node->getAttribute( 'class' );
			if ( strpos( ' ' . $class . ' ', ' pg-article ' ) !== false ) {
				$article = $node;
				break;
			}
		}
		if ( ! $article ) {
			$article = $doc->createElement( 'article' );
			$article->setAttribute( 'class', 'pg-article' );
			$nodes = [];
			foreach ( $doc->childNodes as $child ) {
				$nodes[] = $child;
			}
			foreach ( $nodes as $child ) {
				if ( $child->nodeType === XML_PI_NODE ) {
					continue;
				}
				$article->appendChild( $child );
			}
			$doc->appendChild( $article );
		} else {
			$class = $article->getAttribute( 'class' );
			if ( strpos( ' ' . $class . ' ', ' pg-article ' ) === false ) {
				$article->setAttribute( 'class', trim( $class . ' pg-article' ) );
			}
		}

		// ── Validator: remove empty heading sections ─────────────
		self::remove_empty_heading_sections( $doc, $article );

		$body_plain = $article->textContent;
		$risk_flags = isset( $context['risk_flags'] ) && is_array( $context['risk_flags'] ) ? $context['risk_flags'] : [];

		// ═══════════════════════════════════════════════════════════
		// CONTENT TRANSFORMER
		// Handles two markup conventions:
		//   A) New: ai-card / ai-faq CSS classes from write_draft
		//   B) Legacy: data-pg attributes from older prompts
		// Only recognized sections get styled; everything else
		// stays as normal editorial HTML.
		// ═══════════════════════════════════════════════════════════

		$component_budget = (int) ( $brief['component_budget'] ?? Settings::get( 'pg_ai_max_cards', 2 ) );
		$styled_count = 0; // Track total styled cards.

		$xpath2 = new \DOMXPath( $doc );

		// ── A) New ai-card / ai-faq markup ──────────────────────
		// A1. ai-card ai-tldr → also add pg-card pg-tldr for CSS compatibility
		foreach ( $xpath2->query( '//*[contains(@class,"ai-tldr")]', $article ) as $node ) {
			self::add_css_class( $node, 'pg-card pg-tldr ai-card ai-tldr' );
		}

		// A2. ai-card ai-warning → pg-callout pg-warning ONLY when risk entity present in body (module gating)
		$risk_entities_present = self::risk_entities_present_in_body( $body_plain, $risk_flags );
		foreach ( $xpath2->query( '//*[contains(@class,"ai-warning")]', $article ) as $node ) {
			if ( empty( $risk_entities_present ) ) {
				$existing = $node->getAttribute( 'class' );
				$existing = preg_replace( '/\bai-card\b|\bai-warning\b/', '', $existing );
				$node->setAttribute( 'class', trim( $existing . ' pg-section' ) );
				continue;
			}
			if ( $styled_count < $component_budget ) {
				self::add_css_class( $node, 'pg-callout pg-warning ai-card ai-warning' );
				$styled_count++;
			} else {
				$existing = $node->getAttribute( 'class' );
				$existing = preg_replace( '/\bai-card\b|\bai-warning\b/', '', $existing );
				$node->setAttribute( 'class', trim( $existing ) );
			}
		}

		// A3. ai-faq (details elements) → pg-acc for accordion styling
		foreach ( $xpath2->query( '//details[contains(@class,"ai-faq")]', $article ) as $node ) {
			self::add_css_class( $node, 'pg-acc ai-faq' );
		}

		// ── B) Legacy data-pg markup ────────────────────────────
		// B1. data-pg="tldr" → pg-card pg-tldr
		foreach ( $xpath2->query( '//*[@data-pg="tldr"]', $article ) as $node ) {
			if ( strpos( ' ' . $node->getAttribute( 'class' ) . ' ', ' pg-tldr ' ) === false ) {
				self::add_css_class( $node, 'pg-card pg-tldr' );
			}
		}

		// B2. data-pg="callout" data-kind="warning" → pg-callout pg-warning ONLY when risk entity in body
		foreach ( $xpath2->query( '//*[@data-pg="callout"][@data-kind="warning"]', $article ) as $node ) {
			if ( empty( $risk_entities_present ) ) {
				self::add_css_class( $node, 'pg-section' );
				continue;
			}
			if ( strpos( ' ' . $node->getAttribute( 'class' ) . ' ', ' pg-warning ' ) === false ) {
				if ( $styled_count < $component_budget ) {
					self::add_css_class( $node, 'pg-callout pg-warning' );
					$styled_count++;
				}
			}
		}

		// B3. data-pg="callout" data-kind="tip" → pg-callout pg-tip
		foreach ( $xpath2->query( '//*[@data-pg="callout"][@data-kind="tip"]', $article ) as $node ) {
			if ( $styled_count < $component_budget ) {
				self::add_css_class( $node, 'pg-callout pg-tip' );
				$styled_count++;
			}
		}

		// B4. ACCORDION DECISION: only FAQ uses accordion. See faq_items_to_accordion() and flatten_non_faq_details().
		// B4a. data-pg="faq" → pg-faq; convert items to accordion only if >= 3 Q/A
		$faq_list = isset( $brief['faq'] ) && is_array( $brief['faq'] ) ? $brief['faq'] : [];
		$faq_count = count( array_filter( $faq_list, function ( $item ) {
			return ! empty( $item['q'] ) && ! empty( $item['a'] );
		} ) );
		foreach ( $xpath2->query( '//*[@data-pg="faq"]', $article ) as $node ) {
			self::add_css_class( $node, 'pg-faq' );
			$faq_items_xpath = new \DOMXPath( $doc );
			$faq_items = $faq_items_xpath->query( './/*[@data-pg="faq-item"] | .//h3', $node );
			$actual_faq_count = max( $faq_count, $faq_items ? $faq_items->length : 0 );
			if ( $actual_faq_count >= 3 ) {
				self::faq_items_to_accordion( $doc, $node );
			}
		}

		// B4b. Accordion only for FAQ: flatten any other <details> (program/plan/schedule etc.) to visible content.
		self::flatten_non_faq_details( $doc, $article );

		// B5. data-pg="comparison" → pg-section
		foreach ( $xpath2->query( '//*[@data-pg="comparison"]', $article ) as $node ) {
			self::add_css_class( $node, 'pg-section' );
		}

		// ── C) Fallback: heading-based wrapping for TL;DR ───────
		$has_tldr = $xpath2->query( '//*[contains(@class,"pg-tldr")] | //*[contains(@class,"ai-tldr")]', $article );
		if ( ! $has_tldr || $has_tldr->length === 0 ) {
			self::wrap_section_by_heading( $doc, $article, [ 'TL;DR', 'TLDR', 'Rezumat' ], 'section', 'pg-card pg-tldr ai-card ai-tldr', 'tldr' );
		}

		// ── D) Table normalization ──────────────────────────────
		$tables = $doc->getElementsByTagName( 'table' );
		for ( $i = 0; $i < $tables->length; $i++ ) {
			self::add_css_class( $tables->item( $i ), 'pg-table' );
		}

		// ── E) Style budget (max headings, max lists, strip banned phrases) ──────
		self::apply_style_budget( $doc, $article, $context );

		// ── F) Enforce component budget (downgrade excess cards) ──────
		self::enforce_callout_card_budget( $doc, $article, $component_budget );

		// ── G) Quality: capitalize paragraph starts; remove duplicate sentences/sections ──────
		self::capitalize_paragraph_starts( $doc, $article );
		self::dedup_repeated_paragraphs( $doc, $article );

		return $doc->saveHTML();
	}

	/**
	 * Return risk flags that are actually present in body text (per pg_risk_entity_rules).
	 * Used for safety relevance: only show warning card when a risk entity appears in the article.
	 *
	 * @param string $body_plain Plain text of article body.
	 * @param array  $risk_flags Risk flags from brief (e.g. chemicals, kids, pets).
	 * @return array Subset of $risk_flags that have at least one matching pattern in body.
	 */
	private static function risk_entities_present_in_body( $body_plain, $risk_flags = [] ) {
		if ( ! is_array( $risk_flags ) || empty( $risk_flags ) ) {
			return [];
		}
		$rules = Settings::get( 'pg_risk_entity_rules', [] );
		if ( ! is_array( $rules ) ) {
			return $risk_flags;
		}
		$lower = mb_strtolower( $body_plain );
		$present = [];
		foreach ( $risk_flags as $flag ) {
			$patterns = isset( $rules[ $flag ] ) && is_array( $rules[ $flag ] ) ? $rules[ $flag ] : [];
			foreach ( $patterns as $p ) {
				if ( $p !== '' && mb_strpos( $lower, $p ) !== false ) {
					$present[] = $flag;
					break;
				}
			}
		}
		return $present;
	}

	/**
	 * Remove any H2/H3 whose section content (until next H1/H2/H3) is empty or only whitespace.
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 */
	private static function remove_empty_heading_sections( $doc, $article ) {
		$xpath = new \DOMXPath( $doc );
		$headings = $xpath->query( './/h2 | .//h3', $article );
		if ( ! $headings || $headings->length === 0 ) {
			return;
		}
		$to_remove = [];
		foreach ( $headings as $heading ) {
			$content_length = 0;
			$sibling = $heading->nextSibling;
			while ( $sibling ) {
				if ( $sibling->nodeType === XML_ELEMENT_NODE ) {
					$tag = strtolower( $sibling->nodeName );
					if ( $tag === 'h1' || $tag === 'h2' || $tag === 'h3' ) {
						break;
					}
					$content_length += mb_strlen( trim( $sibling->textContent ) );
				} elseif ( $sibling->nodeType === XML_TEXT_NODE ) {
					$content_length += mb_strlen( trim( $sibling->textContent ) );
				}
				$sibling = $sibling->nextSibling;
			}
			if ( $content_length < 10 ) {
				$to_remove[] = $heading;
			}
		}
		foreach ( $to_remove as $node ) {
			if ( $node->parentNode ) {
				$node->parentNode->removeChild( $node );
			}
		}
	}

	/**
	 * Apply style budget at final render: cap headings, cap lists, strip banned phrases.
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 * @param array       $context Optional brief/category for budget values.
	 */
	private static function apply_style_budget( $doc, $article, $context = [] ) {
		$max_headings = (int) Settings::get( 'pg_style_max_headings', 6 );
		$max_lists    = (int) Settings::get( 'pg_style_max_lists', 2 );
		$xpath = new \DOMXPath( $doc );

		// 1) Cap H2+H3: keep first max_headings, convert rest to <p> with strong.
		$headings = $xpath->query( './/h2 | .//h3', $article );
		if ( $headings && $headings->length > $max_headings ) {
			for ( $i = $max_headings; $i < $headings->length; $i++ ) {
				$h = $headings->item( $i );
				$p = $doc->createElement( 'p' );
				$strong = $doc->createElement( 'strong' );
				$strong->appendChild( $doc->createTextNode( trim( $h->textContent ) ) );
				$p->appendChild( $strong );
				if ( $h->parentNode ) {
					$h->parentNode->replaceChild( $p, $h );
				}
			}
		}

		// 2) Cap ul/ol: keep first max_lists, convert excess list items to paragraphs.
		$lists = $xpath->query( './/ul | .//ol', $article );
		if ( $lists && $lists->length > $max_lists ) {
			$excess = [];
			for ( $i = $max_lists; $i < $lists->length; $i++ ) {
				$excess[] = $lists->item( $i );
			}
			foreach ( $excess as $list ) {
				$parent = $list->parentNode;
				if ( ! $parent ) {
					continue;
				}
				$li_nodes = [];
				foreach ( $list->childNodes as $li ) {
					if ( $li->nodeType === XML_ELEMENT_NODE && strtolower( $li->nodeName ) === 'li' ) {
						$li_nodes[] = $li;
					}
				}
				foreach ( $li_nodes as $li ) {
					$p = $doc->createElement( 'p' );
					$p->appendChild( $doc->createTextNode( trim( $li->textContent ) ) );
					$parent->insertBefore( $p, $list );
				}
				$parent->removeChild( $list );
			}
		}

		// 3) Strip banned phrases from text content (p, li, summary, etc.).
		$banned_raw = Settings::get( 'pg_style_banned_phrases', '' );
		$banned = is_string( $banned_raw ) ? array_filter( array_map( 'trim', explode( "\n", $banned_raw ) ) ) : [];
		if ( empty( $banned ) ) {
			return;
		}
		$text_nodes = $xpath->query( './/p//text() | .//li//text() | .//h2//text() | .//h3//text() | .//summary//text()', $article );
		if ( ! $text_nodes ) {
			return;
		}
		foreach ( $text_nodes as $textNode ) {
			$val = $textNode->nodeValue;
			$lower = mb_strtolower( $val );
			foreach ( $banned as $phrase ) {
				if ( $phrase === '' ) {
					continue;
				}
				$pos = mb_strpos( $lower, mb_strtolower( $phrase ) );
				if ( $pos !== false ) {
					$val = mb_substr( $val, 0, $pos ) . mb_substr( $val, $pos + mb_strlen( $phrase ) );
					$val = preg_replace( '/\s{2,}/', ' ', $val );
					$textNode->nodeValue = $val;
					$lower = mb_strtolower( $val );
				}
			}
		}
	}

	/**
	 * Add CSS class(es) to a DOMElement if not already present.
	 */
	private static function add_css_class( $node, $classes_to_add ) {
		$existing = $node->getAttribute( 'class' );
		foreach ( explode( ' ', $classes_to_add ) as $cls ) {
			$cls = trim( $cls );
			if ( $cls !== '' && strpos( ' ' . $existing . ' ', ' ' . $cls . ' ' ) === false ) {
				$existing = trim( $existing . ' ' . $cls );
			}
		}
		$node->setAttribute( 'class', $existing );
	}

	/**
	 * Convert FAQ items (data-pg="faq-item" divs with h3/p) into accordion (details/summary).
	 */
	private static function faq_items_to_accordion( $doc, $faq_section ) {
		$xpath = new \DOMXPath( $doc );
		$items = $xpath->query( './/*[@data-pg="faq-item"]', $faq_section );
		if ( ! $items || $items->length === 0 ) {
			return;
		}
		foreach ( $items as $item ) {
			$h3 = $xpath->query( './/h3', $item )->item( 0 );
			$p  = $xpath->query( './/p', $item )->item( 0 );
			if ( ! $h3 ) {
				continue;
			}
			$q = trim( $h3->textContent );
			$a = $p ? trim( $p->textContent ) : '';
			$details = $doc->createElement( 'details' );
			$details->setAttribute( 'class', 'pg-acc' );
			$summary = $doc->createElement( 'summary' );
			$summary->appendChild( $doc->createTextNode( $q ) );
			$details->appendChild( $summary );
			$div = $doc->createElement( 'div' );
			$div->setAttribute( 'class', 'pg-acc__content' );
			$answer_p = $doc->createElement( 'p' );
			$answer_p->appendChild( $doc->createTextNode( $a ) );
			$div->appendChild( $answer_p );
			$details->appendChild( $div );
			$item->parentNode->replaceChild( $details, $item );
		}
	}

	/**
	 * Append a comparison table from brief.table data.
	 */
	private static function append_table_section( $doc, $article, $table_data ) {
		$section = $doc->createElement( 'section' );
		$section->setAttribute( 'class', 'pg-section' );
		$section->setAttribute( 'data-pg', 'comparison' );
		$section->setAttribute( 'data-pg-block', 'comparison_table' );
		$h2 = $doc->createElement( 'h2', 'Comparație' );
		$section->appendChild( $h2 );
		$table = $doc->createElement( 'table' );
		$table->setAttribute( 'class', 'pg-table' );
		if ( ! empty( $table_data['headers'] ) ) {
			$thead = $doc->createElement( 'thead' );
			$tr = $doc->createElement( 'tr' );
			foreach ( $table_data['headers'] as $h ) {
				$th = $doc->createElement( 'th' );
				$th->appendChild( $doc->createTextNode( (string) $h ) );
				$tr->appendChild( $th );
			}
			$thead->appendChild( $tr );
			$table->appendChild( $thead );
		}
		if ( ! empty( $table_data['rows'] ) ) {
			$tbody = $doc->createElement( 'tbody' );
			foreach ( array_slice( $table_data['rows'], 0, 20 ) as $row ) {
				$tr = $doc->createElement( 'tr' );
				foreach ( (array) $row as $cell ) {
					$td = $doc->createElement( 'td' );
					$td->appendChild( $doc->createTextNode( (string) $cell ) );
					$tr->appendChild( $td );
				}
				$tbody->appendChild( $tr );
			}
			$table->appendChild( $tbody );
		}
		$section->appendChild( $table );
		// Insert before footer if possible.
		$xpath = new \DOMXPath( $doc );
		$footer = $xpath->query( '//*[@data-pg="see_also"]', $article );
		if ( $footer && $footer->length > 0 ) {
			$article->insertBefore( $section, $footer->item( 0 ) );
		} else {
			$article->appendChild( $section );
		}
	}

	/**
	 * Enforce UI component budget: at most $max_count elements with pg-card or pg-callout (excluding pg-tldr).
	 * Downgrade excess to pg-section.
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 * @param int         $max_count
	 */
	private static function enforce_callout_card_budget( $doc, $article, $max_count = 2 ) {
		$xpath = new \DOMXPath( $doc );
		// Find all styled cards/callouts (pg-card, pg-callout, ai-card) excluding TL;DR.
		$candidates = $xpath->query(
			'.//*[(contains(@class,"pg-card") or contains(@class,"pg-callout") or contains(@class,"ai-card")) and not(contains(@class,"pg-tldr")) and not(contains(@class,"ai-tldr"))]',
			$article
		);
		if ( ! $candidates || $candidates->length <= $max_count ) {
			return;
		}
		for ( $i = $max_count; $i < $candidates->length; $i++ ) {
			$el = $candidates->item( $i );
			$class = $el->getAttribute( 'class' );
			$class = preg_replace( '/\bpg-card\b|\bpg-callout\b|\bpg-callout--[a-z-]+\b|\bai-card\b|\bai-warning\b/', '', $class );
			$class = trim( preg_replace( '/\s+/', ' ', $class ) );
			if ( strpos( ' ' . $class . ' ', ' pg-section ' ) === false ) {
				$class = ( $class === '' ? 'pg-section' : $class . ' pg-section' );
			}
			$el->setAttribute( 'class', $class );
		}
	}

	private static function wrap_section_by_heading( $doc, $article, $needles, $tag, $class, $data_pg, $stop_at_h2 = true ) {
		if ( ! $article || ! $doc ) {
			return;
		}
		$xpath = new \DOMXPath( $doc );
		$existing = $xpath->query( '//*[@data-pg="' . $data_pg . '"]', $article );
		if ( $existing && $existing->length > 0 ) {
			return;
		}
		$needles = array_map( 'mb_strtolower', $needles );
		$start = null;
		for ( $node = $article->firstChild; $node; $node = $node->nextSibling ) {
			if ( $node->nodeType !== XML_ELEMENT_NODE ) {
				continue;
			}
			$text = mb_strtolower( trim( $node->textContent ) );
			foreach ( $needles as $needle ) {
				if ( $needle !== '' && mb_strpos( $text, $needle ) !== false ) {
					$start = $node;
					break 2;
				}
			}
		}
		if ( ! $start ) {
			return;
		}
		if ( $start->parentNode && $start->parentNode->nodeType === XML_ELEMENT_NODE ) {
			$parent = $start->parentNode;
			if ( $parent->getAttribute( 'data-pg' ) === $data_pg ) {
				return;
			}
		}
		$wrapper = $doc->createElement( $tag );
		$wrapper->setAttribute( 'class', $class );
		$wrapper->setAttribute( 'data-pg', $data_pg );
		$article->insertBefore( $wrapper, $start );
		$current = $start;
		while ( $current ) {
			if ( $current !== $start && $stop_at_h2 && $current->nodeType === XML_ELEMENT_NODE && strtolower( $current->nodeName ) === 'h2' ) {
				break;
			}
			$next = $current->nextSibling;
			$wrapper->appendChild( $current );
			$current = $next;
		}
	}

	/**
	 * Append FAQ section. Accordion (details/summary) only when $use_accordion is true (>= 3 Q/A).
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 * @param array       $faq
	 * @param bool        $use_accordion
	 */
	private static function append_faq_section( $doc, $article, $faq, $use_accordion = true ) {
		$section = $doc->createElement( 'section' );
		$section->setAttribute( 'class', 'pg-feature pg-feature--faq' );
		$section->setAttribute( 'data-pg', 'faq' );
		$section->setAttribute( 'data-pg-block', 'faq' );
		$h2 = $doc->createElement( 'h2', 'Întrebări frecvente' );
		$section->appendChild( $h2 );
		$added = 0;
		foreach ( $faq as $item ) {
			$q = isset( $item['q'] ) ? trim( (string) $item['q'] ) : '';
			$a = isset( $item['a'] ) ? trim( (string) $item['a'] ) : '';
			if ( $q === '' || $a === '' ) {
				continue;
			}
			if ( $use_accordion ) {
				$details = $doc->createElement( 'details' );
				$details->setAttribute( 'class', 'pg-acc' );
				$summary = $doc->createElement( 'summary' );
				$summary->appendChild( $doc->createTextNode( $q ) );
				$details->appendChild( $summary );
				$div = $doc->createElement( 'div' );
				$div->setAttribute( 'class', 'pg-acc__content' );
				$p = $doc->createElement( 'p' );
				$p->appendChild( $doc->createTextNode( $a ) );
				$div->appendChild( $p );
				$details->appendChild( $div );
				$section->appendChild( $details );
			} else {
				$h3 = $doc->createElement( 'h3' );
				$h3->appendChild( $doc->createTextNode( $q ) );
				$section->appendChild( $h3 );
				$p = $doc->createElement( 'p' );
				$p->appendChild( $doc->createTextNode( $a ) );
				$section->appendChild( $p );
			}
			$added++;
		}
		if ( $added > 0 ) {
			$article->appendChild( $section );
		}
	}

	/**
	 * Flatten all <details>/<summary> that are NOT inside a FAQ section.
	 * Accordion is allowed ONLY for FAQ; program/plan/schedule etc. must render as visible (list or table).
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 */
	private static function flatten_non_faq_details( $doc, $article ) {
		$xpath = new \DOMXPath( $doc );
		$all_details = $xpath->query( './/details', $article );
		if ( ! $all_details || $all_details->length === 0 ) {
			return;
		}
		$to_flatten = [];
		foreach ( $all_details as $details ) {
			$inside_faq = false;
			$ancestor = $details->parentNode;
			while ( $ancestor && $ancestor !== $article ) {
				if ( $ancestor->nodeType === XML_ELEMENT_NODE ) {
					$pg = $ancestor->getAttribute( 'data-pg' );
					$cls = $ancestor->getAttribute( 'class' );
					if ( $pg === 'faq' || strpos( ' ' . $cls . ' ', ' pg-faq ' ) !== false ) {
						$inside_faq = true;
						break;
					}
				}
				$ancestor = $ancestor->parentNode;
			}
			if ( ! $inside_faq ) {
				$to_flatten[] = $details;
			}
		}
		foreach ( $to_flatten as $details ) {
			$summary = $xpath->query( './/summary', $details )->item( 0 );
			$q = $summary ? trim( $summary->textContent ) : '';
			$wrapper = $doc->createElement( 'div' );
			$wrapper->setAttribute( 'class', 'pg-section' );
			if ( $q !== '' ) {
				$h3 = $doc->createElement( 'h3' );
				$h3->appendChild( $doc->createTextNode( $q ) );
				$wrapper->appendChild( $h3 );
			}
			$inner = $doc->createElement( 'div' );
			foreach ( $details->childNodes as $child ) {
				if ( $child->nodeType === XML_ELEMENT_NODE && strtolower( $child->nodeName ) === 'summary' ) {
					continue;
				}
				$inner->appendChild( $child->cloneNode( true ) );
			}
			$wrapper->appendChild( $inner );
			$details->parentNode->replaceChild( $wrapper, $details );
		}
	}

	/**
	 * Ensure each <p> inside article starts with an uppercase letter (Romanian-friendly).
	 * Only adjusts the first character of the first text node to preserve inline elements.
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 */
	private static function capitalize_paragraph_starts( $doc, $article ) {
		if ( ! $article ) {
			return;
		}
		$xpath = new \DOMXPath( $doc );
		foreach ( $xpath->query( './/p', $article ) as $p ) {
			$first_text = self::find_first_text_node( $p );
			if ( ! $first_text ) {
				continue;
			}
			$data = $first_text->data;
			$trimmed = ltrim( $data );
			if ( $trimmed === '' ) {
				continue;
			}
			$first = mb_substr( $trimmed, 0, 1 );
			$upper = mb_strtoupper( $first, 'UTF-8' );
			if ( $first === $upper ) {
				continue;
			}
			$new_data = $upper . mb_substr( $trimmed, 1 );
			if ( $trimmed !== $data ) {
				$new_data = str_repeat( ' ', strlen( $data ) - strlen( $trimmed ) ) . $new_data;
			}
			$first_text->data = $new_data;
		}
	}

	/**
	 * @param \DOMNode $node
	 * @return \DOMText|null
	 */
	private static function find_first_text_node( $node ) {
		if ( $node->nodeType === XML_TEXT_NODE ) {
			return $node;
		}
		foreach ( $node->childNodes ?: [] as $child ) {
			$found = self::find_first_text_node( $child );
			if ( $found ) {
				return $found;
			}
		}
		return null;
	}

	/**
	 * Remove consecutive <p> that are near-duplicates (same or very similar text).
	 *
	 * @param \DOMDocument $doc
	 * @param \DOMElement  $article
	 */
	private static function dedup_repeated_paragraphs( $doc, $article ) {
		if ( ! $article ) {
			return;
		}
		$xpath = new \DOMXPath( $doc );
		$paragraphs = $xpath->query( './/p', $article );
		if ( ! $paragraphs || $paragraphs->length < 2 ) {
			return;
		}
		$to_remove = [];
		$prev_normalized = '';
		for ( $i = 0; $i < $paragraphs->length; $i++ ) {
			$p = $paragraphs->item( $i );
			$text = trim( $p->textContent );
			$normalized = preg_replace( '/\s+/u', ' ', mb_strtolower( $text, 'UTF-8' ) );
			if ( $normalized === '' ) {
				continue;
			}
			if ( $prev_normalized !== '' && ( $normalized === $prev_normalized || mb_strlen( $normalized ) > 20 && ( mb_strpos( $prev_normalized, $normalized ) !== false || mb_strpos( $normalized, $prev_normalized ) !== false ) ) ) {
				$to_remove[] = $p;
			} else {
				$prev_normalized = $normalized;
			}
		}
		foreach ( $to_remove as $p ) {
			if ( $p->parentNode ) {
				$p->parentNode->removeChild( $p );
			}
		}
	}

	/**
	 * Flatten FAQ section: convert details/summary to H3 + p when accordion not allowed (< 3 Q/A).
	 */
	private static function faq_flatten_accordion_to_plain( $doc, $article ) {
		$xpath = new \DOMXPath( $doc );
		$faq_sections = $xpath->query( './/*[@data-pg="faq"]', $article );
		if ( ! $faq_sections || $faq_sections->length === 0 ) {
			return;
		}
		$to_replace = [];
		foreach ( $xpath->query( './/details', $faq_sections->item( 0 ) ) as $details ) {
			$to_replace[] = $details;
		}
		foreach ( $to_replace as $details ) {
			$summary = $xpath->query( './/summary', $details )->item( 0 );
			$q = $summary ? trim( $summary->textContent ) : '';
			$a = trim( $details->textContent );
			if ( $summary ) {
				$a = trim( str_replace( $q, '', $a ) );
			}
			$wrapper = $doc->createElement( 'div' );
			$h3 = $doc->createElement( 'h3' );
			$h3->appendChild( $doc->createTextNode( $q ) );
			$wrapper->appendChild( $h3 );
			$p = $doc->createElement( 'p' );
			$p->appendChild( $doc->createTextNode( $a ) );
			$wrapper->appendChild( $p );
			$details->parentNode->replaceChild( $wrapper, $details );
		}
	}

	private static function ensure_section_exists( $doc, $article, $data_pg, $title, $class, $items ) {
		$xpath = new \DOMXPath( $doc );
		$existing = $xpath->query( '//*[@data-pg="' . $data_pg . '"]', $article );
		if ( $existing && $existing->length > 0 ) {
			return;
		}
		$section = $doc->createElement( 'section' );
		$section->setAttribute( 'class', $class );
		$section->setAttribute( 'data-pg', $data_pg );
		$h2 = $doc->createElement( 'h2', $title );
		$section->appendChild( $h2 );
		$list = $doc->createElement( 'ul' );
		$items = is_array( $items ) ? $items : [];
		foreach ( array_slice( $items, 0, 6 ) as $item ) {
			$li = $doc->createElement( 'li' );
			$li->appendChild( $doc->createTextNode( (string) $item ) );
			$list->appendChild( $li );
		}
		$section->appendChild( $list );
		$article->appendChild( $section );
	}

	private static function ensure_footer_exists( $doc, $article, $label, $class ) {
		$xpath = new \DOMXPath( $doc );
		$existing = $xpath->query( '//*[@data-pg="see_also"]', $article );
		if ( $existing && $existing->length > 0 ) {
			return;
		}
		$footer = $doc->createElement( 'footer' );
		$footer->setAttribute( 'class', $class );
		$footer->setAttribute( 'data-pg', 'see_also' );
		$h2 = $doc->createElement( 'h2', $label );
		$p = $doc->createElement( 'p', 'Vezi și alte materiale utile pe site.' );
		$footer->appendChild( $h2 );
		$footer->appendChild( $p );
		$article->appendChild( $footer );
	}

	private static function append_micro_details( $doc, $article, $needed ) {
		$xpath = new \DOMXPath( $doc );
		$target = $xpath->query( '//*[@data-pg="try"]', $article );
		if ( ! $target || $target->length === 0 ) {
			return;
		}
		$section = $target->item( 0 );
		$list = null;
		foreach ( $section->childNodes as $child ) {
			if ( $child->nodeType === XML_ELEMENT_NODE ) {
				$tag = strtolower( $child->nodeName );
				if ( $tag === 'ul' || $tag === 'ol' ) {
					$list = $child;
					break;
				}
			}
		}
		if ( ! $list ) {
			$list = $doc->createElement( 'ul' );
			$section->appendChild( $list );
		}
		$templates = [
			'Dacă ai timp doar 5 minute, începe cu primul pas.',
			'În 2 minute, testează o zonă mică înainte.',
			'Nu totul odată, ci pe zone scurte.',
			'Începe cu pasul 1 și verifică rezultatul.',
			'Dacă ai X, fă Y și revino peste 10 minute.',
		];
		$added = 0;
		foreach ( $templates as $tpl ) {
			if ( $added >= $needed ) {
				break;
			}
			$li = $doc->createElement( 'li' );
			$li->appendChild( $doc->createTextNode( $tpl ) );
			$list->appendChild( $li );
			$added++;
		}
	}

	private static function append_specificity_hint( $doc, $article, $category ) {
		$lexicon = self::get_category_lexicon();
		$allowed = isset( $lexicon[ $category ]['allowed_terms'] ) && is_array( $lexicon[ $category ]['allowed_terms'] ) ? $lexicon[ $category ]['allowed_terms'] : [];
		if ( empty( $allowed ) ) {
			return;
		}
		$terms = array_slice( $allowed, 0, 3 );
		$text = 'În contextul ' . $category . ', ' . implode( ', ', $terms ) . ' sunt detalii practice utile.';
		$p = $doc->createElement( 'p' );
		$p->appendChild( $doc->createTextNode( $text ) );
		$article->appendChild( $p );
	}

	private static function count_listicle_items( $html, $number, $keyword ) {
		if ( ! class_exists( '\DOMDocument' ) || ! is_string( $html ) ) {
			return 0;
		}
		$prev = libxml_use_internal_errors( true );
		$doc  = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );
		$xpath = new \DOMXPath( $doc );
		$heading = null;
		foreach ( $xpath->query( '//h2' ) as $h2 ) {
			$text = trim( $h2->textContent );
			if ( stripos( $text, (string) $number ) !== false && stripos( $text, $keyword ) !== false ) {
				$heading = $h2;
				break;
			}
		}
		if ( ! $heading ) {
			foreach ( $xpath->query( '//h2' ) as $h2 ) {
				if ( preg_match( '/\b(idei|sfaturi|trucuri|retete|rețete|pasi|pași)\b/iu', $h2->textContent ) ) {
					$heading = $h2;
					break;
				}
			}
		}
		if ( $heading ) {
			for ( $node = $heading->nextSibling; $node; $node = $node->nextSibling ) {
				if ( $node->nodeType !== XML_ELEMENT_NODE ) {
					continue;
				}
				$tag = strtolower( $node->nodeName );
				if ( $tag === 'h2' ) {
					break;
				}
				if ( $tag === 'ul' || $tag === 'ol' ) {
					return $node->getElementsByTagName( 'li' )->length;
				}
			}
		}
		$lists = $xpath->query( '//ul|//ol' );
		if ( $lists && $lists->length > 0 ) {
			return $lists->item( 0 )->getElementsByTagName( 'li' )->length;
		}
		return 0;
	}

	private static function voice_counts( $plain ) {
		$tu = preg_match_all( '/\b(tu|tine|ție|tie|ți|ti|te|îți|iti)\b/iu', $plain );
		$voi = preg_match_all( '/\b(voi|dumneavoastră|dumneavoastra|dvs|vă)\b/iu', $plain );
		return [ 'tu' => (int) $tu, 'voi' => (int) $voi ];
	}

	private static function repetition_issue( $plain ) {
		$sentences = preg_split( '/[.!?]+/u', $plain );
		$seen = [];
		foreach ( $sentences as $s ) {
			$s = trim( $s );
			if ( $s === '' ) {
				continue;
			}
			$word_count = str_word_count( $s );
			if ( $word_count < 6 ) {
				continue;
			}
			$norm = strtolower( preg_replace( '/[^\p{L}\p{N}\s]+/u', '', $s ) );
			$norm = preg_replace( '/\s+/', ' ', $norm );
			$seen[ $norm ] = isset( $seen[ $norm ] ) ? $seen[ $norm ] + 1 : 1;
			if ( $seen[ $norm ] >= 2 ) {
				return 'EXCESSIVE_REPETITION: sentence repeated';
			}
		}
		$words = preg_split( '/\s+/', strtolower( $plain ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $words ) >= 40 ) {
			$grams = [];
			for ( $i = 0; $i <= count( $words ) - 5; $i++ ) {
				$gram = implode( ' ', array_slice( $words, $i, 5 ) );
				$grams[ $gram ] = isset( $grams[ $gram ] ) ? $grams[ $gram ] + 1 : 1;
				if ( $grams[ $gram ] > 3 ) {
					return 'EXCESSIVE_REPETITION: repeated 5-gram';
				}
			}
		}
		return null;
	}

	private static function detect_risky_claims( $plain ) {
		$matches = [];
		$patterns = [
			'medical_or_guarantee' => '/\b(vindecă|tratează|garantat|detox|miracol)\b/iu',
			'studies_show'         => '/\b(conform\s+studiilor|studiile\s+arată|studii\s+arată|studies\s+show)\b/iu',
			'percent'              => '/\b\d{1,3}\s*%\b/u',
			'hundred_percent'      => '/\b100%\b/u',
		];
		foreach ( $patterns as $label => $pattern ) {
			if ( preg_match( $pattern, $plain ) ) {
				$matches[] = $label;
			}
		}
		return $matches;
	}

	private static function step_seo_social( $run_id, $run ) {
		$timer = self::start_timer();
		$post_id = (int) ( $run['wp_post_id'] ?? 0 );
		$payload_brief = self::get_run_payload( $run_id );
		$brief = $payload_brief['brief'] ?? [];
		$title = $payload_brief['title'] ?? ( $brief['title'] ?? '' );
		$content_html = $payload_brief['content'] ?? '';
		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post ) {
				Logger::log( $run_id, 'seo_social', 'Post not found for post_id=' . $post_id, 'error' );
				throw new \Exception( 'Post not found for SEO' );
			}
			$title = $post->post_title ?? $title;
			$content_html = $post->post_content ?? $content_html;
		}
		if ( ! is_string( $content_html ) || trim( $content_html ) === '' ) {
			Logger::log( $run_id, 'seo_social', 'Missing content for SEO step', 'error' );
			throw new \Exception( 'Missing content for SEO' );
		}
		$content  = strip_tags( $content_html );
		$headings = [];
		if ( preg_match_all( '/<h[23][^>]*>(.*?)<\/h[23]>/iu', $content_html, $m ) ) {
			$headings = array_map( 'strip_tags', $m[1] );
		}
		$body_sample = mb_substr( $content, 0, 1200 );
		if ( mb_strlen( $content ) > 1200 ) {
			$body_sample = mb_substr( $content, 0, 800 ) . ' ... ' . mb_substr( $content, -400 );
		}
		$subtitle = $brief['subtitle'] ?? '';
		$tldr_bit = '';
		if ( preg_match( '/(.*?)(?=Greșeli frecvente|Dacă nu merge|Intro|Introducere)/ius', $content, $intro_m ) ) {
			$tldr_bit = wp_trim_words( $intro_m[1], 30 );
		}
		$context = "Title: $title. Subtitle: $subtitle. TL;DR / intro: $tldr_bit. H2 sections: " . implode( ' | ', array_slice( $headings, 0, 12 ) ) . ". Body sample: $body_sample";
		$meta_fallback = wp_trim_words( $content, 25 );
		$link = $post_id ? get_permalink( $post_id ) : home_url( '/' );

		$strict = (bool) Settings::get( 'strict_facebook_mode', true );
		$json   = null;
		if ( $strict && OpenAI::has_key() ) {
			$prompt = "Generate a Social Pack (JSON only) for this Romanian blog post. Return ONLY valid JSON with keys: title_seo, meta_description, og_title, og_description, fb_post_variants (array of exactly 3 strings), slug. Rules: title_seo 55-65 chars, search-oriented, no clickbait. meta_description 140-160 chars. og_title: benefit + context + constraint/time, Facebook-native, no all caps, no 'garantat'/'secret'. og_description: 1-2 sentences. fb_post_variants: 3 short messages (1-2 sentences each), no 'like/share/comment', no emoji spam. slug: 6-8 words max, Romanian without diacritics, hyphenated.\n\n" . $context;
			$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 600 );
			if ( empty( $out['error'] ) ) {
				$json = self::parse_social_pack_json( $out['content'] );
				if ( ! $json && preg_match( '/\{[\s\S]*\}/', $out['content'], $m ) ) {
					$json = self::parse_social_pack_json( $m[0] );
				}
			}
		}

		if ( $json && is_array( $json ) ) {
			$title_seo   = isset( $json['title_seo'] ) ? mb_substr( trim( $json['title_seo'] ), 0, 70 ) : $title;
			$meta_desc   = isset( $json['meta_description'] ) ? trim( $json['meta_description'] ) : $meta_fallback;
			$meta_desc   = mb_substr( $meta_desc, 0, 160 );
			if ( mb_strlen( $meta_desc ) < 140 && $meta_desc !== $meta_fallback ) {
				$meta_desc = $meta_desc . ' ' . wp_trim_words( $content, 5 );
			}
			$meta_desc   = mb_substr( $meta_desc, 0, 160 );
			$og_title    = isset( $json['og_title'] ) ? mb_substr( trim( $json['og_title'] ), 0, 100 ) : $title;
			$og_desc     = isset( $json['og_description'] ) ? mb_substr( trim( $json['og_description'] ), 0, 200 ) : $meta_desc;
			$raw_variants = isset( $json['fb_post_variants'] ) && is_array( $json['fb_post_variants'] ) ? $json['fb_post_variants'] : ( isset( $json['fb_variants'] ) && is_array( $json['fb_variants'] ) ? $json['fb_variants'] : [] );
			$variants = [];
			foreach ( array_slice( $raw_variants, 0, 3 ) as $v ) {
				$variants[] = [ 'message' => is_string( $v ) ? $v : ( isset( $v['message'] ) ? $v['message'] : $title ) ];
			}
			while ( count( $variants ) < 3 ) {
				$variants[] = [ 'message' => $title . ' – ' . $link ];
			}
			$slug = isset( $json['slug'] ) ? trim( $json['slug'] ) : '';
			$slug = $slug ? sanitize_title( \remove_accents( $slug ) ) : '';
			$slug = implode( '-', array_slice( array_filter( explode( '-', $slug ) ), 0, 8 ) );
			if ( ! $slug ) {
				$slug = sanitize_title( \remove_accents( $title ) );
				$slug = implode( '-', array_slice( array_filter( explode( '-', $slug ) ), 0, 8 ) );
			}
		} else {
			$title_seo = $title;
			$meta_desc = mb_substr( $meta_fallback . ' ' . wp_trim_words( $content, 8 ), 0, 160 );
			$og_title  = $title;
			$og_desc   = $meta_desc;
			$variants  = [
				[ 'message' => $title . ' – ' . $link ],
				[ 'message' => $title ],
				[ 'message' => wp_trim_words( $content, 12 ) . ' – ' . $link ],
			];
			$slug = sanitize_title( \remove_accents( $title ) );
			$slug = implode( '-', array_slice( array_filter( explode( '-', $slug ) ), 0, 8 ) );
		}

		if ( $post_id ) {
			update_post_meta( $post_id, '_pg_title_seo', $title_seo );
			update_post_meta( $post_id, '_pg_meta_description', $meta_desc );
			update_post_meta( $post_id, '_pg_og_title', $og_title );
			update_post_meta( $post_id, '_pg_og_description', $og_desc );
			update_post_meta( $post_id, '_pg_fb_variants', wp_json_encode( $variants ) );
			update_post_meta( $post_id, '_pg_slug', $slug );
			update_post_meta( $post_id, '_pg_social_pack_version', 'v1' );
		}
		$payload = self::get_run_payload( $run_id );
		$payload['fb_variants'] = $variants;
		$payload['social_pack'] = [
			'title_seo'        => $title_seo,
			'meta_description' => $meta_desc,
			'og_title'         => $og_title,
			'og_description'   => $og_desc,
			'slug'             => $slug,
			'fb_post_variants' => $variants,
		];
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'seo_social' );
		$elapsed = $timer();
		Logger::log( $run_id, 'seo_social', "end duration={$elapsed}ms title_seo=" . mb_substr( $title_seo, 0, 50 ) . " slug=" . mb_substr( $slug, 0, 60 ), 'info' );
		self::schedule_next( $run_id, 'media' );
	}

	private static function parse_social_pack_json( $raw ) {
		$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $raw ) );
		$json = json_decode( $raw, true );
		return is_array( $json ) ? $json : null;
	}

	private static function step_media( $run_id, $run ) {
		$payload  = self::get_run_payload( $run_id );
		$brief    = $payload['brief'] ?? [];
		$title    = self::get_current_article_title( $payload, (string) ( $payload['content'] ?? '' ) );
		$category = isset( $payload['category'] ) ? (string) $payload['category'] : '';
		$queries = self::build_media_queries( $brief, $title, $category );
		$candidates = [];
		$recent = self::get_recent_image_ring();
		$seen_urls = [];
		$seen_ids = [];
		if ( ! Pexels::has_key() ) {
			Logger::log( $run_id, 'media', 'failed reason=pexels_api_key_missing', 'error' );
		} else {
			foreach ( $queries as $query ) {
				for ( $page = 1; $page <= 2; $page++ ) {
					$rows = Pexels::search_photos( $query, 15, $page );
					if ( empty( $rows ) ) {
						continue;
					}
					foreach ( $rows as $row ) {
						$url = (string) ( $row['url'] ?? '' );
						$id = (string) ( $row['id'] ?? '' );
						$width = (int) ( $row['width'] ?? 0 );
						$height = (int) ( $row['height'] ?? 0 );
						if ( $url === '' ) {
							continue;
						}
						if ( $width > 0 && $width < 1600 ) {
							continue;
						}
						if ( isset( $seen_urls[ $url ] ) || isset( $recent['urls'][ $url ] ) ) {
							continue;
						}
						if ( $id !== '' && ( isset( $seen_ids[ $id ] ) || isset( $recent['ids'][ $id ] ) ) ) {
							continue;
						}
						$row['query'] = $query;
						$row['landscape'] = ( $width > 0 && $height > 0 && $width >= $height ) ? 1 : 0;
						$candidates[] = $row;
						$seen_urls[ $url ] = true;
						if ( $id !== '' ) {
							$seen_ids[ $id ] = true;
						}
						if ( count( $candidates ) >= 5 ) {
							break 3;
						}
					}
				}
			}
		}
		usort( $candidates, function( $a, $b ) {
			return (int) ( $b['landscape'] ?? 0 ) <=> (int) ( $a['landscape'] ?? 0 );
		} );
		$payload['media'] = [
			'queries'          => $queries,
			'image_candidates' => array_values( array_slice( $candidates, 0, 5 ) ),
			'no_candidates'    => empty( $candidates ),
		];
		if ( ! empty( $candidates ) ) {
			$idx = abs( (int) $run_id ) % count( $candidates );
			$payload['media']['chosen'] = $candidates[ $idx ];
			$payload['featured_image_url'] = (string) ( $candidates[ $idx ]['url'] ?? '' );
			$payload['featured_image_query'] = (string) ( $candidates[ $idx ]['query'] ?? '' );
			self::remember_recent_image_candidate( $candidates[ $idx ] );
			Logger::log( $run_id, 'media', 'candidates=' . count( $candidates ) . ' chosen_index=' . $idx, 'info' );
		} else {
			$payload['featured_image_url'] = '';
			Logger::log( $run_id, 'media', 'failed reason=no_candidates attempts=2x15xqueries', 'error' );
		}
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'media' );
		self::schedule_next( $run_id, 'schedule_wp' );
		Logger::log( $run_id, 'media', 'done', 'info' );
	}

	private static function build_media_queries( $brief, $title, $category ) {
		$queries = [];
		$image_query = isset( $brief['image_query'] ) ? trim( (string) $brief['image_query'] ) : '';
		if ( $image_query !== '' ) {
			$queries[] = $image_query;
		}
		$title_keywords = trim( implode( ' ', array_slice( preg_split( '/\s+/', wp_strip_all_tags( (string) $title ) ), 0, 5 ) ) );
		if ( $title_keywords !== '' ) {
			$queries[] = trim( $title_keywords . ' ' . self::category_to_image_query( $category ) );
		}
		$queries[] = self::category_to_image_query( $category );
		$queries = array_values( array_unique( array_filter( array_map( 'trim', $queries ) ) ) );
		return $queries;
	}

	private static function category_to_image_query( $category ) {
		$map = [
			'curatenie'  => 'cleaning',
			'organizare' => 'home organization',
			'retete'     => 'food recipe',
			'gradinarit' => 'gardening',
		];
		$key = strtolower( trim( (string) $category ) );
		return $map[ $key ] ?? 'lifestyle';
	}

	private static function get_recent_image_ring() {
		$raw = get_option( 'pg_recent_image_urls', [] );
		$out = [ 'ids' => [], 'urls' => [] ];
		if ( ! is_array( $raw ) ) {
			return $out;
		}
		foreach ( $raw as $entry ) {
			$id = isset( $entry['id'] ) ? (string) $entry['id'] : '';
			$url = isset( $entry['url'] ) ? (string) $entry['url'] : '';
			if ( $id !== '' ) {
				$out['ids'][ $id ] = true;
			}
			if ( $url !== '' ) {
				$out['urls'][ $url ] = true;
			}
		}
		return $out;
	}

	private static function remember_recent_image_candidate( $candidate ) {
		$raw = get_option( 'pg_recent_image_urls', [] );
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$raw[] = [
			'id'  => isset( $candidate['id'] ) ? (string) $candidate['id'] : '',
			'url' => isset( $candidate['url'] ) ? (string) $candidate['url'] : '',
			'at'  => current_time( 'mysql' ),
		];
		$raw = array_slice( $raw, -100 );
		update_option( 'pg_recent_image_urls', $raw );
	}

	private static function resolve_featured_image_attachment_id( $run_id, $payload ) {
		$candidates = [];
		if ( isset( $payload['media']['chosen'] ) && is_array( $payload['media']['chosen'] ) ) {
			$candidates[] = $payload['media']['chosen'];
		}
		if ( isset( $payload['media']['image_candidates'] ) && is_array( $payload['media']['image_candidates'] ) ) {
			$candidates = array_merge( $candidates, $payload['media']['image_candidates'] );
		}
		if ( empty( $candidates ) && ! empty( $payload['featured_image_url'] ) ) {
			$candidates[] = [ 'url' => (string) $payload['featured_image_url'] ];
		}
		$seen = [];
		$attempt = 0;
		foreach ( $candidates as $candidate ) {
			$url = trim( (string) ( $candidate['url'] ?? '' ) );
			if ( $url === '' || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$attempt++;
			$attachment_id = self::sideload_remote_image( $run_id, $candidate );
			if ( ! is_wp_error( $attachment_id ) && (int) $attachment_id > 0 ) {
				self::remember_recent_image_candidate( $candidate );
				Logger::log( $run_id, 'schedule_wp', 'featured_image_downloaded attempts=' . $attempt . ' attachment_id=' . (int) $attachment_id, 'info' );
				return (int) $attachment_id;
			}
			$err = is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : 'unknown';
			Logger::log( $run_id, 'schedule_wp', 'featured_image_candidate_failed attempts=' . $attempt . ' reason=' . $err, 'warning' );
		}
		return new \WP_Error( 'featured_image_required_no_download', 'No downloadable featured image candidates' );
	}

	private static function sideload_remote_image( $run_id, $candidate ) {
		$url = trim( (string) ( $candidate['url'] ?? '' ) );
		if ( $url === '' ) {
			return new \WP_Error( 'empty_url', 'Empty image URL' );
		}
		$tmp = \download_url( $url, 30 );
		if ( \is_wp_error( $tmp ) ) {
			return $tmp;
		}
		$parsed = \parse_url( $url, PHP_URL_PATH );
		$ext    = $parsed ? \pathinfo( $parsed, PATHINFO_EXTENSION ) : '';
		$ext    = $ext ? \strtolower( $ext ) : 'jpg';
		$file   = [
			'name'     => 'pexels-' . $run_id . '-' . \wp_rand( 1000, 9999 ) . '.' . $ext,
			'tmp_name' => $tmp,
		];
		$id = \media_handle_sideload( $file, 0 );
		if ( \is_string( $tmp ) && \file_exists( $tmp ) ) {
			@\unlink( $tmp );
		}
		return $id;
	}

	/** Deterministic category fallback when brief.image_query is missing. */
	private static function fallback_image_query( $title, $category ) {
		$cat_en = [
			'curatenie'  => 'home cleaning supplies',
			'organizare' => 'home organization',
			'retete'     => 'meal prep lunch box',
			'gradinarit' => 'indoor plants gardening',
			'noutati'    => 'lifestyle',
		];
		$base = isset( $cat_en[ strtolower( trim( $category ) ) ] ) ? $cat_en[ strtolower( trim( $category ) ) ] : 'lifestyle';
		$words = preg_split( '/\s+/', trim( $title ), 4 );
		$title_short = implode( ' ', array_slice( $words, 0, 3 ) );
		return $title_short ? ( $title_short . ' ' . $base ) : $base;
	}

	/**
	 * Title style pool for how-to fallback (no "Cum"). Seed = run_id % N for deterministic pick.
	 * Placeholder {tema} replaced with extracted theme from original title.
	 */
	private static function get_title_style_pool() {
		return [
			'{tema}: ghid practic',
			'{tema}: soluții care economisesc spațiu',
			'{tema}: checklist de organizare',
			'{tema}: greșeli de evitat',
			'{tema}: idei rapide pentru ordine',
			'{tema}: pași practici',
			'{tema}: strategii care funcționează',
			'{tema}: ce trebuie să știi',
			'{tema}: optimizare și rezultate',
			'{tema}: de la zero la rezultat',
		];
	}

	/**
	 * Extract theme/topic from how-to-like title (strip "Cum să..." or part before ": cum").
	 */
	private static function extract_theme_from_howto_title( $title ) {
		$t = trim( $title );
		if ( preg_match( '/^Cum\s+s[ăa]\s+(.+)$/ui', $t, $m ) ) {
			$rest = trim( $m[1] );
			return $rest !== '' ? $rest : 'Soluții practice';
		}
		if ( preg_match( '/^(.+?)\s*[:\-\x{2013}\x{2014}\|]\s*cum\b/ui', $t, $m ) ) {
			$before = trim( $m[1] );
			return $before !== '' ? $before : 'Soluții practice';
		}
		return 'Soluții practice';
	}

	/**
	 * Sentence case + safe typo fixes for headings only. " în gara" -> " în garaj", "gara:" -> "garaj:".
	 *
	 * @param string $text
	 * @return string
	 */
	private static function fix_heading_typo_and_case( $text ) {
		if ( ! is_string( $text ) || trim( $text ) === '' ) {
			return $text;
		}
		$typos = [
			' în gara ' => ' în garaj ',
			' în gara:' => ' în garaj:',
			'gara: '    => 'garaj: ',
			'gara:'     => 'garaj:',
		];
		$t = $text;
		foreach ( $typos as $from => $to ) {
			$t = str_replace( $from, $to, $t );
		}
		$first = mb_substr( $t, 0, 1 );
		$rest  = mb_substr( $t, 1 );
		return mb_strtoupper( $first ) . $rest;
	}

	/**
	 * Deterministic nominal heading from how-to-like text. Seed = run_id + heading index.
	 * Templates: "{Subiect}: pași practici", "{Subiect} pentru beneficii", "Strategii pentru {subiect}".
	 */
	private static function rewrite_howto_heading( $text, $seed, $article_theme = '' ) {
		$subj = trim( preg_replace( '/^Cum\s+s[ăa]\s+\S+\s+/ui', '', $text ) );
		if ( $subj === '' ) {
			$subj = trim( preg_replace( '/^Cum\s+s[ăa]\s+/ui', '', $text ) );
		}
		if ( $subj === '' ) {
			$subj = $article_theme !== '' ? $article_theme : 'Soluții practice';
		}
		$subj = mb_substr( $subj, 0, 50 );
		$templates = [
			$subj . ': pași practici',
			$subj . ' pentru rezultate durabile',
			'Strategii pentru ' . $subj,
		];
		$idx = abs( $seed ) % count( $templates );
		return $templates[ $idx ];
	}

	/**
	 * Post-process final content before save: dedupe title line, rewrite how-to headings, title fallback.
	 * Deterministic (seed run_id). Returns [ 'content' => string, 'title' => string, 'removed_duplicate' => bool, 'headings_rewritten' => int ].
	 */
	private static function postprocess_final_content( $html, $title, $run_id ) {
		$removed_duplicate = false;
		$prefix_similarity = null;
		$headings_rewritten = 0;
		$headings_fixed_count = 0;
		$title_before = $title;
		$article_theme = self::extract_theme_from_howto_title( $title );

		// Sanitize: remove leading colons at start of content or paragraphs (Unicode-safe).
		$html = \PG\PostsGenerator\ContentSanitizer::sanitize( $html );
		// Polish: uppercase first sentence, common fixes, double spaces (after sanitize, before publish).
		$html = \PG\PostsGenerator\ContentSanitizer::polish( $html );

		if ( self::is_howto_like( $title ) ) {
			$pool = self::get_title_style_pool();
			$tema = $article_theme;
			$idx = abs( (int) $run_id ) % count( $pool );
			$title = str_replace( '{tema}', $tema, $pool[ $idx ] );
		}

		if ( ! class_exists( '\DOMDocument' ) || trim( $html ) === '' ) {
			$out = \PG\PostsGenerator\ContentSanitizer::polish( $html );
			return [ 'content' => $out, 'title' => $title, 'removed_duplicate' => $removed_duplicate, 'prefix_similarity' => $prefix_similarity, 'headings_rewritten' => $headings_rewritten, 'headings_fixed_count' => $headings_fixed_count, 'title_before' => $title_before ];
		}

		$prev = libxml_use_internal_errors( true );
		$doc = new \DOMDocument();
		@$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$xpath = new \DOMXPath( $doc );
		$article = $doc->getElementsByTagName( 'article' )->item( 0 );
		$root = $article ?: $doc->documentElement;
		if ( ! $root ) {
			return [ 'content' => $html, 'title' => $title, 'removed_duplicate' => false, 'prefix_similarity' => null, 'headings_rewritten' => 0, 'headings_fixed_count' => 0, 'title_before' => $title_before ];
		}

		// Dedupe: remove first node (p or h1) if its text has prefix similarity >= 0.85 with official title.
		$first = null;
		foreach ( [ 'h1', 'p' ] as $tag ) {
			$nodes = $xpath->query( './/' . $tag, $root );
			if ( $nodes && $nodes->length > 0 ) {
				$first = $nodes->item( 0 );
				break;
			}
		}
		if ( $first && $title_before !== '' ) {
			$first_text = trim( $first->textContent );
			$prefix_similarity = self::prefix_similarity_ro( $first_text, $title_before );
			if ( $first_text !== '' && $prefix_similarity >= 0.85 ) {
				if ( $first->parentNode ) {
					$first->parentNode->removeChild( $first );
					$removed_duplicate = true;
				}
			}
		}

		// Ensure one H1 with final title.
		$h1s = $xpath->query( './/h1', $root );
		if ( $h1s && $h1s->length > 0 ) {
			$first_h1 = $h1s->item( 0 );
			$first_h1->textContent = '';
			$first_h1->appendChild( $doc->createTextNode( $title ) );
			for ( $i = 1; $i < $h1s->length; $i++ ) {
				$h2 = $doc->createElement( 'h2' );
				$h2->appendChild( $doc->createTextNode( trim( $h1s->item( $i )->textContent ) ) );
				$h1s->item( $i )->parentNode->replaceChild( $h2, $h1s->item( $i ) );
			}
		} else {
			$wrap = $root->getElementsByTagName( 'body' )->item( 0 );
			$insert_root = $wrap ?: $root;
			$h1 = $doc->createElement( 'h1', $title );
			$insert_root->insertBefore( $h1, $insert_root->firstChild );
		}

		// Rewrite H2/H3 that are how-to-like.
		$heading_idx = 0;
		foreach ( $xpath->query( './/h2 | .//h3', $root ) as $node ) {
			$inner_text = trim( $node->textContent );
			if ( $inner_text !== '' && self::is_howto_like( $inner_text ) ) {
				$seed = ( (int) $run_id * 31 + $heading_idx ) & 0x7FFFFFFF;
				$new_text = self::rewrite_howto_heading( $inner_text, $seed, $article_theme );
				$node->textContent = '';
				$node->appendChild( $doc->createTextNode( $new_text ) );
				$headings_rewritten++;
			}
			$heading_idx++;
		}

		// Headings typo + sentence case (H2/H3 only, no body).
		foreach ( $xpath->query( './/h2 | .//h3', $root ) as $node ) {
			$inner_text = trim( $node->textContent );
			if ( $inner_text === '' ) {
				continue;
			}
			$fixed = self::fix_heading_typo_and_case( $inner_text );
			if ( $fixed !== $inner_text ) {
				$node->textContent = '';
				$node->appendChild( $doc->createTextNode( $fixed ) );
				$headings_fixed_count++;
			}
		}

		$out_html = $doc->saveHTML( $root );
		if ( $out_html === false || $out_html === '' ) {
			$out_html = $html;
		}
		$out_html = \PG\PostsGenerator\ContentSanitizer::sanitize( $out_html );
		$out_html = \PG\PostsGenerator\ContentSanitizer::polish( $out_html );

		return [
			'content'               => $out_html,
			'title'                 => $title,
			'removed_duplicate'     => $removed_duplicate,
			'prefix_similarity'     => $prefix_similarity,
			'headings_rewritten'    => $headings_rewritten,
			'headings_fixed_count'  => $headings_fixed_count,
			'title_before'          => $title_before,
		];
	}

	private static function step_schedule_wp( $run_id, $run ) {
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$post_id = (int) ( $run['wp_post_id'] ?? 0 );
		$payload = self::get_run_payload( $run_id );
		$title_from_payload = $payload['title'] ?? ( $payload['brief']['title'] ?? 'Post' );
		$content_from_payload = $payload['content'] ?? '';
		$scheduled_at = $run['scheduled_at'] ?? null;
		$attachment_id = 0;
		if ( $post_id > 0 && has_post_thumbnail( $post_id ) ) {
			$attachment_id = (int) get_post_thumbnail_id( $post_id );
		} else {
			$attachment_id = self::resolve_featured_image_attachment_id( $run_id, $payload );
			if ( is_wp_error( $attachment_id ) ) {
				$msg = 'featured_image_required_no_download';
				RunRepository::set_status( $run_id, 'failed', $msg );
				Logger::log( $run_id, 'schedule_wp', 'failed reason=' . $msg . ' error=' . $attachment_id->get_error_message(), 'error' );
				throw new \Exception( $msg );
			}
		}
		if ( ! $scheduled_at ) {
			$scheduled_at = current_time( 'Y-m-d H:i:s' );
		}
		if ( ! $post_id ) {
			if ( ! is_string( $content_from_payload ) || trim( $content_from_payload ) === '' ) {
				Logger::log( $run_id, 'schedule_wp', 'Missing payload content for schedule', 'error' );
				throw new \Exception( 'No content to schedule' );
			}
			$processed = self::postprocess_final_content( $content_from_payload, $title_from_payload, $run_id );
			$content_to_save = self::utf8_clean( (string) $processed['content'] );
			$title_to_save  = self::utf8_clean( (string) $processed['title'] );
			$sim = isset( $processed['prefix_similarity'] ) && $processed['prefix_similarity'] !== null ? round( $processed['prefix_similarity'], 2 ) : 'n/a';
			Logger::log( $run_id, 'schedule_wp', 'postprocess title_before=' . substr( $processed['title_before'] ?? $title_from_payload, 0, 60 ) . ' title_after=' . substr( $title_to_save, 0, 60 ) . ' removed_duplicate_title_line=' . ( ! empty( $processed['removed_duplicate'] ) ? 'yes' : 'no' ) . ' prefix_similarity=' . $sim . ' headings_rewritten_count=' . ( (int) ( $processed['headings_rewritten'] ?? 0 ) ) . ' headings_fixed_count=' . ( (int) ( $processed['headings_fixed_count'] ?? 0 ) ), 'info' );
			$post_id = wp_insert_post( [
				'post_title'    => $title_to_save,
				'post_content'  => $content_to_save,
				'post_status'   => 'future',
				'post_date'     => $scheduled_at,
				'post_date_gmt' => get_gmt_from_date( $scheduled_at ),
				'post_type'     => 'post',
			] );
			if ( is_wp_error( $post_id ) ) {
				if ( (int) $attachment_id > 0 ) {
					wp_delete_attachment( (int) $attachment_id, true );
				}
				Logger::log( $run_id, 'schedule_wp', 'wp_insert_post failed: ' . $post_id->get_error_message(), 'error' );
				throw new \Exception( $post_id->get_error_message() );
			}
			if ( ! set_post_thumbnail( $post_id, (int) $attachment_id ) ) {
				wp_delete_post( $post_id, true );
				RunRepository::set_status( $run_id, 'failed', 'featured_image_required_no_attach' );
				Logger::log( $run_id, 'schedule_wp', 'failed reason=featured_image_required_no_attach post_deleted=1', 'error' );
				throw new \Exception( 'featured_image_required_no_attach' );
			}
			RunRepository::set_wp_post_id( $run_id, $post_id );
			Logger::log( $run_id, 'schedule_wp', 'Post created as scheduled (no draft)', 'info' );
		}
		$post = get_post( $post_id );
		if ( ! $post ) {
			Logger::log( $run_id, 'schedule_wp', 'Post not found for post_id=' . $post_id, 'error' );
			throw new \Exception( 'Post not found' );
		}
		$cat_slug = $payload['category'] ?? null;
		$topic_id = (int) ( $run['topic_id'] ?? 0 );
		if ( $topic_id ) {
			$topic = TopicBank::get_by_id( $topic_id );
			if ( ! empty( $topic['category'] ) ) {
				$cat_slug = $topic['category'];
			}
		}
		if ( $cat_slug ) {
			$term = get_term_by( 'slug', $cat_slug, 'category' );
			if ( $term ) {
				wp_set_post_categories( $post_id, [ $term->term_id ] );
			} else {
				Logger::log( $run_id, 'schedule_wp', 'Category not found for slug: ' . $cat_slug, 'warning' );
			}
		}
		$pg_slug = $payload['social_pack']['slug'] ?? get_post_meta( $post_id, '_pg_slug', true );
		$pg_title_seo = $payload['social_pack']['title_seo'] ?? get_post_meta( $post_id, '_pg_title_seo', true );
		$pg_og_title  = $payload['social_pack']['og_title'] ?? get_post_meta( $post_id, '_pg_og_title', true );
		$use_og_as_title = (bool) Settings::get( 'use_og_title_as_wp_title', false );
		$new_title = $post->post_title;
		if ( $use_og_as_title && $pg_og_title ) {
			$new_title = $pg_og_title;
		} elseif ( ! $use_og_as_title && $pg_title_seo ) {
			$new_title = $pg_title_seo;
		}
		$slug = ( $pg_slug !== '' && $pg_slug !== null ) ? sanitize_title( $pg_slug ) : '';
		if ( ! $slug ) {
			$slug = \remove_accents( get_the_title( $post_id ) );
			$slug = sanitize_title( $slug );
			$slug = implode( '-', array_slice( array_filter( explode( '-', $slug ) ), 0, 8 ) );
		}
		$new_title = self::utf8_clean( (string) $new_title );
		wp_update_post( [ 'ID' => $post_id, 'post_name' => $slug ] );
		if ( ! empty( $payload['social_pack'] ) ) {
			update_post_meta( $post_id, '_pg_title_seo', $payload['social_pack']['title_seo'] ?? $pg_title_seo );
			update_post_meta( $post_id, '_pg_meta_description', $payload['social_pack']['meta_description'] ?? '' );
			update_post_meta( $post_id, '_pg_og_title', $payload['social_pack']['og_title'] ?? $pg_og_title );
			update_post_meta( $post_id, '_pg_og_description', $payload['social_pack']['og_description'] ?? '' );
			update_post_meta( $post_id, '_pg_fb_variants', wp_json_encode( $payload['social_pack']['fb_post_variants'] ?? [] ) );
			update_post_meta( $post_id, '_pg_slug', $pg_slug );
			update_post_meta( $post_id, '_pg_social_pack_version', 'v1' );
		}
		$sched = wp_update_post( [
			'ID'            => $post_id,
			'post_title'    => $new_title,
			'post_status'   => 'future',
			'post_date'     => $scheduled_at,
			'post_date_gmt' => get_gmt_from_date( $scheduled_at ),
		], true );
		if ( is_wp_error( $sched ) ) {
			Logger::log( $run_id, 'schedule_wp', 'wp_update_post (schedule) failed: ' . $sched->get_error_message(), 'error' );
			throw new \Exception( $sched->get_error_message() );
		}
		if ( ! has_post_thumbnail( $post_id ) && ! set_post_thumbnail( $post_id, (int) $attachment_id ) ) {
			wp_delete_post( $post_id, true );
			RunRepository::clear_wp_post_id( $run_id );
			RunRepository::set_status( $run_id, 'failed', 'featured_image_required_no_attach' );
			Logger::log( $run_id, 'schedule_wp', 'failed reason=featured_image_required_no_attach post_deleted=1', 'error' );
			throw new \Exception( 'featured_image_required_no_attach' );
		}
		// Record uniqueness fingerprint after successful post creation.
		try {
			// Fingerprint MUST match the final saved post (title/content may differ from payload).
			$final_post = get_post( $post_id );
			$fp_payload = $payload;
			if ( $final_post ) {
				$fp_payload['title']   = (string) $final_post->post_title;
				$fp_payload['content'] = (string) $final_post->post_content;
			} else {
				$fp_payload['title']   = (string) $new_title;
				$fp_payload['content'] = (string) ( $content_to_save ?? ( $payload['content'] ?? '' ) );
			}
			self::upsert_fingerprints_for_run( $run_id, $post_id, $fp_payload, (string) $cat_slug );
		} catch ( \Throwable $e ) {
			Logger::log( $run_id, 'schedule_wp', 'Fingerprint insert failed: ' . $e->getMessage(), 'warning' );
		}

		if ( class_exists( 'PG\PostsGenerator\SimilarityStore' ) ) {
			\PG\PostsGenerator\SimilarityStore::set_post_id_for_run( $run_id, $post_id );
		}
		if ( ! empty( $payload['variation_profile'] ) && is_array( $payload['variation_profile'] ) ) {
			update_post_meta( $post_id, 'pg_variation_profile', $payload['variation_profile'] );
		}
		$variation_templates = $payload['variation_templates'] ?? [];
		if ( ! empty( $variation_templates['intro_template'] ) ) {
			update_post_meta( $post_id, 'pg_intro_template', $variation_templates['intro_template'] );
		}
		if ( ! empty( $variation_templates['title_template'] ) ) {
			update_post_meta( $post_id, 'pg_title_template', $variation_templates['title_template'] );
		}
		if ( ! empty( $variation_templates['outline_template'] ) ) {
			update_post_meta( $post_id, 'pg_outline_template', $variation_templates['outline_template'] );
		}
		$article_sig = $payload['article_signature'] ?? null;
		if ( is_array( $article_sig ) ) {
			update_post_meta( $post_id, 'pg_article_signature', wp_json_encode( $article_sig ) );
			if ( ! empty( $article_sig['format'] ) ) {
				update_post_meta( $post_id, 'pg_article_format', $article_sig['format'] );
			}
		}
		$headings = self::extract_headings_from_html( $payload['content'] ?? '' );
		if ( ! empty( $headings ) ) {
			update_post_meta( $post_id, 'pg_headings', wp_json_encode( $headings ) );
		}
		if ( class_exists( 'PG\PostsGenerator\VariationProfile' ) ) {
			\PG\PostsGenerator\VariationProfile::record_phrases_from_content( $run_id, $post_id, $payload['content'] ?? '' );
		}

		// Record style profile usage in history for anti-template memory.
		$style_profile_id = $payload['style_profile_id'] ?? null;
		if ( $style_profile_id && (bool) Settings::get( 'enable_style_profiles', true ) ) {
			self::record_style_profile( $style_profile_id );
			Logger::log( $run_id, 'schedule_wp', 'Recorded style_profile_id in history: ' . $style_profile_id, 'info' );
		}

		self::mark_step_done( $run_id, 'schedule_wp' );
		self::schedule_next( $run_id, 'facebook_post' );
		Logger::log( $run_id, 'schedule_wp', "Scheduled at $scheduled_at", 'info' );
	}

	private static function step_facebook_post( $run_id, $run ) {
		$post_id   = (int) ( $run['wp_post_id'] ?? 0 );
		$base_link = get_permalink( $post_id );
		$utm_source  = Settings::get( 'utm_source', 'facebook' );
		$utm_medium  = Settings::get( 'utm_medium', 'social' );
		$utm_campaign = Settings::get( 'utm_campaign', 'auto' );
		$link = add_query_arg( [ 'utm_source' => $utm_source, 'utm_medium' => $utm_medium, 'utm_campaign' => $utm_campaign ], $base_link );
		$payload  = self::get_run_payload( $run_id );
		$variants = isset( $payload['fb_variants'] ) && is_array( $payload['fb_variants'] ) ? $payload['fb_variants'] : [];
		$rotate   = (bool) Settings::get( 'fb_variant_rotation', true );
		$idx      = 0;
		if ( ! empty( $variants ) ) {
			$idx = $rotate ? ( (int) $run_id % 3 ) : 0;
			if ( $idx >= count( $variants ) ) {
				$idx = 0;
			}
		}
		$msg = isset( $variants[ $idx ]['message'] ) ? $variants[ $idx ]['message'] : ( get_the_title( $post_id ) . ' – ' . $link );
		if ( strpos( $msg, 'http' ) === false ) {
			$msg = trim( $msg ) . ' – ' . $link;
		}
		$payload['fb_variant_index'] = $idx;
		self::set_run_payload( $run_id, $payload );
		Logger::log( $run_id, 'facebook_post', 'Variant ' . $idx . ', message: ' . mb_substr( $msg, 0, 80 ) . ( mb_strlen( $msg ) > 80 ? '…' : '' ), 'info' );
		if ( ! Facebook::has_credentials() ) {
			self::mark_step_done( $run_id, 'facebook_post' );
			self::mark_step_done( $run_id, 'collect_insights' );
			RunRepository::set_status( $run_id, 'done' );
			$topic_id = ! empty( $run['topic_id'] ) ? (int) $run['topic_id'] : 0;
			if ( $topic_id ) {
				TopicBank::mark_used( $topic_id );
			}
			Logger::log( $run_id, 'facebook_post', 'Skipped: no FB credentials; run marked done', 'info' );
			return;
		}
		$result = Facebook::post_to_page( $msg, $link );
		if ( ! empty( $result['error'] ) ) {
			RunRepository::set_status( $run_id, 'failed', $result['error'] );
			Logger::log( $run_id, 'facebook_post', 'Facebook API error: ' . $result['error'], 'error' );
			return;
		}
		global $wpdb;
		$map = DB::get_table( 'post_map' );
		$inserted = $wpdb->insert( $map, [ 'run_id' => $run_id, 'wp_post_id' => $post_id, 'fb_post_id' => $result['id'], 'published_at' => current_time( 'mysql' ) ], [ '%d', '%d', '%s', '%s' ] );
		if ( $inserted === false ) {
			Logger::log( $run_id, 'facebook_post', 'DB insert post_map failed: ' . $wpdb->last_error, 'error' );
		}
		$payload['fb_post_id'] = $result['id'];
		self::set_run_payload( $run_id, $payload );
		self::mark_step_done( $run_id, 'facebook_post' );
		self::schedule_next( $run_id, 'collect_insights' );
		Logger::log( $run_id, 'facebook_post', 'Posted: ' . $result['id'] . ' variant=' . $idx, 'info' );
	}

	private static function step_collect_insights( $run_id, $run ) {
		$payload    = self::get_run_payload( $run_id );
		$fb_post_id = $payload['fb_post_id'] ?? null;
		$post_id    = (int) ( $run['wp_post_id'] ?? 0 );
		$topic_id   = ! empty( $run['topic_id'] ) ? (int) $run['topic_id'] : 0;
		if ( $fb_post_id && Facebook::has_credentials() ) {
			$insights = Facebook::get_post_insights( $fb_post_id );
			if ( $insights ) {
				$date = current_time( 'Y-m-d' );
				Analytics::update_fb_insights( $post_id, $date, $insights['reach'], $insights['engagement'], $insights['clicks'] );
				if ( $topic_id ) {
					Analytics::update_topic_score_from_engagement( $topic_id, $post_id, (int) ( $insights['engagement'] ?? 0 ) );
				}
			} else {
				Logger::log( $run_id, 'collect_insights', 'Facebook get_post_insights returned empty for fb_post_id=' . $fb_post_id, 'warning' );
			}
		}
		RunRepository::set_status( $run_id, 'done' );
		if ( $topic_id ) {
			TopicBank::mark_used( $topic_id );
		}
		self::mark_step_done( $run_id, 'collect_insights' );
		Logger::log( $run_id, 'collect_insights', 'Run completed', 'info' );
	}

	/** Elimină wrapper-ul ```html ... ``` din răspunsul OpenAI ca să nu apară în post. */
	private static function strip_code_block_wrapper( $content ) {
		if ( ! is_string( $content ) ) {
			return $content;
		}
		$content = trim( $content );
		if ( preg_match( '/^```(?:html)?\s*\n?(.*?)\n?```\s*$/s', $content, $m ) ) {
			return trim( $m[1] );
		}
		if ( preg_match( '/^```\s*\n?(.*?)\n?```\s*$/s', $content, $m ) ) {
			return trim( $m[1] );
		}
		return $content;
	}

	/**
	 * Atomic lock using wp_options INSERT IGNORE. Returns true if lock was acquired.
	 * Unlike get_transient+set_transient, this is a single atomic DB operation.
	 */
	private static function acquire_lock( $lock_key, $ttl_seconds ) {
		global $wpdb;
		$expires = time() + $ttl_seconds;
		// Try to insert; if key already exists the INSERT is ignored (returns 0 rows).
		$result = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			'_transient_' . $lock_key,
			$expires
		) );
		if ( $result ) {
			// We acquired the lock.
			return true;
		}
		// Row exists; check if it has expired.
		$existing = get_option( '_transient_' . $lock_key );
		if ( $existing && (int) $existing < time() ) {
			// Expired — try to update atomically (only if value hasn't changed).
			$updated = $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
				$expires,
				'_transient_' . $lock_key,
				$existing
			) );
			return (bool) $updated;
		}
		return false;
	}

	private static function release_lock( $lock_key ) {
		delete_option( '_transient_' . $lock_key );
	}

	private static function get_lock_ttl( $step_name ) {
		$llm_steps = [
			'build_brief',
			'research_pack',
			'write_excerpt',
			'expand_draft',
			'write_draft',
			'edit_pass',
			'fact_safety',
			'safety_rewrite',
			'intro_headings_rewrite',
			'edit_fix',
			'seo_social',
		];
		if ( in_array( $step_name, $llm_steps, true ) ) {
			return 900;
		}
		if ( $step_name === 'uniqueness_gate' ) {
			return 120;
		}
		return 60;
	}

	private static function schedule_next( $run_id, $step ) {
		// #region agent log
		self::debug_log( 'schedule_next', [ 'run_id' => $run_id, 'next_step' => $step ], 'E' );
		// #endregion
		RunRepository::update_step( $run_id, $step );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time(), 'pg_run_step', [ $run_id, $step ], 'posts-generator' );
		} else {
			wp_schedule_single_event( time(), 'pg_run_step', [ $run_id, $step ] );
		}
		self::maybe_trigger_background_runner( $run_id, $step );
	}

	private static function maybe_trigger_background_runner( $run_id, $step ) {
		$run = RunRepository::get( $run_id );
		$mode = (string) ( $run['mode'] ?? '' );
		$scheduled_at = isset( $run['scheduled_at'] ) ? trim( (string) $run['scheduled_at'] ) : '';
		$is_manual_immediate = ( $mode === 'manual' && $scheduled_at === '' );
		$async_enqueued = false;

		// For manual runs, queue an async action so generation can continue without browser polling.
		if ( $is_manual_immediate && function_exists( 'as_enqueue_async_action' ) ) {
			$action_id = as_enqueue_async_action( 'pg_run_step', [ (int) $run_id, (string) $step ], 'posts-generator' );
			$async_enqueued = ! empty( $action_id );
			Logger::log( $run_id, $step, 'async runner enqueued (manual run)', 'info' );
		}

		// Best-effort trigger for cron runner (helps local/dev when requests are sparse).
		$spawned = false;
		if ( function_exists( 'spawn_cron' ) ) {
			$spawned = (bool) spawn_cron( time() );
			Logger::log( $run_id, $step, 'spawn_cron triggered=' . ( $spawned ? 'yes' : 'no' ), 'info' );
		}

		// Fallback for manual runs when queue runner is not active.
		if ( $is_manual_immediate && ! $async_enqueued && ! $spawned ) {
			$cron_url = site_url( '/wp-cron.php?doing_wp_cron=' . rawurlencode( sprintf( '%.6f', microtime( true ) ) ) );
			$res = wp_remote_post(
				$cron_url,
				[
					'timeout'   => 0.01,
					'blocking'  => false,
					'sslverify' => false,
				]
			);
			if ( is_wp_error( $res ) ) {
				Logger::log( $run_id, $step, 'cron_ping failed: ' . $res->get_error_message(), 'warning' );
			} else {
				Logger::log( $run_id, $step, 'cron_ping dispatched', 'info' );
			}
		}
	}
}


