<?php
/**
 * Unit tests for repetition validator.
 * Run from plugin root: php -d display_errors=1 tests/RepetitionValidatorTest.php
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

$dup = 'Acest paragraf explica aceiasi pasi in ordine clara, cu exemple concrete despre timpul necesar, instrumente minime si verificari la fiecare pas pentru rezultate stabile.';
$html_repeated = '<article>'
	. '<p>' . $dup . '</p>'
	. '<p>' . $dup . '</p>'
	. '<p>Acum continuam cu un paragraf diferit care adauga o nuanta practica noua.</p>'
	. '</article>';
$res_repeated = ValueGateHelper::validate_repetition( $html_repeated );
ok( $res_repeated['ok'] === false, 'repetition fails for duplicated paragraphs', $failed );
ok(
	count(
		array_filter(
			$res_repeated['issues'] ?? [],
			function ( $i ) {
				return ( $i['code'] ?? '' ) === 'REPETITION_PARAGRAPHS';
			}
		)
	) > 0,
	'repetition emits REPETITION_PARAGRAPHS',
	$failed
);

$html_ok = '<article><p>Primul paragraf explica problema.</p><p>Al doilea paragraf aduce solutia prin pasi diferiti.</p></article>';
$res_ok = ValueGateHelper::validate_repetition( $html_ok );
ok( $res_ok['ok'] === true, 'repetition passes for non-duplicate paragraphs', $failed );

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "\nAll RepetitionValidator tests passed.\n";
exit( 0 );

