<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds candidates (pg_topics) from new signals: AdSense filter, TopicSpec LLM, upsert.
 */
final class CandidateBuilder {

	const LOCK_TRANSIENT = 'pg_candidate_build_lock';
	const LOCK_TTL = 600;

	/**
	 * Process new signals into candidates. Returns counts.
	 *
	 * @return array{processed: int, inserted: int, updated: int, skipped: int, errors: string[]}
	 */
	public static function build_from_signals() {
		if ( get_transient( self::LOCK_TRANSIENT ) ) {
			Logger::log( 0, 'candidate_build', 'Skip: build already in progress (lock)', 'info' );
			return [ 'processed' => 0, 'inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [ 'Lock active' ] ];
		}
		set_transient( self::LOCK_TRANSIENT, '1', self::LOCK_TTL );

		DB::ensure_schema();
		$limit = max( 5, min( 50, (int) Settings::get( 'candidate_build_batch_size', 20 ) ) );
		$signals = SignalFetcher::get_new_signals( $limit );
		$inserted = 0;
		$updated = 0;
		$skipped = 0;
		$errors = [];

		$block_keywords = Settings::get( 'adsense_safe_block_keywords', [] );
		if ( ! is_array( $block_keywords ) ) {
			$block_keywords = array_filter( array_map( 'trim', explode( ',', (string) $block_keywords ) ) );
		}
		$adsense_enabled = (bool) Settings::get( 'adsense_safe_filter_enabled', true );
		$weights = Settings::get( 'autopilot_weights', [ 'demand' => 0.45, 'performance' => 0.35, 'freshness' => 0.20 ] );
		if ( ! is_array( $weights ) ) {
			$weights = [ 'demand' => 0.45, 'performance' => 0.35, 'freshness' => 0.20 ];
		}
		$social_ttl_hours = max( 24, (int) Settings::get( 'autopilot_social_ttl_hours', 72 ) );

		foreach ( $signals as $sig ) {
			$signal_id = (int) $sig['id'];
			$title = trim( (string) ( $sig['title'] ?? '' ) );
			$link = trim( (string) ( $sig['link'] ?? '' ) );

			if ( $adsense_enabled && ! empty( $block_keywords ) ) {
				$title_lower = mb_strtolower( $title );
				foreach ( $block_keywords as $kw ) {
					if ( $kw !== '' && mb_strpos( $title_lower, mb_strtolower( $kw ) ) !== false ) {
						SignalFetcher::mark_signal_status( $signal_id, 'skipped', 'risk' );
						$skipped++;
						Logger::log( 0, 'candidate_build', "Signal $signal_id skipped: block keyword", 'info' );
						continue 2;
					}
				}
			}

			$topic_spec = self::build_topic_spec( $title, $link, $sig );
			if ( $topic_spec === null ) {
				SignalFetcher::mark_signal_status( $signal_id, 'error', 'topic_spec_failed' );
				$skipped++;
				$errors[] = "Signal $signal_id: TopicSpec failed";
				continue;
			}

			$kind = isset( $topic_spec['kind'] ) && $topic_spec['kind'] === 'social' ? 'social' : 'seo';
			// Use full canonical list so candidates get the right category (sport, travel, politica, etc.),
			// not limited by which WP terms exist. Terms are created via "CreeazÃ„Æ’ categoriile implicite".
			$allowed = \PG\PostsGenerator\CategoryClassifier::all_slugs();
			$classified = \PG\PostsGenerator\CategoryClassifier::classify( $title, $link, $allowed, [ 'allow_openai' => true, 'fallback_slug' => Settings::get( 'pg_category_fallback', 'actualitate' ) ] );
			$category = $classified['category_slug'];
			if ( ! in_array( $category, $allowed, true ) ) {
				$category = Settings::get( 'pg_category_fallback', 'actualitate' );
			}
			$primary = isset( $topic_spec['primary_keyword'] ) ? trim( (string) $topic_spec['primary_keyword'] ) : $title;
			if ( $primary === '' ) {
				$primary = substr( $title, 0, 100 );
			}
			$seed = isset( $topic_spec['title_options'][0] ) ? trim( (string) $topic_spec['title_options'][0] ) : $primary;
			$expiry_hours = isset( $topic_spec['expiry_hours'] ) ? (int) $topic_spec['expiry_hours'] : $social_ttl_hours;
			$expires_at = $kind === 'social' ? gmdate( 'Y-m-d H:i:s', time() + $expiry_hours * 3600 ) : null;
			$score_hint = isset( $topic_spec['score_hint'] ) ? max( 0, min( 100, (int) $topic_spec['score_hint'] ) ) : 50;
			$score = self::score_from_hint_and_freshness( $score_hint, $sig );

			$cluster_key = md5( mb_strtolower( preg_replace( '/\s+/', ' ', $primary ) ) . '|' . $category . '|' . $kind );
			$meta = [
				'topic_spec'   => $topic_spec,
				'signals_refs' => [ [ 'id' => $signal_id, 'title' => $title, 'link' => $link ] ],
			];

			$result = TopicBank::upsert_candidate( [
				'seed'        => $seed,
				'category'    => $category,
				'kind'        => $kind,
				'source'      => 'signals',
				'cluster_key' => $cluster_key,
				'expires_at'  => $expires_at,
				'meta'        => $meta,
				'score'       => $score,
			] );

			SignalFetcher::mark_signal_status( $signal_id, 'processed' );
			if ( $result['created'] ) {
				$inserted++;
			} else {
				$updated++;
			}
		}

		delete_transient( self::LOCK_TRANSIENT );
		$processed = $inserted + $updated + $skipped;
		Logger::log( 0, 'candidate_build', "Done processed=$processed inserted=$inserted updated=$updated skipped=$skipped", 'info' );
		return [ 'processed' => $processed, 'inserted' => $inserted, 'updated' => $updated, 'skipped' => $skipped, 'errors' => $errors ];
	}

	private static function score_from_hint_and_freshness( $hint, $sig ) {
		$pub = isset( $sig['published_at'] ) && $sig['published_at'] ? strtotime( $sig['published_at'] ) : time();
		$age_days = max( 0, ( time() - $pub ) / 86400 );
		$freshness = max( 0, 100 - $age_days * 2 );
		return (int) round( ( $hint * 0.6 ) + ( $freshness * 0.4 ) );
	}

	/**
	 * Build TopicSpec JSON from signal (LLM or heuristic).
	 *
	 * @return array|null topic_spec or null on failure
	 */
	private static function build_topic_spec( $title, $link, array $sig ) {
		if ( \PG\PostsGenerator\Providers\OpenAI::has_key() ) {
			$prompt = "Din acest titlu/semnal de stiri sau trend, genereaza STRICT un JSON pentru un articol de blog in romana.\n";
			$prompt .= "Titlu: " . substr( $title, 0, 300 ) . "\n";
			$prompt .= "Return ONLY valid JSON with these exact keys: primary_keyword (string), kind (seo or social), stake (ce pierde cititorul), promise (ce obtine), deliverable_type (checklist|table|decision_tree), deliverable_items (array min 6 for checklist), must_include_sections (array: include \"Verdict rapid\", \"Pasi\", \"Cand NU functioneaza\", \"Greseli frecvente\"), do_not_cover (array), title_options (array 2-3 strings), category_suggested (one of: actualitate, politica, economie, tehnologie, sport, cultura, travel, sanatate-lifestyle, casa-living, ghiduri, curatenie, organizare, retete, gradinarit), expiry_hours (72 for social), score_hint (0-100).\n";
			$prompt .= "No markdown, no explanation.";
			$out = \PG\PostsGenerator\Providers\OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 800 );
			if ( ! empty( $out['error'] ) ) {
				return null;
			}
			$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $out['content'] ?? '' ) );
			if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
				$spec = json_decode( $m[0], true );
				if ( is_array( $spec ) && ! empty( $spec['primary_keyword'] ) ) {
					return $spec;
				}
			}
		}
		// Heuristic fallback (category is set by classifier in caller)
		return [
			'primary_keyword'       => substr( $title, 0, 80 ),
			'kind'                  => 'seo',
			'stake'                 => 'Timp si rezultate slabe fara pasi concreti.',
			'promise'               => 'Ghid practic aplicabil.',
			'deliverable_type'      => 'checklist',
			'deliverable_items'     => [],
			'must_include_sections' => [ 'Verdict rapid', 'Pasi', 'Cand NU functioneaza', 'Greseli frecvente' ],
			'do_not_cover'          => [],
			'title_options'         => [ $title ],
			'expiry_hours'          => 72,
			'score_hint'            => 50,
		];
	}
}

