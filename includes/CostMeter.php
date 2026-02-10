<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CostMeter {

	public static function get_cap_per_post() {
		return (float) Settings::get( 'budget_cap_per_post_usd', 0.30 );
	}

	public static function can_afford( $run_id, $estimated_usd = 0 ) {
		$cap = self::get_cap_per_post();
		$spent = RunRepository::get_run_cost( $run_id );
		return ( $spent + (float) $estimated_usd ) <= $cap;
	}

	public static function record_cost( $run_id, $tokens_in, $tokens_out, $cost_usd ) {
		global $wpdb;
		$table = DB::get_table( 'runs' );
		$run_id = (int) $run_id;
		$in  = max( 0, (int) $tokens_in );
		$out = max( 0, (int) $tokens_out );
		$usd = max( 0.0, (float) $cost_usd );
		// Atomic accumulation to avoid race conditions between concurrent step updates.
		$wpdb->query( $wpdb->prepare(
			"UPDATE $table
			SET tokens_in = COALESCE(tokens_in, 0) + %d,
			    tokens_out = COALESCE(tokens_out, 0) + %d,
			    cost_usd = COALESCE(cost_usd, 0) + %f
			WHERE id = %d",
			$in,
			$out,
			$usd,
			$run_id
		) );
	}
}
