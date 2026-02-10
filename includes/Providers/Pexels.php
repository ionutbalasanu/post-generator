<?php
namespace PG\PostsGenerator\Providers;

use PG\PostsGenerator\Settings;
use PG\PostsGenerator\HttpHelper;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Pexels {

	public static function has_key() {
		return ! empty( Settings::get( 'pexels_api_key' ) );
	}

	/**
	 * Search Pexels for photos and return normalized candidate list.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	public static function search_photos( $query, $per_page = 15, $page = 1 ) {
		$key = Settings::get( 'pexels_api_key' );
		if ( empty( $key ) ) {
			return [];
		}
		$query = self::normalize_search_query( $query );
		if ( empty( $query ) ) {
			return [];
		}
		$per_page = max( 1, min( (int) $per_page, 15 ) );
		$page = max( 1, (int) $page );
		$request_url = add_query_arg( [
			'query'    => $query,
			'per_page' => $per_page,
			'page'     => $page,
		], 'https://api.pexels.com/v1/search' );
		$res = HttpHelper::get( $request_url, [
			'headers' => [ 'Authorization' => $key ],
		] );
		if ( \is_wp_error( $res ) ) {
			return [];
		}
		$code = \wp_remote_retrieve_response_code( $res );
		if ( $code !== 200 ) {
			return [];
		}
		$data = json_decode( \wp_remote_retrieve_body( $res ), true );
		$photos = ( isset( $data['photos'] ) && is_array( $data['photos'] ) ) ? $data['photos'] : [];
		$out = [];
		foreach ( $photos as $photo ) {
			if ( empty( $photo['src'] ) || ! is_array( $photo['src'] ) ) {
				continue;
			}
			$src = $photo['src'];
			$url = isset( $src['large2x'] ) ? $src['large2x'] : ( isset( $src['original'] ) ? $src['original'] : ( isset( $src['large'] ) ? $src['large'] : '' ) );
			if ( empty( $url ) ) {
				continue;
			}
			$out[] = [
				'id'           => isset( $photo['id'] ) ? (int) $photo['id'] : 0,
				'url'          => $url,
				'photographer' => isset( $photo['photographer'] ) ? (string) $photo['photographer'] : '',
				'width'        => isset( $photo['width'] ) ? (int) $photo['width'] : 0,
				'height'       => isset( $photo['height'] ) ? (int) $photo['height'] : 0,
				'src'          => $src,
				'query'        => $query,
				'page'         => $page,
			];
		}
		return $out;
	}

	/**
	 * Backward-compatible wrapper that returns the first usable photo.
	 * Returns array with 'url' key or 'error'.
	 */
	public static function search_photo( $query, $per_page = 1 ) {
		$photos = self::search_photos( $query, max( 1, (int) $per_page ), 1 );
		if ( empty( $photos ) ) {
			return [ 'url' => null, 'error' => 'No photos found' ];
		}
		$first = $photos[0];
		return [
			'url'          => $first['url'] ?? null,
			'photographer' => $first['photographer'] ?? '',
		];
	}

	/** Pexels funcționează mai bine cu query în engleză; elimină diacritice și caractere inutile. */
	public static function normalize_search_query( $query ) {
		$query = trim( (string) $query );
		$query = preg_replace( '/\s+/', ' ', $query );
		return substr( $query, 0, 100 );
	}
}
