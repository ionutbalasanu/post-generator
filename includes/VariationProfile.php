<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mandatory variation profile per article: angle, format, hook_style, signature_sections, banned_phrases.
 * Stored in payload + history (wp_options). Used to force structural and phrasing variety.
 */
final class VariationProfile {

	const ANGLES = [
		'practical_quick', 'problem_solution', 'before_after', 'mistakes_avoid',
		'step_by_step', 'comparison', 'myth_vs_fact', 'seasonal', 'budget', 'time_saver',
		'beginner_friendly', 'deep_dive',
	];

	const FORMATS = [
		'classic_guide', 'checklist_first', 'listicle', 'howto_compact',
		'myth_fact', 'comparison_table', 'scenario_based', 'qa_style',
	];

	const HOOK_STYLES = [
		'scene',           // scenă scurtă
		'soft_stat',       // statistică soft (fără cifre inventate)
		'concrete_problem',// problemă concretă
		'mini_dialog',     // mini-dialog
		'before_after',    // before/after
		'confession',      // confesiune
		'challenge_10min', // provocare 10 minute
		'question',        // întrebare retorică
		'direct_benefit',  // beneficiu direct
		'contrast',        // contrast (înainte/după)
	];

	const SIGNATURE_SECTIONS = [
		'greșeli_frecvente', 'dacă_nu_merge', 'mini_checklist', 'tabel_comparație',
		'întrebări_frecvente', 'pași_rapizi', 'resurse_extra', 'semnătura_autor',
		'ce_evita', 'când_să_apelezi', 'variante_eco', 'plan_săptămânal',
	];

	const OPTION_PROFILE_HISTORY = 'pg_variation_profile_history';
	const OPTION_PHRASE_HISTORY  = 'pg_phrase_history';
	const MAX_PROFILE_HISTORY    = 30;
	const MAX_PHRASE_HISTORY     = 20;
	const PHRASES_PER_ARTICLE    = 12;
	const BANNED_PHRASES_N       = 12;

	/**
	 * Build a new random profile, avoiding recent ones.
	 *
	 * @return array{angle: string, format: string, hook_style: string, signature_sections: array, banned_phrases: array}
	 */
	public static function create() {
		$recent = self::get_profile_history();
		$used_combos = [];
		foreach ( $recent as $entry ) {
			$key = ( $entry['angle'] ?? '' ) . '|' . ( $entry['format'] ?? '' ) . '|' . ( $entry['hook_style'] ?? '' );
			$used_combos[ $key ] = true;
		}
		$angle = self::ANGLES[ array_rand( self::ANGLES ) ];
		$format = self::FORMATS[ array_rand( self::FORMATS ) ];
		$hook = self::HOOK_STYLES[ array_rand( self::HOOK_STYLES ) ];
		$key = $angle . '|' . $format . '|' . $hook;
		$attempts = 0;
		while ( isset( $used_combos[ $key ] ) && $attempts < 15 ) {
			$angle = self::ANGLES[ array_rand( self::ANGLES ) ];
			$format = self::FORMATS[ array_rand( self::FORMATS ) ];
			$hook = self::HOOK_STYLES[ array_rand( self::HOOK_STYLES ) ];
			$key = $angle . '|' . $format . '|' . $hook;
			$attempts++;
		}
		$sig = (array) array_rand( array_flip( self::SIGNATURE_SECTIONS ), 2 );
		if ( count( $sig ) < 2 ) {
			$sig = array_slice( self::SIGNATURE_SECTIONS, 0, 2 );
		}
		$banned = self::get_banned_phrases();
		return [
			'angle'              => $angle,
			'format'             => $format,
			'hook_style'         => $hook,
			'signature_sections' => array_values( $sig ),
			'banned_phrases'     => $banned,
		];
	}

	/**
	 * Get banned phrases from last N articles (signal phrases to avoid repeating).
	 *
	 * @param int $n Number of recent articles to pull from (default from settings).
	 * @return array<string>
	 */
	public static function get_banned_phrases( $n = null ) {
		if ( $n === null ) {
			$n = (int) Settings::get( 'pg_title_rolling_window', 20 );
		}
		$n = max( 5, min( 30, $n ) );
		$history = get_option( self::OPTION_PHRASE_HISTORY, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history = array_slice( $history, -$n );
		$phrases = [];
		foreach ( $history as $entry ) {
			if ( ! empty( $entry['phrases'] ) && is_array( $entry['phrases'] ) ) {
				foreach ( $entry['phrases'] as $p ) {
					$p = trim( (string) $p );
					if ( $p !== '' && mb_strlen( $p ) > 10 ) {
						$phrases[] = $p;
					}
				}
			}
		}
		$phrases = array_values( array_unique( $phrases ) );
		return array_slice( $phrases, -self::BANNED_PHRASES_N );
	}

	/**
	 * Record signal phrases from a published article (call from schedule_wp).
	 *
	 * @param int    $run_id
	 * @param int    $wp_post_id
	 * @param string $content_html
	 */
	public static function record_phrases_from_content( $run_id, $wp_post_id, $content_html ) {
		$plain = wp_strip_all_tags( $content_html );
		$plain = html_entity_decode( $plain, ENT_QUOTES, 'UTF-8' );
		$phrases = [];
		// First 2 sentences (intro).
		if ( preg_match_all( '/[^.!?]+[.!?]+/u', $plain, $m ) && ! empty( $m[0] ) ) {
			foreach ( array_slice( $m[0], 0, 3 ) as $s ) {
				$s = trim( $s );
				if ( mb_strlen( $s ) >= 15 && mb_strlen( $s ) <= 120 ) {
					$phrases[] = $s;
				}
			}
		}
		// First 80 chars as generic opener pattern
		$chunk = mb_substr( $plain, 0, 80 );
		if ( mb_strlen( $chunk ) >= 20 ) {
			$phrases[] = $chunk;
		}
		// Extract H2-like lines (from content if we have headings)
		if ( preg_match_all( '/<h[23][^>]*>([^<]+)</u', $content_html, $h ) && ! empty( $h[1] ) ) {
			foreach ( array_slice( $h[1], 0, 5 ) as $t ) {
				$t = trim( wp_strip_all_tags( $t ) );
				if ( $t !== '' && mb_strlen( $t ) <= 80 ) {
					$phrases[] = $t;
				}
			}
		}
		$phrases = array_slice( array_unique( $phrases ), 0, self::PHRASES_PER_ARTICLE );
		$history = get_option( self::OPTION_PHRASE_HISTORY, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = [
			'run_id'     => $run_id,
			'wp_post_id' => $wp_post_id,
			'phrases'    => $phrases,
			'created_at' => current_time( 'mysql' ),
		];
		$history = array_slice( $history, -self::MAX_PHRASE_HISTORY );
		update_option( self::OPTION_PHRASE_HISTORY, $history );
	}

	/**
	 * Save profile to history (ring buffer).
	 *
	 * @param array $profile
	 */
	public static function record_profile( $profile ) {
		if ( empty( $profile['angle'] ) ) {
			return;
		}
		$history = get_option( self::OPTION_PROFILE_HISTORY, [] );
		if ( ! is_array( $history ) ) {
			$history = [];
		}
		$history[] = array_merge( $profile, [ 'created_at' => current_time( 'mysql' ) ] );
		$history = array_slice( $history, -self::MAX_PROFILE_HISTORY );
		update_option( self::OPTION_PROFILE_HISTORY, $history );
	}

	/**
	 * @return array<array>
	 */
	private static function get_profile_history() {
		$h = get_option( self::OPTION_PROFILE_HISTORY, [] );
		return is_array( $h ) ? $h : [];
	}

	/**
	 * Get hook style label for prompts (Romanian).
	 *
	 * @param string $hook_style
	 * @return string
	 */
	public static function get_hook_instruction( $hook_style ) {
		$map = [
			'scene'            => 'Începe cu o scenă scurtă (1-2 propoziții), concretă, fără „Te-ai întrebat” sau „Ajungi în grabă”.',
			'soft_stat'        => 'Începe cu o observație generală (fără cifre inventate), ex: „Mulți oameni…” / „În practică…”',
			'concrete_problem' => 'Începe cu o problemă concretă pe care readerul o recunoaște imediat.',
			'mini_dialog'      => 'Începe cu un mini-dialog (1-2 replici) sau o întrebare directă.',
			'before_after'     => 'Începe cu contrast înainte/după (scurt, fără clișee).',
			'confession'       => 'Începe cu o „confesiune” scurtă (ex: „Am făcut și eu greșeala asta…”).',
			'challenge_10min'  => 'Începe cu o provocare de tip „în 10 minute poți…”.',
			'question'         => 'Începe cu o întrebare retorică puternică, specifică subiectului.',
			'direct_benefit'   => 'Începe cu beneficiul direct (ce obții dacă aplici).',
			'contrast'         => 'Începe cu un contrast clar (ex: cum era vs cum e acum).',
		];
		return isset( $map[ $hook_style ] ) ? $map[ $hook_style ] : $map['scene'];
	}

	/**
	 * Clear profile and phrase history (on reset similarity).
	 */
	public static function reset_history() {
		update_option( self::OPTION_PROFILE_HISTORY, [] );
		update_option( self::OPTION_PHRASE_HISTORY, [] );
	}
}
