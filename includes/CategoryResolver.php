<?php
/**
 * Resolve best WordPress category (slug) from text (title/subject).
 * Heuristic + optional OpenAI.
 *
 * @deprecated Use CategoryClassifier for all category resolution (schedule_wp, candidates, etc.).
 * @package PG\PostsGenerator
 */

namespace PG\PostsGenerator;

defined( 'ABSPATH' ) || exit;

/** @deprecated Use CategoryClassifier */
final class CategoryResolver {

	/**
	 * Heuristic keyword → slug mapping (Romanian). One slug per row; first match wins by score.
	 *
	 * @var array<string, array{slug: string, keywords: string[]}>
	 */
	private static function get_heuristic_map() {
		return [
			'organizare' => [
				'slug'     => 'organizare',
				'keywords' => [ 'bagaj', 'valiză', 'valiza', 'listă', 'lista', 'checklist', 'organizare', 'organizezi', 'depozitare', 'raft', 'dulap', 'sertar', 'untold', 'festival', 'pregătit', 'pregatit', 'împachetat', 'impachetat', 'travel', 'călătorie', 'calatorie' ],
			],
			'retete' => [
				'slug'     => 'retete',
				'keywords' => [ 'rețet', 'retet', 'ingrediente', 'rețetă', 'reteta', 'mâncare', 'mancare', 'gătit', 'gatit', 'coacere', 'salată', 'salata', 'sos', 'ciorbă', 'ciorba', 'desert' ],
			],
			'gradinarit' => [
				'slug'     => 'gradinarit',
				'keywords' => [ 'grădin', 'gradin', 'plant', 'udat', 'flori', 'răsad', 'rasad', 'semințe', 'seminte', 'sol', 'fertilizare', 'tăieri', 'taieri', 'livadă', 'livada' ],
			],
			'curatenie' => [
				'slug'     => 'curatenie',
				'keywords' => [ 'curăț', 'curat', 'curățenie', 'curatenie', 'igien', 'aspir', 'spălat', 'spalat', 'detergent', 'chiuvetă', 'chiuveta', 'baie', 'bucătărie', 'bucatarie', 'pode', 'geam', 'faianță', 'faianta' ],
			],
			'casa-intretinere' => [
				'slug'     => 'casa-intretinere',
				'keywords' => [ 'casă', 'casa', 'întreținere', 'intretinere', 'reparații', 'reparatii', 'instalații', 'instalatii', 'termoficient', 'izolație', 'izolatie' ],
			],
		];
	}

	/**
	 * Resolve best category slug from text.
	 *
	 * @param string $text             Title or subject (e.g. "bagaj Untold 2026").
	 * @param array  $available_slugs  Allowed slugs (e.g. from Settings::get('categories')).
	 * @param array  $opts             Optional: ['allow_openai' => true].
	 * @return array{slug: string, confidence: float, method: string, debug?: array}
	 */
	public static function resolve_best_category( $text, array $available_slugs, array $opts = [] ) {
		$text = is_string( $text ) ? trim( $text ) : '';
		$available_slugs = array_filter( array_map( 'strval', $available_slugs ) );
		if ( empty( $available_slugs ) ) {
			$available_slugs = [ 'curatenie', 'organizare', 'retete', 'gradinarit' ];
		}
		$allow_openai = ! empty( $opts['allow_openai'] );
		$use_ai = $allow_openai && (bool) Settings::get( 'pg_enable_category_ai', false ) && \PG\PostsGenerator\Providers\OpenAI::has_key();

		// 1) Heuristic scoring
		$scores = [];
		$map = self::get_heuristic_map();
		$text_lower = mb_strtolower( $text );
		$text_norm = self::normalize_for_match( $text_lower );
		foreach ( $map as $key => $data ) {
			$slug = $data['slug'];
			if ( ! in_array( $slug, $available_slugs, true ) ) {
				continue;
			}
			$score = 0;
			foreach ( $data['keywords'] as $kw ) {
				$kw_norm = self::normalize_for_match( $kw );
				if ( $kw_norm === '' ) {
					continue;
				}
				if ( mb_strpos( $text_norm, $kw_norm ) !== false || mb_strpos( $text_lower, mb_strtolower( $kw ) ) !== false ) {
					$score += 1;
				}
			}
			if ( $score > 0 ) {
				$scores[ $slug ] = $score;
			}
		}
		arsort( $scores, SORT_NUMERIC );
		$heuristic_slug = null;
		$heuristic_confidence = 0.0;
		if ( ! empty( $scores ) ) {
			$top = array_key_first( $scores );
			$heuristic_slug = $top;
			$max_score = (float) max( $scores );
			$heuristic_confidence = min( 1.0, 0.3 + ( $max_score * 0.15 ) );
		}
		if ( ! $heuristic_slug ) {
			$heuristic_slug = $available_slugs[0];
			$heuristic_confidence = 0.2;
		}

		// 2) Optional OpenAI
		if ( $use_ai && class_exists( '\PG\PostsGenerator\Providers\OpenAI' ) ) {
			$list = implode( ', ', $available_slugs );
			$prompt = "Pentru titlul/subiectul de articol în română de mai jos, alege UN SINGUR slug de categorie din lista dată. Răspunde DOAR cu slug-ul, fără punctuație sau explicații.\nLista de slug-uri: $list\n\nTitlul: " . substr( $text, 0, 300 );
			$out = \PG\PostsGenerator\Providers\OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 50 );
			if ( empty( $out['error'] ) && ! empty( $out['content'] ) ) {
				$ai_slug = trim( preg_replace( '/[^a-z0-9\-]/', '', strtolower( $out['content'] ) ) );
				if ( in_array( $ai_slug, $available_slugs, true ) ) {
					return [
						'slug'       => $ai_slug,
						'confidence' => 0.85,
						'method'     => 'openai',
						'debug'      => [ 'heuristic_slug' => $heuristic_slug, 'heuristic_confidence' => $heuristic_confidence ],
					];
				}
			}
		}

		return [
			'slug'       => $heuristic_slug,
			'confidence' => $heuristic_confidence,
			'method'     => 'heuristic',
			'debug'      => [ 'scores' => $scores ],
		];
	}

	private static function normalize_for_match( $s ) {
		$s = mb_strtolower( (string) $s );
		$map = [ 'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't' ];
		return strtr( $s, $map );
	}
}
