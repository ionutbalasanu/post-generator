<?php
/**
 * Safe mode claims helper unit test.
 *
 * Run:
 *   php tests/SafeModeClaimsTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/../includes/Queue/PrewriteGateHelper.php';

use PG\PostsGenerator\Queue\PrewriteGateHelper;

$failed = 0;

$text_with_claims = 'Oferta promite raspuns in 2 ore si migrare prin SPV.';
$claims = PrewriteGateHelper::detect_safe_mode_claims( $text_with_claims );
$codes = array_values( array_unique( array_map( static function( $c ) {
	return (string) ( $c['code'] ?? '' );
}, $claims ) ) );

if ( ! in_array( 'SAFE_MODE_NUMERIC_CLAIM', $codes, true ) ) {
	echo "FAIL: expected SAFE_MODE_NUMERIC_CLAIM for numeric deadline.\n";
	$failed++;
}
if ( ! in_array( 'SAFE_MODE_SPV_CLAIM', $codes, true ) ) {
	echo "FAIL: expected SAFE_MODE_SPV_CLAIM for SPV mention.\n";
	$failed++;
}

$text_clean = 'Compara contractele si verifica oferta in documentele oficiale.';
$claims_clean = PrewriteGateHelper::detect_safe_mode_claims( $text_clean );
if ( ! empty( $claims_clean ) ) {
	echo "FAIL: expected no safe mode claims for generic, cautious text.\n";
	$failed++;
}

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "OK: SafeModeClaimsTest passed.\n";
exit( 0 );
