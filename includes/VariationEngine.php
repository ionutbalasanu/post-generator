<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Picks one intro template + one title template + one outline template per post
 * to improve content variety. Stored in payload and post meta for debugging.
 */
final class VariationEngine {

	/** At least 10 intro opening instructions (no "Cum să"). */
	const INTRO_TEMPLATES = [
		[ 'id' => 'scene', 'instruction' => 'Deschide cu o scenă scurtă și concretă (cititorul într-o situație recognoscibilă).' ],
		[ 'id' => 'question', 'instruction' => 'Deschide cu o întrebare directă adresată cititorului.' ],
		[ 'id' => 'soft_stat', 'instruction' => 'Deschide cu o observație sau un fapt soft (fără statistici inventate).' ],
		[ 'id' => 'concrete_problem', 'instruction' => 'Deschide enunțând direct problema pe care o rezolvă articolul.' ],
		[ 'id' => 'before_after', 'instruction' => 'Deschide cu un contrast scurt înainte/după sau o transformare.' ],
		[ 'id' => 'challenge_10min', 'instruction' => 'Deschide cu o provocare scurtă (ex: „În 10 minute poți…”).' ],
		[ 'id' => 'direct_benefit', 'instruction' => 'Deschide cu beneficiul direct pentru cititor (ce câștigă).' ],
		[ 'id' => 'contrast', 'instruction' => 'Deschide cu un contrast (ce nu merge vs ce merge).' ],
		[ 'id' => 'mini_dialog', 'instruction' => 'Deschide cu un mini-dialog sau o replică recognoscibilă.' ],
		[ 'id' => 'confession', 'instruction' => 'Deschide cu o confesiune scurtă sau o recunoaștere comună.' ],
		[ 'id' => 'curiosity', 'instruction' => 'Deschide cu o curiozitate sau un „ce se întâmplă dacă…”.' ],
	];

	/** Title templates (no "Cum să") — id + template with {{topic}}. At least 12. */
	const TITLE_TEMPLATES = [
		[ 'id' => 'checklist', 'template' => 'Checklist: {{topic}}' ],
		[ 'id' => 'plan_rapid', 'template' => 'Plan rapid: {{topic}}' ],
		[ 'id' => 'ghid_practic', 'template' => 'Ghid practic: {{topic}}' ],
		[ 'id' => 'greseli', 'template' => 'Greșeli frecvente: {{topic}}' ],
		[ 'id' => 'inainte_dupa', 'template' => 'Înainte și după: {{topic}}' ],
		[ 'id' => 'sistem_pasi', 'template' => 'Sistemul {{topic}}: pași esențiali' ],
		[ 'id' => 'in_15_min', 'template' => '{{topic}} în 15 minute' ],
		[ 'id' => 'pasi_pentru', 'template' => '5 pași pentru {{topic}}' ],
		[ 'id' => 'ce_functioneaza', 'template' => 'Ce funcționează când vine vorba de {{topic}}' ],
		[ 'id' => 'ordine_fara', 'template' => 'Ordine în {{topic}} fără bătăi de cap' ],
		[ 'id' => 'trucuri', 'template' => 'Trucuri simple pentru {{topic}}' ],
		[ 'id' => 'ghid_az', 'template' => '{{topic}}: ghid de la A la Z' ],
		[ 'id' => 'rezolva_rapid', 'template' => 'Rezolvă {{topic}} rapid' ],
		[ 'id' => 'ce_trebuie', 'template' => '{{topic}} — ce trebuie să știi' ],
	];

	/** Outline structure hints (section order / style). At least 8. */
	const OUTLINE_TEMPLATES = [
		[ 'id' => 'myth_vs_fact', 'instruction' => 'Structură: începe cu Mit vs realitate sau Ce nu știai; apoi ce funcționează; apoi pași practici.' ],
		[ 'id' => 'checklist_first', 'instruction' => 'Structură: checklist sau listă scurtă la început (după intro); apoi explicații pe secțiuni.' ],
		[ 'id' => 'story_first', 'instruction' => 'Structură: o mini-poveste sau scenariu la început; apoi lecții practice ca secțiuni.' ],
		[ 'id' => 'problem_solution', 'instruction' => 'Structură: problemă → cauze → soluții ca H2; încheiere cu ce faci dacă nu merge.' ],
		[ 'id' => 'qa_style', 'instruction' => 'Structură: secțiuni sub formă de întrebări (H2) cu răspunsuri; variere în formulări.' ],
		[ 'id' => 'mistakes_avoid', 'instruction' => 'Structură: greșeli de evitat sau mituri; apoi ce să faci în schimb; apoi pași/sfaturi.' ],
		[ 'id' => 'minimal_steps', 'instruction' => 'Structură: pași minimali, puține secțiuni (3–5), fără listă lungă la început.' ],
		[ 'id' => 'room_by_room', 'instruction' => 'Structură: organizare pe spații/zone (cameră cu cameră sau zonă cu zonă) dacă se potrivește topicului.' ],
	];

	/**
	 * Pick one intro + one title + one outline template at random.
	 *
	 * @return array{intro_template: string, intro_instruction: string, title_template: string, title_template_text: string, outline_template: string, outline_instruction: string}
	 */
	public static function pick() {
		$intro  = self::INTRO_TEMPLATES[ array_rand( self::INTRO_TEMPLATES ) ];
		$title  = self::TITLE_TEMPLATES[ array_rand( self::TITLE_TEMPLATES ) ];
		$outline = self::OUTLINE_TEMPLATES[ array_rand( self::OUTLINE_TEMPLATES ) ];
		return [
			'intro_template'     => $intro['id'],
			'intro_instruction'  => $intro['instruction'],
			'title_template'     => $title['id'],
			'title_template_text'=> $title['template'],
			'outline_template'   => $outline['id'],
			'outline_instruction'=> $outline['instruction'],
		];
	}

	/**
	 * Apply title template: replace {{topic}} with $topic (e.g. from brief).
	 *
	 * @param string $template_text Template with {{topic}}.
	 * @param string $topic Topic phrase.
	 * @return string
	 */
	public static function apply_title_template( $template_text, $topic ) {
		if ( $topic === '' ) {
			$topic = 'subiectul tău';
		}
		$out = str_replace( [ '{{topic}}', '{{rest}}' ], [ $topic, $topic ], $template_text );
		$out = preg_replace( '/\s+X\s+/u', ' 5 ', $out );
		return trim( $out );
	}
}
