<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Title template engine for Romanian: provides non-"Cum să" templates and rewrites
 * to keep title variety (max ~30–35% how-to style in rolling window).
 */
final class TitleTemplateEngine {

	/** Templates that do NOT start with "Cum să" — placeholder {{topic}} or {{rest}}. */
	const TEMPLATES_ALT = [
		'Checklist: {{topic}}',
		'Plan rapid: {{topic}}',
		'Ghid practic: {{topic}}',
		'Greșeli frecvente: {{topic}}',
		'Înainte și după: {{topic}}',
		'Sistemul {{topic}}: pași esențiali',
		'{{topic}} în 15 minute',
		'X pași pentru {{topic}}',
		'Ce funcționează când vine vorba de {{topic}}',
		'Ordine în {{topic}} fără bătăi de cap',
		'Trucuri simple pentru {{topic}}',
		'{{topic}}: ghid de la A la Z',
		'Rezolvă {{topic}} rapid',
		'{{topic}} — ce trebuie să știi',
	];

	/** One "Cum să" template allowed in the pool (limited ratio). */
	const TEMPLATE_HOWTO = 'Cum să {{rest}}';

	/**
	 * Whether the title looks like a how-to (starts with "Cum să" or ": cum" / "— cum" etc.).
	 *
	 * @param string $title
	 * @return bool
	 */
	public static function is_howto_like( $title ) {
		$t = trim( (string) $title );
		if ( $t === '' ) {
			return false;
		}
		if ( preg_match( '/^\s*cum\s+/ui', $t ) ) {
			return true;
		}
		if ( preg_match( '/[:\-\x{2013}\x{2014}\|]\s*cum\b/u', $t ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Extract main topic/keyword from a "Cum să X" title (X part).
	 *
	 * @param string $title
	 * @return string Topic phrase for {{topic}} or full rest for {{rest}}.
	 */
	public static function extract_topic_from_howto( $title ) {
		$title = trim( (string) $title );
		if ( preg_match( '/^\s*cum\s+să\s+(.+)$/ui', $title, $m ) ) {
			return trim( $m[1] );
		}
		if ( preg_match( '/^(.+?)\s*[:\-\x{2013}\x{2014}\|]\s*cum\s+/ui', $title, $m ) ) {
			return trim( $m[1] );
		}
		return $title;
	}

	/**
	 * Rewrite a how-to-like title using an alternative template (no "Cum să").
	 *
	 * @param string $title Original title.
	 * @return string New title using one of TEMPLATES_ALT.
	 */
	public static function rewrite_to_alt_template( $title ) {
		$topic = self::extract_topic_from_howto( $title );
		if ( $topic === '' ) {
			$topic = 'subiectul tău';
		}
		$templates = self::TEMPLATES_ALT;
		$tpl = $templates[ array_rand( $templates ) ];
		$out = str_replace( [ '{{topic}}', '{{rest}}' ], [ $topic, $topic ], $tpl );
		$out = preg_replace( '/\s+X\s+/', ' 5 ', $out );
		return trim( $out );
	}

	/**
	 * Get all alternative templates (for admin/settings display).
	 *
	 * @return array<string>
	 */
	public static function get_alt_templates() {
		return self::TEMPLATES_ALT;
	}
}
