<?php
namespace PG\PostsGenerator\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Routes {

	const NAMESPACE = 'posts-generator/v1';

	public static function init() {
		add_action( 'rest_api_init', [ __CLASS__, 'register' ] );
	}

	public static function register() {
		Controllers\SettingsController::register();
		Controllers\RunsController::register();
		Controllers\TopicsController::register();
		Controllers\VoiceController::register();
		Controllers\StatsController::register();
		Controllers\LogsController::register();
		Controllers\FacebookController::register();
		Controllers\TrackController::register();
		Controllers\AutopilotController::register();
		Controllers\SignalsController::register();
	}

	public static function permission_admin() {
		return current_user_can( 'manage_options' );
	}
}
