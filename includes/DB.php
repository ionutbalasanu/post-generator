<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DB {

	const PREFIX = 'pg_';
	const VERSION = 8;

	public static function get_table( $name ) {
		global $wpdb;
		return $wpdb->prefix . self::PREFIX . $name;
	}

	public static function maybe_install() {
		$option = 'pg_db_version';
		$current = get_option( $option, 0 );
		if ( (int) $current >= self::VERSION ) {
			return;
		}
		self::install();
		self::migrate();
		update_option( $option, self::VERSION );
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$topics = self::get_table( 'topics' );
		$sql_topics = "CREATE TABLE $topics (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			seed text,
			category varchar(64) NOT NULL DEFAULT '',
			title text,
			hook text,
			primary_keyword varchar(255) DEFAULT NULL,
			intent varchar(64) DEFAULT NULL,
			ymyl_risk varchar(32) DEFAULT NULL,
			deliverable_type varchar(64) DEFAULT NULL,
			source_urls_json longtext,
			origin_signal_id bigint(20) unsigned DEFAULT NULL,
			tags text,
			season varchar(32) DEFAULT NULL,
			format varchar(32) DEFAULT 'article',
			score float DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'active',
			last_used_at datetime DEFAULT NULL,
			used_at datetime DEFAULT NULL,
			blocked_reason text,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			kind varchar(16) NOT NULL DEFAULT 'seo',
			source varchar(32) NOT NULL DEFAULT 'manual',
			cluster_key varchar(64) DEFAULT NULL,
			expires_at datetime DEFAULT NULL,
			meta longtext DEFAULT NULL,
			PRIMARY KEY (id),
			KEY category (category),
			KEY status (status),
			KEY kind (kind),
			KEY source (source),
			KEY cluster_key (cluster_key),
			KEY expires_at (expires_at),
			KEY score (score),
			KEY used_at (used_at),
			KEY origin_signal_id (origin_signal_id)
		) $charset;";
		dbDelta( $sql_topics );

		$runs = self::get_table( 'runs' );
		$sql_runs = "CREATE TABLE $runs (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			topic_id bigint(20) unsigned DEFAULT NULL,
			custom_subject text,
			mode varchar(32) NOT NULL DEFAULT 'scheduled',
			status varchar(32) NOT NULL DEFAULT 'pending',
			step varchar(64) DEFAULT NULL,
			payload longtext,
			wp_post_id bigint(20) unsigned DEFAULT NULL,
			scheduled_at datetime DEFAULT NULL,
			tokens_in int(11) DEFAULT 0,
			tokens_out int(11) DEFAULT 0,
			cost_usd decimal(10,6) DEFAULT 0,
			error text,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY status (status),
			KEY scheduled_at (scheduled_at),
			KEY wp_post_id (wp_post_id)
		) $charset;";
		dbDelta( $sql_runs );

		$post_map = self::get_table( 'post_map' );
		$sql_post_map = "CREATE TABLE $post_map (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			run_id bigint(20) unsigned NOT NULL,
			wp_post_id bigint(20) unsigned NOT NULL,
			fb_post_id varchar(128) DEFAULT NULL,
			published_at datetime DEFAULT NULL,
			PRIMARY KEY (id),
			KEY run_id (run_id),
			KEY wp_post_id (wp_post_id)
		) $charset;";
		dbDelta( $sql_post_map );

		$voice = self::get_table( 'voice' );
		$sql_voice = "CREATE TABLE $voice (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			text text NOT NULL,
			tags varchar(255) DEFAULT NULL,
			weight int(11) NOT NULL DEFAULT 100,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id)
		) $charset;";
		dbDelta( $sql_voice );

		$analytics = self::get_table( 'analytics_daily' );
		$sql_analytics = "CREATE TABLE $analytics (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			date date NOT NULL,
			wp_post_id bigint(20) unsigned NOT NULL,
			pageviews int(11) NOT NULL DEFAULT 0,
			avg_engaged_seconds int(11) DEFAULT 0,
			fb_reach int(11) DEFAULT 0,
			fb_engagement int(11) DEFAULT 0,
			fb_clicks int(11) DEFAULT 0,
			PRIMARY KEY (id),
			UNIQUE KEY date_post (date, wp_post_id)
		) $charset;";
		dbDelta( $sql_analytics );

		$signal_sources = self::get_table( 'signal_sources' );
		$sql_signal_sources = "CREATE TABLE $signal_sources (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			url text NOT NULL,
			enabled tinyint(1) NOT NULL DEFAULT 1,
			weight int(11) NOT NULL DEFAULT 100,
			tags text,
			last_fetch_at datetime DEFAULT NULL,
			last_status varchar(32) DEFAULT NULL,
			last_error text,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY enabled (enabled)
		) $charset;";
		dbDelta( $sql_signal_sources );

		$signals = self::get_table( 'signals' );
		$sql_signals = "CREATE TABLE $signals (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_id bigint(20) unsigned DEFAULT NULL,
			source varchar(64) NOT NULL DEFAULT '',
			url varchar(512) NOT NULL DEFAULT '',
			title text,
			link text,
			published_at datetime DEFAULT NULL,
			fetched_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			hash varchar(64) NOT NULL,
			status varchar(16) NOT NULL DEFAULT 'new',
			reason text,
			meta longtext,
			related_urls_json longtext,
			raw_json longtext,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			UNIQUE KEY hash (hash),
			KEY published_at (published_at),
			KEY source (source),
			KEY status (status),
			KEY source_id (source_id)
		) $charset;";
		dbDelta( $sql_signals );

		$fingerprints = self::get_table( 'fingerprints' );
		$sql_fingerprints = "CREATE TABLE $fingerprints (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			wp_post_id bigint(20) unsigned DEFAULT NULL,
			run_id bigint(20) unsigned DEFAULT NULL,
			created_at datetime DEFAULT CURRENT_TIMESTAMP,
			simhash varchar(32) NOT NULL,
			title text DEFAULT NULL,
			fp_kind varchar(16) NOT NULL DEFAULT 'full',
			simhash64 bigint(20) unsigned DEFAULT NULL,
			len_words int(11) NOT NULL DEFAULT 0,
			lang varchar(8) NOT NULL DEFAULT 'ro',
			category_slug varchar(64) DEFAULT '',
			PRIMARY KEY (id),
			KEY fp_kind_simhash64 (fp_kind, simhash64),
			KEY run_id (run_id),
			KEY wp_post_id (wp_post_id),
			KEY created_at (created_at)
		) $charset;";
		dbDelta( $sql_fingerprints );

		update_option( 'pg_db_version', self::VERSION );
	}

	public static function migrate() {
		global $wpdb;
		$fingerprints = self::get_table( 'fingerprints' );
		$exists_fp = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $fingerprints ) );
		if ( $exists_fp === $fingerprints ) {
			$wpdb->query( "ALTER TABLE $fingerprints MODIFY COLUMN run_id bigint(20) unsigned NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE $fingerprints MODIFY COLUMN simhash varchar(32) NOT NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE $fingerprints MODIFY COLUMN title text NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			self::ensure_column( $fingerprints, 'fp_kind', "ALTER TABLE $fingerprints ADD COLUMN fp_kind varchar(16) NOT NULL DEFAULT 'full'" );
			self::ensure_column( $fingerprints, 'simhash64', "ALTER TABLE $fingerprints ADD COLUMN simhash64 bigint(20) unsigned DEFAULT NULL" );
			self::ensure_column( $fingerprints, 'len_words', "ALTER TABLE $fingerprints ADD COLUMN len_words int(11) NOT NULL DEFAULT 0" );
			self::ensure_column( $fingerprints, 'lang', "ALTER TABLE $fingerprints ADD COLUMN lang varchar(8) NOT NULL DEFAULT 'ro'" );
			self::ensure_column( $fingerprints, 'category_slug', "ALTER TABLE $fingerprints ADD COLUMN category_slug varchar(64) DEFAULT ''" );
			self::ensure_index(  $fingerprints, 'fp_kind_simhash64', "ALTER TABLE $fingerprints ADD KEY fp_kind_simhash64 (fp_kind, simhash64)" );
			self::ensure_index(  $fingerprints, 'run_id', "ALTER TABLE $fingerprints ADD KEY run_id (run_id)" );
			self::ensure_index(  $fingerprints, 'wp_post_id', "ALTER TABLE $fingerprints ADD KEY wp_post_id (wp_post_id)" );
			self::ensure_index(  $fingerprints, 'created_at', "ALTER TABLE $fingerprints ADD KEY created_at (created_at)" );
		}

		$topics = self::get_table( 'topics' );
		$exists_topics = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $topics ) );
		if ( $exists_topics !== $topics ) {
			return;
		}
		self::ensure_column( $topics, 'kind', "ALTER TABLE $topics ADD COLUMN kind varchar(16) NOT NULL DEFAULT 'seo'" );
		self::ensure_column( $topics, 'source', "ALTER TABLE $topics ADD COLUMN source varchar(32) NOT NULL DEFAULT 'legacy'" );
		self::ensure_column( $topics, 'cluster_key', "ALTER TABLE $topics ADD COLUMN cluster_key varchar(64) DEFAULT NULL" );
		self::ensure_column( $topics, 'expires_at', "ALTER TABLE $topics ADD COLUMN expires_at datetime DEFAULT NULL" );
		self::ensure_column( $topics, 'meta', "ALTER TABLE $topics ADD COLUMN meta longtext DEFAULT NULL" );
		self::ensure_index( $topics, 'kind', "ALTER TABLE $topics ADD KEY kind (kind)" );
		self::ensure_index( $topics, 'source', "ALTER TABLE $topics ADD KEY source (source)" );
		self::ensure_index( $topics, 'cluster_key', "ALTER TABLE $topics ADD KEY cluster_key (cluster_key)" );
		self::ensure_index( $topics, 'expires_at', "ALTER TABLE $topics ADD KEY expires_at (expires_at)" );

		// Backfill existing rows: kind/source where empty; cluster_key where NULL (idempotent).
		$wpdb->query( "UPDATE $topics SET kind = 'seo' WHERE kind = '' OR kind IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE $topics SET source = 'legacy' WHERE source = '' OR source IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT id, seed, category, kind FROM $topics WHERE cluster_key IS NULL OR cluster_key = ''", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $rows ) ) {
			$normalized = function( $s ) {
				$s = trim( (string) $s );
				$s = mb_strtolower( $s );
				if ( function_exists( 'remove_accents' ) ) {
					$s = remove_accents( $s );
				}
				return preg_replace( '/\s+/', ' ', $s );
			};
			foreach ( $rows as $r ) {
				$k = isset( $r['kind'] ) && $r['kind'] !== '' ? $r['kind'] : 'seo';
				$c = isset( $r['category'] ) ? $r['category'] : '';
				$seed_n = $normalized( $r['seed'] ?? '' );
				$cluster_key = md5( $seed_n . '|' . $c . '|' . $k );
				$wpdb->update( $topics, [ 'cluster_key' => $cluster_key ], [ 'id' => (int) $r['id'] ], [ '%s' ], [ '%d' ] );
			}
		}
		// Legacy candidates: ensure meta contains topic_spec (heuristic) where meta is null/empty.
		$legacy = $wpdb->get_results( "SELECT id, seed, category FROM $topics WHERE (meta IS NULL OR meta = '' OR meta = '{}') AND source IN ('legacy','manual')", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! empty( $legacy ) ) {
			foreach ( $legacy as $r ) {
				$seed = $r['seed'] ?? '';
				$cat = $r['category'] ?? \PG\PostsGenerator\Settings::get( 'pg_category_fallback', 'actualitate' );
				$topic_spec = [
					'primary_keyword' => $seed,
					'kind' => 'seo',
					'stake' => 'Timp și rezultate slabe fără pași concreți.',
					'promise' => 'Ghid practic aplicabil.',
					'deliverable_type' => 'checklist',
					'deliverable_items' => [],
					'must_include_sections' => [ 'Verdict rapid', 'Pași', 'Când NU funcționează', 'Greșeli frecvente' ],
					'do_not_cover' => [],
					'title_options' => [ $seed ],
					'category_suggested' => $cat,
					'score_hint' => 50,
				];
				$meta = wp_json_encode( [ 'topic_spec' => $topic_spec, 'signals_refs' => [] ] );
				$wpdb->update( $topics, [ 'meta' => $meta ], [ 'id' => (int) $r['id'] ], [ '%s' ], [ '%d' ] );
			}
		}
		// Signals table: add reason, meta, source_url if missing (idempotent).
		$sig = self::get_table( 'signals' );
		$exists_sig = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sig ) );
		if ( $exists_sig === $sig ) {
			self::ensure_column( $sig, 'reason', "ALTER TABLE $sig ADD COLUMN reason text" );
			self::ensure_column( $sig, 'meta', "ALTER TABLE $sig ADD COLUMN meta longtext" );
			self::ensure_index( $sig, 'status', "ALTER TABLE $sig ADD KEY status (status)" );
			self::ensure_column( $sig, 'source_id', "ALTER TABLE $sig ADD COLUMN source_id bigint(20) unsigned DEFAULT NULL AFTER id" );
			self::ensure_column( $sig, 'related_urls_json', "ALTER TABLE $sig ADD COLUMN related_urls_json longtext" );
			self::ensure_column( $sig, 'raw_json', "ALTER TABLE $sig ADD COLUMN raw_json longtext" );
			self::ensure_column( $sig, 'created_at', "ALTER TABLE $sig ADD COLUMN created_at datetime DEFAULT CURRENT_TIMESTAMP" );
			self::ensure_index( $sig, 'source_id', "ALTER TABLE $sig ADD KEY source_id (source_id)" );
		}

		// V8: signal_sources table (create if missing).
		$t_sources = self::get_table( 'signal_sources' );
		$exists_sources = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_sources ) );
		if ( $exists_sources !== $t_sources ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$charset = $wpdb->get_charset_collate();
			$sql = "CREATE TABLE $t_sources (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				url text NOT NULL,
				enabled tinyint(1) NOT NULL DEFAULT 1,
				weight int(11) NOT NULL DEFAULT 100,
				tags text,
				last_fetch_at datetime DEFAULT NULL,
				last_status varchar(32) DEFAULT NULL,
				last_error text,
				created_at datetime DEFAULT CURRENT_TIMESTAMP,
				updated_at datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				PRIMARY KEY (id),
				KEY enabled (enabled)
			) $charset;";
			dbDelta( $sql );
		}

		// V8: topics pool columns.
		$topics = self::get_table( 'topics' );
		$exists_topics = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $topics ) );
		if ( $exists_topics === $topics ) {
			self::ensure_column( $topics, 'title', "ALTER TABLE $topics ADD COLUMN title text AFTER category" );
			self::ensure_column( $topics, 'hook', "ALTER TABLE $topics ADD COLUMN hook text" );
			self::ensure_column( $topics, 'primary_keyword', "ALTER TABLE $topics ADD COLUMN primary_keyword varchar(255) DEFAULT NULL" );
			self::ensure_column( $topics, 'intent', "ALTER TABLE $topics ADD COLUMN intent varchar(64) DEFAULT NULL" );
			self::ensure_column( $topics, 'ymyl_risk', "ALTER TABLE $topics ADD COLUMN ymyl_risk varchar(32) DEFAULT NULL" );
			self::ensure_column( $topics, 'deliverable_type', "ALTER TABLE $topics ADD COLUMN deliverable_type varchar(64) DEFAULT NULL" );
			self::ensure_column( $topics, 'source_urls_json', "ALTER TABLE $topics ADD COLUMN source_urls_json longtext" );
			self::ensure_column( $topics, 'origin_signal_id', "ALTER TABLE $topics ADD COLUMN origin_signal_id bigint(20) unsigned DEFAULT NULL" );
			self::ensure_column( $topics, 'used_at', "ALTER TABLE $topics ADD COLUMN used_at datetime DEFAULT NULL" );
			self::ensure_column( $topics, 'blocked_reason', "ALTER TABLE $topics ADD COLUMN blocked_reason text" );
			self::ensure_index( $topics, 'score', "ALTER TABLE $topics ADD KEY score (score)" );
			self::ensure_index( $topics, 'used_at', "ALTER TABLE $topics ADD KEY used_at (used_at)" );
			self::ensure_index( $topics, 'origin_signal_id', "ALTER TABLE $topics ADD KEY origin_signal_id (origin_signal_id)" );
		}
	}

	private static function ensure_column( $table, $column, $sql ) {
		global $wpdb;
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `$table` LIKE %s", $column ) );
		if ( empty( $exists ) ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}
	
	private static function ensure_index( $table, $index, $sql ) {
		global $wpdb;
		$exists = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `$table` WHERE Key_name=%s", $index ) );
		if ( empty( $exists ) ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Ensure all tables exist (signals, signal_sources, topics, etc.). Call on init and at start of signal fetch.
	 */
	public static function ensure_schema() {
		self::maybe_install();
	}
}

