<?php
namespace PG\PostsGenerator\Signals;

use PG\PostsGenerator\DB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD for topic pool (wp_pg_topics). Candidates for generation.
 */
final class TopicsRepository {

	public static function get_table() {
		return DB::get_table( 'topics' );
	}

	/**
	 * Insert a topic candidate.
	 *
	 * @param array $c title, hook, primary_keyword, intent, ymyl_risk, deliverable_type, source_urls_json, origin_signal_id, score, status
	 * @return int Insert id or 0 on failure.
	 */
	public static function insert_candidate( array $c ) {
		global $wpdb;
		$table = self::get_table();
		$title = isset( $c['title'] ) ? trim( (string) $c['title'] ) : ( isset( $c['seed'] ) ? trim( (string) $c['seed'] ) : '' );
		$category = isset( $c['category'] ) ? substr( sanitize_title( (string) $c['category'] ), 0, 64 ) : '';
		if ( $category === '' ) {
			$category = \PG\PostsGenerator\Settings::get( 'pg_category_fallback', 'actualitate' );
		}
		$data = [
			'title'             => $title,
			'hook'              => isset( $c['hook'] ) ? trim( (string) $c['hook'] ) : '',
			'primary_keyword'   => isset( $c['primary_keyword'] ) ? substr( trim( (string) $c['primary_keyword'] ), 0, 255 ) : ( $title ? substr( $title, 0, 255 ) : null ),
			'intent'            => isset( $c['intent'] ) ? substr( trim( (string) $c['intent'] ), 0, 64 ) : null,
			'ymyl_risk'         => isset( $c['ymyl_risk'] ) ? substr( trim( (string) $c['ymyl_risk'] ), 0, 32 ) : null,
			'deliverable_type'  => isset( $c['deliverable_type'] ) ? substr( trim( (string) $c['deliverable_type'] ), 0, 64 ) : null,
			'source_urls_json'  => isset( $c['source_urls_json'] ) ? ( is_array( $c['source_urls_json'] ) ? wp_json_encode( $c['source_urls_json'] ) : (string) $c['source_urls_json'] ) : null,
			'origin_signal_id'  => isset( $c['origin_signal_id'] ) ? (int) $c['origin_signal_id'] : null,
			'score'             => isset( $c['score'] ) ? (float) $c['score'] : 0,
			'status'            => isset( $c['status'] ) && in_array( $c['status'], [ 'active', 'used', 'blocked' ], true ) ? $c['status'] : 'active',
			'used_at'           => null,
			'blocked_reason'    => null,
			'category'          => $category,
			'seed'              => isset( $c['seed'] ) ? trim( (string) $c['seed'] ) : $title,
		];
		$formats = [ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%f', '%s', '%s', '%s', '%s', '%s' ];
		$wpdb->insert( $table, $data, $formats );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Get candidates available for picking: status=active, (used_at IS NULL OR used_at older than X days).
	 *
	 * @param int $reuse_after_days Consider used_at older than this as pickable again (0 = never reuse used).
	 * @param int $limit
	 * @return array<int, array>
	 */
	public static function get_pickable_candidates( $reuse_after_days = 0, $limit = 50 ) {
		global $wpdb;
		$table = self::get_table();
		$reuse = max( 0, (int) $reuse_after_days );
		$limit = max( 1, min( 100, (int) $limit ) );
		$cols = 'id, title, hook, primary_keyword, intent, ymyl_risk, deliverable_type, source_urls_json, origin_signal_id, score, status, used_at, category, kind, source';
		if ( $reuse > 0 ) {
			$cut = gmdate( 'Y-m-d H:i:s', time() - $reuse * 86400 );
			$sql = $wpdb->prepare(
				"SELECT $cols FROM $table WHERE status = 'active' AND (used_at IS NULL OR used_at < %s) ORDER BY score DESC, used_at ASC, id ASC LIMIT %d",
				$cut,
				$limit
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT $cols FROM $table WHERE status = 'active' AND used_at IS NULL ORDER BY score DESC, id ASC LIMIT %d",
				$limit
			);
		}
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Mark candidate as used.
	 *
	 * @param int $id Topic id.
	 * @return bool
	 */
	public static function mark_used( $id ) {
		global $wpdb;
		$table = self::get_table();
		$now = current_time( 'mysql' );
		return (bool) $wpdb->update(
			$table,
			[ 'used_at' => $now, 'status' => 'used' ],
			[ 'id' => (int) $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Mark candidate as blocked.
	 *
	 * @param int    $id
	 * @param string $reason
	 * @return bool
	 */
	public static function mark_blocked( $id, $reason = '' ) {
		global $wpdb;
		$table = self::get_table();
		return (bool) $wpdb->update(
			$table,
			[ 'status' => 'blocked', 'blocked_reason' => substr( $reason, 0, 1000 ) ],
			[ 'id' => (int) $id ],
			[ '%s', '%s' ],
			[ '%d' ]
		);
	}

	/**
	 * Get recent used topic titles for similarity filtering (e.g. last N used).
	 *
	 * @param int $limit
	 * @return array<int, array{id: int, title: string}>
	 */
	public static function get_recent_used_titles( $limit = 50 ) {
		global $wpdb;
		$table = self::get_table();
		$limit = max( 1, min( 200, (int) $limit ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, title FROM $table WHERE status = 'used' AND used_at IS NOT NULL ORDER BY used_at DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	public static function get_by_id( $id ) {
		global $wpdb;
		$table = self::get_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
	}

	/**
	 * List for admin: all or by status.
	 *
	 * @param string|null $status active|used|blocked
	 * @param int         $limit
	 * @return array
	 */
	public static function get_all( $status = null, $limit = 200 ) {
		global $wpdb;
		$table = self::get_table();
		$sql = "SELECT id, title, seed, hook, primary_keyword, intent, ymyl_risk, deliverable_type, source_urls_json, origin_signal_id, score, status, used_at, blocked_reason, created_at, category FROM $table";
		$where = [];
		// Exclude empty candidates (no title and no seed) so the pool list is not cluttered with blank rows.
		$where[] = "( COALESCE(TRIM(title), '') != '' OR COALESCE(TRIM(seed), '') != '' )";
		if ( $status !== null && $status !== '' ) {
			$where[] = $wpdb->prepare( 'status = %s', $status );
		}
		if ( ! empty( $where ) ) {
			$sql .= ' WHERE ' . implode( ' AND ', $where );
		}
		$sql .= ' ORDER BY score DESC, id DESC';
		$limit = max( 1, min( 500, (int) $limit ) );
		$sql .= $wpdb->prepare( ' LIMIT %d', $limit );
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	/**
	 * Count candidates by status (default: active).
	 *
	 * @param string|null $status active|used|blocked or null for all.
	 * @return int
	 */
	public static function count_active( $status = 'active' ) {
		global $wpdb;
		$table = self::get_table();
		if ( $status === null || $status === '' ) {
			return (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = %s", $status ) );
	}

	/**
	 * Update topic candidate fields.
	 *
	 * @param int   $id   Topic id.
	 * @param array $data Keys: title, hook, primary_keyword, category, score, status, seed.
	 * @return bool
	 */
	public static function update( $id, array $data ) {
		global $wpdb;
		$table = self::get_table();
		$allowed = [ 'title', 'hook', 'primary_keyword', 'category', 'score', 'status', 'seed', 'blocked_reason' ];
		$update = [];
		$formats = [];
		foreach ( $allowed as $col ) {
			if ( ! array_key_exists( $col, $data ) ) {
				continue;
			}
			$v = $data[ $col ];
			if ( $col === 'score' ) {
				$update[ $col ] = (float) $v;
				$formats[] = '%f';
			} elseif ( in_array( $col, [ 'status', 'blocked_reason' ], true ) ) {
				$update[ $col ] = $col === 'status' ? ( in_array( $v, [ 'active', 'used', 'blocked' ], true ) ? $v : 'active' ) : substr( (string) $v, 0, 1000 );
				$formats[] = '%s';
			} else {
				$update[ $col ] = $v;
				$formats[] = '%s';
			}
		}
		if ( empty( $update ) ) {
			return false;
		}
		return (bool) $wpdb->update( $table, $update, [ 'id' => (int) $id ], $formats, [ '%d' ] );
	}

	public static function set_status( $id, $status ) {
		global $wpdb;
		$table = self::get_table();
		if ( ! in_array( $status, [ 'active', 'used', 'blocked' ], true ) ) {
			return false;
		}
		$data = [ 'status' => $status ];
		if ( $status === 'used' ) {
			$data['used_at'] = current_time( 'mysql' );
		}
		$formats = [ '%s' ];
		if ( isset( $data['used_at'] ) ) {
			$formats[] = '%s';
		}
		return (bool) $wpdb->update( $table, $data, [ 'id' => (int) $id ], $formats, [ '%d' ] );
	}

	/**
	 * Delete all used candidates from topic pool.
	 *
	 * @return int Number of deleted rows.
	 */
	public static function delete_used() {
		global $wpdb;
		$table = self::get_table();
		$wpdb->query( "DELETE FROM $table WHERE status = 'used'" );
		return (int) $wpdb->rows_affected;
	}
}
