<?php
/**
 * Deterministic tests for marker-based section targeting.
 *
 * Run:
 *   php tests/EditFixMarkerTargetingTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/../includes/Queue/SectionMarkerHelper.php';

use PG\PostsGenerator\Queue\SectionMarkerHelper;

$failed = 0;

$html = '<article class="pg-article"><h1>Titlu</h1><h2>Cand NU functioneaza (limitari si capcane)</h2><ul><li>x</li></ul><h2>Micro-detalii rapide</h2><ul><li>MICRO: y</li></ul></article>';
$ensured = SectionMarkerHelper::ensure_markers( $html, 'economie', false );
$with_markers = $ensured['html'];
if ( stripos( $with_markers, '<!--PG:LIMITATIONS-->' ) === false ) {
	echo "FAIL: expected LIMITATIONS marker insertion.\n";
	$failed++;
}
if ( stripos( $with_markers, '<!--PG:MICRO-->' ) === false ) {
	echo "FAIL: expected MICRO marker insertion.\n";
	$failed++;
}

$lim_block = SectionMarkerHelper::extract_marked_block( $with_markers, 'LIMITATIONS' );
$micro_block = SectionMarkerHelper::extract_marked_block( $with_markers, 'MICRO' );
if ( empty( $lim_block['found'] ) || empty( $micro_block['found'] ) ) {
	echo "FAIL: expected marker block extraction to work.\n";
	$failed++;
}
if ( strpos( $lim_block['block'], 'Cand NU functioneaza' ) === false ) {
	echo "FAIL: expected limitations content in extracted block.\n";
	$failed++;
}

$html_without_sections = '<article class="pg-article"><h1>Titlu</h1><p>Continut fara sectiuni.</p></article>';
$ensured_with_append = SectionMarkerHelper::ensure_markers( $html_without_sections, 'economie', true );
$out = $ensured_with_append['html'];
if ( stripos( $out, '<!--PG:LIMITATIONS-->' ) === false || stripos( $out, '<!--PG:MICRO-->' ) === false ) {
	echo "FAIL: expected fallback marker sections to be appended.\n";
	$failed++;
}
if ( strpos( $out, 'Micro-detalii rapide' ) === false ) {
	echo "FAIL: expected fallback micro section heading.\n";
	$failed++;
}

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "OK: EditFixMarkerTargetingTest passed.\n";
exit( 0 );

