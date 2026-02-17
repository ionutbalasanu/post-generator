<?php
/**
 * Value-gate helpers (deterministic MICRO: count). Public for unit testing.
 *
 * @package PG\PostsGenerator
 */

namespace PG\PostsGenerator\Queue;

defined( 'ABSPATH' ) || exit;

class ValueGateHelper {

	/**
	 * Count occurrences of the invisible marker <!--MICRO--> in HTML (deterministic; comments are stripped in plain text).
	 *
	 * @param string $html Raw HTML content.
	 * @return int Number of <!--MICRO--> occurrences.
	 */
	public static function count_micro_comment( $html ) {
		$html = is_string( $html ) ? $html : '';
		return substr_count( $html, '<!--MICRO-->' );
	}

	/**
	 * Count occurrences of the exact marker "MICRO:" in text (deterministic gate).
	 *
	 * @param string $plain Plain or HTML text.
	 * @return int Number of "MICRO:" occurrences.
	 */
	public static function count_micro_marker( $plain ) {
		$plain = is_string( $plain ) ? $plain : '';
		$plain = strip_tags( $plain );
		$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return substr_count( $plain, 'MICRO:' );
	}

	/**
	 * Run deterministic quality validators used by value_gate.
	 *
	 * @param string $html         Article HTML.
	 * @param array  $research_pack Optional research pack for claim anchoring.
	 * @return array{ok:bool,issues:array,validators:array}
	 */
	public static function run_quality_validators( $html, array $research_pack = [] ) {
		$content_integrity = self::validate_content_integrity( $html );
		$specific_claims = self::validate_specific_claims( $html, $research_pack );
		$repetition = self::validate_repetition( $html );
		$issues = array_merge(
			$content_integrity['issues'] ?? [],
			$specific_claims['issues'] ?? [],
			$repetition['issues'] ?? []
		);

		return [
			'ok'         => empty( $issues ),
			'issues'     => $issues,
			'validators' => [
				'content_integrity' => $content_integrity,
				'specific_claims'   => $specific_claims,
				'repetition'        => $repetition,
			],
		];
	}

	/**
	 * Detect placeholders and truncated endings.
	 *
	 * @param string $html Article HTML.
	 * @return array{ok:bool,issues:array,signals:array}
	 */
	public static function validate_content_integrity( $html ) {
		$html = is_string( $html ) ? $html : '';
		$plain = self::html_to_plain_text( $html );
		$issues = [];
		$signals = [];

		if ( trim( $plain ) === '' ) {
			$issues[] = [
				'validator' => 'content_integrity',
				'code'      => 'CONTENT_EMPTY',
				'message'   => 'CONTENT_EMPTY: conținutul este gol după sanitizare.',
			];
			return [ 'ok' => false, 'issues' => $issues, 'signals' => $signals ];
		}

		$placeholder_patterns = [
			'/\bTODO\b/i'                                  => 'TODO marker',
			'/\blorem(\s+ipsum)?\b/i'                      => 'lorem placeholder',
			'/\bplaceholder\b/i'                           => 'placeholder marker',
			'/\bsemn[aă]tur[aă]\s*:\s*(?:\.\.\.|…)?\s*$/iu' => 'semnătură incompletă',
			'/\bde\s+completat\b/iu'                       => 'text de completat',
		];
		foreach ( $placeholder_patterns as $pattern => $label ) {
			if ( preg_match( $pattern, $plain ) ) {
				$issues[] = [
					'validator' => 'content_integrity',
					'code'      => 'CONTENT_PLACEHOLDER',
					'message'   => 'CONTENT_PLACEHOLDER: detectat ' . $label . '.',
				];
				$signals[] = $label;
			}
		}

		$last_line = self::last_non_empty_line( $plain );
		$last_line_trimmed = trim( $last_line );
		if ( $last_line_trimmed !== '' ) {
			$truncated_patterns = [
				'/\bMICRO:\s*[^\.\!\?]{0,40}$/u'                                    => 'linie MICRO: incompletă',
				'/\b(?:și|si|sau|pentru|cu|de|la|din|în|in)\s*$/iu'                 => 'final de propoziție tăiat',
				'/[:;,]\s*$/u'                                                       => 'punctuație de final fără continuare',
				'/\b(?:termen(?:ul)?\s+legal|24\s*[-–]\s*48\s*h?)\s*$/iu'           => 'claim concret tăiat la final',
			];
			foreach ( $truncated_patterns as $pattern => $label ) {
				if ( preg_match( $pattern, $last_line_trimmed ) ) {
					$issues[] = [
						'validator' => 'content_integrity',
						'code'      => 'CONTENT_TRUNCATION',
						'message'   => 'CONTENT_TRUNCATION: ' . $label . '.',
					];
					$signals[] = $last_line_trimmed;
					break;
				}
			}
		}

		if ( substr_count( $html, '<' ) !== substr_count( $html, '>' ) ) {
			$issues[] = [
				'validator' => 'content_integrity',
				'code'      => 'CONTENT_MALFORMED_HTML',
				'message'   => 'CONTENT_MALFORMED_HTML: număr inegal de delimitatori HTML (< / >).',
			];
		}

		return [
			'ok'      => empty( $issues ),
			'issues'  => $issues,
			'signals' => $signals,
		];
	}

	/**
	 * Detect unanchored concrete claims that can read as fabricated details.
	 *
	 * @param string $html Article HTML/plain.
	 * @param array  $research_pack Research pack payload.
	 * @return array{ok:bool,issues:array,matches:array}
	 */
	public static function validate_specific_claims( $html, array $research_pack = [] ) {
		$plain = self::html_to_plain_text( $html );
		$issues = [];
		$matches = [];
		$anchors = self::flatten_strings( $research_pack );
		$anchor_corpus = self::normalize_text( implode( ' ', $anchors ) );

		$patterns = [
			[ 'code' => 'CLAIM_INTERNAL_MEETING', 'regex' => '/\b(ședinț[ăe]|sedint[ăa])\s+intern[ăe]\b/iu' ],
			[ 'code' => 'CLAIM_EMPLOYEE_QUOTE', 'regex' => '/\bun\s+angajat\b[^.]{0,120}\b(a\s+spus|a\s+declarat|recunoștea|recunostea)\b/iu' ],
			[ 'code' => 'CLAIM_LEGAL_DEADLINE', 'regex' => '/\b(\d{1,3}\s*(?:-|–|to)?\s*\d{0,3}\s*(h|ore?|zile|săptăm[aâ]ni|luni)|termen(?:ul)?\s+legal)\b/iu' ],
			[ 'code' => 'CLAIM_LOCATION', 'regex' => '/\b(Cluj|București|Bucuresti|Iași|Iasi|Timișoara|Timisoara|Constanța|Constanta|Brașov|Brasov|Oradea|Sibiu)\b/u' ],
			[ 'code' => 'CLAIM_ENTITY', 'regex' => '/\b(Romsilva|Kaufland|WizzAir|Wizz\s*Air|CNSAS|Comisia\s+Electorală|Comisia\s+Electorala)\b/u' ],
		];

		foreach ( $patterns as $item ) {
			if ( empty( $item['regex'] ) ) {
				continue;
			}
			if ( ! preg_match_all( $item['regex'], $plain, $all, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $all[0] as $m ) {
				$raw_match = (string) ( $m[0] ?? '' );
				$offset = (int) ( $m[1] ?? 0 );
				$normalized_match = self::normalize_text( $raw_match );
				if ( $normalized_match === '' ) {
					continue;
				}
				$legal_context = true;
				if ( ( $item['code'] ?? '' ) === 'CLAIM_LEGAL_DEADLINE' ) {
					$legal_context = self::has_legal_deadline_context( $plain, $offset, self::safe_strlen( $raw_match ), $raw_match );
					// Numeric durations are allowed in practical/how-to content unless legal/procedural context is explicit.
					if ( ! $legal_context ) {
						continue;
					}
				}
				$anchored = ( $anchor_corpus !== '' && strpos( $anchor_corpus, $normalized_match ) !== false );
				$hypothetical = self::is_hypothetical_context( $plain, $offset, self::safe_strlen( $raw_match ) );
				$matches[] = [
					'code'         => $item['code'],
					'match'        => $raw_match,
					'offset'       => $offset,
					'legal_context'=> $legal_context,
					'anchored'     => $anchored,
					'hypothetical' => $hypothetical,
				];
				if ( $anchored || $hypothetical ) {
					continue;
				}
				$issues[] = [
					'validator' => 'specific_claims',
					'code'      => 'SPECIFIC_CLAIMS_UNANCHORED',
					'message'   => 'SPECIFIC_CLAIMS_UNANCHORED: claim concret fără ancorare/reformulare ipotetică (' . $item['code'] . ': ' . $raw_match . ').',
					'match'     => $raw_match,
				];
			}
		}

		return [
			'ok'      => empty( $issues ),
			'issues'  => $issues,
			'matches' => $matches,
		];
	}

	private static function has_legal_deadline_context( $plain, $offset, $length, $raw_match ) {
		$raw_match = self::normalize_text( (string) $raw_match );
		if ( strpos( $raw_match, 'termen legal' ) !== false ) {
			return true;
		}
		$offset = max( 0, (int) $offset );
		$length = max( 1, (int) $length );
		$start = max( 0, $offset - 120 );
		$window = self::safe_substr( (string) $plain, $start, 240 + $length );
		$window = self::normalize_text( $window );
		if ( $window === '' ) {
			return false;
		}
		$legal_markers = [
			'termen legal',
			'in termen de',
			'contestatie',
			'depunere',
			'plangere',
			'sesizare',
			'comisie electorala',
			'autoritate',
			'obligatie legala',
			'conform legii',
			'potrivit legii',
			'legea',
			'ordonanta',
			'hotarare',
			'regulament',
			'instanta',
			'judecator',
			'prescriptie',
			'sanctiune',
			'procedura',
			'validare',
		];
		foreach ( $legal_markers as $marker ) {
			if ( strpos( $window, $marker ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Detect obvious paragraph repetition and repeated n-gram blocks.
	 *
	 * @param string $html Article HTML/plain.
	 * @return array{ok:bool,issues:array,similar_pairs:array}
	 */
	public static function validate_repetition( $html ) {
		$html = is_string( $html ) ? $html : '';
		$paragraphs = self::extract_paragraphs( $html );
		$issues = [];
		$similar_pairs = [];

		$count = count( $paragraphs );
		if ( $count >= 2 ) {
			for ( $i = 0; $i < $count; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$a = $paragraphs[ $i ];
					$b = $paragraphs[ $j ];
					if ( self::safe_strlen( $a ) < 70 || self::safe_strlen( $b ) < 70 ) {
						continue;
					}
					$score = self::trigram_jaccard( $a, $b );
					if ( $score >= 0.82 ) {
						$similar_pairs[] = [
							'left'  => $i,
							'right' => $j,
							'score' => round( $score, 3 ),
						];
					}
				}
			}
		}
		if ( ! empty( $similar_pairs ) ) {
			$issues[] = [
				'validator' => 'repetition',
				'code'      => 'REPETITION_PARAGRAPHS',
				'message'   => 'REPETITION_PARAGRAPHS: există paragrafe cu similaritate ridicată (>= 0.82).',
				'pairs'     => $similar_pairs,
			];
		}

		$plain = self::normalize_text( self::html_to_plain_text( $html ) );
		$tokens = preg_split( '/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY );
		$window = 8;
		$seen = [];
		$duplicate_blocks = 0;
		if ( is_array( $tokens ) && count( $tokens ) >= $window ) {
			for ( $i = 0; $i <= count( $tokens ) - $window; $i++ ) {
				$gram = implode( ' ', array_slice( $tokens, $i, $window ) );
				if ( $gram === '' ) {
					continue;
				}
				$seen[ $gram ] = (int) ( $seen[ $gram ] ?? 0 ) + 1;
			}
			foreach ( $seen as $occurrences ) {
				if ( $occurrences > 1 ) {
					$duplicate_blocks++;
				}
			}
		}
		if ( $duplicate_blocks > 4 ) {
			$issues[] = [
				'validator' => 'repetition',
				'code'      => 'REPETITION_NGRAM',
				'message'   => 'REPETITION_NGRAM: blocuri repetate de text (n-gram) peste prag.',
				'blocks'    => $duplicate_blocks,
			];
		}

		return [
			'ok'            => empty( $issues ),
			'issues'        => $issues,
			'similar_pairs' => $similar_pairs,
		];
	}

	private static function extract_paragraphs( $html ) {
		$paragraphs = [];
		if ( preg_match_all( '/<p\b[^>]*>(.*?)<\/p>/is', $html, $m ) ) {
			foreach ( $m[1] as $chunk ) {
				$text = self::html_to_plain_text( (string) $chunk );
				$text = preg_replace( '/\s+/u', ' ', trim( $text ) );
				if ( $text !== '' ) {
					$paragraphs[] = $text;
				}
			}
		}
		if ( ! empty( $paragraphs ) ) {
			return $paragraphs;
		}
		$plain = self::html_to_plain_text( $html );
		$parts = preg_split( '/\n{2,}/u', $plain );
		if ( ! is_array( $parts ) ) {
			return [];
		}
		foreach ( $parts as $part ) {
			$part = preg_replace( '/\s+/u', ' ', trim( (string) $part ) );
			if ( $part !== '' ) {
				$paragraphs[] = $part;
			}
		}
		return $paragraphs;
	}

	private static function flatten_strings( $value ) {
		$out = [];
		if ( is_string( $value ) ) {
			$txt = trim( $value );
			if ( $txt !== '' ) {
				$out[] = $txt;
			}
			return $out;
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				$out = array_merge( $out, self::flatten_strings( $item ) );
			}
		}
		return $out;
	}

	private static function is_hypothetical_context( $plain, $offset, $length ) {
		$offset = max( 0, (int) $offset );
		$length = max( 1, (int) $length );
		$start = max( 0, $offset - 80 );
		$window = self::safe_substr( $plain, $start, 200 + $length );
		$window = self::normalize_text( $window );
		$markers = [
			'intr-un scenariu ipotetic',
			'scenariu ipotetic',
			'de exemplu',
			'sa presupunem',
			'presupunem ca',
			'imagineaza-ti',
			'ipotetic',
			'ar putea',
			'orientativ',
			'estimativ',
			'in general',
			'depinde de context',
		];
		foreach ( $markers as $marker ) {
			if ( strpos( $window, $marker ) !== false ) {
				return true;
			}
		}
		return false;
	}

	private static function trigram_jaccard( $a, $b ) {
		$ta = self::trigrams( $a );
		$tb = self::trigrams( $b );
		if ( empty( $ta ) || empty( $tb ) ) {
			return 0.0;
		}
		$set_a = array_flip( $ta );
		$set_b = array_flip( $tb );
		$inter = count( array_intersect_key( $set_a, $set_b ) );
		$union = count( array_unique( array_merge( $ta, $tb ) ) );
		return $union > 0 ? (float) $inter / (float) $union : 0.0;
	}

	private static function trigrams( $text ) {
		$text = self::normalize_text( $text );
		$text = preg_replace( '/\s+/u', ' ', trim( $text ) );
		$len = self::safe_strlen( $text );
		$out = [];
		if ( $len < 3 ) {
			return $out;
		}
		for ( $i = 0; $i <= $len - 3; $i++ ) {
			$out[] = self::safe_substr( $text, $i, 3 );
		}
		return array_values( array_unique( $out ) );
	}

	private static function last_non_empty_line( $text ) {
		$lines = preg_split( '/\R/u', (string) $text );
		if ( ! is_array( $lines ) ) {
			return trim( (string) $text );
		}
		for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
			$line = trim( (string) $lines[ $i ] );
			if ( $line !== '' ) {
				return $line;
			}
		}
		return '';
	}

	private static function html_to_plain_text( $html ) {
		$text = is_string( $html ) ? $html : '';
		$text = strip_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\R/u', "\n", $text );
		return trim( (string) $text );
	}

	private static function normalize_text( $text ) {
		$text = self::safe_strtolower( (string) $text );
		$text = strtr(
			$text,
			[
				'ă' => 'a',
				'â' => 'a',
				'î' => 'i',
				'ș' => 's',
				'ş' => 's',
				'ț' => 't',
				'ţ' => 't',
			]
		);
		$text = preg_replace( '/[^\p{L}\p{N}\s\-\:]/u', ' ', $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( (string) $text );
	}

	private static function safe_strlen( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( (string) $text, 'UTF-8' );
		}
		return strlen( (string) $text );
	}

	private static function safe_substr( $text, $start, $length = null ) {
		if ( function_exists( 'mb_substr' ) ) {
			if ( $length === null ) {
				return (string) mb_substr( (string) $text, (int) $start, null, 'UTF-8' );
			}
			return (string) mb_substr( (string) $text, (int) $start, (int) $length, 'UTF-8' );
		}
		if ( $length === null ) {
			return (string) substr( (string) $text, (int) $start );
		}
		return (string) substr( (string) $text, (int) $start, (int) $length );
	}

	private static function safe_strtolower( $text ) {
		if ( function_exists( 'mb_strtolower' ) ) {
			return (string) mb_strtolower( (string) $text, 'UTF-8' );
		}
		return strtolower( (string) $text );
	}
}
