<?php
namespace PG\PostsGenerator;

use PG\PostsGenerator\Signals\SignalSourcesRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches RSS/Atom feeds from configured signal sources and upserts into wp_pg_signals.
 * Tables are ensured before any write. Per-source 404/502 are logged and skipped; job continues.
 */
final class SignalFetcher {

	const USER_AGENT = 'PostsGenerator/1.0 (WordPress; RSS Harvester)';
	const LOCK_TRANSIENT = 'pg_signal_fetch_lock';
	const LOCK_TTL = 300;

	/**
	 * Fetch all configured sources and upsert items by hash.
	 *
	 * @return array{inserted: int, updated: int, skipped: int, errors: string[]}
	 */
	public static function fetch_all() {
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			Logger::log( 0, 'signal_fetch', 'Skip: fetch already in progress (lock)', 'info' );
			return [ 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [ 'Lock active' ] ];
		}
		set_transient( self::LOCK_TRANSIENT, '1', self::LOCK_TTL );

		DB::ensure_schema();

		$sources = self::get_sources_to_fetch();
		$max_per_source = max( 5, (int) Settings::get( 'pg_signal_max_items_per_source', 50 ) );
		$inserted = 0;
		$updated = 0;
		$skipped = 0;
		$errors = [];

		foreach ( $sources as $source_row ) {
			$feed_url = is_array( $source_row ) ? ( $source_row['url'] ?? '' ) : (string) $source_row;
			$feed_url = trim( $feed_url );
			if ( $feed_url === '' ) {
				continue;
			}
			if ( strpos( $feed_url, 'http' ) !== 0 ) {
				$feed_url = 'https://' . $feed_url;
			}
			$source_id = is_array( $source_row ) ? ( (int) ( $source_row['id'] ?? 0 ) ) : 0;
			$source_label = self::source_label( $feed_url );

			$response = wp_remote_get( $feed_url, [
				'timeout'     => 30,
				'user-agent'  => self::USER_AGENT,
				'headers'     => [
					'Accept' => 'application/xml, text/xml, application/atom+xml, */*',
				],
				'redirection' => 5,
			] );

			if ( is_wp_error( $response ) ) {
				$errors[] = $source_label . ': ' . $response->get_error_message();
				Logger::log( 0, 'signal_fetch', "Feed error: $source_label " . $response->get_error_message(), 'warning' );
				if ( $source_id ) {
					SignalSourcesRepository::set_last_fetch( $source_id, 'error', $response->get_error_message() );
				}
				continue;
			}
			$code = wp_remote_retrieve_response_code( $response );
			if ( $code < 200 || $code >= 300 ) {
				$errors[] = $source_label . ': HTTP ' . $code;
				if ( $source_id ) {
					SignalSourcesRepository::set_last_fetch( $source_id, 'http_' . $code, 'HTTP ' . $code );
				}
				Logger::log( 0, 'signal_fetch', "Source $source_label HTTP $code (skipped, job continues)", 'warning' );
				continue;
			}
			$body = wp_remote_retrieve_body( $response );
			if ( $body === '' ) {
				$errors[] = $source_label . ': empty body';
				if ( $source_id ) {
					SignalSourcesRepository::set_last_fetch( $source_id, 'empty', 'Empty body' );
				}
				continue;
			}

			if ( $source_id ) {
				SignalSourcesRepository::set_last_fetch( $source_id, 'ok', null );
			}

			$items = self::parse_feed( $body, $feed_url, $source_label, $source_id );
			$count = 0;
			foreach ( array_slice( $items, 0, $max_per_source ) as $item ) {
				$item['source_id'] = $source_id;
				$res = self::upsert_signal( $item );
				if ( $res === 'inserted' ) {
					$inserted++;
				} elseif ( $res === 'updated' ) {
					$updated++;
				} else {
					$skipped++;
				}
				$count++;
			}
			Logger::log( 0, 'signal_fetch', "Source $source_label: " . count( $items ) . " items, processed $count", 'info' );
		}

		delete_transient( self::LOCK_TRANSIENT );
		$err_count = count( $errors );
		Logger::log( 0, 'signal_fetch', "Done inserted=$inserted updated=$updated skipped=$skipped errors=$err_count" . ( $err_count ? ' [' . implode( '; ', $errors ) . ']' : '' ), 'info' );
		return [ 'inserted' => $inserted, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors ];
	}

	/**
	 * Sources to fetch: from wp_pg_signal_sources (enabled) or fallback to Settings. Excludes known broken URLs.
	 *
	 * @return array<int, array{id?: int, url: string}|string>
	 */
	private static function get_sources_to_fetch() {
		$from_table = SignalSourcesRepository::get_all( true );
		if ( ! empty( $from_table ) ) {
			return $from_table;
		}
		$from_settings = Settings::get( 'pg_signal_sources', [] );
		if ( ! is_array( $from_settings ) ) {
			$from_settings = array_filter( array_map( 'trim', explode( "\n", is_string( $from_settings ) ? $from_settings : '' ) ) );
		}
		$broken = [ 'trends.google.com/trending/rss', 'trends/trending/rss' ];
		$out = [];
		foreach ( $from_settings as $url ) {
			$url = trim( (string) $url );
			if ( $url === '' ) {
				continue;
			}
			$skip = false;
			foreach ( $broken as $b ) {
				if ( strpos( $url, $b ) !== false ) {
					$skip = true;
					break;
				}
			}
			if ( ! $skip ) {
				$out[] = [ 'url' => $url ];
			}
		}
		return $out;
	}

	private static function source_label( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return $host ?: preg_replace( '/^https?:\/\//', '', substr( $url, 0, 40 ) );
	}

	/**
	 * Parse RSS or Atom XML into array of items with keys: source, url, title, link, published_at, related_urls, raw_json (optional).
	 *
	 * @param string   $body         Raw XML.
	 * @param string   $feed_url     Feed URL.
	 * @param string   $source_label Label for source.
	 * @param int      $source_id    Optional source_id from wp_pg_signal_sources.
	 * @return array<int, array{source: string, url: string, title: string, link: string, published_at: string|null, related_urls?: string[], raw_json?: string}>
	 */
	private static function parse_feed( $body, $feed_url, $source_label, $source_id = 0 ) {
		$items = [];
		libxml_use_internal_errors( true );
		$xml = @simplexml_load_string( $body );
		if ( $xml === false ) {
			libxml_clear_errors();
			return $items;
		}
		$xml->registerXPathNamespace( 'atom', 'http://www.w3.org/2005/Atom' );
		$xml->registerXPathNamespace( 'media', 'http://search.yahoo.com/mrss/' );
		$xml->registerXPathNamespace( 'dc', 'http://purl.org/dc/elements/1.1/' );

		$entries = $xml->xpath( '//item' );
		if ( empty( $entries ) ) {
			$entries = $xml->xpath( '//atom:entry' );
		}
		if ( empty( $entries ) ) {
			$entries = $xml->xpath( '//entry' );
		}

		foreach ( $entries as $entry ) {
			$title = Text::normalize_utf8( self::text_from_node( $entry, [ 'title', 'atom:title' ] ) );
			$link  = Text::normalize_utf8( self::link_from_entry( $entry ) );
			if ( $title === '' && $link === '' ) {
				continue;
			}
			if ( $title === '' ) {
				$title = Text::normalize_utf8( substr( strip_tags( (string) $entry ), 0, 200 ) );
			}
			$pub = self::published_from_entry( $entry );
			$desc = Text::normalize_utf8( self::text_from_node( $entry, [ 'description', 'content', 'atom:content', 'atom:summary' ] ) );
			if ( $desc === '' && isset( $entry->children( 'http://purl.org/rss/1.0/modules/content/' )->encoded ) ) {
				$desc = Text::normalize_utf8( (string) $entry->children( 'http://purl.org/rss/1.0/modules/content/' )->encoded );
			}
			$related_urls = self::extract_related_urls( $desc, $link );
			$row = [
				'source'        => Text::normalize_utf8( $source_label ),
				'url'           => Text::normalize_utf8( $feed_url ),
				'title'         => $title,
				'link'          => $link,
				'published_at'  => $pub,
				'related_urls'  => $related_urls,
			];
			if ( $source_id ) {
				$row['source_id'] = $source_id;
			}
			$items[] = $row;
		}
		libxml_clear_errors();
		return $items;
	}

	/**
	 * Extract related URLs from HTML description (e.g. Google Trends daily RSS item links).
	 *
	 * @param string $html_content Description or content with possible <a href="...">.
	 * @param string $exclude_url  Main item URL to exclude from related.
	 * @return string[]
	 */
	private static function extract_related_urls( $html_content, $exclude_url ) {
		if ( $html_content === '' || strpos( $html_content, 'href=' ) === false ) {
			return [];
		}
		$out = [];
		$exclude = strtolower( trim( $exclude_url ) );
		if ( preg_match_all( '/<a\s[^>]*href\s*=\s*["\']([^"\']+)["\'][^>]*>/i', $html_content, $m ) ) {
			foreach ( $m[1] as $href ) {
				$href = trim( $href );
				if ( $href === '' || strpos( $href, '#' ) === 0 ) {
					continue;
				}
				$norm = strtolower( $href );
				if ( $norm !== $exclude && filter_var( $href, FILTER_VALIDATE_URL ) ) {
					$out[] = $href;
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	private static function text_from_node( \SimpleXMLElement $node, array $names ) {
		foreach ( $names as $name ) {
			$ns = null;
			if ( strpos( $name, ':' ) !== false ) {
				list( $ns, $name ) = explode( ':', $name, 2 );
			}
			$child = $ns ? $node->children( $ns, true )->{$name} : $node->{$name};
			if ( $child !== null && (string) $child !== '' ) {
				return trim( (string) $child );
			}
		}
		return '';
	}

	private static function link_from_entry( \SimpleXMLElement $entry ) {
		// Atom: prefer rel="alternate" then first link
		$links = $entry->xpath( 'atom:link[@rel="alternate"][@href]' );
		if ( empty( $links ) ) {
			$links = $entry->xpath( 'atom:link[@href]' );
		}
		if ( empty( $links ) ) {
			$links = $entry->xpath( 'link[@href]' );
		}
		if ( ! empty( $links ) ) {
			$href = (string) $links[0]['href'];
			if ( $href !== '' ) {
				return trim( $href );
			}
		}
		// RSS: link element
		$link = isset( $entry->link ) ? (string) $entry->link : '';
		if ( $link !== '' ) {
			return trim( $link );
		}
		// Atom: id as URL when it looks like one
		$id = isset( $entry->id ) ? trim( (string) $entry->id ) : '';
		if ( $id !== '' && ( strpos( $id, 'http://' ) === 0 || strpos( $id, 'https://' ) === 0 ) ) {
			return $id;
		}
		return '';
	}

	private static function published_from_entry( \SimpleXMLElement $entry ) {
		$raw = (string) ( $entry->pubDate ?? $entry->published ?? $entry->updated ?? $entry->{'dc:date'} ?? '' );
		if ( $raw === '' ) {
			return null;
		}
		$ts = strtotime( $raw );
		if ( $ts === false ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * Normalize URL for hashing: lowercase, no fragment.
	 *
	 * @param string $url
	 * @return string
	 */
	private static function normalize_url_for_hash( $url ) {
		$url = trim( (string) $url );
		if ( $url === '' ) {
			return '';
		}
		$pos = strpos( $url, '#' );
		if ( $pos !== false ) {
			$url = substr( $url, 0, $pos );
		}
		return strtolower( $url );
	}

	/**
	 * Upsert one signal by hash. Returns 'inserted', 'updated', or 'skipped'.
	 * Hash = sha1(lower(title)|normalized_link|published_or_empty). Stores source_id, related_urls_json, raw_json.
	 *
	 * @param array $item source, url, title, link, published_at, source_id?, related_urls?, raw_json?
	 * @return string
	 */
	private static function upsert_signal( array $item ) {
		global $wpdb;
		$table = DB::get_table( 'signals' );
		$link  = isset( $item['link'] ) ? trim( (string) $item['link'] ) : '';
		$title = isset( $item['title'] ) ? trim( Text::normalize_utf8( (string) $item['title'] ) ) : '';
		$link  = Text::normalize_utf8( $link );
		if ( Text::has_replacement_char( $title ) || Text::has_replacement_char( $link ) ) {
			Logger::log( 0, 'signal_fetch', 'replacement_char_detected in signal title/link', 'warning' );
		}
		$pub   = ! empty( $item['published_at'] ) ? $item['published_at'] : '';
		$norm  = self::normalize_url_for_hash( $link );
		$hash  = hash( 'sha1', mb_strtolower( $title ) . '|' . $norm . '|' . $pub );

		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, fetched_at FROM $table WHERE hash = %s",
			$hash
		), ARRAY_A );

		$now      = current_time( 'mysql' );
		$published = $pub ?: null;
		$source   = isset( $item['source'] ) ? substr( Text::normalize_utf8( (string) $item['source'] ), 0, 64 ) : '';
		$feed_url = isset( $item['url'] ) ? substr( Text::normalize_utf8( (string) $item['url'] ), 0, 512 ) : '';
		$source_id = isset( $item['source_id'] ) ? (int) $item['source_id'] : null;
		$related  = isset( $item['related_urls'] ) && is_array( $item['related_urls'] )
			? wp_json_encode( array_slice( $item['related_urls'], 0, 50 ) )
			: null;
		$raw_json = isset( $item['raw_json'] ) ? $item['raw_json'] : null;

		$update_data = [
			'fetched_at'        => $now,
			'title'             => $title,
			'link'              => substr( $link, 0, 1024 ),
			'published_at'      => $published,
			'related_urls_json' => $related,
		];
		$update_formats = [ '%s', '%s', '%s', '%s', '%s' ];
		if ( $source_id !== null ) {
			$update_data['source_id'] = $source_id;
			$update_formats[] = '%d';
		}

		if ( $existing ) {
			$wpdb->update(
				$table,
				$update_data,
				[ 'id' => (int) $existing['id'] ],
				$update_formats,
				[ '%d' ]
			);
			return 'updated';
		}

		$insert = [
			'source_id'         => $source_id,
			'source'            => $source,
			'url'               => $feed_url,
			'title'             => $title,
			'link'              => substr( $link, 0, 1024 ),
			'published_at'      => $published,
			'fetched_at'        => $now,
			'hash'              => $hash,
			'status'            => 'new',
			'related_urls_json' => $related,
			'raw_json'          => $raw_json,
		];
		$formats = [ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ];
		$r = $wpdb->insert( $table, $insert, $formats );
		if ( $r ) {
			return 'inserted';
		}
		$err = $wpdb->last_error;
		if ( strpos( (string) $err, 'Duplicate' ) !== false ) {
			$existing = $wpdb->get_row( $wpdb->prepare(
				"SELECT id FROM $table WHERE hash = %s",
				$hash
			), ARRAY_A );
			if ( $existing ) {
				$wpdb->update(
					$table,
					$update_data,
					[ 'id' => (int) $existing['id'] ],
					[ '%s', '%s', '%s', '%s', '%s' ],
					[ '%d' ]
				);
				return 'updated';
			}
		}
		Logger::log( 0, 'signal_fetch', 'upsert_failed hash=' . substr( $hash, 0, 8 ) . ' error=' . ( $err ?: 'unknown' ), 'warning' );
		return 'skipped';
	}

	/**
	 * Get signals with status=new for candidate building.
	 *
	 * @param int $limit
	 * @return array
	 */
	public static function get_new_signals( $limit = 30 ) {
		global $wpdb;
		$table = DB::get_table( 'signals' );
		$limit = max( 1, min( 100, (int) $limit ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, source_id, source, url, title, link, published_at, hash, status, related_urls_json FROM $table WHERE status = 'new' ORDER BY fetched_at ASC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}

	/**
	 * Mark signal status and optional reason.
	 */
	public static function mark_signal_status( $id, $status, $reason = null ) {
		global $wpdb;
		$table = DB::get_table( 'signals' );
		$data = [ 'status' => $status ];
		$formats = [ '%s' ];
		if ( $reason !== null ) {
			$data['reason'] = $reason;
			$formats[] = '%s';
		}
		return $wpdb->update( $table, $data, [ 'id' => (int) $id ], $formats, [ '%d' ] );
	}

	/**
	 * Get last N signals for admin list.
	 *
	 * @param int $limit
	 * @return array
	 */
	public static function get_recent( $limit = 100 ) {
		global $wpdb;
		$table = DB::get_table( 'signals' );
		$limit = max( 1, min( 500, (int) $limit ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, source, url, title, link, published_at, fetched_at, hash, status, reason FROM $table ORDER BY fetched_at DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
	}
}
