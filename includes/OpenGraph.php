<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OpenGraph {

	public static function init() {
		add_action( 'wp_head', [ __CLASS__, 'output_og_tags' ], 5 );
	}

	public static function output_og_tags() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		$post_id = get_queried_object_id();
		$og_title = get_post_meta( $post_id, '_pg_og_title', true );
		$og_desc  = get_post_meta( $post_id, '_pg_og_description', true );
		if ( $og_title === '' && $og_desc === '' ) {
			return;
		}
		$url = get_permalink( $post_id );
		$type = 'article';
		if ( $og_title !== '' && $og_title !== null ) {
			echo '<meta property="og:title" content="' . esc_attr( $og_title ) . '">' . "\n";
		}
		if ( $og_desc !== '' && $og_desc !== null ) {
			echo '<meta property="og:description" content="' . esc_attr( $og_desc ) . '">' . "\n";
		}
		echo '<meta property="og:type" content="' . esc_attr( $type ) . '">' . "\n";
		echo '<meta property="og:url" content="' . esc_url( $url ) . '">' . "\n";
		$thumb_id = get_post_thumbnail_id( $post_id );
		if ( $thumb_id ) {
			$img = wp_get_attachment_image_src( $thumb_id, 'large' );
			if ( ! empty( $img[0] ) ) {
				echo '<meta property="og:image" content="' . esc_url( $img[0] ) . '">' . "\n";
			}
		}
		$meta_desc = get_post_meta( $post_id, '_pg_meta_description', true );
		if ( $meta_desc !== '' && $meta_desc !== null ) {
			echo '<meta name="description" content="' . esc_attr( $meta_desc ) . '">' . "\n";
		}
	}
}
