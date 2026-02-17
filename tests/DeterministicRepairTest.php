<?php
/**
 * Unit tests for DeterministicRepair (limitations section + MICRO details).
 * Run from plugin root: php -d display_errors=1 tests/DeterministicRepairTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}
require_once __DIR__ . '/../includes/Queue/ValueGateHelper.php';
require_once __DIR__ . '/../includes/Content/DeterministicRepair.php';

use PG\PostsGenerator\Content\DeterministicRepair;

$failed = 0;

function ok( $cond, $label, &$failed ) {
	if ( ! $cond ) {
		echo "FAIL $label\n";
		$failed++;
		return;
	}
	echo "OK   $label\n";
}

// --- hasLimitationsSection: heading "Limitari" (no diacritics) must be accepted
$html_limitari = '<article><h2>Limitari</h2><p>Nu merge pe toate.</p></article>';
ok( DeterministicRepair::has_limitations_section( $html_limitari ), 'hasLimitationsSection: heading Limitari (no diacritics)', $failed );

// --- hasLimitationsSection: "Când NU funcționează" in H2
$html_cand = '<article><h2>Când NU funcționează</h2><ul><li>X</li></ul></article>';
ok( DeterministicRepair::has_limitations_section( $html_cand ), 'hasLimitationsSection: Când NU funcționează in H2', $failed );

// --- hasLimitationsSection: Capcane in text
$html_capcane = '<article><p>Articol. Capcane: nu folosi pe marmură.</p></article>';
ok( DeterministicRepair::has_limitations_section( $html_capcane ), 'hasLimitationsSection: Capcane in text', $failed );

// --- No limitations section
$html_no_lim = '<article class="pg-article"><h2>Intro</h2><p>Text.</p><h2>Pași</h2><p>Altceva.</p></article>';
ok( ! DeterministicRepair::has_limitations_section( $html_no_lim ), 'hasLimitationsSection: no section returns false', $failed );

// --- ensureLimitationsSection: adds section and hasLimitationsSection becomes true
$out_lim = DeterministicRepair::ensure_limitations_section( $html_no_lim );
ok( DeterministicRepair::has_limitations_section( $out_lim ), 'ensureLimitationsSection: after add, hasLimitationsSection is true', $failed );
ok( strpos( $out_lim, 'Când NU funcționează (limitări și capcane)' ) !== false, 'ensureLimitationsSection: contains exact heading', $failed );
// Idempotent: run again, should not duplicate
$out_lim2 = DeterministicRepair::ensure_limitations_section( $out_lim );
$count_heading = substr_count( $out_lim2, 'Când NU funcționează (limitări și capcane)' );
ok( $count_heading === 1, 'ensureLimitationsSection: idempotent (one heading only)', $failed );

// --- ensureMicroDetails: input with 2 MICRO: → complete up to min 6
$html_2micro = '<article><h2>Micro-detalii rapide</h2><ul><li>MICRO: First.</li><li>MICRO: Second.</li></ul></article>';
$out_micro = DeterministicRepair::ensure_micro_details( $html_2micro, 6 );
$count = DeterministicRepair::count_micro_markers( $out_micro );
ok( $count >= 6, 'ensureMicroDetails: 2 MICRO: → at least 6 after repair (found ' . $count . ')', $failed );
// Idempotent
$out_micro2 = DeterministicRepair::ensure_micro_details( $out_micro, 6 );
ok( DeterministicRepair::count_micro_markers( $out_micro2 ) >= 6, 'ensureMicroDetails: idempotent (still >= 6)', $failed );

// --- repair_if_needed: adds both when missing
$html_empty = '<article class="pg-article"><h2>Intro</h2><p>Content.</p></article>';
$out_repair = DeterministicRepair::repair_if_needed( $html_empty, 6 );
ok( DeterministicRepair::has_limitations_section( $out_repair ), 'repair_if_needed: has limitations after', $failed );
ok( DeterministicRepair::count_micro_markers( $out_repair ) >= 6, 'repair_if_needed: has >= 6 MICRO after', $failed );

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}
echo "\nAll DeterministicRepair tests passed.\n";
exit( 0 );
