<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TopicBank {

	public static function ensure_categories_exist() {
		$slugs = Settings::get( 'categories', [] );
		foreach ( $slugs as $slug ) {
			$term = get_term_by( 'slug', $slug, 'category' );
			if ( ! $term ) {
				wp_insert_term( $slug, 'category', [ 'slug' => $slug ] );
			}
		}
	}

	public static function seed_from_assets_if_empty() {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		if ( $count > 0 ) {
			return;
		}
		self::seed_from_assets_merge();
	}

	/**
	 * Import default topics from assets/default-topics.json. Inserts only topics that don't already exist (same seed).
	 * Call this when user clicks "Importă subiecte implicite" so it always does something useful.
	 *
	 * @return int Number of topics inserted.
	 */
	public static function seed_from_assets_merge() {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$path = PG_POSTS_GENERATOR_PATH . 'assets/default-topics.json';
		if ( ! file_exists( $path ) ) {
			return 0;
		}
		$json = file_get_contents( $path );
		$data = json_decode( $json, true );
		if ( empty( $data['topics'] ) || ! is_array( $data['topics'] ) ) {
			return 0;
		}
		$categories = Settings::get( 'categories', [] );
		if ( empty( $categories ) ) {
			$categories = [ 'curatenie', 'organizare', 'retete', 'gradinarit' ];
		}
		$inserted = 0;
		foreach ( $data['topics'] as $i => $t ) {
			$seed = is_string( $t ) ? $t : ( $t['seed'] ?? $t['title'] ?? '' );
			if ( empty( $seed ) ) {
				continue;
			}
			$exists = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT 1 FROM $table WHERE seed = %s LIMIT 1",
				$seed
			) );
			if ( $exists ) {
				continue;
			}
			$category = isset( $t['category'] ) ? $t['category'] : ( $categories[ $i % count( $categories ) ] ?? 'curatenie' );
			if ( ! in_array( $category, $categories, true ) ) {
				$category = $categories[0];
			}
			$tags = isset( $t['tags'] ) ? ( is_array( $t['tags'] ) ? implode( ',', $t['tags'] ) : $t['tags'] ) : '';
			$wpdb->insert(
				$table,
				[
					'seed'     => $seed,
					'category' => $category,
					'tags'     => $tags,
					'season'   => $t['season'] ?? null,
					'format'   => $t['format'] ?? 'article',
					'score'    => isset( $t['score'] ) ? (int) $t['score'] : 0,
					'status'   => 'active',
				],
				[ '%s', '%s', '%s', '%s', '%s', '%d', '%s' ]
			);
			if ( $wpdb->insert_id ) {
				$inserted++;
			}
		}
		return $inserted;
	}

	/**
	 * Pick a topic for a time slot. Optional $kind filters to seo|social; respects expires_at.
	 *
	 * @param string   $category          Category slug.
	 * @param string   $date              Date (Y-m-d).
	 * @param int[]    $exclude_topic_ids IDs to exclude (e.g. already used today).
	 * @param string|null $kind           Optional: 'seo' or 'social' to filter by kind.
	 * @return object|null Row with id, seed, category, tags, format, kind, source, meta, cluster_key, expires_at.
	 */
	public static function pick_topic_for_slot( $category, $date, $exclude_topic_ids = [], $kind = null ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$exclude_topic_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $exclude_topic_ids ) ) ) );
		$exclude_sql = '';
		if ( ! empty( $exclude_topic_ids ) ) {
			$exclude_sql = ' AND id NOT IN (' . implode( ',', $exclude_topic_ids ) . ')';
		}
		$kind_sql = '';
		if ( $kind !== null && $kind !== '' ) {
			$kind_sql = $wpdb->prepare( ' AND kind = %s', $kind );
		}
		$cols = 'id, seed, category, tags, format, kind, source, meta, cluster_key, expires_at';
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT $cols FROM $table WHERE status = 'active' AND (expires_at IS NULL OR expires_at > NOW()) AND (category = %s OR category = '') $exclude_sql $kind_sql ORDER BY score DESC, last_used_at ASC, RAND() LIMIT 1",
			$category
		), ARRAY_A );
		if ( ! $row ) {
			$fallback_exclude = $exclude_sql ? ' AND id NOT IN (' . implode( ',', $exclude_topic_ids ) . ')' : '';
			$row = $wpdb->get_row( "SELECT $cols FROM $table WHERE status = 'active' AND (expires_at IS NULL OR expires_at > NOW()) $fallback_exclude $kind_sql ORDER BY score DESC, last_used_at ASC, RAND() LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		if ( ! $row ) {
			$row = $wpdb->get_row( "SELECT $cols FROM $table WHERE status = 'active' $exclude_sql ORDER BY score DESC, last_used_at ASC, RAND() LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $row ? (object) $row : null;
	}

	public static function mark_used( $topic_id ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$wpdb->update( $table, [ 'last_used_at' => current_time( 'mysql' ) ], [ 'id' => $topic_id ], [ '%s' ], [ '%d' ] );
	}

	public static function get_all( $status = null ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$sql = "SELECT * FROM $table";
		if ( $status !== null ) {
			$sql .= $wpdb->prepare( ' WHERE status = %s', $status );
		}
		$sql .= ' ORDER BY id DESC';
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	public static function get_by_id( $id ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
	}

	public static function set_status( $id, $status ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		return $wpdb->update( $table, [ 'status' => $status ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
	}

	/**
	 * Insert a topic. Optional $extra can contain: kind, source, cluster_key, expires_at, meta, score.
	 *
	 * @param string     $seed    Topic seed text.
	 * @param string     $category Category slug.
	 * @param string     $tags    Tags (comma or empty).
	 * @param string     $format  Format (default article).
	 * @param array|null $extra   Optional: kind, source, cluster_key, expires_at, meta, score.
	 * @return int Insert id.
	 */
	public static function insert( $seed, $category, $tags = '', $format = 'article', $extra = null ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$data = [
			'seed'     => $seed,
			'category' => $category,
			'tags'     => $tags,
			'format'   => $format,
			'status'   => 'active',
		];
		$formats = [ '%s', '%s', '%s', '%s', '%s' ];
		if ( is_array( $extra ) ) {
			$allowed_extra = [ 'kind' => 'seo', 'source' => 'manual', 'cluster_key' => null, 'expires_at' => null, 'meta' => null, 'score' => 0 ];
			foreach ( $allowed_extra as $key => $default ) {
				if ( array_key_exists( $key, $extra ) ) {
					$data[ $key ] = $extra[ $key ] ?? $default;
					$formats[] = in_array( $key, [ 'score' ], true ) ? '%d' : '%s';
				}
			}
		}
		$wpdb->insert( $table, $data, $formats );
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, $data ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$allowed = [ 'seed', 'category', 'tags', 'season', 'format', 'score', 'status', 'kind', 'source', 'cluster_key', 'expires_at', 'meta' ];
		$update = [];
		$formats = [];
		foreach ( $allowed as $col ) {
			if ( array_key_exists( $col, $data ) ) {
				$update[ $col ] = $data[ $col ];
				$formats[] = in_array( $col, [ 'score' ], true ) ? '%d' : '%s';
			}
		}
		if ( empty( $update ) ) {
			return false;
		}
		return $wpdb->update( $table, $update, [ 'id' => $id ], $formats, [ '%d' ] );
	}

	/**
	 * Upsert a candidate topic by cluster_key. If exists (same cluster_key, status != blocked): update score (max), merge meta, update expires_at (max). Else insert.
	 *
	 * @param array $c Keys: seed, category, kind, source, cluster_key (optional), expires_at, meta (array or JSON string), score.
	 * @return array{id: int, created: bool} Topic id and whether a new row was created.
	 */
	public static function upsert_candidate( array $c ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$seed = isset( $c['seed'] ) ? trim( preg_replace( '/\s+/', ' ', (string) $c['seed'] ) ) : '';
		if ( $seed === '' ) {
			return [ 'id' => 0, 'created' => false ];
		}
		$category = isset( $c['category'] ) ? sanitize_title( (string) $c['category'] ) : '';
		$kind = isset( $c['kind'] ) && in_array( $c['kind'], [ 'seo', 'social' ], true ) ? $c['kind'] : 'seo';
		$source = isset( $c['source'] ) ? sanitize_text_field( (string) $c['source'] ) : 'manual';
		$cluster_key = isset( $c['cluster_key'] ) && (string) $c['cluster_key'] !== '' ? (string) $c['cluster_key'] : null;
		if ( $cluster_key === null ) {
			$normalized = function( $s ) {
				$s = trim( (string) $s );
				$s = mb_strtolower( $s );
				if ( function_exists( 'remove_accents' ) ) {
					$s = remove_accents( $s );
				}
				return preg_replace( '/\s+/', ' ', $s );
			};
			$cluster_key = md5( $normalized( $seed ) . '|' . $category . '|' . $kind );
		}
		$expires_at = isset( $c['expires_at'] ) ? (string) $c['expires_at'] : null;
		$meta = isset( $c['meta'] ) ? ( is_array( $c['meta'] ) ? wp_json_encode( $c['meta'] ) : (string) $c['meta'] ) : null;
		$score = isset( $c['score'] ) ? max( 0, min( 100, (int) $c['score'] ) ) : 50;

		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, score, meta, expires_at, source FROM $table WHERE cluster_key = %s AND status != 'blocked' LIMIT 1",
			$cluster_key
		), ARRAY_A );

		if ( $existing ) {
			$id = (int) $existing['id'];
			$new_score = max( (int) $existing['score'], $score );
			$old_meta = isset( $existing['meta'] ) && $existing['meta'] !== '' ? json_decode( $existing['meta'], true ) : [];
			$new_meta = is_array( $old_meta ) ? array_merge( $old_meta, is_array( $c['meta'] ?? [] ) ? $c['meta'] : [] ) : ( $c['meta'] ?? [] );
			$new_expires = $expires_at;
			if ( isset( $existing['expires_at'] ) && $existing['expires_at'] !== null && $existing['expires_at'] !== '' ) {
				if ( $new_expires !== null && $new_expires !== '' && strtotime( $new_expires ) < strtotime( $existing['expires_at'] ) ) {
					$new_expires = $existing['expires_at'];
				} elseif ( $new_expires === null || $new_expires === '' ) {
					$new_expires = $existing['expires_at'];
				}
			}
			$wpdb->update(
				$table,
				[
					'score'      => $new_score,
					'meta'       => is_array( $new_meta ) ? wp_json_encode( $new_meta ) : (string) $new_meta,
					'expires_at' => $new_expires,
				],
				[ 'id' => $id ],
				[ '%d', '%s', '%s' ],
				[ '%d' ]
			);
			return [ 'id' => $id, 'created' => false ];
		}

		$tags = isset( $c['tags'] ) ? ( is_array( $c['tags'] ) ? implode( ',', $c['tags'] ) : (string) $c['tags'] ) : '';
		$format = isset( $c['format'] ) ? (string) $c['format'] : 'article';
		$id = self::insert( $seed, $category, $tags, $format, [
			'kind'        => $kind,
			'source'      => $source,
			'cluster_key' => $cluster_key,
			'expires_at'  => $expires_at,
			'meta'        => $meta,
			'score'       => $score,
		] );
		return [ 'id' => $id, 'created' => $id > 0 ];
	}

	/**
	 * Count active topics (optionally by kind), respecting expires_at.
	 *
	 * @param string|null $kind Optional: 'seo' or 'social'.
	 * @return int
	 */
	public static function count_active( $kind = null ) {
		global $wpdb;
		$table = DB::get_table( 'topics' );
		$sql = "SELECT COUNT(*) FROM $table WHERE status = 'active' AND (expires_at IS NULL OR expires_at > NOW())";
		if ( $kind !== null && $kind !== '' ) {
			$sql .= $wpdb->prepare( ' AND kind = %s', $kind );
		}
		return (int) $wpdb->get_var( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
