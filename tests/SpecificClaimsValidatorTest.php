<?php
/**
 * Unit tests for specific claims validator (anti-fabrication).
 * Run from plugin root: php -d display_errors=1 tests/SpecificClaimsValidatorTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/../' );
}
require_once __DIR__ . '/../includes/Queue/ValueGateHelper.php';

use PG\PostsGenerator\Queue\ValueGateHelper;

$failed = 0;

function ok( $condition, $label, &$failed ) {
	if ( ! $condition ) {
		echo "FAIL $label\n";
		$failed++;
		return;
	}
	echo "OK   $label\n";
}

$text_unanchored = '<article><p>In Cluj, dupa o sedinta interna, un angajat a spus ca termenul legal este 24-48h.</p></article>';
$res_unanchored = ValueGateHelper::validate_specific_claims( $text_unanchored, [] );
ok( $res_unanchored['ok'] === false, 'specific_claims fails for unanchored concrete claims', $failed );
ok(
	count(
		array_filter(
			$res_unanchored['issues'] ?? [],
			function ( $i ) {
				return ( $i['code'] ?? '' ) === 'SPECIFIC_CLAIMS_UNANCHORED';
			}
		)
	) > 0,
	'specific_claims emits SPECIFIC_CLAIMS_UNANCHORED code',
	$failed
);

$research_pack = [
	'key_facts' => [
		'In Cluj, dupa o sedinta interna, un angajat a spus ca termenul legal este 24-48h.',
	],
];
$res_anchored = ValueGateHelper::validate_specific_claims( $text_unanchored, $research_pack );
ok( $res_anchored['ok'] === true, 'specific_claims passes when claim is anchored in research_pack', $failed );

$text_hypothetical = '<article><p>Intr-un scenariu ipotetic, de exemplu in Cluj, termenul legal poate fi prezentat ca interval orientativ 24-48h.</p></article>';
$res_hypothetical = ValueGateHelper::validate_specific_claims( $text_hypothetical, [] );
ok( $res_hypothetical['ok'] === true, 'specific_claims allows hypothetical context', $failed );

$text_duration_non_legal = '<article><p>Planul de invatare dureaza 9 luni, iar recapitularea finala dureaza 2 ore.</p></article>';
$res_duration_non_legal = ValueGateHelper::validate_specific_claims( $text_duration_non_legal, [] );
ok( $res_duration_non_legal['ok'] === true, 'specific_claims ignores generic durations without legal context', $failed );

$text_duration_legal = '<article><p>Contestatia se depune in termen de 30 zile conform legii.</p></article>';
$res_duration_legal = ValueGateHelper::validate_specific_claims( $text_duration_legal, [] );
ok( $res_duration_legal['ok'] === false, 'specific_claims still flags legal deadlines without anchoring', $failed );

$text_legal_but_hypothetical = '<article><p>Intr-un scenariu estimativ, contestatia ar putea dura 2 luni in functie de context.</p></article>';
$res_legal_but_hypothetical = ValueGateHelper::validate_specific_claims( $text_legal_but_hypothetical, [] );
ok( $res_legal_but_hypothetical['ok'] === true, 'specific_claims allows legal-like durations when clearly hypothetical/orientative', $failed );

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "\nAll SpecificClaimsValidator tests passed.\n";
exit( 0 );
