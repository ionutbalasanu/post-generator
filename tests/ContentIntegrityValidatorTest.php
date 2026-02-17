<?php
/**
 * Unit tests for content integrity validator (truncation + placeholders).
 * Run from plugin root: php -d display_errors=1 tests/ContentIntegrityValidatorTest.php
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

$truncated = "<article><p>Pasii sunt simpli.</p>\n<p>MICRO: Aloc</p></article>";
$res_truncated = ValueGateHelper::validate_content_integrity( $truncated );
ok( $res_truncated['ok'] === false, 'content_integrity fails for truncated MICRO line', $failed );
ok(
	count(
		array_filter(
			$res_truncated['issues'] ?? [],
			function ( $i ) {
				return ( $i['code'] ?? '' ) === 'CONTENT_TRUNCATION';
			}
		)
	) > 0,
	'content_integrity emits CONTENT_TRUNCATION',
	$failed
);

$placeholder = '<article><p>TODO: completeaza sectiunea.</p><p>Semnatura: ...</p></article>';
$res_placeholder = ValueGateHelper::validate_content_integrity( $placeholder );
ok( $res_placeholder['ok'] === false, 'content_integrity fails for placeholders', $failed );
ok(
	count(
		array_filter(
			$res_placeholder['issues'] ?? [],
			function ( $i ) {
				return ( $i['code'] ?? '' ) === 'CONTENT_PLACEHOLDER';
			}
		)
	) > 0,
	'content_integrity emits CONTENT_PLACEHOLDER',
	$failed
);

$ok_html = '<article><h2>Concluzie</h2><p>In final, aplica pasii in ritmul tau.</p></article>';
$res_ok = ValueGateHelper::validate_content_integrity( $ok_html );
ok( $res_ok['ok'] === true, 'content_integrity passes for complete content', $failed );

if ( $failed > 0 ) {
	echo "\n$failed assertion(s) failed.\n";
	exit( 1 );
}

echo "\nAll ContentIntegrityValidator tests passed.\n";
exit( 0 );

