<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Template registry for category-driven article generation.
 * Two templates per category; rotation and subtopic diversification.
 *
 * To add a new template: add an entry to TEMPLATES with template_slug, category_slug,
 * title_pattern (optional), hook_rules, outline_sections, mandatory_constraints, optional_modules.
 * To add subtopics: extend the SUBTOPIC_POOLS array for that category.
 */
final class CategoryTemplates {

	const OPTION_LAST_TEMPLATE = 'pg_last_used_template_per_category';
	const OPTION_SUBTOPICS_PREFIX = 'pg_last_used_subtopics_';
	const SUBTOPIC_HISTORY_SIZE = 50;

	/** @var array[] */
	private static $templates = null;

	/** @var array */
	private static $subtopic_pools = null;

	/**
	 * All templates (2 per category). Keys: template_slug.
	 *
	 * @return array[]
	 */
	public static function get_all_templates() {
		if ( self::$templates !== null ) {
			return self::$templates;
		}
		self::$templates = [
			// ── curatenie ──
			'curatenie_plan_rapid' => [
				'template_slug'          => 'curatenie_plan_rapid',
				'category_slug'          => 'curatenie',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation (no ":", "-", "—").',
				'outline_sections'       => [
					'Obiectiv clar (1 short paragraph)',
					'Checklist 10–20 min (numbered steps)',
					'Ordinea corectă (dry before wet; top to bottom)',
					'Produse minime (3 + alternatives)',
					'Greșeli frecvente (bullets)',
					'Rutina 5 min/zi (micro-routine)',
				],
				'mandatory_constraints'  => 'Style: practical, short sentences. Bans: no generic "Cum să…" title; no clickbait.',
				'optional_modules'      => [ 'tldr', 'checklist', 'warning_callout' ],
			],
			'curatenie_problema_specifica' => [
				'template_slug'          => 'curatenie_problema_specifica',
				'category_slug'          => 'curatenie',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Ce problemă rezolvi (calcar/grasime/miros etc)',
					'De ce apare (simple)',
					'Soluții: ușor/mediu/greu',
					'Ce NU face (bullets)',
					'Prevenție',
					'FAQ (3 Q)',
				],
				'mandatory_constraints'  => 'Style: problem-solution. Bans: no generic title; no invented statistics.',
				'optional_modules'      => [ 'tldr', 'faq', 'warning_callout' ],
			],
			// ── gradinarit ──
			'gradinarit_calendar' => [
				'template_slug'          => 'gradinarit_calendar',
				'category_slug'          => 'gradinarit',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Context sezon',
					'Plan pe săptămână (3 sesiuni)',
					'Unelte minime',
					'Greșeli comune RO',
					'Dacă ai balcon/spațiu mic',
				],
				'mandatory_constraints'  => 'Style: calendar/seasonal. Bans: no toxic plant claims; no invented stats.',
				'optional_modules'      => [ 'tldr', 'checklist' ],
			],
			'gradinarit_diagnostic' => [
				'template_slug'          => 'gradinarit_diagnostic',
				'category_slug'          => 'gradinarit',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Simptome',
					'Cauze probabile (top 3)',
					'Ce verifici prima dată (order)',
					'Soluții safe',
					'Când replantezi/renunți',
					'Checklist prevenție',
				],
				'mandatory_constraints'  => 'Style: diagnostic. Bans: no invented toxicity; cautious phrasing.',
				'optional_modules'      => [ 'tldr', 'checklist', 'warning_callout' ],
			],
			// ── organizare ──
			'organizare_zone' => [
				'template_slug'          => 'organizare_zone',
				'category_slug'          => 'organizare',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Obiectiv clar',
					'3–5 zone + exemple',
					'Etichete + cutii (standard)',
					'La îndemână vs depozit',
					'Mentenanță 10 min/săptămână',
					'Mini-checklist final',
				],
				'mandatory_constraints'  => 'Style: zones + maintenance. Bans: no generic "Cum să organizezi".',
				'optional_modules'      => [ 'tldr', 'checklist' ],
			],
			'organizare_before_after_2h' => [
				'template_slug'          => 'organizare_before_after_2h',
				'category_slug'          => 'organizare',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Setup',
					'Sprint sortare',
					'Sprint depozitare',
					'Sprint etichetare + reguli',
					'3 scenarii locuință',
					'Regula "1 intră, 1 iese"',
				],
				'mandatory_constraints'  => 'Style: time-boxed sprint. Bans: no generic title.',
				'optional_modules'      => [ 'tldr', 'checklist' ],
			],
			// ── retete ──
			'retete_rapid' => [
				'template_slug'          => 'retete_rapid',
				'category_slug'          => 'retete',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Rezultat + timp',
					'Ingrediente + substituții',
					'Pași numerotați',
					'Greșeli + fix',
					'Variante (ieftin/light/copii)',
					'Păstrare + reîncălzire',
				],
				'mandatory_constraints'  => 'Style: recipe. Bans: no health promises (detox, vindecă).',
				'optional_modules'      => [ 'tldr', 'warning_callout' ],
			],
			'retete_meal_prep_3in1' => [
				'template_slug'          => 'retete_meal_prep_3in1',
				'category_slug'          => 'retete',
				'title_pattern'          => null,
				'hook_rules'             => '2 sentences max. NO "Ai pățit…", NO "după o zi…", NO questions, NO starting punctuation.',
				'outline_sections'       => [
					'Baza',
					'3 mese diferite din bază',
					'Lista cumpărături',
					'Organizare frigider',
					'Timing paralel',
					'FAQ congelare/porții',
				],
				'mandatory_constraints'  => 'Style: meal prep. Bans: no health promises.',
				'optional_modules'      => [ 'tldr', 'faq' ],
			],
		];
		return self::$templates;
	}

	/**
	 * Templates for a category (2 per category).
	 *
	 * @param string $category_slug
	 * @return array[]
	 */
	public static function get_templates_for_category( $category_slug ) {
		$all = self::get_all_templates();
		return array_values( array_filter( $all, function ( $t ) use ( $category_slug ) {
			return $t['category_slug'] === $category_slug;
		} ) );
	}

	/**
	 * Pick next template for category (rotate: do not repeat same twice in a row).
	 *
	 * @param string $category_slug
	 * @param string[] $exclude_slugs Optional list of template slugs to exclude (e.g. already used in same batch).
	 * @return array|null Template array or null if none.
	 */
	public static function pick_template_for_category( $category_slug, $exclude_slugs = [] ) {
		$candidates = self::get_templates_for_category( $category_slug );
		if ( empty( $candidates ) ) {
			return null;
		}
		$last = get_option( self::OPTION_LAST_TEMPLATE, [] );
		$last_slug = is_array( $last ) && isset( $last[ $category_slug ] ) ? $last[ $category_slug ] : null;
		$available = array_filter( $candidates, function ( $t ) use ( $last_slug, $exclude_slugs ) {
			if ( in_array( $t['template_slug'], $exclude_slugs, true ) ) {
				return false;
			}
			return $t['template_slug'] !== $last_slug;
		} );
		if ( empty( $available ) ) {
			$available = array_filter( $candidates, function ( $t ) use ( $exclude_slugs ) {
				return ! in_array( $t['template_slug'], $exclude_slugs, true );
			} );
		}
		if ( empty( $available ) ) {
			$available = $candidates;
		}
		$picked = $available[ array_rand( $available ) ];
		$last[ $category_slug ] = $picked['template_slug'];
		update_option( self::OPTION_LAST_TEMPLATE, $last );
		return $picked;
	}

	/**
	 * Subtopic pools per category (min 20 each).
	 *
	 * @return array<string, string[]>
	 */
	public static function get_subtopic_pools() {
		if ( self::$subtopic_pools !== null ) {
			return self::$subtopic_pools;
		}
		self::$subtopic_pools = [
			'curatenie' => [
				'bucatarie-grasime', 'baie-calcar', 'geamuri-fara-urme', 'mirosuri-frigider', 'covoare-intretinere',
				'canapea-pete', 'cuptor-curatare', 'chiuveta-inox', 'rosturi-faianta', 'praf-rapid',
				'pardoseala-laminat', 'mobilier-lemn', 'aer-conditionat', 'ventilatie', 'masa-de-bucatarie',
				'dulapuri-interior', 'plita-inducție', 'microunde', 'frigider-deghet', 'wc-curatare',
			],
			'gradinarit' => [
				'udare-corecta', 'pamant-amestec', 'rasaduri', 'daunatori-afide', 'mucegai',
				'iernare-plante', 'balcon-ierburi', 'compost', 'transplantare', 'fertilizare',
				'taiere-pom', 'ghiveci-drenaj', 'plante-umbra', 'plante-soare', 'legume-balcon',
				'seminat-rasad', 'insecte-benefice', 'mulci', 'irigat-gotele', 'sera-mini',
			],
			'organizare' => [
				'jucarii', 'haine-sezon', 'camara', 'birou-acasa', 'acte',
				'cabluri', 'baie', 'hol', 'debara', 'balcon',
				'bucatarie-ustensile', 'dulap-haine', 'pantofi', 'documente', 'foto-albume',
				'electronice-vechi', 'recipiente', 'condimente', 'medicamente', 'curatatoare',
			],
			'retete' => [
				'cina-20-min', 'mic-dejun-proteic', 'supa-iarna', 'paste-ieftin', 'orez-3-feluri',
				'pui-tava', 'legume-la-cuptor', 'salate-satioase', 'desert-rapid', 'ciorba-acra',
				'prajituri-simple', 'smoothie', 'fulgi-ovaz', 'peste-cuptor', 'tocana-legume',
				'pizza-casa', 'paine-casa', 'dulceata', 'muraturi', 'salate-boeuf',
			],
		];
		return self::$subtopic_pools;
	}

	/**
	 * Pick a subtopic for category; avoid last N used if possible.
	 *
	 * @param string $category_slug
	 * @param string[] $exclude_subtopics Must not pick these (e.g. other two in batch).
	 * @return string Subtopic slug.
	 */
	public static function pick_subtopic_for_category( $category_slug, $exclude_subtopics = [] ) {
		$pools = self::get_subtopic_pools();
		$pool = isset( $pools[ $category_slug ] ) && is_array( $pools[ $category_slug ] ) ? $pools[ $category_slug ] : [ 'general' ];
		$used = get_option( self::OPTION_SUBTOPICS_PREFIX . $category_slug, [] );
		if ( ! is_array( $used ) ) {
			$used = [];
		}
		$avoid = array_merge( $exclude_subtopics, array_slice( $used, 0, self::SUBTOPIC_HISTORY_SIZE ) );
		$candidates = array_values( array_filter( $pool, function ( $s ) use ( $avoid ) {
			return ! in_array( $s, $avoid, true );
		} ) );
		if ( empty( $candidates ) ) {
			$candidates = array_values( array_filter( $pool, function ( $s ) use ( $exclude_subtopics ) {
				return ! in_array( $s, $exclude_subtopics, true );
			} ) );
		}
		if ( empty( $candidates ) ) {
			$candidates = $pool;
		}
		$picked = $candidates[ array_rand( $candidates ) ];
		self::record_used_subtopic( $category_slug, $picked );
		return $picked;
	}

	/**
	 * Record a used subtopic (ring buffer, max SUBTOPIC_HISTORY_SIZE).
	 *
	 * @param string $category_slug
	 * @param string $subtopic
	 */
	public static function record_used_subtopic( $category_slug, $subtopic ) {
		$key = self::OPTION_SUBTOPICS_PREFIX . $category_slug;
		$used = get_option( $key, [] );
		if ( ! is_array( $used ) ) {
			$used = [];
		}
		$used = array_values( array_filter( $used, function ( $s ) use ( $subtopic ) {
			return $s !== $subtopic;
		} ) );
		array_unshift( $used, $subtopic );
		$used = array_slice( $used, 0, self::SUBTOPIC_HISTORY_SIZE );
		update_option( $key, $used );
	}

	/**
	 * Whether the category uses template-driven generation.
	 *
	 * @param string $category_slug
	 * @return bool
	 */
	public static function is_template_driven_category( $category_slug ) {
		$pools = self::get_subtopic_pools();
		return isset( $pools[ $category_slug ] );
	}
}
