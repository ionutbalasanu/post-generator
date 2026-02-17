<?php
namespace PG\PostsGenerator\Evidence;

use PG\PostsGenerator\DB;
use PG\PostsGenerator\HttpHelper;
use PG\PostsGenerator\Logger;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\Text;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SourcePack {
	const CACHE_TTL_SECONDS = 43200; // 12h.
	const CACHE_KEY_PREFIX = 'pg_src_cache_';

	/**
	 * Build source pack using URLs from candidate/topic payload.
	 *
	 * @param int   $run_id
	 * @param array $payload
	 * @return array{
	 *   ok:bool,
	 *   sources:array<int,array<string,mixed>>,
	 *   stats:array<string,int>,
	 *   errors:array<int,string>
	 * }
	 */
	public static function build_for_run( $run_id, array $payload ) {
		$urls = self::resolve_urls( $payload );
		$max_sources = max( 1, (int) Settings::get( 'pg_news_max_sources', 3 ) );
		$urls = array_slice( $urls, 0, $max_sources );
		$stats = [
			'cache_hits'            => 0,
			'cache_miss'            => 0,
			'extracted_chars_total' => 0,
			'sources_used'          => 0,
		];
		$errors = [];
		$sources = [];

		foreach ( $urls as $url ) {
			$cache_key = self::CACHE_KEY_PREFIX . sha1( $url );
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && ! empty( $cached['text'] ) ) {
				$stats['cache_hits']++;
				$stats['extracted_chars_total'] += strlen( (string) ( $cached['text'] ?? '' ) );
				$cached['url'] = $url;
				$sources[] = $cached;
				Logger::log( $run_id, 'source_pack', 'cache_hit url=' . $url . ' chars=' . strlen( (string) ( $cached['text'] ?? '' ) ), 'info' );
				continue;
			}

			$stats['cache_miss']++;
			$source = self::fetch_and_extract_source( $url, $run_id );
			if ( ! empty( $source['error'] ) ) {
				$errors[] = (string) $source['error'];
				Logger::log( $run_id, 'source_pack', 'fetch_fail url=' . $url . ' error=' . $source['error'], 'warning' );
				continue;
			}
			$stats['extracted_chars_total'] += strlen( (string) ( $source['text'] ?? '' ) );
			set_transient( $cache_key, $source, self::CACHE_TTL_SECONDS );
			$sources[] = $source;
			Logger::log( $run_id, 'source_pack', 'cache_miss url=' . $url . ' extracted_chars=' . strlen( (string) ( $source['text'] ?? '' ) ), 'info' );
		}

		$stats['sources_used'] = count( $sources );
		return [
			'ok'      => ! empty( $sources ),
			'sources' => $sources,
			'stats'   => $stats,
			'errors'  => $errors,
		];
	}

	private static function resolve_urls( array $payload ) {
		$urls = [];
		if ( ! empty( $payload['topic_payload']['source_urls'] ) && is_array( $payload['topic_payload']['source_urls'] ) ) {
			$urls = $payload['topic_payload']['source_urls'];
		}
		if ( empty( $urls ) && ! empty( $payload['topic_payload']['source_urls_json'] ) ) {
			$decoded = json_decode( (string) $payload['topic_payload']['source_urls_json'], true );
			if ( is_array( $decoded ) ) {
				$urls = $decoded;
			}
		}

		$filtered = [];
		foreach ( (array) $urls as $url ) {
			$url = trim( Text::normalize_utf8( (string) $url ) );
			if ( $url === '' ) {
				continue;
			}
			if ( strpos( $url, 'http://' ) !== 0 && strpos( $url, 'https://' ) !== 0 ) {
				continue;
			}
			$filtered[] = $url;
		}

		return array_values( array_unique( $filtered ) );
	}

	private static function fetch_and_extract_source( $url, $run_id ) {
		$timeout = max( 10, (int) Settings::get( 'http_timeout', 60 ) );
		$response = HttpHelper::get(
			$url,
			[
				'timeout' => $timeout,
				'headers' => [
					'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				],
			],
			[
				'run_id' => $run_id,
				'step'   => 'source_pack',
			]
		);

		if ( is_wp_error( $response ) ) {
			return [ 'error' => $response->get_error_message() ];
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return [ 'error' => 'HTTP ' . $code ];
		}
		$body = (string) wp_remote_retrieve_body( $response );
		if ( trim( $body ) === '' ) {
			return [ 'error' => 'empty_body' ];
		}

		$body = Text::normalize_utf8( $body, false );
		if ( Text::has_replacement_char( $body ) ) {
			Logger::log( $run_id, 'source_pack', 'replacement_char_detected url=' . $url, 'warning' );
		}

		$extracted = self::extract_main_text( $body );
		$title = Text::normalize_utf8( (string) ( $extracted['title'] ?? '' ) );
		$text = Text::normalize_utf8( (string) ( $extracted['text'] ?? '' ) );
		$publisher = Text::normalize_utf8( self::publisher_from_url( $url ) );
		$published_at = Text::normalize_utf8( (string) ( $extracted['published_at'] ?? '' ) );

		$max_chars = 8000;
		if ( function_exists( 'mb_substr' ) ) {
			$text = mb_substr( $text, 0, $max_chars, 'UTF-8' );
		} else {
			$text = substr( $text, 0, $max_chars );
		}

		if ( trim( $text ) === '' ) {
			return [ 'error' => 'no_extractable_text' ];
		}

		return [
			'url'          => $url,
			'title'        => $title !== '' ? $title : $url,
			'publisher'    => $publisher,
			'published_at' => $published_at,
			'text'         => $text,
			'text_hash'    => sha1( $text ),
		];
	}

	private static function extract_main_text( $html ) {
		$result = [
			'title'        => '',
			'published_at' => '',
			'text'         => '',
		];
		if ( ! is_string( $html ) || trim( $html ) === '' ) {
			return $result;
		}

		$doc = new \DOMDocument();
		libxml_use_internal_errors( true );
		$loaded = @$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		if ( ! $loaded ) {
			return $result;
		}

		$xpath = new \DOMXPath( $doc );
		$title_node = $xpath->query( '//meta[@property="og:title"]/@content | //meta[@name="twitter:title"]/@content | //title' );
		if ( $title_node && $title_node->length > 0 ) {
			$result['title'] = trim( (string) $title_node->item( 0 )->nodeValue );
		}
		$published_node = $xpath->query( '//meta[@property="article:published_time"]/@content | //meta[@name="pubdate"]/@content | //time/@datetime' );
		if ( $published_node && $published_node->length > 0 ) {
			$result['published_at'] = trim( (string) $published_node->item( 0 )->nodeValue );
		}

		foreach ( [ 'script', 'style', 'nav', 'footer', 'header', 'aside', 'noscript', 'form', 'svg' ] as $tag ) {
			$nodes = $doc->getElementsByTagName( $tag );
			for ( $i = $nodes->length - 1; $i >= 0; $i-- ) {
				$node = $nodes->item( $i );
				if ( $node && $node->parentNode ) {
					$node->parentNode->removeChild( $node );
				}
			}
		}

		$root = null;
		$article_nodes = $xpath->query( '//article' );
		if ( $article_nodes && $article_nodes->length > 0 ) {
			$root = $article_nodes->item( 0 );
		}
		if ( ! $root ) {
			$body_nodes = $doc->getElementsByTagName( 'body' );
			$root = ( $body_nodes && $body_nodes->length > 0 ) ? $body_nodes->item( 0 ) : $doc;
		}

		$chunks = [];
		$text_nodes = $xpath->query( './/h1|.//h2|.//h3|.//p|.//li', $root );
		if ( $text_nodes ) {
			foreach ( $text_nodes as $node ) {
				$txt = Text::normalize_utf8( (string) $node->textContent );
				if ( function_exists( 'mb_strlen' ) ) {
					if ( mb_strlen( $txt, 'UTF-8' ) < 25 ) {
						continue;
					}
				} elseif ( strlen( $txt ) < 25 ) {
					continue;
				}
				$chunks[] = $txt;
			}
		}
		if ( empty( $chunks ) ) {
			$desc_node = $xpath->query( '//meta[@property="og:description"]/@content | //meta[@name="description"]/@content' );
			if ( $desc_node && $desc_node->length > 0 ) {
				$chunks[] = Text::normalize_utf8( (string) $desc_node->item( 0 )->nodeValue );
			}
		}
		$result['text'] = implode( "\n", array_values( array_unique( array_filter( $chunks ) ) ) );
		return $result;
	}

	private static function publisher_from_url( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$host = preg_replace( '/^www\./i', '', $host );
		return $host !== '' ? $host : $url;
	}
}

