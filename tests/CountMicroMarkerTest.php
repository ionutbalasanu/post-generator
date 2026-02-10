<?php
/**
 * Unit test for MICRO: marker count (ValueGateHelper::count_micro_marker).
 * Run from plugin root: php -d display_errors=1 tests/CountMicroMarkerTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}
require_once __DIR__ . '/../includes/Queue/ValueGateHelper.php';

use PG\PostsGenerator\Queue\ValueGateHelper;

$failed = 0;

function assert_count( $expected, $text, $label, &$failed ) {
	$got = ValueGateHelper::count_micro_marker( $text );
	if ( $got !== $expected ) {
		echo "FAIL $label: expected $expected, got $got\n";
		$failed++;
		return;
	}
	echo "OK   $label\n";
}

// Exactly 5 MICRO: → pass threshold 5
assert_count( 5, "MICRO: one. MICRO: two. MICRO: three. MICRO: four. MICRO: five.", "5 markers plain", $failed );
// 6 with buffer
assert_count( 6, "MICRO: a\nMICRO: b\nMICRO: c\nMICRO: d\nMICRO: e\nMICRO: f", "6 markers", $failed );
// 0
assert_count( 0, "No marker here.", "no marker", $failed );
assert_count( 0, "Micro-detalii fără prefix explicit (nu folosi markerul).", "word micro without MICRO: substring", $failed );
// HTML stripped
assert_count( 2, "<p>MICRO: first</p><li>MICRO: second</li>", "2 in HTML", $failed );
// Substring MICRO: only (exact)
assert_count( 1, "MICRO: one situation in 10 minutes.", "one full bullet", $failed );
assert_count( 0, "MICRO", "MICRO without colon", $failed );
assert_count( 0, "MICRO : space before colon", "MICRO space colon", $failed );

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}
echo "\nAll CountMicroMarker tests passed.\n";
exit( 0 );
