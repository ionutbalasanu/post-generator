<?php
namespace PG\PostsGenerator\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BudgetHelper {
	public static function evaluate( $spent_total, $budget_total, $stop_on_exceed ) {
		$spent_total = max( 0, (int) $spent_total );
		$budget_total = max( 0, (int) $budget_total );
		$stop_on_exceed = (bool) $stop_on_exceed;
		$exceeded = ( $budget_total > 0 && $spent_total > $budget_total );
		return [
			'exceeded'        => $exceeded,
			'should_stop'     => $exceeded && $stop_on_exceed,
			'spent_total'     => $spent_total,
			'budget_total'    => $budget_total,
			'stop_on_exceed'  => $stop_on_exceed,
			'remaining'       => $budget_total > 0 ? max( 0, $budget_total - $spent_total ) : 0,
		];
	}
}

