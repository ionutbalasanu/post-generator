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
		$max_sources = max( 2, min( 4, (int) Settings::get( 'pg_news_max_sources', 4 ) ) );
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
			if ( is_array( $cached ) && ! empty( $cached['text'] ) && ! self::should_refresh_cached_source( $cached, $url ) ) {
				$stats['cache_hits']++;
				$stats['extracted_chars_total'] += strlen( (string) ( $cached['full_text'] ?? ( $cached['text'] ?? '' ) ) );
				$cached['url'] = $url;
				$sources[] = $cached;
				Logger::log( $run_id, 'source_pack', 'cache_hit url=' . $url . ' chars=' . strlen( (string) ( $cached['full_text'] ?? ( $cached['text'] ?? '' ) ) ), 'info' );
				continue;
			}

			$stats['cache_miss']++;
			$source = self::fetch_and_extract_source( $url, $run_id );
			if ( ! empty( $source['error'] ) ) {
				$errors[] = (string) $source['error'];
				Logger::log( $run_id, 'source_pack', 'fetch_fail url=' . $url . ' error=' . $source['error'], 'warning' );
				continue;
			}
			$stats['extracted_chars_total'] += strlen( (string) ( $source['full_text'] ?? '' ) );
			set_transient( $cache_key, $source, self::CACHE_TTL_SECONDS );
			$sources[] = $source;
			Logger::log( $run_id, 'source_pack', 'cache_miss url=' . $url . ' extracted_chars=' . strlen( (string) ( $source['full_text'] ?? '' ) ), 'info' );
		}

		$sources = self::dedupe_sources_by_title( $sources, $max_sources );
		$stats['sources_used'] = count( $sources );
		return [
			'ok'      => ! empty( $sources ),
			'sources' => $sources,
			'stats'   => $stats,
			'errors'  => $errors,
		];
	}

	private static function dedupe_sources_by_title( array $sources, $max_sources ) {
		$max_sources = max( 2, min( 4, (int) $max_sources ) );
		$kept = [];
		foreach ( $sources as $candidate ) {
			$title = self::normalize_title_key( (string) ( $candidate['title'] ?? '' ) );
			$outlet = strtolower( trim( (string) ( $candidate['outlet'] ?? ( $candidate['publisher'] ?? '' ) ) ) );
			$is_duplicate = false;
			if ( $title !== '' ) {
				foreach ( $kept as $existing ) {
					$existing_title = self::normalize_title_key( (string) ( $existing['title'] ?? '' ) );
					$existing_outlet = strtolower( trim( (string) ( $existing['outlet'] ?? ( $existing['publisher'] ?? '' ) ) ) );
					if ( $existing_title === '' ) {
						continue;
					}
					if ( $title === $existing_title ) {
						$is_duplicate = true;
						break;
					}
					similar_text( $title, $existing_title, $pct );
					if ( (float) $pct >= 96.0 && $existing_outlet !== '' && $outlet !== '' && $existing_outlet === $outlet ) {
						$is_duplicate = true;
						break;
					}
				}
			}
			if ( ! $is_duplicate ) {
				$kept[] = $candidate;
			}
			if ( count( $kept ) >= $max_sources ) {
				break;
			}
		}
		if ( count( $kept ) < 2 && count( $sources ) >= 2 ) {
			$kept = array_slice( array_values( $sources ), 0, min( $max_sources, count( $sources ) ) );
		}
		return array_values( $kept );
	}

	private static function normalize_title_key( $title ) {
		$title = Text::normalize_utf8( (string) $title );
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( function_exists( 'mb_strtolower' ) ) {
			$title = mb_strtolower( $title, 'UTF-8' );
		} else {
			$title = strtolower( $title );
		}
		$title = preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', $title );
		$title = preg_replace( '/\s+/u', ' ', $title );
		return trim( (string) $title );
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
		$seen = [];
		foreach ( (array) $urls as $url ) {
			$url = trim( Text::normalize_utf8( (string) $url ) );
			if ( $url === '' ) {
				continue;
			}
			if ( strpos( $url, 'http://' ) !== 0 && strpos( $url, 'https://' ) !== 0 ) {
				continue;
			}
			$canonical = self::canonicalize_url( $url );
			if ( isset( $seen[ $canonical ] ) ) {
				continue;
			}
			$seen[ $canonical ] = true;
			$filtered[] = $url;
		}

		return array_values( $filtered );
	}

	private static function canonicalize_url( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return strtolower( trim( (string) $url ) );
		}
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : 'https';
		$host = isset( $parts['host'] ) ? strtolower( preg_replace( '/^www\./i', '', $parts['host'] ) ) : '';
		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';
		return $scheme . '://' . $host . $path;
	}

	private static function is_google_news_url( $url ) {
		$host = strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) );
		return $host === 'news.google.com';
	}

	private static function should_refresh_cached_source( array $cached, $url ) {
		if ( self::is_google_news_url( $url ) ) {
			return true;
		}
		$outlet = strtolower( trim( (string) ( $cached['outlet'] ?? ( $cached['publisher'] ?? '' ) ) ) );
		$title = strtolower( trim( (string) ( $cached['title'] ?? '' ) ) );
		if ( $outlet === 'news.google.com' ) {
			return true;
		}
		if ( strpos( $title, 'google news' ) !== false ) {
			return true;
		}
		return false;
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
		$resolved_url = self::resolve_canonical_source_url( $url, $extracted );

		if ( self::is_google_news_url( $url ) && $resolved_url !== $url ) {
			$response2 = HttpHelper::get(
				$resolved_url,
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
			if ( ! is_wp_error( $response2 ) ) {
				$code2 = (int) wp_remote_retrieve_response_code( $response2 );
				$body2 = (string) wp_remote_retrieve_body( $response2 );
				if ( $code2 >= 200 && $code2 < 300 && trim( $body2 ) !== '' ) {
					$body2 = Text::normalize_utf8( $body2, false );
					$extracted2 = self::extract_main_text( $body2 );
					if ( ! empty( trim( (string) ( $extracted2['text'] ?? '' ) ) ) ) {
						$extracted = $extracted2;
						$resolved_url = self::resolve_canonical_source_url( $resolved_url, $extracted2 );
					}
				}
			}
		}

		$title = Text::normalize_utf8( (string) ( $extracted['title'] ?? '' ) );
		$text = Text::normalize_utf8( (string) ( $extracted['text'] ?? '' ) );
		$publisher = Text::normalize_utf8( self::publisher_from_url( $resolved_url ) );
		$published_at = Text::normalize_utf8( (string) ( $extracted['published_at'] ?? '' ) );

		$max_chars = 12000;
		if ( function_exists( 'mb_substr' ) ) {
			$text = mb_substr( $text, 0, $max_chars, 'UTF-8' );
		} else {
			$text = substr( $text, 0, $max_chars );
		}

		if ( trim( $text ) === '' ) {
			return [ 'error' => 'no_extractable_text' ];
		}

		$word_count = 0;
		if ( preg_match_all( '/[\p{L}\p{N}]+/u', $text, $m ) ) {
			$word_count = count( $m[0] );
		}
		$excerpt = $text;
		if ( function_exists( 'mb_substr' ) ) {
			$excerpt = trim( mb_substr( $excerpt, 0, 360, 'UTF-8' ) );
		} else {
			$excerpt = trim( substr( $excerpt, 0, 360 ) );
		}

		return [
			'url'          => $resolved_url,
			'title'        => $title !== '' ? $title : $url,
			'outlet'       => $publisher,
			'published_at' => $published_at,
			'excerpt'      => $excerpt,
			'full_text'    => $text,
			'word_count'   => $word_count,
			'hash'         => sha1( $text ),
			// Backward compatibility for existing code paths.
			'publisher'    => $publisher,
			'text'         => $text,
			'text_hash'    => sha1( $text ),
		];
	}

	private static function extract_main_text( $html ) {
		$result = [
			'title'        => '',
			'published_at' => '',
			'canonical_url'=> '',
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
		$canonical_node = $xpath->query( '//meta[@property="og:url"]/@content | //link[@rel="canonical"]/@href' );
		if ( $canonical_node && $canonical_node->length > 0 ) {
			$result['canonical_url'] = trim( (string) $canonical_node->item( 0 )->nodeValue );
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

	private static function resolve_canonical_source_url( $fallback_url, array $extracted ) {
		$candidate = trim( (string) ( $extracted['canonical_url'] ?? '' ) );
		if ( $candidate === '' ) {
			return $fallback_url;
		}
		if ( strpos( $candidate, 'http://' ) !== 0 && strpos( $candidate, 'https://' ) !== 0 ) {
			return $fallback_url;
		}
		return $candidate;
	}

	private static function publisher_from_url( $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$host = preg_replace( '/^www\./i', '', $host );
		return $host !== '' ? $host : $url;
	}
}
