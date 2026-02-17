<?php
namespace PG\PostsGenerator\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PrewriteGateHelper {
	const DEFAULT_TITLE_SIMILARITY_THRESHOLD = 0.22;

	private static function normalize( $text ) {
		if ( ! is_string( $text ) ) {
			return '';
		}
		$t = mb_strtolower( trim( $text ), 'UTF-8' );
		$t = strtr(
			$t,
			[
				'ă' => 'a',
				'â' => 'a',
				'î' => 'i',
				'ș' => 's',
				'ş' => 's',
				'ț' => 't',
				'ţ' => 't',
				'Ă' => 'a',
				'Â' => 'a',
				'Î' => 'i',
				'Ș' => 's',
				'Ş' => 's',
				'Ț' => 't',
				'Ţ' => 't',
				'Äƒ' => 'a',
				'Ã¢' => 'a',
				'Ã®' => 'i',
				'È™' => 's',
				'ÅŸ' => 's',
				'È›' => 't',
				'Å£' => 't',
			]
		);
		$t = preg_replace( '/[^\p{L}\p{N}\s]/u', ' ', $t );
		$t = preg_replace( '/\s+/u', ' ', $t );
		return trim( (string) $t );
	}

	private static function trigrams( $text ) {
		$normalized = self::normalize( $text );
		if ( $normalized === '' ) {
			return [];
		}
		$chars = preg_replace( '/\s+/u', ' ', $normalized );
		$len = mb_strlen( $chars, 'UTF-8' );
		if ( $len < 3 ) {
			return [ $chars ];
		}
		$out = [];
		for ( $i = 0; $i <= $len - 3; $i++ ) {
			$out[] = mb_substr( $chars, $i, 3, 'UTF-8' );
		}
		return array_values( array_unique( $out ) );
	}

	public static function trigram_jaccard( $a, $b ) {
		$ta = self::trigrams( $a );
		$tb = self::trigrams( $b );
		if ( empty( $ta ) || empty( $tb ) ) {
			return 0.0;
		}
		$intersection = count( array_intersect( $ta, $tb ) );
		$union = count( array_unique( array_merge( $ta, $tb ) ) );
		return $union > 0 ? ( $intersection / $union ) : 0.0;
	}

	public static function evaluate_title_guard( $brief_title, $candidate_title, $threshold = self::DEFAULT_TITLE_SIMILARITY_THRESHOLD ) {
		$brief_title = is_string( $brief_title ) ? trim( $brief_title ) : '';
		$candidate_title = is_string( $candidate_title ) ? trim( $candidate_title ) : '';
		$threshold = max( 0.05, min( 0.95, (float) $threshold ) );
		$similarity = self::trigram_jaccard( $brief_title, $candidate_title );
		$reject = ( $brief_title !== '' && $candidate_title !== '' && $similarity < $threshold );
		return [
			'brief_title'     => $brief_title,
			'candidate_title' => $candidate_title,
			'similarity'      => round( $similarity, 4 ),
			'threshold'       => $threshold,
			'reject'          => $reject,
		];
	}

	public static function build_brief_text_blob( $brief ) {
		$parts = [];
		$brief = is_array( $brief ) ? $brief : [];
		foreach ( [ 'title', 'subtitle', 'angle', 'audience' ] as $k ) {
			if ( ! empty( $brief[ $k ] ) && is_string( $brief[ $k ] ) ) {
				$parts[] = $brief[ $k ];
			}
		}
		$lists = [ 'structure_plan', 'outline', 'keywords', 'tldr_points', 'micro_scenarios' ];
		foreach ( $lists as $k ) {
			if ( ! empty( $brief[ $k ] ) && is_array( $brief[ $k ] ) ) {
				$parts[] = implode( ' ', array_map( 'strval', $brief[ $k ] ) );
			}
		}
		return trim( implode( ' ', $parts ) );
	}

	public static function detect_off_topic_hits( $text, $category ) {
		$category = self::normalize( (string) $category );
		$blob = self::normalize( (string) $text );
		if ( $blob === '' ) {
			return [];
		}
		$map = [
			'economie' => [
				'joaca',
				'joc',
				'jucarie',
				'jucarii',
				'copil',
				'copii',
				'consola',
				'raft',
				'aspirator',
				'eticheta',
				'detergent',
				'burete',
				'curatenie',
				'organizare casa',
			],
		];
		$terms = $map[ $category ] ?? [];
		if ( empty( $terms ) ) {
			return [];
		}
		$hits = [];
		foreach ( $terms as $term ) {
			$needle = self::normalize( $term );
			if ( $needle === '' ) {
				continue;
			}
			if ( strpos( $blob, $needle ) !== false ) {
				$hits[] = $needle;
			}
		}
		return array_values( array_unique( $hits ) );
	}

	public static function default_anchor_keywords( $subject, $category ) {
		$subject_norm = self::normalize( (string) $subject );
		$category = self::normalize( (string) $category );
		if ( $category === 'economie' && preg_match( '/\b(energie|kwh)\b/u', $subject_norm ) ) {
			return [ 'energie', 'kwh', 'pret', 'furnizor', 'contract', 'tarif' ];
		}
		$tokens = preg_split( '/\s+/u', $subject_norm, -1, PREG_SPLIT_NO_EMPTY );
		$stop = [ 'de', 'si', 'la', 'in', 'cu', 'pentru', 'din', 'pe', 'un', 'o', 'ce', 'cum', 'este' ];
		$out = [];
		foreach ( $tokens as $tk ) {
			if ( mb_strlen( $tk, 'UTF-8' ) < 4 || in_array( $tk, $stop, true ) ) {
				continue;
			}
			$out[] = $tk;
			if ( count( $out ) >= 6 ) {
				break;
			}
		}
		return array_values( array_unique( $out ) );
	}

	public static function keyword_coverage( $text, $keywords ) {
		$blob = self::normalize( (string) $text );
		$required = [];
		foreach ( (array) $keywords as $kw ) {
			$kw_norm = self::normalize( (string) $kw );
			if ( $kw_norm !== '' ) {
				$required[] = $kw_norm;
			}
		}
		$required = array_values( array_unique( $required ) );
		if ( empty( $required ) ) {
			return [
				'required' => [],
				'matched'  => [],
				'coverage' => 1.0,
			];
		}
		$matched = [];
		foreach ( $required as $kw ) {
			if ( strpos( $blob, $kw ) !== false ) {
				$matched[] = $kw;
			}
		}
		$matched = array_values( array_unique( $matched ) );
		return [
			'required' => $required,
			'matched'  => $matched,
			'coverage' => count( $required ) > 0 ? ( count( $matched ) / count( $required ) ) : 1.0,
		];
	}

	public static function evaluate_prewrite_focus( $brief, $subject, $category, $anchor_keywords = [] ) {
		$brief_text = self::build_brief_text_blob( (array) $brief );
		$off_topic_hits = self::detect_off_topic_hits( $brief_text, (string) $category );
		$required_keywords = ! empty( $anchor_keywords ) ? array_values( array_unique( array_map( 'strval', (array) $anchor_keywords ) ) ) : self::default_anchor_keywords( (string) $subject, (string) $category );
		$coverage = self::keyword_coverage( $brief_text, $required_keywords );
		$required_count = count( $coverage['required'] );
		$min_required = 1;
		if ( $required_count >= 4 ) {
			$min_required = 2;
		} elseif ( $required_count === 0 ) {
			$min_required = 0;
		}
		$reasons = [];
		if ( ! empty( $off_topic_hits ) ) {
			$reasons[] = 'PREWRITE_OFFTOPIC: off-topic tokens found: ' . implode( ', ', $off_topic_hits );
		}
		if ( count( $coverage['matched'] ) < $min_required ) {
			$reasons[] = 'PREWRITE_KEYWORD_COVERAGE_LOW: required ' . $min_required . ' keyword(s), matched ' . count( $coverage['matched'] ) . '. Expected: ' . implode( ', ', $coverage['required'] );
		}
		return [
			'ok'               => empty( $reasons ),
			'off_topic_hits'   => $off_topic_hits,
			'keyword_required' => $coverage['required'],
			'keyword_matched'  => $coverage['matched'],
			'minimum_required' => $min_required,
			'reasons'          => $reasons,
		];
	}

	public static function detect_safe_mode_claims( $text ) {
		$text = self::normalize( (string) $text );
		if ( $text === '' ) {
			return [];
		}
		$matches = [];
		if ( preg_match( '/\b\d{1,3}(?:\s*[-–]\s*\d{1,3})?\s*(ore?|zile|saptamani|luni|ani|lei|ron|%|kwh)\b/u', $text, $m ) ) {
			$matches[] = [ 'code' => 'SAFE_MODE_NUMERIC_CLAIM', 'match' => $m[0] ];
		}
		if ( preg_match( '/\bspv\b/u', $text, $m ) ) {
			$matches[] = [ 'code' => 'SAFE_MODE_SPV_CLAIM', 'match' => $m[0] ];
		}
		return $matches;
	}
}
