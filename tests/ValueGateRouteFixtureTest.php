<?php
/**
 * Fixture-like test for value_gate routing logic: failed validators => edit_fix.
 * Run from plugin root: php -d display_errors=1 tests/ValueGateRouteFixtureTest.php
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

$fixture_payload = [
	'content' => '<article><p>In Cluj, dupa o sedinta interna, un angajat a spus ceva.</p><p>MICRO: Aloc</p></article>',
	'research_pack' => [],
];

$validation = ValueGateHelper::run_quality_validators(
	(string) ( $fixture_payload['content'] ?? '' ),
	is_array( $fixture_payload['research_pack'] ?? null ) ? $fixture_payload['research_pack'] : []
);

$qa_issues = array_map(
	function ( $issue ) {
		return [
			'type'    => 'value',
			'code'    => (string) ( $issue['code'] ?? 'VALUE_GATE_VALIDATOR_FAIL' ),
			'message' => (string) ( $issue['message'] ?? 'validator failed' ),
		];
	},
	(array) ( $validation['issues'] ?? [] )
);

$next_step = empty( $qa_issues ) ? 'fact_safety' : 'edit_fix';
ok( $validation['ok'] === false, 'fixture validators fail as expected', $failed );
ok( count( $qa_issues ) > 0, 'fixture produces qa_issues for value_gate', $failed );
ok( $next_step === 'edit_fix', 'fixture routes to edit_fix on validator fail', $failed );

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "\nAll ValueGateRouteFixture tests passed.\n";
exit( 0 );

