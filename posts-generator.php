<?php
/**
 * Plugin Name: Posts Generator
 * Description: Generate and schedule posts with OpenAI, Pexels, Facebook. Action Scheduler pipeline.
 * Version: 1.0.0
 * Author: Novaweb Agency
 * Text Domain: posts-generator
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PG_POSTS_GENERATOR_VERSION', '1.0.0' );
define( 'PG_POSTS_GENERATOR_PLUGIN_FILE', __FILE__ );
define( 'PG_POSTS_GENERATOR_PATH', plugin_dir_path( __FILE__ ) );
define( 'PG_POSTS_GENERATOR_URL', plugin_dir_url( __FILE__ ) );
define( 'PG_POSTS_GENERATOR_BASENAME', plugin_basename( __FILE__ ) );

require_once PG_POSTS_GENERATOR_PATH . 'includes/Bootstrap.php';

add_action( 'plugins_loaded', [ \PG\PostsGenerator\Bootstrap::class, 'init' ], 5 );

register_activation_hook( __FILE__, [ \PG\PostsGenerator\Bootstrap::class, 'activate' ] );
register_deactivation_hook( __FILE__, [ \PG\PostsGenerator\Bootstrap::class, 'deactivate' ] );
