<?php
/**
 * Classify topic/candidate into one of the allowed category slugs (top-level or casa-living sub).
 * Used at RSS import, candidate build, and run creation. Heuristics + optional LLM fallback.
 *
 * @package PG\PostsGenerator
 */

namespace PG\PostsGenerator;

defined( 'ABSPATH' ) || exit;

final class CategoryClassifier {

	/** Top-level category slugs (max ~10). */
	const TOP_LEVEL_SLUGS = [
		'actualitate',
		'politica',
		'economie',
		'tehnologie',
		'sport',
		'cultura',
		'travel',
		'sanatate-lifestyle',
		'casa-living',
		'ghiduri',
	];

	/** Subcategories under casa-living (template-driven prompts apply only to these). */
	const CASA_LIVING_SUB = [ 'curatenie', 'organizare', 'retete', 'gradinarit' ];

	/** Minimum confidence to use heuristic result; below this use fallback slug. */
	const CONFIDENCE_THRESHOLD = 0.35;

	/**
	 * Classify title (+ optional brief/seed) into best allowed category.
	 *
	 * @param string $title         Topic/signal title or subject.
	 * @param string $brief_or_seed Optional extra text (brief, seed).
	 * @param array  $allowed_slugs Allowed category slugs (from settings). If empty, uses all top-level + casa sub.
	 * @param array  $opts         Optional: ['allow_openai' => true, 'fallback_slug' => 'actualitate'].
	 * @return array{category_slug: string, confidence: float, reason: string, method: string}
	 */
	public static function classify( $title, $brief_or_seed = '', array $allowed_slugs = [], array $opts = [] ) {
		$title = is_string( $title ) ? trim( $title ) : '';
		$brief_or_seed = is_string( $brief_or_seed ) ? trim( $brief_or_seed ) : '';
		$text = $title . ' ' . $brief_or_seed;
		if ( $text === '' ) {
			$fallback = self::get_fallback_slug( $opts );
			return [
				'category_slug' => $fallback,
				'confidence'    => 0,
				'reason'        => 'empty_input',
				'method'        => 'fallback',
			];
		}
		$all_slugs = array_merge( self::TOP_LEVEL_SLUGS, self::CASA_LIVING_SUB );
		if ( empty( $allowed_slugs ) ) {
			$allowed_slugs = $all_slugs;
		}
		$allowed_slugs = array_values( array_unique( array_filter( array_map( 'strval', $allowed_slugs ) ) ) );

		$scores = self::heuristic_scores( $text, $allowed_slugs );
		arsort( $scores, SORT_NUMERIC );
		$top_slug = array_key_first( $scores );
		$top_score = $top_slug !== null ? (float) $scores[ $top_slug ] : 0;
		$second_score = 0;
		if ( count( $scores ) >= 2 ) {
			$vals = array_values( $scores );
			$second_score = (float) ( $vals[1] ?? 0 );
		}
		$confidence = self::score_to_confidence( $top_score, $second_score );
		$reason = $top_slug ? self::reason_from_slug( $top_slug, $scores ) : 'no_match';

		if ( $top_slug === null || ! in_array( $top_slug, $allowed_slugs, true ) ) {
			$top_slug = self::get_fallback_slug( $opts );
			if ( ! in_array( $top_slug, $allowed_slugs, true ) ) {
				$top_slug = $allowed_slugs[0] ?? 'actualitate';
			}
			$confidence = 0.2;
			$reason = 'no_match_fallback';
		} elseif ( $confidence < self::CONFIDENCE_THRESHOLD ) {
			$top_slug = self::get_fallback_slug( $opts );
			if ( ! in_array( $top_slug, $allowed_slugs, true ) ) {
				$top_slug = $allowed_slugs[0] ?? 'actualitate';
			}
			$confidence = 0.25;
			$reason = 'low_confidence_fallback';
		}

		// Optional OpenAI
		$allow_openai = ! empty( $opts['allow_openai'] ) && Settings::get( 'pg_enable_category_ai', false ) && \PG\PostsGenerator\Providers\OpenAI::has_key();
		if ( $allow_openai && class_exists( '\PG\PostsGenerator\Providers\OpenAI' ) ) {
			$list = implode( ', ', $allowed_slugs );
			$prompt = "Pentru titlul de mai jos, alege UN SINGUR slug din lista. Răspunde DOAR cu slug-ul, fără punctuație.\nLista: $list\n\nTitlu: " . substr( $title, 0, 300 );
			$out = \PG\PostsGenerator\Providers\OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 50 );
			if ( empty( $out['error'] ) && ! empty( $out['content'] ) ) {
				$ai_slug = trim( preg_replace( '/[^a-z0-9\-]/', '', strtolower( $out['content'] ) ) );
				if ( in_array( $ai_slug, $allowed_slugs, true ) ) {
					return [
						'category_slug' => $ai_slug,
						'confidence'    => 0.85,
						'reason'        => 'openai',
						'method'        => 'openai',
					];
				}
			}
		}

		return [
			'category_slug' => $top_slug,
			'confidence'    => $confidence,
			'reason'        => $reason,
			'method'        => 'heuristic',
		];
	}

	private static function get_fallback_slug( array $opts ) {
		if ( ! empty( $opts['fallback_slug'] ) && is_string( $opts['fallback_slug'] ) ) {
			return $opts['fallback_slug'];
		}
		return (string) Settings::get( 'pg_category_fallback', 'actualitate' );
	}

	/**
	 * Heuristic keyword → slug mapping (Romanian). Returns score per allowed slug.
	 *
	 * @return array<string, float>
	 */
	private static function heuristic_scores( $text, array $allowed_slugs ) {
		$text_lower = mb_strtolower( $text );
		$text_norm = self::normalize_ro( $text_lower );
		$map = self::get_keyword_map();
		$scores = [];
		foreach ( $map as $slug => $keywords ) {
			if ( ! in_array( $slug, $allowed_slugs, true ) ) {
				continue;
			}
			$score = 0;
			foreach ( $keywords as $kw ) {
				$kw_norm = self::normalize_ro( $kw );
				if ( $kw_norm === '' ) {
					continue;
				}
				if ( mb_strpos( $text_norm, $kw_norm ) !== false || mb_strpos( $text_lower, mb_strtolower( $kw ) ) !== false ) {
					$score += 1.0;
				}
			}
			if ( $score > 0 ) {
				$scores[ $slug ] = $score;
			}
		}
		return $scores;
	}

	private static function get_keyword_map() {
		return [
			'politica'         => [ 'politic', 'guvern', 'parlament', 'partid', 'election', 'alegeri', 'lege', 'proiect de lege', 'ministru', 'președinte', 'presedinte', 'românia', 'romania', 'ue', 'bruxelles', 'război', 'razboi', 'nato', 'romsilva', 'proces', 'instanță', 'instanta', 'justiție', 'justitie', 'grevă', 'greva', 'primarii', 'primării', 'bolojan', 'trump', 'magistrați', 'magistrati', 'pensii', 'ucraina', 'rubio', 'delegație', 'congres', 'sua', 'pace', 'elementul-cheie', 'condiții pace' ],
			'economie'         => [ 'economie', 'bancă', 'banca', 'bursă', 'bursa', 'profit', 'companie', 'companii', 'investiții', 'investitii', 'piață', 'piata', 'inflație', 'inflatie', 'buget', 'taxe', 'lei', 'eur', 'dividende', 'acțiuni', 'actiuni', 'datorii', 'firme la stat', 'plafonare', 'gaze', 'autorizații', 'taxi', 'bucurești', 'kaufland', 'reduceri', 'dragobete', 'salarii', 'cheltuieli', 'rezidențial', 'piața imobiliară' ],
			'tehnologie'       => [ 'tehnologie', 'tech', 'software', 'app', 'aplicație', 'aplicatie', 'smartphone', 'laptop', 'ai', 'inteligentă artificială', 'chatgpt', 'digital', 'internet', 'rețea', 'retea', 'server', 'cloud', 'startup', 'it ', 'snapdragon', 'sony', 'wf-1000xm6', 'xm6', 'dispozitiv', 'headphone', 'căști', 'casti', 'android', 'motor', 'hybrid', 'dacia' ],
			'sport'           => [ 'sport', 'fotbal', 'meci', 'liga', 'campionat', 'echipă', 'echipa', 'jucător', 'jucator', 'gol', 'Lucescu', 'Hagi', 'națională', 'nationala', 'olimpic', 'atlet', 'tenis', 'basket', 'handbal', 'volei', 'antrenor', 'sportivă', 'sportiva', 'jutta', 'leerdam', 'trăistariu', 'traistariu', 'rapid', 'transfer', 'cedare', 'mercato', 'realizări', 'realizari', 'carieră', 'cariera', 'aur olimpic', 'record mondial' ],
			'cultura'         => [ 'cultur', 'festival', 'untold', 'concert', 'muzică', 'muzica', 'film', 'teatru', 'artă', 'arta', 'carte', 'literatură', 'expoziție', 'expozitie', 'eveniment', 'artist', 'trupa', 'trupă', 'bilete', 'ticket', 'tickets', 'untold 2026', 'ghid bilete' ],
			'travel'          => [ 'travel', 'călătorie', 'calatorie', 'vacanță', 'vacanta', 'wizz', 'wizzair', 'ryanair', 'bagaj', 'valiză', 'valiza', 'avion', 'aeroport', 'hotel', 'destinație', 'destinatie', 'oraș', 'oras', 'țară', 'tara', 'viza', 'pașaport', 'pasaport', 'politica de bagaje', 'zbor', 'zboruri', 'check-in', 'oferte wizz', 'wizz air' ],
			'sanatate-lifestyle' => [ 'sănătate', 'sanatate', 'medic', 'boală', 'boala', 'dietă', 'dieta', 'nutriție', 'nutritie', 'fitness', 'somn', 'stres', 'bien-being', 'lifestyle', 'wellness', 'remediu', 'tratament', 'vitamine', 'supliment', 'tratament agresiv', 'medicină', 'absolvenți medicină' ],
			'casa-living'     => [ 'casă', 'casa', 'living', 'gospodărie', 'gospodarie', 'găteală', 'gateala', 'curățenie', 'curatenie', 'organizare casă', 'organizare casa', 'bucătărie', 'bucatarie', 'baie', 'întreținere', 'intretinere' ],
			'curatenie'        => [ 'curăț', 'curat', 'curățenie', 'curatenie', 'curățare', 'curatare', 'igien', 'aspir', 'spălat', 'spalat', 'detergent', 'chiuvetă', 'chiuveta', 'pode', 'geam', 'faianță', 'faianta', 'murdărie', 'murdarie' ],
			'organizare'       => [ 'listă', 'lista', 'checklist', 'organizare', 'depozitare', 'raft', 'dulap', 'sertar', 'pregătit', 'pregatit', 'împachetat', 'impachetat' ],
			'retete'           => [ 'rețet', 'retet', 'ingrediente', 'rețetă', 'reteta', 'mâncare', 'mancare', 'gătit', 'gatit', 'coacere', 'salată', 'salata', 'sos', 'ciorbă', 'ciorba', 'desert', 'tort', 'prăjitură', 'prajitura' ],
			'gradinarit'       => [ 'grădin', 'gradin', 'plant', 'udat', 'flori', 'răsad', 'rasad', 'semințe', 'seminte', 'sol', 'fertilizare', 'tăieri', 'taieri', 'livadă', 'livada', 'ghiveci' ],
			'ghiduri'          => [ 'ghid', 'ghid de cumpărare', 'ghid de cumparare', 'cum să', 'cum sa', 'pași', 'pasi', 'tutorial', 'sfaturi', 'recomandări', 'recomandari', 'comparativ', 'top 10', 'best ', 'ce să alegi', 'ce sa alegi' ],
			'actualitate'      => [ 'știre', 'stire', 'news', 'azi', 'recent', 'declarație', 'declaratie', 'sursă', 'sursa', 'raport', 'eveniment', 'ultimă oră', 'ultima ora' ],
		];
	}

	private static function normalize_ro( $s ) {
		$s = mb_strtolower( (string) $s );
		$map = [ 'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't' ];
		return strtr( $s, $map );
	}

	private static function score_to_confidence( $top, $second ) {
		if ( $top <= 0 ) {
			return 0;
		}
		$gap = $top - $second;
		$base = min( 1.0, 0.25 + $top * 0.12 );
		if ( $gap >= 2 ) {
			return min( 1.0, $base + 0.15 );
		}
		if ( $gap >= 1 ) {
			return $base;
		}
		return max( 0.2, $base - 0.15 );
	}

	private static function reason_from_slug( $slug, array $scores ) {
		$score = isset( $scores[ $slug ] ) ? $scores[ $slug ] : 0;
		return 'keywords_score_' . (int) $score;
	}

	/**
	 * Whether the category is one of the template-driven (casa-living subcategories).
	 *
	 * @param string $category_slug
	 * @return bool
	 */
	public static function is_template_driven_category( $category_slug ) {
		return in_array( (string) $category_slug, self::CASA_LIVING_SUB, true );
	}

	/**
	 * All slugs that can be used (top-level + casa sub). For settings default / validation.
	 *
	 * @return string[]
	 */
	public static function all_slugs() {
		return array_merge( self::TOP_LEVEL_SLUGS, self::CASA_LIVING_SUB );
	}
}
