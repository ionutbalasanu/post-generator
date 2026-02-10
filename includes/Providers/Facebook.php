<?php
namespace PG\PostsGenerator\Providers;

use PG\PostsGenerator\Settings;
use PG\PostsGenerator\HttpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Facebook {

	public static function has_credentials() {
		return ! empty( Settings::get( 'fb_page_id' ) ) && ! empty( Settings::get( 'fb_page_access_token' ) );
	}

	public static function post_to_page( $message, $link ) {
		$page_id = Settings::get( 'fb_page_id' );
		$token = Settings::get( 'fb_page_access_token' );
		if ( empty( $page_id ) || empty( $token ) ) {
			return [ 'error' => 'Missing Facebook credentials' ];
		}
		$url = "https://graph.facebook.com/v18.0/{$page_id}/feed";
		$res = HttpHelper::post( $url, [
			'body' => [
				'message' => $message,
				'link'    => $link,
				'access_token' => $token,
			],
		] );
		if ( is_wp_error( $res ) ) {
			return [ 'error' => $res->get_error_message() ];
		}
		$code = wp_remote_retrieve_response_code( $res );
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( $code !== 200 || empty( $data['id'] ) ) {
			return [ 'error' => $data['error']['message'] ?? 'Unknown Facebook API error' ];
		}
		return [ 'id' => $data['id'] ];
	}

	public static function test_post() {
		return self::post_to_page(
			'Test post from Posts Generator plugin.',
			home_url( '/' )
		);
	}

	public static function get_post_insights( $fb_post_id ) {
		$token = Settings::get( 'fb_page_access_token' );
		if ( empty( $token ) ) {
			return null;
		}
		$post_id = str_replace( '_', '/', $fb_post_id );
		$url = "https://graph.facebook.com/v18.0/{$post_id}/insights?metric=post_impressions,post_engaged_users,post_clicks&access_token=" . urlencode( $token );
		$res = HttpHelper::get( $url );
		if ( is_wp_error( $res ) || wp_remote_retrieve_response_code( $res ) !== 200 ) {
			return null;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $data['data'] ) ) {
			return null;
		}
		$out = [ 'reach' => 0, 'engagement' => 0, 'clicks' => 0 ];
		foreach ( $data['data'] as $metric ) {
			$name = $metric['name'] ?? '';
			$val = (int) ( $metric['values'][0]['value'] ?? 0 );
			if ( $name === 'post_impressions' ) {
				$out['reach'] = $val;
			} elseif ( $name === 'post_engaged_users' ) {
				$out['engagement'] = $val;
			} elseif ( $name === 'post_clicks' ) {
				$out['clicks'] = $val;
			}
		}
		return $out;
	}
}
