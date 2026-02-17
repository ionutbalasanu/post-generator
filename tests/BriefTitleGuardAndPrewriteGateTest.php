<?php
/**
 * Deterministic tests for brief title guard + prewrite focus gate.
 *
 * Run:
 *   php tests/BriefTitleGuardAndPrewriteGateTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/../includes/Queue/PrewriteGateHelper.php';

use PG\PostsGenerator\Queue\PrewriteGateHelper;

$failed = 0;

$title_guard = PrewriteGateHelper::evaluate_title_guard(
	'Dezordinea la joaca, rezolvata simplu',
	'Impactul reducerii pretului la energie la 1 leu/kWh',
	0.22
);
if ( empty( $title_guard['reject'] ) ) {
	echo "FAIL: expected brief title rejection for unrelated title.\n";
	$failed++;
}

$title_guard_ok = PrewriteGateHelper::evaluate_title_guard(
	'Pretul energiei la 1 leu/kWh: impact pentru furnizori',
	'Impactul reducerii pretului la energie la 1 leu/kWh',
	0.22
);
if ( ! empty( $title_guard_ok['reject'] ) ) {
	echo "FAIL: expected brief title to pass similarity guard.\n";
	$failed++;
}

$brief_off_topic = [
	'title' => 'Dezordinea la joaca, rezolvata simplu',
	'angle' => 'Organizare rafturi si etichete pentru copii',
	'structure_plan' => [ 'Rafturi si aspirator', 'Eticheta pe cutii', 'Consola in camera copiilor' ],
	'keywords' => [ 'organizare casa', 'aspirator' ],
];
$eval_off_topic = PrewriteGateHelper::evaluate_prewrite_focus(
	$brief_off_topic,
	'Impactul reducerii pretului la energie la 1 leu/kWh',
	'economie',
	[ 'energie', 'kwh', 'pret', 'furnizor' ]
);
if ( ! empty( $eval_off_topic['ok'] ) ) {
	echo "FAIL: expected prewrite gate to fail on off-topic brief.\n";
	$failed++;
}
if ( empty( $eval_off_topic['off_topic_hits'] ) ) {
	echo "FAIL: expected off-topic hits to be detected.\n";
	$failed++;
}

$brief_on_topic = [
	'title' => 'Pretul energiei la 1 leu/kWh: ce verifica furnizorii',
	'angle' => 'Impact economic pe contract si oferta',
	'structure_plan' => [ 'Verificare contract energie', 'Comparatie pret furnizor', 'Pasii de recalcul' ],
	'keywords' => [ 'energie', 'kwh', 'pret', 'furnizor' ],
];
$eval_on_topic = PrewriteGateHelper::evaluate_prewrite_focus(
	$brief_on_topic,
	'Impactul reducerii pretului la energie la 1 leu/kWh',
	'economie',
	[ 'energie', 'kwh', 'pret', 'furnizor' ]
);
if ( empty( $eval_on_topic['ok'] ) ) {
	echo "FAIL: expected prewrite gate to pass on focused brief.\n";
	$failed++;
}

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "OK: BriefTitleGuardAndPrewriteGateTest passed.\n";
exit( 0 );

