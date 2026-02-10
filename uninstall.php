<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
$prefix = $wpdb->prefix . 'pg_';
$tables = [ 'topics', 'runs', 'post_map', 'voice', 'analytics_daily' ];
foreach ( $tables as $t ) {
	$wpdb->query( "DROP TABLE IF EXISTS {$prefix}{$t}" );
}
delete_option( 'pg_settings' );
delete_option( 'pg_db_version' );
delete_option( 'pg_logs' );

$wpdb->query( "DELETE FROM $wpdb->options WHERE option_name LIKE 'pg_%'" );
