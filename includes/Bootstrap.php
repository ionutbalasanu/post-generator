<?php
namespace PG\PostsGenerator;

use PG\PostsGenerator\Signals\SignalSourcesRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Bootstrap {

	public static function init() {
		self::load_includes();
		self::load_action_scheduler();
		DB::maybe_install();
		Capabilities::ensure();
		Settings::init();
		TopicBank::enforce_category_schema();
		Logger::init();
		Admin::init();
		OpenGraph::init();
		Rest\Routes::init();
		add_action( 'wp_ajax_posts_generator_generate_batch', [ Rest\Controllers\RunsController::class, 'ajax_generate_batch' ], 10 );
		Queue\Scheduler::init();
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once PG_POSTS_GENERATOR_PATH . 'includes/CLI.php';
			CLI::register();
		}
		add_action( 'init', [ __CLASS__, 'register_scripts' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_frontend_styles' ] );
	}

	public static function activate() {
		self::load_includes();
		Capabilities::ensure();
		DB::install();
		DB::ensure_schema();
		Settings::set_defaults();
		TopicBank::enforce_category_schema( true );
		SignalSourcesRepository::seed_defaults_if_empty();
		Queue\Scheduler::schedule_daily_plan_if_not();
		Queue\Scheduler::schedule_backfill_plan_if_not();
		Queue\Scheduler::schedule_fingerprint_backfill_if_not();
		Queue\Scheduler::schedule_autopilot_if_not();
		Queue\Scheduler::schedule_fetch_signals_if_not();
		Queue\Scheduler::schedule_build_candidates_if_not();
	}

	public static function deactivate() {
		Queue\Scheduler::unschedule_all();
	}

	public static function register_scripts() {
		wp_register_script(
			'pg-analytics',
			PG_POSTS_GENERATOR_URL . 'public/analytics.js',
			[],
			PG_POSTS_GENERATOR_VERSION,
			true
		);
	}

	public static function enqueue_frontend_styles() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_post();
		if ( ! $post || ! is_string( $post->post_content ) ) {
			return;
		}
		if ( strpos( $post->post_content, 'pg-article' ) === false ) {
			return;
		}
		wp_enqueue_style(
			'pg-frontend',
			PG_POSTS_GENERATOR_URL . 'assets/pg-frontend.css',
			[],
			PG_POSTS_GENERATOR_VERSION
		);

		// Inject custom CSS variables from settings.
		$card_bg = Settings::get( 'pg_css_card_bg', '' );
		$card_border = Settings::get( 'pg_css_card_border', '' );
		$warn_bg = Settings::get( 'pg_css_warn_bg', '' );
		$warn_border = Settings::get( 'pg_css_warn_border', '' );
		$palette = Settings::get( 'pg_palette', 'light' );
		$custom_css = '';
		if ( $card_bg ) {
			$custom_css .= '--pg-card-bg:' . esc_attr( $card_bg ) . ';';
		}
		if ( $card_border ) {
			$custom_css .= '--pg-card-border:' . esc_attr( $card_border ) . ';';
		}
		if ( $warn_bg ) {
			$custom_css .= '--pg-warn-bg:' . esc_attr( $warn_bg ) . ';';
		}
		if ( $warn_border ) {
			$custom_css .= '--pg-warn-border:' . esc_attr( $warn_border ) . ';';
		}
		if ( $custom_css ) {
			wp_add_inline_style( 'pg-frontend', '.pg-article{' . $custom_css . '}' );
		}
		// Dark palette class injection via filter.
		if ( $palette === 'dark' ) {
			add_filter( 'the_content', function( $content ) {
				return str_replace( 'class="pg-article"', 'class="pg-article pg-palette-dark"', $content );
			}, 99 );
		}
	}

	private static function load_includes() {
		$base = PG_POSTS_GENERATOR_PATH . 'includes/';
		require_once $base . 'DB.php';
		require_once $base . 'Capabilities.php';
		require_once $base . 'Settings.php';
		require_once $base . 'Text.php';
		require_once $base . 'HttpHelper.php';
		require_once $base . 'Logger.php';
		require_once $base . 'CostMeter.php';
		require_once $base . 'TopicBank.php';
		require_once $base . 'CategoryTemplates.php';
		require_once $base . 'TitleTemplateEngine.php';
		require_once $base . 'ContentSanitizer.php';
		require_once $base . 'Html/FlowNormalizer.php';
		require_once $base . 'VariationEngine.php';
		require_once $base . 'VariationProfile.php';
		require_once $base . 'SimilarityStore.php';
		require_once $base . 'OutlineGenerator.php';
		require_once $base . 'IdeaGenerator.php';
		require_once $base . 'Analytics.php';
		require_once $base . 'Autopilot.php';
		require_once $base . 'SignalFetcher.php';
		require_once $base . 'Signals/SignalSourcesRepository.php';
		require_once $base . 'Signals/TopicsRepository.php';
		require_once $base . 'Signals/TopicPicker.php';
		require_once $base . 'Signals/TopicForge.php';
		require_once $base . 'CandidateBuilder.php';
		// CategoryResolver deprecated; category resolution uses CategoryClassifier only.
		require_once $base . 'CategoryClassifier.php';
		require_once $base . 'Admin.php';
		require_once $base . 'OpenGraph.php';
		require_once $base . 'Providers/OpenAI.php';
		require_once $base . 'Providers/Pexels.php';
		require_once $base . 'Providers/Facebook.php';
		require_once $base . 'Evidence/SourcePack.php';
		require_once $base . 'Evidence/FactPack.php';
		require_once $base . 'Queue/RunRepository.php';
		require_once $base . 'Queue/Scheduler.php';
		require_once $base . 'Queue/Uniqueness.php';
		require_once $base . 'Queue/ValueGateHelper.php';
		require_once $base . 'Queue/BudgetHelper.php';
		require_once $base . 'Queue/PrewriteGateHelper.php';
		require_once $base . 'Queue/SectionMarkerHelper.php';
		require_once $base . 'Quality/DomainDrift.php';
		require_once $base . 'Content/DeterministicRepair.php';
		require_once $base . 'Queue/Steps.php';
		require_once $base . 'Rest/Routes.php';
		require_once $base . 'Rest/Controllers/SettingsController.php';
		require_once $base . 'Rest/Controllers/RunsController.php';
		require_once $base . 'Rest/Controllers/TopicsController.php';
		require_once $base . 'Rest/Controllers/VoiceController.php';
		require_once $base . 'Rest/Controllers/StatsController.php';
		require_once $base . 'Rest/Controllers/LogsController.php';
		require_once $base . 'Rest/Controllers/FacebookController.php';
		require_once $base . 'Rest/Controllers/TrackController.php';
		require_once $base . 'Rest/Controllers/AutopilotController.php';
		require_once $base . 'Rest/Controllers/SignalsController.php';
	}

	private static function load_action_scheduler() {
		$as_path = PG_POSTS_GENERATOR_PATH . 'vendor/action-scheduler/action-scheduler.php';
		if ( file_exists( $as_path ) && ! class_exists( 'ActionScheduler_Store', false ) ) {
			require_once $as_path;
		}
	}
}
