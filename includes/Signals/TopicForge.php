<?php
namespace PG\PostsGenerator\Signals;

use PG\PostsGenerator\DB;
use PG\PostsGenerator\Settings;
use PG\PostsGenerator\Logger;
use PG\PostsGenerator\SignalFetcher;
use PG\PostsGenerator\Text;
use PG\PostsGenerator\Providers\OpenAI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Converts new signals into topic candidates (Topic Pool). Uses LLM to produce 1–3 candidates per signal.
 */
final class TopicForge {

	const LOCK_TRANSIENT = 'pg_topic_forge_lock';
	const LOCK_TTL = 600;
	const MAX_CANDIDATES_PER_SIGNAL = 3;
	const MIN_TITLE_WORDS = 3;

	/**
	 * Process new signals into topic candidates. Returns counts.
	 *
	 * @return array{processed: int, inserted: int, skipped: int, errors: string[]}
	 */
	public static function forge_from_signals() {
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			Logger::log( 0, 'topic_forge', 'Skip: forge already in progress (lock)', 'info' );
			return [ 'processed' => 0, 'inserted' => 0, 'skipped' => 0, 'errors' => [ 'Lock active' ] ];
		}
		set_transient( self::LOCK_TRANSIENT, '1', self::LOCK_TTL );

		DB::ensure_schema();
		$limit = max( 5, min( 50, (int) Settings::get( 'topic_forge_batch_size', 20 ) ) );
		$signals = SignalFetcher::get_new_signals( $limit );
		$inserted = 0;
		$skipped = 0;
		$errors = [];
		$category_counts = [];
		$allowed_categories = \PG\PostsGenerator\TopicBank::get_available_category_slugs();
		$fallback_category = (string) Settings::get( 'pg_category_fallback', 'actualitate' );
		if ( empty( $allowed_categories ) ) {
			$allowed_categories = \PG\PostsGenerator\CategoryClassifier::all_slugs();
		}
		if ( ! in_array( $fallback_category, $allowed_categories, true ) ) {
			$fallback_category = $allowed_categories[0] ?? 'actualitate';
		}

		$block_keywords = Settings::get( 'adsense_safe_block_keywords', [] );
		if ( ! is_array( $block_keywords ) ) {
			$block_keywords = array_filter( array_map( 'trim', explode( ',', (string) $block_keywords ) ) );
		}
		$adsense_enabled = (bool) Settings::get( 'adsense_safe_filter_enabled', true );

		foreach ( $signals as $sig ) {
			$signal_id = (int) $sig['id'];
			$title = trim( Text::normalize_utf8( (string) ( $sig['title'] ?? '' ) ) );
			$link = trim( Text::normalize_utf8( (string) ( $sig['link'] ?? '' ) ) );
			$related = isset( $sig['related_urls_json'] ) ? json_decode( $sig['related_urls_json'], true ) : [];
			if ( ! is_array( $related ) ) {
				$related = [];
			}

			if ( $adsense_enabled && ! empty( $block_keywords ) ) {
				$title_lower = mb_strtolower( $title );
				foreach ( $block_keywords as $kw ) {
					if ( $kw !== '' && mb_strpos( $title_lower, mb_strtolower( $kw ) ) !== false ) {
						SignalFetcher::mark_signal_status( $signal_id, 'skipped', 'risk' );
						$skipped++;
						continue 2;
					}
				}
			}

			$candidates = self::signal_to_candidates( $title, $link, $related, $sig );
			if ( empty( $candidates ) ) {
				SignalFetcher::mark_signal_status( $signal_id, 'error', 'no_candidates' );
				$skipped++;
				$errors[] = "Signal $signal_id: no candidates";
				continue;
			}

			$source_weight = self::source_weight_for_signal( $sig );
			$source_urls = array_merge( [ $link ], array_slice( $related, 0, 10 ) );
			$source_urls = array_values( array_unique( array_filter( $source_urls ) ) );

			foreach ( array_slice( $candidates, 0, self::MAX_CANDIDATES_PER_SIGNAL ) as $c ) {
				$category_text = trim(
					(string) ( $c['title'] ?? '' ) . ' ' .
					(string) ( $c['primary_keyword'] ?? '' ) . ' ' .
					(string) $title
				);
				$classified = \PG\PostsGenerator\CategoryClassifier::classify(
					$category_text,
					$link,
					$allowed_categories,
					[
						'allow_openai'  => true,
						'fallback_slug' => $fallback_category,
					]
				);
				$category = (string) ( $classified['category_slug'] ?? '' );
				if ( ! in_array( $category, $allowed_categories, true ) ) {
					$category = $fallback_category;
				}
				$c['category'] = $category;
				$category_counts[ $category ] = (int) ( $category_counts[ $category ] ?? 0 ) + 1;
				$c['title'] = Text::normalize_utf8( (string) ( $c['title'] ?? '' ) );
				$c['primary_keyword'] = Text::normalize_utf8( (string) ( $c['primary_keyword'] ?? $c['title'] ?? '' ) );
				$c['hook'] = Text::normalize_utf8( (string) ( $c['hook'] ?? '' ) );
				$c['origin_signal_id'] = $signal_id;
				$c['source_urls_json'] = $source_urls;
				$c['score'] = self::score_candidate( $c, $sig, $source_weight );
				$c['status'] = 'active';
				if ( TopicsRepository::insert_candidate( $c ) ) {
					$inserted++;
				}
			}

			SignalFetcher::mark_signal_status( $signal_id, 'processed' );
		}

		delete_transient( self::LOCK_TRANSIENT );
		$processed = count( $signals );
		$cats_summary = '';
		if ( ! empty( $category_counts ) ) {
			arsort( $category_counts, SORT_NUMERIC );
			$parts = [];
			foreach ( $category_counts as $slug => $count ) {
				$parts[] = $slug . '=' . (int) $count;
			}
			$cats_summary = ' categories=' . implode( ',', $parts );
		}
		Logger::log( 0, 'topic_forge', "Done processed=$processed inserted=$inserted skipped=$skipped$cats_summary", 'info' );
		return [ 'processed' => $processed, 'inserted' => $inserted, 'skipped' => $skipped, 'errors' => $errors ];
	}

	/**
	 * Call LLM to produce 1–3 topic candidates from signal title/link/related. Output strict JSON.
	 *
	 * @param string $title   Signal title.
	 * @param string $link    Signal URL.
	 * @param array  $related Related URLs.
	 * @param array  $sig     Full signal row.
	 * @return array<int, array{title: string, primary_keyword: string, hook: string, intent: string, ymyl_risk: string, deliverable_type: string}>
	 */
	private static function signal_to_candidates( $title, $link, array $related, array $sig ) {
		if ( ! OpenAI::has_key() ) {
			return self::heuristic_candidate( $title, $link, $related );
		}

		$prompt = "Din acest titlu/semnál de știri sau trend, generează STRICT un JSON array de 1–3 obiecte pentru articole de blog în română.\n";
		$prompt .= "Titlu: " . substr( $title, 0, 300 ) . "\n";
		$prompt .= "URL: " . substr( $link, 0, 200 ) . "\n";
		if ( ! empty( $related ) ) {
			$prompt .= "URL-uri legate (opțional): " . implode( ', ', array_slice( $related, 0, 5 ) ) . "\n";
		}
		$prompt .= "Return ONLY a valid JSON array. Each object MUST have exactly: title (string, SEO-friendly), primary_keyword (string), hook (string, one line), intent (string: informational|transactional|navigational), ymyl_risk (string: low|medium|high), deliverable_type (string: checklist|table|decision_tree|guide). No markdown, no explanation.\n";
		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 800 );
		if ( ! empty( $out['error'] ) ) {
			Logger::log( 0, 'topic_forge', 'LLM error: ' . $out['error'], 'warning' );
			return self::heuristic_candidate( $title, $link, $related );
		}
		$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $out['content'] ?? '' ) );
		if ( preg_match( '/\[\s*\{[\s\S]*\}\s*\]/', $raw, $m ) ) {
			$arr = json_decode( $m[0], true );
			if ( is_array( $arr ) ) {
				$candidates = [];
				foreach ( $arr as $item ) {
					if ( ! is_array( $item ) || empty( $item['title'] ) ) {
						continue;
					}
					$candidates[] = [
						'title'            => Text::normalize_utf8( trim( (string) $item['title'] ) ),
						'primary_keyword'  => isset( $item['primary_keyword'] ) ? Text::normalize_utf8( trim( (string) $item['primary_keyword'] ) ) : Text::normalize_utf8( (string) $item['title'] ),
						'hook'             => isset( $item['hook'] ) ? Text::normalize_utf8( trim( (string) $item['hook'] ) ) : '',
						'intent'           => isset( $item['intent'] ) ? substr( trim( (string) $item['intent'] ), 0, 64 ) : 'informational',
						'ymyl_risk'        => isset( $item['ymyl_risk'] ) ? substr( trim( (string) $item['ymyl_risk'] ), 0, 32 ) : 'low',
						'deliverable_type' => isset( $item['deliverable_type'] ) ? substr( trim( (string) $item['deliverable_type'] ), 0, 64 ) : 'guide',
					];
				}
				if ( ! empty( $candidates ) ) {
					return $candidates;
				}
			}
		}
		if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
			$item = json_decode( $m[0], true );
			if ( is_array( $item ) && ! empty( $item['title'] ) ) {
				return [ [
					'title'            => Text::normalize_utf8( trim( (string) $item['title'] ) ),
					'primary_keyword'  => isset( $item['primary_keyword'] ) ? Text::normalize_utf8( trim( (string) $item['primary_keyword'] ) ) : Text::normalize_utf8( (string) $item['title'] ),
					'hook'             => isset( $item['hook'] ) ? Text::normalize_utf8( trim( (string) $item['hook'] ) ) : '',
					'intent'           => isset( $item['intent'] ) ? substr( trim( (string) $item['intent'] ), 0, 64 ) : 'informational',
					'ymyl_risk'        => isset( $item['ymyl_risk'] ) ? substr( trim( (string) $item['ymyl_risk'] ), 0, 32 ) : 'low',
					'deliverable_type' => isset( $item['deliverable_type'] ) ? substr( trim( (string) $item['deliverable_type'] ), 0, 64 ) : 'guide',
				] ];
			}
		}
		return self::heuristic_candidate( $title, $link, $related );
	}

	private static function heuristic_candidate( $title, $link, array $related ) {
		$words = preg_split( '/\s+/', trim( $title ), -1, PREG_SPLIT_NO_EMPTY );
		if ( count( $words ) < self::MIN_TITLE_WORDS && ! empty( $related ) ) {
			$title = 'Ghid: ' . trim( $title ) . ' – pași și recomandări';
		}
		if ( trim( $title ) === '' ) {
			$title = 'Subiect din surse de știri';
		}
		return [ [
			'title'            => Text::normalize_utf8( $title ),
			'primary_keyword'  => Text::normalize_utf8( substr( $title, 0, 100 ) ),
			'hook'             => 'Informații actualizate și pași practici.',
			'intent'           => 'informational',
			'ymyl_risk'        => 'low',
			'deliverable_type' => 'guide',
		] ];
	}

	private static function source_weight_for_signal( array $sig ) {
		if ( empty( $sig['source_id'] ) ) {
			return 50;
		}
		$row = SignalSourcesRepository::get_by_id( (int) $sig['source_id'] );
		return $row && isset( $row['weight'] ) ? (int) $row['weight'] : 50;
	}

	private static function score_candidate( array $c, array $sig, $source_weight ) {
		$score = (float) min( 100, max( 0, $source_weight ) ) * 0.3;
		$pub = isset( $sig['published_at'] ) && $sig['published_at'] ? strtotime( $sig['published_at'] ) : time();
		$age_days = max( 0, ( time() - $pub ) / 86400 );
		$freshness = max( 0, 100 - $age_days * 2 );
		$score += $freshness * 0.4;
		$related = isset( $sig['related_urls_json'] ) ? json_decode( $sig['related_urls_json'], true ) : [];
		if ( is_array( $related ) && count( $related ) > 0 ) {
			$score += 10;
		}
		$title = $c['title'] ?? '';
		if ( preg_match( '/\d+/', $title ) ) {
			$score += 5;
		}
		return min( 100.0, round( $score, 1 ) );
	}
}

