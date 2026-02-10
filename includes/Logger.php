<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Logger {

	const OPTION = 'pg_logs';
	const MAX_ENTRIES = 500;
	const LOG_DIR = 'logs';

	public static function init() {
		if ( ! defined( 'PG_POSTS_GENERATOR_PATH' ) ) {
			return;
		}
		$dir = PG_POSTS_GENERATOR_PATH . self::LOG_DIR;
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// Evită accesul direct la fișierele de log din browser.
			$ht = $dir . '/.htaccess';
			if ( ! file_exists( $ht ) ) {
				file_put_contents( $ht, "Deny from all\n" );
			}
		}
	}

	/** Cale fișier log zilnic: logs/pg-YYYY-MM-DD.log */
	public static function get_log_file_path() {
		if ( ! defined( 'PG_POSTS_GENERATOR_PATH' ) ) {
			return '';
		}
		$dir = PG_POSTS_GENERATOR_PATH . self::LOG_DIR;
		return $dir . '/pg-' . current_time( 'Y-m-d' ) . '.log';
	}

	public static function log( $run_id, $step, $message, $level = 'info', $context = [] ) {
		$entry = [
			'run_id'   => (int) $run_id,
			'step'     => $step,
			'message'  => $message,
			'level'    => $level,
			'context'  => $context,
			'datetime' => current_time( 'mysql' ),
		];
		$logs = get_option( self::OPTION, [] );
		if ( ! is_array( $logs ) ) {
			$logs = [];
		}
		$logs[] = $entry;
		if ( count( $logs ) > self::MAX_ENTRIES ) {
			$logs = array_slice( $logs, -self::MAX_ENTRIES, null, true );
		}
		update_option( self::OPTION, $logs );

		// Scriere și în fișier pentru a vedea toate erorile unei rulări într-un singur loc.
		self::write_to_file( $run_id, $step, $message, $level, $context );
	}

	private static function write_to_file( $run_id, $step, $message, $level, $context ) {
		$path = self::get_log_file_path();
		if ( $path === '' ) {
			return;
		}
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$line = sprintf(
			"[%s] [%s] [run_id=%s] [step=%s] %s\n",
			current_time( 'Y-m-d H:i:s' ),
			strtoupper( $level ),
			(int) $run_id,
			$step,
			str_replace( [ "\r", "\n" ], ' ', $message )
		);
		if ( ! empty( $context ) ) {
			$line = rtrim( $line ) . ' ' . wp_json_encode( $context ) . "\n";
		}
		file_put_contents( $path, $line, FILE_APPEND | LOCK_EX );
	}

	public static function get_logs( $run_id = null, $limit = 100 ) {
		$logs = get_option( self::OPTION, [] );
		if ( ! is_array( $logs ) ) {
			return [];
		}
		$logs = array_reverse( $logs );
		if ( $run_id !== null ) {
			$logs = array_filter( $logs, function ( $e ) use ( $run_id ) {
				return (int) $e['run_id'] === (int) $run_id;
			} );
		}
		return array_slice( array_values( $logs ), 0, $limit );
	}
}
