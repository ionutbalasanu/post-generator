<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CostMeter {
	/**
	 * Price per 1M tokens (USD), approximated and overridable in code.
	 * Keys are matched by exact model, then by prefix.
	 */
	private static function get_rate_card() {
		return [
			'gpt-4.1'       => [ 'in' => 2.00, 'out' => 8.00 ],
			'gpt-4.1-mini'  => [ 'in' => 0.40, 'out' => 1.60 ],
			'gpt-4o'        => [ 'in' => 2.50, 'out' => 10.00 ],
			'gpt-4o-mini'   => [ 'in' => 0.15, 'out' => 0.60 ],
			'gpt-5'         => [ 'in' => 5.00, 'out' => 15.00 ],
			'gpt-5-mini'    => [ 'in' => 1.00, 'out' => 4.00 ],
			'gpt-5-nano'    => [ 'in' => 0.20, 'out' => 0.80 ],
			'default'       => [ 'in' => 1.00, 'out' => 4.00 ],
		];
	}

	private static function resolve_model_rates( $model_name ) {
		$model = strtolower( trim( (string) $model_name ) );
		$card = self::get_rate_card();
		if ( isset( $card[ $model ] ) ) {
			return $card[ $model ];
		}
		foreach ( $card as $prefix => $rates ) {
			if ( $prefix === 'default' ) {
				continue;
			}
			if ( strpos( $model, $prefix ) === 0 ) {
				return $rates;
			}
		}
		return $card['default'];
	}

	public static function estimate_cost_usd( $model_name, $tokens_in, $tokens_out ) {
		$in = max( 0, (int) $tokens_in );
		$out = max( 0, (int) $tokens_out );
		$rates = self::resolve_model_rates( $model_name );
		$cost = ( $in * (float) $rates['in'] / 1000000.0 ) + ( $out * (float) $rates['out'] / 1000000.0 );
		return round( max( 0.0, $cost ), 6 );
	}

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

	public static function record_model_usage( $run_id, $model_name, $tokens_in, $tokens_out ) {
		$estimated = self::estimate_cost_usd( $model_name, $tokens_in, $tokens_out );
		self::record_cost( $run_id, $tokens_in, $tokens_out, $estimated );
		return $estimated;
	}
}
