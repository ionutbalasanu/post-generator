<?php
namespace PG\PostsGenerator;

use PG\PostsGenerator\Queue\Uniqueness;
use PG\PostsGenerator\Providers\OpenAI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates strict JSON outline before write_draft. Used for outline-first + anti-dup on outline.
 */
final class OutlineGenerator {

	/**
	 * Generate outline (headings) and simhash. Uses variation_profile for angle/format/hook/signature.
	 *
	 * @param int   $run_id
	 * @param array $payload Must contain brief, category, research_pack (optional).
	 * @param array $variation_profile From VariationProfile::create() or existing.
	 * @return array{outline: array, simhash_dec: string, profile: array} or array{error: string}
	 */
	public static function generate( $run_id, $payload, $variation_profile ) {
		$brief = $payload['brief'] ?? [];
		$title = $brief['title'] ?? 'Articol';
		$subject = $payload['custom_subject'] ?? $title;
		$category = $payload['category'] ?? \PG\PostsGenerator\Settings::get( 'pg_category_fallback', 'actualitate' );
		$angle = $variation_profile['angle'] ?? 'practical_quick';
		$format = $variation_profile['format'] ?? 'classic_guide';
		$hook = $variation_profile['hook_style'] ?? 'scene';
		$sig_sections = $variation_profile['signature_sections'] ?? [];
		$hook_instruction = VariationProfile::get_hook_instruction( $hook );

		$prompt = "Generează DOAR un outline (lista de titluri H2) pentru un articol de blog în română.\n";
		$prompt .= "Titlu articol: $title\n";
		$prompt .= "Subiect: $subject\n";
		$prompt .= "Categorie: $category\n";
		$prompt .= "Unghi: $angle. Format: $format.\n";
		$prompt .= "Include exact 2 secțiuni „semnătură” dintre: " . implode( ', ', $sig_sections ) . ".\n";
		$prompt .= "Returnează DOAR JSON valid, fără markdown: {\"headings\": [\"Titlu H2 unu\", \"Titlu H2 doi\", ...]}. 5-8 titluri H2, concrete și variate. Fără Intro/Concluzie ca titluri — doar secțiuni de conținut.\n";

		$out = OpenAI::completion( [ [ 'role' => 'user', 'content' => $prompt ] ], 'economy', 600 );
		if ( ! empty( $out['error'] ) ) {
			return [ 'error' => $out['error'] ];
		}
		$raw = trim( preg_replace( '/^```\w*\s*|\s*```$/','', $out['content'] ?? '' ) );
		if ( preg_match( '/\{[\s\S]*\}/', $raw, $m ) ) {
			$json = json_decode( $m[0], true );
		} else {
			$json = null;
		}
		if ( ! is_array( $json ) || empty( $json['headings'] ) ) {
			$headings = [ 'Ce ai nevoie', 'Pași esențiali', 'Sfaturi practice', 'Greșeli de evitat', 'Rezumat' ];
		} else {
			$headings = array_values( array_filter( array_map( 'trim', $json['headings'] ) ) );
		}
		$outline_text = implode( ' ', $headings );
		$simhash_bits = Uniqueness::simhash_bits( $outline_text );
		$simhash_dec = Uniqueness::bits_to_decimal( $simhash_bits );

		return [
			'outline'     => $headings,
			'simhash_dec' => $simhash_dec,
			'profile'     => $variation_profile,
			'hook_instruction' => $hook_instruction,
		];
	}
}
