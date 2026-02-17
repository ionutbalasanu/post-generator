<?php
namespace PG\PostsGenerator;

use PG\PostsGenerator\Queue\RunRepository;
use PG\PostsGenerator\Queue\Uniqueness;
use PG\PostsGenerator\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP-CLI commands for Posts Generator.
 */
final class CLI {

	public static function register() {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'posts-generator reset-similarity', [ __CLASS__, 'cmd_reset_similarity' ], [
			'shortdesc' => 'Reset similarity history (fingerprints table). Use after DB reset or bulk post delete.',
		] );
		\WP_CLI::add_command( 'posts-generator show-title-stats', [ __CLASS__, 'cmd_show_title_stats' ], [
			'shortdesc' => 'Show title variety stats: total titles, how-to count, ratio, max ratio setting.',
		] );
		\WP_CLI::add_command( 'posts-generator check-utf8', [ __CLASS__, 'cmd_check_utf8' ], [
			'shortdesc' => 'Check recent runs for invalid UTF-8 in title/content payload.',
		] );
		\WP_CLI::add_command( 'posts-generator classify-category', [ __CLASS__, 'cmd_classify_category' ], [
			'shortdesc' => 'Classify one or more titles into category slugs. Usage: wp posts-generator classify-category "Title 1" "Title 2" or run with no args for example set.',
			'synopsis'  => [
				[ 'type' => 'positional', 'name' => 'titles', 'description' => 'Titles to classify (optional; if omitted runs built-in examples).', 'optional' => true, 'repeating' => true ],
			],
		] );
		\WP_CLI::add_command( 'posts-generator delete-plugin-categories', [ __CLASS__, 'cmd_delete_plugin_categories' ], [
			'shortdesc' => 'Delete from WordPress and plugin all category terms/slugs used by the plugin. Optional: --reset-settings.',
			'synopsis'  => [
				[ 'type' => 'flag', 'name' => 'reset-settings', 'description' => 'Reset plugin option categories to new default list and pg_category_fallback to actualitate.', 'optional' => true ],
				[ 'type' => 'flag', 'name' => 'yes', 'description' => 'Skip confirmation.', 'optional' => true ],
			],
		] );
		\WP_CLI::add_command( 'posts-generator fix-category-hierarchy', [ __CLASS__, 'cmd_fix_category_hierarchy' ], [
			'shortdesc' => 'Repair canonical category schema and clean duplicate slugs (e.g. curatenie-2).',
		] );
		\WP_CLI::add_command( 'posts-generator cancel-run', [ __CLASS__, 'cmd_cancel_run' ], [
			'shortdesc' => 'Force-cancel a run (set status cancelled, clear _in_progress). Usage: wp posts-generator cancel-run <run_id>',
			'synopsis'  => [
				[ 'type' => 'positional', 'name' => 'run_id', 'description' => 'Run ID to cancel.', 'optional' => false ],
			],
		] );
		\WP_CLI::add_command( 'posts-generator reset-research-breaker', [ __CLASS__, 'cmd_reset_research_breaker' ], [
			'shortdesc' => 'Reset research_pack circuit breaker and rolling result history.',
		] );
		\WP_CLI::add_command( 'posts-generator show-run-budget', [ __CLASS__, 'cmd_show_run_budget' ], [
			'shortdesc' => 'Show token budget usage for a run. Usage: wp posts-generator show-run-budget <run_id>',
			'synopsis'  => [
				[ 'type' => 'positional', 'name' => 'run_id', 'description' => 'Run ID.', 'optional' => false ],
			],
		] );
	}

	/**
	 * wp posts-generator reset-similarity
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_reset_similarity( $args, $assoc_args ) {
		$result = Uniqueness::reset_similarity_history();
		if ( ! empty( $result['success'] ) ) {
			\WP_CLI::success( $result['message'] . ' (rows deleted: ' . ( $result['rows_deleted'] ?? 0 ) . ')' );
		} else {
			\WP_CLI::error( $result['message'] ?? 'Reset failed.' );
		}
	}

	/**
	 * wp posts-generator show-title-stats
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_show_title_stats( $args, $assoc_args ) {
		$history = get_option( 'pg_title_history', [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$howto_count = 0;
		foreach ( $history as $entry ) {
			if ( ! empty( $entry['is_howto_like'] ) || ! empty( $entry['is_howto_prefix'] ) ) {
				$howto_count++;
			}
		}
		$total = count( $history );
		$ratio = $total > 0 ? round( $howto_count / $total, 2 ) : 0;
		$max_ratio = (float) Settings::get( 'pg_howto_title_max_ratio', 0.35 );
		\WP_CLI::log( 'Total titles (rolling window): ' . $total );
		\WP_CLI::log( 'How-to like count: ' . $howto_count );
		\WP_CLI::log( 'How-to ratio: ' . $ratio );
		\WP_CLI::log( 'Max ratio (setting): ' . $max_ratio );
		\WP_CLI::success( 'Done.' );
	}

	/**
	 * wp posts-generator classify-category ["Title 1"] ["Title 2"] ...
	 * With no args: runs example titles (Ghid Untold, WizzAir bagaje, Lucescu, Romsilva).
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_classify_category( $args, $assoc_args ) {
		$examples = [
			'Ghid de cumpărare bilete Untold 2026',
			'Politica de bagaje WizzAir',
			'Mircea Lucescu a semnat un nou contract',
			'Romsilva câștigă definitiv procesul',
		];
		$titles = ! empty( $args ) ? $args : $examples;
		$allowed = TopicBank::get_available_category_slugs();
		foreach ( $titles as $title ) {
			$title = trim( (string) $title );
			if ( $title === '' ) {
				continue;
			}
			$out = CategoryClassifier::classify( $title, '', $allowed, [ 'fallback_slug' => Settings::get( 'pg_category_fallback', 'actualitate' ) ] );
			\WP_CLI::log( sprintf( '  %s -> %s (confidence=%.2f method=%s)', $title, $out['category_slug'], $out['confidence'], $out['method'] ) );
		}
		\WP_CLI::success( 'Done.' );
	}

	/**
	 * wp posts-generator delete-plugin-categories [--reset-settings] [--yes]
	 * Deletes from WordPress (taxonomy category) all terms whose slug is used by the plugin.
	 * Optionally resets plugin settings.
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_delete_plugin_categories( $args, $assoc_args ) {
		$reset_settings = isset( $assoc_args['reset-settings'] );
		$yes            = isset( $assoc_args['yes'] );

		$legacy_slugs = [ 'casa-intretinere', 'sezoane-sarbatori', 'hobby-timp-liber', 'auto-mobilitate', 'bani-vieta', 'familie-copii', 'sanatate', 'lifestyle' ];
		$slugs_to_delete = array_unique( array_merge(
			CategoryClassifier::all_slugs(),
			$legacy_slugs
		) );
		// Delete children first (casa-living sub), then casa-living, then the rest.
		$casa_sub = CategoryClassifier::CASA_LIVING_SUB;
		$order = array_merge(
			$casa_sub,
			[ 'casa-living', 'casa-intretinere' ],
			array_diff( $slugs_to_delete, $casa_sub, [ 'casa-living', 'casa-intretinere' ] )
		);
		$order = array_values( array_unique( array_filter( $order ) ) );

		if ( ! $yes ) {
			\WP_CLI::log( 'Slugs that will be removed from WordPress category taxonomy: ' . implode( ', ', $order ) );
			\WP_CLI::log( 'Posts assigned to these terms will be unassigned from that category.' );
			if ( $reset_settings ) {
				\WP_CLI::log( 'Option --reset-settings: plugin option "categories" and "pg_category_fallback" will be reset to defaults.' );
			}
			\WP_CLI::confirm( 'Continue?', $assoc_args );
		}

		$deleted = 0;
		foreach ( $order as $slug ) {
			$term = get_term_by( 'slug', $slug, 'category' );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			$result = wp_delete_term( (int) $term->term_id, 'category' );
			if ( ! is_wp_error( $result ) && $result ) {
				$deleted++;
				\WP_CLI::log( 'Deleted term: ' . $slug . ' (ID ' . $term->term_id . ')' );
			} else {
				\WP_CLI::warning( 'Could not delete term: ' . $slug . ' (maybe has children or in use: ' . ( is_wp_error( $result ) ? $result->get_error_message() : 'unknown' ) . ')' );
			}
		}
		if ( $deleted > 0 ) {
			clean_term_cache( null, 'category' );
			if ( function_exists( 'wp_cache_flush' ) ) {
				wp_cache_flush();
			}
		}

		if ( $reset_settings ) {
			$all = get_option( Settings::OPTION, [] );
			if ( ! is_array( $all ) ) {
				$all = [];
			}
			$all['categories'] = array_merge( CategoryClassifier::TOP_LEVEL_SLUGS, CategoryClassifier::CASA_LIVING_SUB );
			$all['pg_category_fallback'] = 'actualitate';
			update_option( Settings::OPTION, $all );
			\WP_CLI::log( 'Plugin settings reset: categories = new default list, pg_category_fallback = actualitate.' );
		}

		\WP_CLI::success( 'Done. Deleted ' . $deleted . ' WordPress category term(s).' );
	}

	/**
	 * wp posts-generator fix-category-hierarchy
	 * Repairs canonical schema and cleans numeric duplicate slugs.
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_fix_category_hierarchy( $args, $assoc_args ) {
		$result = TopicBank::enforce_category_schema( true );
		\WP_CLI::success(
			sprintf(
				'Category schema repaired. created=%d updated=%d deleted=%d reassigned=%d',
				(int) ( $result['created'] ?? 0 ),
				(int) ( $result['updated'] ?? 0 ),
				(int) ( $result['deleted'] ?? 0 ),
				(int) ( $result['reassigned'] ?? 0 )
			)
		);
	}

	/**
	 * wp posts-generator cancel-run <run_id>
	 * Force-cancel a run (status=cancelled, clear _in_progress).
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_cancel_run( $args, $assoc_args ) {
		$run_id = isset( $args[0] ) ? (int) $args[0] : 0;
		if ( $run_id < 1 ) {
			\WP_CLI::error( 'Usage: wp posts-generator cancel-run <run_id>' );
		}
		$run = RunRepository::get( $run_id );
		if ( ! $run ) {
			\WP_CLI::error( 'Run not found: ' . $run_id );
		}
		$run = RunRepository::cancel( $run_id );
		\WP_CLI::success( 'Run #' . $run_id . ' cancelled (status=' . ( $run['status'] ?? '' ) . ').' );
	}

	public static function cmd_check_utf8( $args, $assoc_args ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$limit = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 50;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload FROM $table ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		$invalid = 0;
		foreach ( $rows as $row ) {
			$payload = json_decode( (string) ( $row['payload'] ?? '{}' ), true );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			$title = (string) ( $payload['title'] ?? ( $payload['brief']['title'] ?? '' ) );
			$content = (string) ( $payload['content'] ?? '' );
			if ( wp_check_invalid_utf8( $title, false ) === '' && $title !== '' ) {
				\WP_CLI::warning( 'Invalid UTF-8 title in run_id=' . (int) $row['id'] );
				$invalid++;
			}
			if ( wp_check_invalid_utf8( $content, false ) === '' && $content !== '' ) {
				\WP_CLI::warning( 'Invalid UTF-8 content in run_id=' . (int) $row['id'] );
				$invalid++;
			}
		}
		if ( $invalid > 0 ) {
			\WP_CLI::warning( 'Found invalid UTF-8 entries: ' . $invalid );
			return;
		}
		\WP_CLI::success( 'No invalid UTF-8 detected in last ' . $limit . ' runs.' );
	}

	/**
	 * wp posts-generator reset-research-breaker
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_reset_research_breaker( $args, $assoc_args ) {
		delete_option( 'pg_research_pack_breaker' );
		update_option( 'pg_research_pack_results', [] );
		\WP_CLI::success( 'Research breaker reset (state + history cleared).' );
	}

	/**
	 * wp posts-generator show-run-budget <run_id>
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public static function cmd_show_run_budget( $args, $assoc_args ) {
		$run_id = isset( $args[0] ) ? (int) $args[0] : 0;
		if ( $run_id < 1 ) {
			\WP_CLI::error( 'Usage: wp posts-generator show-run-budget <run_id>' );
		}
		$run = RunRepository::get( $run_id );
		if ( ! $run ) {
			\WP_CLI::error( 'Run not found: ' . $run_id );
		}
		$payload = is_array( $run['payload'] ?? null ) ? $run['payload'] : [];
		$total = (int) ( $payload['token_spent_total'] ?? 0 );
		$by_step = is_array( $payload['token_spent_by_step'] ?? null ) ? $payload['token_spent_by_step'] : [];
		$budget = (int) Settings::get( 'pg_token_budget_total', 12000 );
		$stop = (bool) Settings::get( 'pg_stop_on_budget_exceed', true );
		\WP_CLI::log( 'Run #' . $run_id . ' status=' . (string) ( $run['status'] ?? '' ) . ' step=' . (string) ( $run['step'] ?? '' ) );
		\WP_CLI::log( 'Token total: ' . $total . ' / budget=' . $budget . ' (stop_on_exceed=' . ( $stop ? 'yes' : 'no' ) . ')' );
		if ( ! empty( $by_step ) ) {
			foreach ( $by_step as $step => $spent ) {
				\WP_CLI::log( '  - ' . $step . ': ' . (int) $spent );
			}
		}
		if ( ! empty( $payload['budget']['exceeded'] ) ) {
			\WP_CLI::warning( 'Budget exceeded at step: ' . (string) ( $payload['budget']['exceeded_at_step'] ?? 'unknown' ) );
		}
		\WP_CLI::success( 'Done.' );
	}
}
