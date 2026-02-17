<?php
/**
 * Deterministic tests for FactPack numeric anchoring.
 *
 * Run:
 *   php tests/FactPackAnchoringTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
	function wp_check_invalid_utf8( $string, $strip = false ) {
		return is_string( $string ) ? $string : '';
	}
}

require_once __DIR__ . '/../includes/Text.php';
require_once __DIR__ . '/../includes/Evidence/FactPack.php';

use PG\PostsGenerator\Evidence\FactPack;

$failed = 0;

$sources = [
	[
		'text' => 'Oferta mentioneaza clar tariful de 1 leu/kWh si termen de 30 zile pentru notificare.',
	],
];

$fact_pack_ok = [
	'numbers' => [
		[ 'value' => '1 leu/kWh' ],
		[ 'value' => '30 zile' ],
	],
];
$res_ok = FactPack::validate_numbers_anchored( $fact_pack_ok, $sources );
if ( empty( $res_ok['ok'] ) ) {
	echo "FAIL: expected anchored numbers to pass validation.\n";
	$failed++;
}

$fact_pack_bad = [
	'numbers' => [
		[ 'value' => '9 luni' ],
	],
];
$res_bad = FactPack::validate_numbers_anchored( $fact_pack_bad, $sources );
if ( ! empty( $res_bad['ok'] ) ) {
	echo "FAIL: expected unanchored number to fail validation.\n";
	$failed++;
}
if ( empty( $res_bad['issues'] ) || strpos( implode( ' ', $res_bad['issues'] ), 'NUMBER_NOT_ANCHORED:9 luni' ) === false ) {
	echo "FAIL: expected NUMBER_NOT_ANCHORED issue for '9 luni'.\n";
	$failed++;
}

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "OK: FactPackAnchoringTest passed.\n";
exit( 0 );
