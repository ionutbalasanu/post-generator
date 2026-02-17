<?php
/**
 * Budget helper unit test.
 *
 * Run:
 *   php tests/BudgetHelperTest.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once __DIR__ . '/../includes/Queue/BudgetHelper.php';

use PG\PostsGenerator\Queue\BudgetHelper;

$failed = 0;

$over_stop = BudgetHelper::evaluate( 15000, 12000, true );
if ( empty( $over_stop['exceeded'] ) || empty( $over_stop['should_stop'] ) ) {
	echo "FAIL: expected exceeded budget to stop when stop_on_exceed=true.\n";
	$failed++;
}
if ( (int) $over_stop['remaining'] !== 0 ) {
	echo "FAIL: expected remaining=0 for exceeded budget.\n";
	$failed++;
}

$over_continue = BudgetHelper::evaluate( 15000, 12000, false );
if ( empty( $over_continue['exceeded'] ) || ! empty( $over_continue['should_stop'] ) ) {
	echo "FAIL: expected exceeded budget to continue when stop_on_exceed=false.\n";
	$failed++;
}

$under = BudgetHelper::evaluate( 5000, 12000, true );
if ( ! empty( $under['exceeded'] ) || ! empty( $under['should_stop'] ) ) {
	echo "FAIL: expected under-budget run to continue.\n";
	$failed++;
}
if ( (int) $under['remaining'] !== 7000 ) {
	echo "FAIL: expected remaining=7000 for under-budget run.\n";
	$failed++;
}

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "OK: BudgetHelperTest passed.\n";
exit( 0 );
