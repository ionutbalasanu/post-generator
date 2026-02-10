<?php
namespace PG\PostsGenerator\Signals;

use PG\PostsGenerator\DB;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * CRUD for wp_pg_signal_sources.
 */
final class SignalSourcesRepository {

	public static function get_table() {
		return DB::get_table( 'signal_sources' );
	}

	/**
	 * @return array<int, array{id: int, url: string, enabled: int, weight: int, tags: string|null, last_fetch_at: string|null, last_status: string|null, last_error: string|null}>
	 */
	public static function get_all( $enabled_only = false ) {
		global $wpdb;
		$table = self::get_table();
		$sql = "SELECT id, url, enabled, weight, tags, last_fetch_at, last_status, last_error, created_at, updated_at FROM $table";
		if ( $enabled_only ) {
			$sql .= ' WHERE enabled = 1';
		}
		$sql .= ' ORDER BY weight DESC, id ASC';
		return $wpdb->get_results( $sql, ARRAY_A );
	}

	public static function get_by_id( $id ) {
		global $wpdb;
		$table = self::get_table();
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ), ARRAY_A );
	}

	public static function insert( $url, $enabled = 1, $weight = 100, $tags = '' ) {
		global $wpdb;
		$table = self::get_table();
		$wpdb->insert( $table, [
			'url'      => $url,
			'enabled'  => $enabled ? 1 : 0,
			'weight'   => (int) $weight,
			'tags'     => is_array( $tags ) ? wp_json_encode( $tags ) : (string) $tags,
		], [ '%s', '%d', '%d', '%s' ] );
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, array $data ) {
		global $wpdb;
		$table = self::get_table();
		$allowed = [ 'url', 'enabled', 'weight', 'tags', 'last_fetch_at', 'last_status', 'last_error' ];
		$update = [];
		$formats = [];
		foreach ( $allowed as $col ) {
			if ( array_key_exists( $col, $data ) ) {
				$update[ $col ] = $data[ $col ];
				$formats[] = in_array( $col, [ 'enabled', 'weight' ], true ) ? '%d' : '%s';
			}
		}
		if ( empty( $update ) ) {
			return false;
		}
		return $wpdb->update( $table, $update, [ 'id' => (int) $id ], $formats, [ '%d' ] );
	}

	public static function set_last_fetch( $id, $status, $error = null ) {
		return self::update( $id, [
			'last_fetch_at' => current_time( 'mysql' ),
			'last_status'   => $status,
			'last_error'    => $error,
		] );
	}

	/**
	 * Delete one source by id.
	 *
	 * @param int $id
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;
		$table = self::get_table();
		return (bool) $wpdb->delete( $table, [ 'id' => (int) $id ], [ '%d' ] );
	}

	/**
	 * Replace all sources with the given list of URLs. Disabled sources are removed; new URLs inserted as enabled.
	 *
	 * @param string[] $urls
	 * @return array{deleted: int, inserted: int}
	 */
	public static function replace_all( array $urls ) {
		global $wpdb;
		$table = self::get_table();
		$deleted = (int) $wpdb->query( "DELETE FROM $table" );
		$inserted = 0;
		foreach ( array_filter( array_map( 'trim', $urls ) ) as $url ) {
			if ( $url !== '' && strpos( $url, 'http' ) !== false ) {
				if ( strpos( $url, 'http' ) !== 0 ) {
					$url = 'https://' . $url;
				}
				self::insert( $url, 1, 100, '' );
				$inserted++;
			}
		}
		return [ 'deleted' => $deleted, 'inserted' => $inserted ];
	}

	/**
	 * Seed default sources if table is empty. Idempotent.
	 *
	 * @return int Number of rows inserted.
	 */
	public static function seed_defaults_if_empty() {
		global $wpdb;
		$table = self::get_table();
		$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" );
		if ( $count > 0 ) {
			return 0;
		}
		$defaults = self::get_default_urls();
		$inserted = 0;
		foreach ( $defaults as $url ) {
			if ( self::insert( $url, 1, 100, '' ) ) {
				$inserted++;
			}
		}
		return $inserted;
	}

	/**
	 * Default RSS/Atom URLs. Excludes broken endpoints (e.g. trends/trending/rss 404).
	 *
	 * @return string[]
	 */
	public static function get_default_urls() {
		return [
			'https://trends.google.com/trendingsearches/daily/rss?geo=RO',
			'https://news.google.com/rss?hl=ro&gl=RO&ceid=RO:ro',
			'https://www.profit.ro/rss',
			'https://rss.hotnews.ro',
			'https://www.reddit.com/r/Romania/.rss',
			'https://www.reddit.com/r/CasualRO/.rss',
		];
	}
}
