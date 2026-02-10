<?php
namespace PG\PostsGenerator;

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
}
