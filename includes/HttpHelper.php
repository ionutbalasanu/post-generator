<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wrapper around wp_remote_* with transport logging, configurable timeouts, retry only for timeout (28) and 429/5xx.
 */
final class HttpHelper {

	const LOG_PREFIX = '[PG HTTP]';

	const DEFAULT_TIMEOUT = 60;
	const DEFAULT_CONNECT_TIMEOUT = 15;
	const BACKOFF_SECONDS = [ 2, 5 ];

	/** Retry only for these: CURLE_OPERATION_TIMEDOUT (28), HTTP 429, 500, 502, 503, 504 */
	const RETRY_HTTP_CODES = [ 429, 500, 502, 503, 504 ];

	/**
	 * Perform remote request with transport logging and retry.
	 * Timeout: use $args['timeout'] if set, else Settings http_timeout. Connect: 10-15s from Settings.
	 *
	 * @param string $url     Full URL (no key in URL for OpenAI).
	 * @param array  $args    wp_remote_request args. timeout optional; if set, used as total timeout.
	 * @param string $method  GET|POST|etc.
	 * @param array  $context Optional: run_id, step, model for logging.
	 * @return array|\WP_Error
	 */
	public static function request( $url, $args = [], $method = 'POST', $context = [] ) {
		$timeout_total   = isset( $args['timeout'] ) ? (int) $args['timeout'] : (int) Settings::get( 'http_timeout', self::DEFAULT_TIMEOUT );
		$timeout_connect = (int) Settings::get( 'http_connect_timeout', self::DEFAULT_CONNECT_TIMEOUT );
		$is_rest = defined( 'REST_REQUEST' ) && REST_REQUEST;
		if ( $is_rest ) {
			$timeout_rest = (int) Settings::get( 'http_timeout_rest', 120 );
			$timeout_total = min( $timeout_total, $timeout_rest );
			$args['timeout'] = $timeout_total;
		} else {
			$args['timeout'] = $timeout_total;
		}
		$args['connect_timeout'] = $timeout_connect;

		$run_id  = isset( $context['run_id'] ) ? $context['run_id'] : 'n/a';
		$step    = isset( $context['step'] ) ? $context['step'] : 'n/a';
		$model   = isset( $context['model'] ) ? $context['model'] : self::extract_model_from_body( $args );
		$body_raw = isset( $args['body'] ) ? $args['body'] : '';
		$bytes_sent = is_string( $body_raw ) ? strlen( $body_raw ) : 0;

		$max_retries = $is_rest ? 0 : ( (int) Settings::get( 'openai_retry_count', 2 ) );
		$max_retries = max( 0, min( 5, $max_retries ) );
		$attempt = 0;
		$last_response = null;
		$last_error = null;

		while ( $attempt <= $max_retries ) {
			$start = microtime( true );
			$start_ts = gmdate( 'Y-m-d H:i:s' );
			error_log( self::LOG_PREFIX . ' BEFORE run_id=' . $run_id . ' step=' . $step . ' url=' . $url . ' method=' . $method . ' model=' . $model . ' timeout=' . $timeout_total . ' connect_timeout=' . $timeout_connect . ' bytes_sent=' . $bytes_sent . ' attempt=' . ( $attempt + 1 ) . ' start=' . $start_ts );

			$response = wp_remote_request( $url, array_merge( $args, [ 'method' => $method ] ) );

			$end = microtime( true );
			$duration_ms = (int) ( ( $end - $start ) * 1000 );
			$end_ts = gmdate( 'Y-m-d H:i:s' );
			$code = is_wp_error( $response ) ? null : wp_remote_retrieve_response_code( $response );
			$curl_errno = null;
			$curl_error = null;
			if ( is_wp_error( $response ) ) {
				$message = $response->get_error_message();
				$curl_error = $message;
				if ( $response->get_error_code() === 'http_request_failed' && preg_match( '/curl error (\d+):/i', $message, $m ) ) {
					$curl_errno = (int) $m[1];
				}
			}
			$body = ! is_wp_error( $response ) ? wp_remote_retrieve_body( $response ) : '';
			$body_preview = '';
			if ( $body !== '' ) {
				$decoded = json_decode( $body, true );
				if ( $decoded === null && json_last_error() !== JSON_ERROR_NONE ) {
					$body_preview = substr( preg_replace( '/\s+/', ' ', trim( $body ) ), 0, 500 );
					$body_preview = preg_replace( '/[^\pL\pN\s\-_.:,;]/u', '', $body_preview );
					error_log( self::LOG_PREFIX . ' NON_JSON_BODY run_id=' . $run_id . ' step=' . $step . ' first_500=' . $body_preview );
				}
			}
			error_log( self::LOG_PREFIX . ' AFTER run_id=' . $run_id . ' step=' . $step . ' url=' . $url . ' end=' . $end_ts . ' total_time_ms=' . $duration_ms . ' http_code=' . ( $code !== null ? $code : 'n/a' ) . ' curl_errno=' . ( $curl_errno !== null ? $curl_errno : 'n/a' ) . ' curl_error=' . ( $curl_error !== null ? substr( $curl_error, 0, 300 ) : 'n/a' ) . ' namelookup_time=n/a connect_time=n/a appconnect_time=n/a starttransfer_time=n/a primary_ip=n/a effective_url=n/a (wp_remote_*)' );

			$last_response = $response;

			if ( ! is_wp_error( $response ) ) {
				$code = (int) $code;
				if ( $code >= 200 && $code < 400 ) {
					return $response;
				}
				$last_error = $response;
				$retryable_code = in_array( $code, self::RETRY_HTTP_CODES, true );
				if ( ! $retryable_code ) {
					return $response;
				}
			} else {
				$last_error = $response;
				$is_timeout = ( $curl_errno === 28 || strpos( $response->get_error_message(), 'timed out' ) !== false );
				if ( ! $is_timeout ) {
					return $response;
				}
			}

			$attempt++;
			if ( $attempt <= $max_retries ) {
				$backoff = isset( self::BACKOFF_SECONDS[ $attempt - 1 ] ) ? self::BACKOFF_SECONDS[ $attempt - 1 ] : 5;
				error_log( self::LOG_PREFIX . ' RETRY in ' . $backoff . 's attempt=' . ( $attempt + 1 ) . ' (timeout or ' . implode( ',', self::RETRY_HTTP_CODES ) . ')' );
				sleep( $backoff );
			}
		}

		return is_wp_error( $last_error ) ? $last_error : $last_response;
	}

	private static function extract_model_from_body( $args ) {
		if ( empty( $args['body'] ) || ! is_string( $args['body'] ) ) {
			return 'n/a';
		}
		$data = json_decode( $args['body'], true );
		return ( is_array( $data ) && isset( $data['model'] ) ) ? $data['model'] : 'n/a';
	}

	public static function post( $url, $args = [], $context = [] ) {
		return self::request( $url, $args, 'POST', $context );
	}

	public static function get( $url, $args = [], $context = [] ) {
		return self::request( $url, $args, 'GET', $context );
	}
}
