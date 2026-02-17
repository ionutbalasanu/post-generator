<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Settings {

	const OPTION = 'pg_settings';

	protected static $defaults = [
		'schedule_weekday_times'   => [ '07:45', '12:20' ],
		'schedule_weekend_times'   => [ '09:30', '14:00' ],
		'posts_per_day'            => 2,
		'plan_job_time'             => '02:30',
		'categories'                => [ 'actualitate', 'politica', 'economie', 'tehnologie', 'sport', 'cultura', 'travel', 'sanatate-lifestyle', 'casa-living', 'ghiduri', 'curatenie', 'organizare', 'retete', 'gradinarit' ],
		'pg_category_fallback'      => 'actualitate',
		'fb_page_id'               => '',
		'fb_page_access_token'     => '',
		'openai_api_key'           => '',
		'http_timeout'             => 60,
		'http_timeout_rest'        => 120,
		'http_connect_timeout'      => 15,
		'openai_model_premium'      => 'gpt-4.1',
		'openai_model_economy'      => 'gpt-4o-mini',
		'openai_model_research'     => 'gpt-4.1',
		'openai_model_nano'         => 'gpt-4o-mini',
		'pexels_api_key'           => '',
		'budget_cap_per_post_usd'   => 0.30,
		'word_range_min'           => 900,
		'word_range_max'           => 1400,
		'utm_source'               => 'facebook',
		'utm_medium'               => 'social',
		'utm_campaign'             => 'auto',
		'site_analytics_enabled'    => true,
		'strict_facebook_mode'      => true,
		'max_intro_words'           => 120,
		'min_micro_details'         => 2,
		'blacklist_phrases'         => "secretul\nmagie instant\ngarantat\nrevoluționar\nîți dezvălui\nrapid rapid\neficient eficient",
		'use_og_title_as_wp_title'  => false,
		'fb_variant_rotation'       => true,
		'enable_llm_qa'             => true,
		'enable_repair_loop'         => true,
		'enable_dynamic_layouts'     => true,
		'enable_dom_postprocess'     => true,
		'enable_flow_dom_merge'      => false,
		'enable_faq_accordion'       => true,
		'enable_safety_rewrite'      => true,
		'enable_research_pack'       => true,
		'research_search_context_size' => 'low',
		'enable_style_profiles'      => true,
		'pg_style_history_size'      => 20,
		'pg_style_repeat_threshold'  => 0.35,
		'pg_uniqueness_history_size' => 50,
		'pg_uniqueness_post_statuses' => [ 'publish', 'draft' ],
		'pg_simhash_max_similarity'  => 10,
		'pg_outline_simhash_threshold' => 10,
		'pg_uniqueness_recent_limit' => 200,
		'pg_simhash_threshold'       => 8,
		'pg_title_jaccard_threshold' => 0.80,
		'pg_uniqueness_max_attempts' => 2,
		'pg_full_min_dist_threshold' => 14,
		'pg_intro_min_dist_threshold' => 12,
		'pg_headings_min_dist_threshold' => 10,
		'pg_title_min_dist_threshold' => 16,
		'pg_title_jaccard_ngram_threshold' => 0.33,
		'pg_title_prefix_threshold' => 0.55,
		'pg_uniqueness_recent_compare_limit' => 1000,
		'pg_uniqueness_repair_delay_hours' => 8,
		'pg_fingerprint_backfill_days' => 60,
		'pg_fingerprint_backfill_batch' => 50,
		'pg_research_breaker_window' => 10,
		'pg_research_breaker_fail_ratio' => 0.50,
		'pg_research_breaker_cooldown_hours' => 24,
		'pg_content_mode'               => 'news', // news | evergreen
		'pg_news_word_min'              => 600,
		'pg_news_word_max'              => 900,
		'pg_news_max_sources'           => 3,
		'pg_news_require_sources'       => true,
		'pg_news_model_write'           => 'economy',
		'pg_news_model_polish'          => 'economy',
		'pg_pipeline_version'          => 'v2', // v2 for fresh installs; existing installs are pinned to v1 on first merge.
		'pg_enable_edit_pass_v2'       => false,
		'pg_token_budget_total'        => 12000,
		'pg_stop_on_budget_exceed'     => true,
		'pg_force_research_categories' => [ 'actualitate', 'economie' ],
		'pg_brief_title_similarity_threshold' => 0.22,
		'pg_howto_title_max_ratio'    => 0.35,
		'pg_title_rolling_window'    => 20,
		'openai_timeout'             => 120,
		'openai_retry_count'          => 2,
		'enable_embeddings_uniqueness' => true,
		'openai_embedding_model'     => 'text-embedding-3-small',
		'pg_embedding_cosine_threshold' => 0.94,
		'layout_weights'             => [],
		'pg_palette'                 => 'light',
		'pg_css_card_bg'             => 'rgba(34,113,177,0.08)',
		'pg_css_card_border'         => 'rgba(34,113,177,0.35)',
		'pg_css_warn_bg'             => 'rgba(220,53,69,0.08)',
		'pg_css_warn_border'         => 'rgba(220,53,69,0.35)',
		// ── Human-first article quality settings ───────────────
		'pg_style_mode'              => 'minimal',   // minimal | enhanced
		'pg_max_components_per_post' => 2,
		'pg_optional_modules'        => [
			'tldr'              => true,
			'mistakes'          => true,
			'troubleshooting'   => true,
			'faq'               => true,
			'checklist'         => false,
			'comparison_table'  => false,
			'warning_callout'   => true,
		],
		'pg_fact_safety_mode'            => 'on',    // on | off
		'pg_forbid_stats_without_source' => true,
		// ── Layout selector + anti-template guard ──────────────
		'pg_listicle_max_ratio'          => 0.30,   // 25-35%: max fraction of recent posts that can be listicle
		'pg_similarity_threshold'        => 0.65,   // Jaccard similarity above this forces re-roll
		'pg_outline_history_size'        => 50,     // How many recent fingerprints to keep
		'pg_ai_max_cards'                => 2,      // Max styled cards per article (TLDR + optional WARNING)
		'pg_ai_blacklist_phrases'        => "Te asigur\nSpecialiștii spun\nStudiile arată\nÎn acest articol\nHai să vedem\nFără îndoială\nCu siguranță\nTransformă-ți\nGhid practic\nIată ce trebuie",
		// ── Style budget (enforced at final render) ─────────────
		'pg_style_max_headings'           => 6,      // Max H2+H3 total
		'pg_style_max_lists'              => 2,      // Max ul/ol total
		'pg_style_min_paragraph_ratio'    => 0.55,   // Min fraction of body as normal paragraphs (0.60 was too strict after edit_fix)
		'pg_style_min_micro_details'      => 3,      // Min topic-specific micro-details (validator)
		'pg_style_banned_phrases'         => "Imaginează-ți\nTe asigur\nspecialiștii spun\nspecialistii spun\nfără sursă\nregiunea X\norașul Y\nMaria din\nIon care",
		// similarityThreshold: pg_similarity_threshold (above)
		// riskEntityRules: pg_risk_entity_rules (below) — warning only if entity present in body
		'pg_risk_entity_rules'            => [
			'chemicals'      => [ 'clor', 'inălbitor', 'oțet', 'otet', 'amoniac', 'detergent', 'acid', 'baza' ],
			'health_claims'  => [ 'sănătate', 'medicament', 'remediu', 'tratament', 'boală', 'detox', 'vitamine' ],
			'kids'           => [ 'copil', 'copii', 'bebeluș', 'bebelus' ],
			'electrical'     => [ 'electric', 'curent', 'priză', 'priza', 'cablu', 'tensiune' ],
			'pets'           => [ 'animale', 'câine', 'caine', 'pisică', 'pisica' ],
			'food_hygiene'   => [ 'ou', 'ouă', 'oua', 'carne', 'crud', 'fierbere', 'păstrare', 'pastrare' ],
		],
		// ── Topic Pool (signals-first) ─────────────────────────
		'topic_forge_batch_size'           => 20,
		'pg_topic_reuse_after_days'        => 0,
		'pg_topic_title_similarity_threshold' => 0.65,
		// ── Autopilot (topic mix) ─────────────────────────────
		'autopilot_enabled'           => true,
		'autopilot_refresh_hours'     => 6,
		'autopilot_seo_ratio'         => 0.70,
		'autopilot_min_active_pool'   => 80,
		'autopilot_trends_rss_urls'   => [],
		'autopilot_social_ttl_hours'   => 72,
		'autopilot_weights'           => [
			'demand'      => 0.45,
			'performance' => 0.35,
			'freshness'   => 0.20,
		],
		// ── Signal Sources (RSS harvesting) ─────────────────────
		'pg_signal_sources'           => [
			'https://trends.google.com/trends/trendingsearches/daily/rss?geo=RO',
			'https://trends.google.com/trending/rss?geo=RO',
			'https://news.google.com/rss?hl=ro&gl=RO&ceid=RO:ro',
			'https://www.profit.ro/rss',
			'https://rss.hotnews.ro',
			'https://www.reddit.com/r/Romania/.rss',
			'https://www.reddit.com/r/CasualRO/.rss',
		],
		'pg_signal_fetch_interval_minutes' => 60,
		'pg_signal_max_items_per_source'   => 50,
		'pg_enable_category_ai'             => false,  // When true, use OpenAI to pick WP category when category=auto.
		// ── Autopilot (unified) ─────────────────────────────────
		'signal_sources'                  => [],   // populated from pg_signal_sources if empty
		'candidate_build_interval_minutes' => 120,
		// ── Domain Drift detection ────────────────────────────────
		'enable_domain_drift_gate'          => true,
		'domain_drift_threshold'            => 2,
		'domain_drift_rewrite_max_paragraphs' => 4,
		'adsense_safe_filter_enabled'      => true,
		'adsense_safe_block_keywords'      => [ 'politică', 'război', 'accident', 'crimă', 'omor', 'violență', 'scandal', 'droguri', 'sinucidere', 'atentat' ],
	];

	public static function init() {
		// no-op
	}

	public static function get_all( $mask_secrets = false ) {
		$raw = get_option( self::OPTION, [] );
		$merged = array_merge( self::$defaults, is_array( $raw ) ? $raw : [] );
		// Backward compatibility: preserve v1 behavior for existing installs unless explicitly toggled.
		if ( is_array( $raw ) && ! empty( $raw ) && ! array_key_exists( 'pg_pipeline_version', $raw ) ) {
			$merged['pg_pipeline_version'] = 'v1';
		}
		if ( ! in_array( (string) ( $merged['pg_pipeline_version'] ?? '' ), [ 'v1', 'v2' ], true ) ) {
			$merged['pg_pipeline_version'] = 'v1';
		}
		if ( $mask_secrets ) {
			if ( ! empty( $merged['openai_api_key'] ) ) {
				$merged['openai_api_key'] = '••••••••';
			}
			if ( ! empty( $merged['fb_page_access_token'] ) ) {
				$merged['fb_page_access_token'] = '••••••••';
			}
			if ( ! empty( $merged['pexels_api_key'] ) ) {
				$merged['pexels_api_key'] = '••••••••';
			}
		}
		return $merged;
	}

	public static function get( $key, $default = null ) {
		$all = self::get_all( false );
		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	public static function set( $key, $value ) {
		$all = self::get_all( false );
		$all[ $key ] = $value;
		update_option( self::OPTION, $all );
	}

	public static function set_defaults() {
		$current = get_option( self::OPTION, [] );
		if ( empty( $current ) || ! is_array( $current ) ) {
			update_option( self::OPTION, self::$defaults );
		} else {
			update_option( self::OPTION, array_merge( self::$defaults, $current ) );
		}
	}

	public static function update_from_array( array $input ) {
		$allowed = array_keys( self::$defaults );
		$masked_values = [ '••••••••', '********' ];
		$all = self::get_all( false );
		foreach ( $allowed as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$val = $input[ $key ];
			if ( in_array( $val, $masked_values, true ) ) {
				continue;
			}
			$all[ $key ] = $val;
		}
		update_option( self::OPTION, $all );
		return $all;
	}
}
