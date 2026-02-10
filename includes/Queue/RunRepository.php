<?php
namespace PG\PostsGenerator\Queue;

use PG\PostsGenerator\DB;
use PG\PostsGenerator\TopicBank;
use PG\PostsGenerator\Signals\TopicsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RunRepository {

	public static function get_run_cost( $run_id ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$v = $wpdb->get_var( $wpdb->prepare( "SELECT cost_usd FROM $table WHERE id = %d", $run_id ) );
		return (float) $v;
	}

	public static function get( $id ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
		if ( $row && ! empty( $row['payload'] ) ) {
			$row['payload'] = json_decode( $row['payload'], true );
		}
		return $row;
	}

	public static function get_all( $status = null, $limit = 50 ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$sql = "SELECT * FROM $table";
		if ( $status !== null ) {
			$sql .= $wpdb->prepare( ' WHERE status = %s', $status );
		}
		$sql .= ' ORDER BY id DESC LIMIT ' . (int) $limit;
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		foreach ( $rows as &$row ) {
			if ( ! empty( $row['payload'] ) ) {
				$row['payload'] = json_decode( $row['payload'], true );
			}
		}
		return $rows;
	}

	public static function create( $topic_id, $custom_subject, $mode, $scheduled_at = null ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$wpdb->insert( $table, [
			'topic_id'       => $topic_id ?: null,
			'custom_subject' => $custom_subject,
			'mode'           => $mode,
			'status'         => 'pending',
			'step'           => null,
			'payload'        => '{}',
			'scheduled_at'   => $scheduled_at,
		], [ '%d', '%s', '%s', '%s', '%s', '%s', '%s' ] );
		return $wpdb->insert_id;
	}

	/**
	 * Create run from a candidate (topic_id = candidate id). Sets payload with topic_spec, category, candidate_id.
	 *
	 * @param int         $candidate_id Candidate (pg_topics.id).
	 * @param string      $mode        'scheduled'|'manual'.
	 * @param string|null $scheduled_at Optional datetime.
	 * @return int Run id or 0 on failure.
	 */
	public static function create_from_candidate( $candidate_id, $mode = 'scheduled', $scheduled_at = null ) {
		$candidate = TopicsRepository::get_by_id( (int) $candidate_id );
		if ( ! $candidate ) {
			$candidate = TopicBank::get_by_id( (int) $candidate_id );
		}
		if ( ! $candidate || ( $candidate['status'] ?? '' ) !== 'active' ) {
			return 0;
		}
		$source_urls = isset( $candidate['source_urls_json'] ) ? json_decode( $candidate['source_urls_json'], true ) : [];
		if ( ! is_array( $source_urls ) ) {
			$source_urls = [];
		}
		$topic_payload = [
			'title'           => $candidate['title'] ?? $candidate['seed'] ?? '',
			'primary_keyword' => $candidate['primary_keyword'] ?? $candidate['title'] ?? $candidate['seed'] ?? '',
			'hook'            => $candidate['hook'] ?? '',
			'source_urls'     => $source_urls,
		];
		$topic_spec = [
			'primary_keyword'       => $topic_payload['primary_keyword'],
			'deliverable_type'      => $candidate['deliverable_type'] ?? 'guide',
			'stake'                 => 'Timp și rezultate slabe fără pași concreți',
			'must_include_sections' => [ 'Verdict rapid', 'Pași', 'Când NU funcționează', 'Greșeli frecvente' ],
			'do_not_cover'          => [],
		];
		$meta = isset( $candidate['meta'] ) && $candidate['meta'] !== '' ? json_decode( $candidate['meta'], true ) : [];
		if ( ! empty( $meta['topic_spec'] ) && is_array( $meta['topic_spec'] ) ) {
			$topic_spec = array_merge( $topic_spec, $meta['topic_spec'] );
		}
		$category = $candidate['category'] ?? $topic_spec['category_suggested'] ?? 'curatenie';
		$payload = [
			'category'         => $category,
			'candidate_id'     => (int) $candidate_id,
			'topic_payload'    => $topic_payload,
			'topic_spec'       => $topic_spec,
			'candidate_kind'   => $candidate['kind'] ?? 'seo',
			'candidate_source' => $candidate['source'] ?? 'signals',
		];
		$run_id = self::create( (int) $candidate_id, null, $mode, $scheduled_at );
		if ( ! $run_id ) {
			return 0;
		}
		TopicsRepository::mark_used( (int) $candidate_id );
		self::update_step( $run_id, 'build_spec', $payload );
		return $run_id;
	}

	public static function update_step( $run_id, $step, $payload = null, $error = null, $wp_post_id = null ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$data    = [ 'step' => $step, 'updated_at' => current_time( 'mysql' ) ];
		$formats = [ '%s', '%s' ];
		if ( $payload !== null ) {
			$data['payload'] = is_string( $payload ) ? $payload : wp_json_encode( $payload );
			$formats[]       = '%s';
		}
		if ( $error !== null ) {
			$data['error'] = $error;
			$formats[]     = '%s';
		}
		if ( $wp_post_id !== null ) {
			$data['wp_post_id'] = $wp_post_id;
			$formats[]          = '%d';
		}
		return $wpdb->update( $table, $data, [ 'id' => $run_id ], $formats, [ '%d' ] );
	}

	public static function set_status( $run_id, $status, $error = null ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$data = [ 'status' => $status ];
		if ( $error !== null ) {
			$data['error'] = $error;
		}
		return $wpdb->update( $table, $data, [ 'id' => $run_id ], [ '%s', '%s' ], [ '%d' ] );
	}

	public static function set_topic_id( $run_id, $topic_id ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		return $wpdb->update( $table, [ 'topic_id' => $topic_id ? (int) $topic_id : null ], [ 'id' => $run_id ], [ '%d' ], [ '%d' ] );
	}

	public static function set_wp_post_id( $run_id, $wp_post_id ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		return $wpdb->update( $table, [ 'wp_post_id' => $wp_post_id ], [ 'id' => $run_id ], [ '%d' ], [ '%d' ] );
	}

	public static function clear_wp_post_id( $run_id ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		return $wpdb->update( $table, [ 'wp_post_id' => null ], [ 'id' => $run_id ], [ '%s' ], [ '%d' ] );
	}

	public static function get_today_planned() {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$today = current_time( 'Y-m-d' );
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM $table WHERE DATE(scheduled_at) = %s ORDER BY scheduled_at",
			$today
		), ARRAY_A );
	}
}
