<?php
namespace PG\PostsGenerator\Quality;

use PG\PostsGenerator\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Deterministic domain-drift detector.
 *
 * Flags cleaning/DIY language that leaked into non-cleaning categories
 * (actualitate, economie, tehnologie, etc.) via template/prompt contamination.
 */
final class DomainDrift {

	/**
	 * Categories where cleaning/DIY tokens are expected and allowed.
	 */
	const CLEANING_CATEGORIES = [
		'curatenie',
		'organizare',
		'gradinarit',
		'retete',
		'casa-living',
	];

	/**
	 * Forbidden token groups for non-cleaning categories.
	 * Each entry: token => regex pattern (case-insensitive, Romanian diacritics).
	 */
	private static function get_forbidden_tokens(): array {
		return [
			// Surfaces / physical objects
			'suprafață'         => 'suprafa[tț][ăa]|suprafe[tț]e',
			'diluare'           => 'dilu(?:are|ezi|at[ăa]?|ez[ie])',
			'etichetă'          => 'etichet[ăa]|etichete',
			'detergent'         => 'detergent(?:ul|ului|i|ilor)?',
			'burete'            => 'burete(?:le|lui)?|bure[tț]i',
			'șterge'            => '[sș]terge(?:re)?|[sș]ters[ăa]?',
			'soluție_curățat'   => 'solu[tț]i[ea]\s+de\s+cur[aă][tț]',
			'spray'             => 'spray(?:-?ul)?',
			'clor'              => '\bclor(?:ul|ului|ină)?\b',
			'oțet'              => 'o[tț]et(?:ul|ului)?',
			'bicarbonat'        => 'bicarbonat(?:ul|ului)?\s+(?:de\s+sodiu)?',
			// Health / allergy (DIY context)
			'alergie'           => 'alergi[ie]|alergic[ăa]?',
			'iritație'          => 'irita[tț]i[ie]|iritant[ăa]?',
			'test_zona'         => 'test(?:eaz[ăa])?\s+(?:pe|într-o)\s+zon[ăa]',
			'suprafețe_sensibile' => 'suprafe[tț]e\s+sensibil',
			// Cleaning-specific phrasing
			'curățenie_fizică'  => 'cur[aă][tț](?:enie|at|a)\s+(?:baia|bucătăria|camera|podelele|blatul|chiuvet)',
			'murdărie'          => 'murd[aă]ri[ei]|p[aă]t[aă]|pete(?:le)?',
			'degresant'         => 'degresan[tț](?:ul|ului)?',
			'dezinfectant'      => 'dezinfectan[tț](?:ul|ului)?',
			'mătură'            => 'm[aă]tur[ăa]|mop(?:ul)?',
			'aspirator'         => 'aspirator(?:ul|ului)?',
			'rufă'              => 'ruf[aeă]|haine\s+(?:murdare|la\s+spălat)',
		];
	}

	/**
	 * Check HTML content for domain drift.
	 *
	 * @param string $html     Full HTML content of the article.
	 * @param string $category Category slug (e.g. 'actualitate', 'economie').
	 * @return array {
	 *     @type bool   $ok              True if no drift detected.
	 *     @type int    $score           Number of distinct forbidden tokens found.
	 *     @type int    $occurrences     Total occurrences across all tokens.
	 *     @type array  $matches         List of distinct token keys that matched.
	 *     @type array  $snippets        Sample text snippets around each match (max 3).
	 *     @type string $issue_message   Pre-formatted issue message for qa_gate.
	 * }
	 */
	public static function check( string $html, string $category ): array {
		$result = [
			'ok'            => true,
			'score'         => 0,
			'occurrences'   => 0,
			'matches'       => [],
			'snippets'      => [],
			'issue_message' => '',
		];

		// Skip check for cleaning-related categories where these tokens are expected.
		if ( in_array( $category, self::CLEANING_CATEGORIES, true ) ) {
			return $result;
		}

		// Skip if feature is disabled.
		if ( ! (bool) Settings::get( 'enable_domain_drift_gate', true ) ) {
			return $result;
		}

		$plain = strip_tags( $html );
		$plain = html_entity_decode( $plain, ENT_QUOTES, 'UTF-8' );
		$tokens = self::get_forbidden_tokens();
		$threshold_distinct = (int) Settings::get( 'domain_drift_threshold', 2 );

		$matched_keys  = [];
		$total_occ     = 0;
		$snippets      = [];

		foreach ( $tokens as $key => $pattern ) {
			if ( preg_match_all( '/\b(?:' . $pattern . ')\b/iu', $plain, $m, PREG_OFFSET_CAPTURE ) ) {
				$count = count( $m[0] );
				$total_occ += $count;
				$matched_keys[] = $key;

				// Collect up to 2 snippets per token.
				$snip_count = 0;
				foreach ( $m[0] as $match ) {
					if ( $snip_count >= 2 ) {
						break;
					}
					$offset = $match[1];
					$start  = max( 0, $offset - 40 );
					$end    = min( mb_strlen( $plain ), $offset + mb_strlen( $match[0] ) + 40 );
					$snippet = '…' . mb_substr( $plain, $start, $end - $start ) . '…';
					$snippets[] = $snippet;
					$snip_count++;
				}
			}
		}

		$distinct = count( $matched_keys );
		$result['score']       = $distinct;
		$result['occurrences'] = $total_occ;
		$result['matches']     = $matched_keys;
		$result['snippets']    = array_slice( $snippets, 0, 6 );

		// Trigger if: distinct tokens >= threshold OR total occurrences >= threshold + 1.
		if ( $distinct >= $threshold_distinct || $total_occ >= ( $threshold_distinct + 1 ) ) {
			$result['ok'] = false;
			$result['issue_message'] = sprintf(
				'DOMAIN_DRIFT: category=%s has %d cleaning/DIY tokens (%s). Rewrite "Când NU funcționează" + "Micro-detalii rapide" sections to match category. Remove: %s.',
				$category,
				$distinct,
				implode( ', ', array_slice( $matched_keys, 0, 8 ) ),
				implode( ', ', array_slice( $matched_keys, 0, 8 ) )
			);
		}

		return $result;
	}

	/**
	 * Extract HTML block under a heading (H2/H3) that matches given pattern, up to next same/lower-level heading.
	 *
	 * @param string $html    Full HTML.
	 * @param string $pattern Regex pattern for the heading text.
	 * @return array{found: bool, block: string, start: int, end: int, heading_tag: string}
	 */
	public static function extract_section_block( string $html, string $pattern ): array {
		$result = [ 'found' => false, 'block' => '', 'start' => 0, 'end' => 0, 'heading_tag' => '' ];

		// Match <h2>...</h2> or <h3>...</h3> whose text contains the pattern.
		$heading_regex = '/<(h[23])\b[^>]*>([^<]*(?:' . $pattern . ')[^<]*)<\/\1>/iu';
		if ( ! preg_match( $heading_regex, $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $result;
		}

		$heading_tag = $m[1][0]; // 'h2' or 'h3'
		$block_start = $m[0][1];
		$heading_level = (int) substr( $heading_tag, 1 ); // 2 or 3

		// Find next heading of same or lower level (h2 for h2; h2 or h3 for h3).
		$rest = substr( $html, $block_start + strlen( $m[0][0] ) );
		$next_heading_regex = '/<h[2-' . $heading_level . ']\b/i';
		if ( preg_match( $next_heading_regex, $rest, $nm, PREG_OFFSET_CAPTURE ) ) {
			$block_end = $block_start + strlen( $m[0][0] ) + $nm[0][1];
		} else {
			// Section runs to end of content (or end of <article>).
			$article_end = strripos( $html, '</article>' );
			$block_end = $article_end !== false ? $article_end : strlen( $html );
		}

		$result['found']       = true;
		$result['block']       = substr( $html, $block_start, $block_end - $block_start );
		$result['start']       = $block_start;
		$result['end']         = $block_end;
		$result['heading_tag'] = $heading_tag;

		return $result;
	}

	/**
	 * Find paragraphs (<p>...</p>) that contain any forbidden token for the given category.
	 *
	 * @param string $html     Full HTML.
	 * @param string $category Category slug.
	 * @param int    $max      Max paragraphs to return.
	 * @return array List of [ 'html' => string, 'start' => int, 'end' => int, 'tokens' => array ].
	 */
	public static function find_drifting_paragraphs( string $html, string $category, int $max = 4 ): array {
		if ( in_array( $category, self::CLEANING_CATEGORIES, true ) ) {
			return [];
		}

		$tokens = self::get_forbidden_tokens();
		$results = [];

		if ( ! preg_match_all( '/<p\b[^>]*>.*?<\/p>/is', $html, $matches, PREG_OFFSET_CAPTURE ) ) {
			return [];
		}

		foreach ( $matches[0] as $m ) {
			$p_html = $m[0];
			$p_plain = strip_tags( $p_html );
			$found_tokens = [];

			foreach ( $tokens as $key => $pattern ) {
				if ( preg_match( '/\b(?:' . $pattern . ')\b/iu', $p_plain ) ) {
					$found_tokens[] = $key;
				}
			}

			if ( ! empty( $found_tokens ) ) {
				$results[] = [
					'html'   => $p_html,
					'start'  => $m[1],
					'end'    => $m[1] + strlen( $p_html ),
					'tokens' => $found_tokens,
				];
			}

			if ( count( $results ) >= $max ) {
				break;
			}
		}

		return $results;
	}

	/**
	 * Get the domain-lock instruction string for a given category.
	 * Used in prompt hardening for build_brief / write_draft / edit_pass.
	 *
	 * @param string $category Category slug.
	 * @return string Instruction text (empty for cleaning categories).
	 */
	public static function get_domain_lock_instruction( ?string $category ): string {
		$category = is_string( $category ) ? trim( $category ) : '';
		if ( $category === '' ) {
			return '';
		}

		if ( in_array( $category, self::CLEANING_CATEGORIES, true ) ) {
			return '';
		}

		$category_hints = [
			'actualitate' => 'political timelines, legislative changes, institutional reactions, data freshness, reporting delays',
			'economie'    => 'fiscal checks, SPV verification, reconciliation, budget deadlines, accounting documents, tax rates',
			'tehnologie'  => 'software versions, compatibility issues, update cycles, API limits, device specifications',
			'politica'    => 'electoral deadlines, legislative procedures, mandate limits, constitutional constraints',
			'sport'       => 'training recovery, injury timelines, competition rules, eligibility criteria',
			'cultura'     => 'copyright constraints, exhibition schedules, venue restrictions, archival access',
			'travel'      => 'visa requirements, booking deadlines, seasonal restrictions, insurance exclusions',
			'sanatate-lifestyle' => 'medical disclaimer phrasing, consultation recommendations, dosage limits, contraindications',
			'ghiduri'     => 'document requirements, processing times, eligibility conditions, fee schedules',
		];

		$hints = $category_hints[ $category ] ?? 'domain-specific limitations, deadlines, institutional constraints';

		$forbidden_tokens = array_keys( self::get_forbidden_tokens() );
		$sample = implode( ', ', array_slice( $forbidden_tokens, 0, 10 ) );

		return "DOMAIN LOCK (category=$category): "
			. "Limitations section (\"Când NU funcționează\") MUST discuss: $hints. "
			. "MICRO: bullets MUST contain concrete actions/checks relevant to $category (e.g. deadlines, document verification, data cross-check), each with time/quantity. "
			. "STRICTLY FORBIDDEN language for this category: $sample. "
			. "Do NOT use cleaning/DIY/household terms (surfaces, dilution, allergies, sprays, detergents). "
			. "All examples, warnings, and micro-details must be 100% relevant to $category.";
	}
}
