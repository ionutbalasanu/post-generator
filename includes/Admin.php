<?php
namespace PG\PostsGenerator;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {

	const SLUG = 'posts-generator';
	const CAP  = 'manage_options';

	public static function init() {
		add_action( 'admin_menu', [ __CLASS__, 'add_menu' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ], 10, 1 );
	}

	public static function add_menu() {
		add_menu_page(
			__( 'Posts Generator', 'posts-generator' ),
			__( 'Posts Generator', 'posts-generator' ),
			self::CAP,
			self::SLUG,
			[ __CLASS__, 'render_root' ],
			'dashicons-edit-page',
			30
		);
		$pages = [
			'pg-dashboard'       => __( 'Panou', 'posts-generator' ),
			'pg-autopilot'       => __( 'Autopilot', 'posts-generator' ),
			'pg-candidates'      => __( 'Topic Pool', 'posts-generator' ),
			'pg-signal-sources'  => __( 'Signal Sources', 'posts-generator' ),
			'pg-signals'        => __( 'Semnale', 'posts-generator' ),
			'pg-settings'        => __( 'Setări', 'posts-generator' ),
			'pg-settings-api'    => __( 'Setări API', 'posts-generator' ),
			'pg-voice'           => __( 'Voce', 'posts-generator' ),
			'pg-schedule-budget' => __( 'Program și buget', 'posts-generator' ),
			'pg-facebook'        => __( 'Facebook', 'posts-generator' ),
			'pg-stats'           => __( 'Statistici', 'posts-generator' ),
			'pg-logs'            => __( 'Jurnal', 'posts-generator' ),
		];
		foreach ( $pages as $sub => $label ) {
			$callback = ( $sub === 'pg-settings-api' ) ? [ __CLASS__, 'render_api_settings' ] : ( ( $sub === 'pg-settings' ) ? [ __CLASS__, 'render_settings' ] : [ __CLASS__, 'render_root' ] );
			add_submenu_page(
				self::SLUG,
				$label,
				$label,
				self::CAP,
				$sub,
				$callback
			);
		}
	}

	public static function render_root() {
		echo '<div id="pg-admin-root"></div>';
	}

	public static function render_api_settings() {
		$s     = Settings::get_all( true );
		$root  = rest_url( 'posts-generator/v1' );
		$nonce = wp_create_nonce( 'wp_rest' );
		$key_openai = $s['openai_api_key'];
		$key_pexels = $s['pexels_api_key'];
		$key_fb_id  = $s['fb_page_id'];
		$key_fb_tok = $s['fb_page_access_token'];
		?>
		<div class="wrap pg-api-settings">
			<h1><?php esc_html_e( 'Setări API', 'posts-generator' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Cheile setate aici sunt folosite la generare: OpenAI pentru text (GPT), Pexels pentru imagini, Facebook pentru postare pe pagină.', 'posts-generator' ); ?></p>

			<div id="pg-api-settings-message" style="margin: 1em 0; display: none;"></div>

			<form id="pg-api-settings-form" method="post" action="" style="max-width: 600px;">
				<table class="form-table">
					<tr>
						<th scope="row"><label for="openai_api_key"><?php esc_html_e( 'OpenAI API Key', 'posts-generator' ); ?></label></th>
						<td>
							<input type="password" id="openai_api_key" name="openai_api_key" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $key_openai ? '•••••••• (lăsați gol pentru a păstra)' : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Obțineți de la platform.openai.com. Folosit pentru brief, draft și edit (GPT-4.1 / gpt-4.1-mini). Fără cheie se folosește conținut placeholder (Lorem ipsum).', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="openai_model_premium"><?php esc_html_e( 'Model premium (draft, edit)', 'posts-generator' ); ?></label></th>
						<td>
							<input type="text" id="openai_model_premium" name="openai_model_premium" value="<?php echo esc_attr( $s['openai_model_premium'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Recomandat: gpt-5.2', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="openai_model_research"><?php esc_html_e( 'Model research (research_pack)', 'posts-generator' ); ?></label></th>
						<td>
							<input type="text" id="openai_model_research" name="openai_model_research" value="<?php echo esc_attr( $s['openai_model_research'] ?? $s['openai_model_premium'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Recomandat: gpt-5.2 (fallback la model premium dacă lipsește).', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="openai_model_economy"><?php esc_html_e( 'Model economic (brief)', 'posts-generator' ); ?></label></th>
						<td>
							<input type="text" id="openai_model_economy" name="openai_model_economy" value="<?php echo esc_attr( $s['openai_model_economy'] ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'Recomandat: gpt-5-mini', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pexels_api_key"><?php esc_html_e( 'Pexels API Key', 'posts-generator' ); ?></label></th>
						<td>
							<input type="password" id="pexels_api_key" name="pexels_api_key" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $key_pexels ? '•••••••• (lăsați gol pentru a păstra)' : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Obțineți de la pexels.com/api. Folosit pentru imaginea featured. Fără cheie pasul de media este sărit.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fb_page_id"><?php esc_html_e( 'Facebook Page ID', 'posts-generator' ); ?></label></th>
						<td>
							<input type="text" id="fb_page_id" name="fb_page_id" value="<?php echo esc_attr( $key_fb_id ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'ID-ul paginii Facebook unde se postează. Opțional.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="fb_page_access_token"><?php esc_html_e( 'Facebook Page Access Token', 'posts-generator' ); ?></label></th>
						<td>
							<input type="password" id="fb_page_access_token" name="fb_page_access_token" value="" class="regular-text" autocomplete="off" placeholder="<?php echo $key_fb_tok ? '•••••••• (lăsați gol pentru a păstra)' : ''; ?>" />
							<p class="description"><?php esc_html_e( 'Token cu permisiuni pentru pagină. Fără token postarea pe Facebook este sărită.', 'posts-generator' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Salvează setările', 'posts-generator' ); ?></button>
				</p>
			</form>
		</div>
		<script>
		(function() {
			var form = document.getElementById('pg-api-settings-form');
			var msg = document.getElementById('pg-api-settings-message');
			if (!form) return;
			form.addEventListener('submit', function(e) {
				e.preventDefault();
				var data = {
					openai_model_premium: document.getElementById('openai_model_premium').value,
						openai_model_research: document.getElementById('openai_model_research').value,
					openai_model_economy: document.getElementById('openai_model_economy').value,
					fb_page_id: document.getElementById('fb_page_id').value
				};
				var openai = document.getElementById('openai_api_key').value;
				var pexels = document.getElementById('pexels_api_key').value;
				var fbTok = document.getElementById('fb_page_access_token').value;
				if (openai) data.openai_api_key = openai;
				if (pexels) data.pexels_api_key = pexels;
				if (fbTok) data.fb_page_access_token = fbTok;
				msg.style.display = 'block';
				msg.className = 'notice notice-info';
				msg.textContent = 'Se salvează...';
				fetch('<?php echo esc_url( rest_url( 'posts-generator/v1/settings' ) ); ?>', {
					method: 'POST',
					headers: {
						'X-WP-Nonce': '<?php echo esc_js( $nonce ); ?>',
						'Content-Type': 'application/json'
					},
					body: JSON.stringify(data)
				}).then(function(r) { return r.json(); }).then(function() {
					msg.className = 'notice notice-success';
					msg.textContent = 'Setările au fost salvate.';
				}).catch(function() {
					msg.className = 'notice notice-error';
					msg.textContent = 'Eroare la salvare. Verificați că sunteți autentificat.';
				});
			});
		})();
		</script>
		<?php
	}

	public static function render_settings() {
		$s = Settings::get_all( true );
		$nonce = wp_create_nonce( 'wp_rest' );
		?>
		<div class="wrap pg-settings">
			<h1><?php esc_html_e( 'Setări generator', 'posts-generator' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Comportament titluri, similaritate și robustețe OpenAI.', 'posts-generator' ); ?></p>

			<div id="pg-settings-message" style="margin: 1em 0; display: none;"></div>

			<form id="pg-settings-form" method="post" action="" style="max-width: 600px;">
				<table class="form-table">
					<tr>
						<th scope="row"><label for="pg_howto_title_max_ratio"><?php esc_html_e( 'How-to title max ratio', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="pg_howto_title_max_ratio" name="pg_howto_title_max_ratio" value="<?php echo esc_attr( $s['pg_howto_title_max_ratio'] ?? 0.35 ); ?>" min="0.1" max="1" step="0.05" class="small-text" />
							<p class="description"><?php esc_html_e( 'Proporția maximă (0–1) de titluri „Cum să…” în ferestra recentă. Default 0.35.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pg_title_rolling_window"><?php esc_html_e( 'Rolling window N', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="pg_title_rolling_window" name="pg_title_rolling_window" value="<?php echo esc_attr( $s['pg_title_rolling_window'] ?? 20 ); ?>" min="5" max="100" step="1" class="small-text" />
							<p class="description"><?php esc_html_e( 'Numărul de titluri recente luate în calcul pentru raportul how-to. Default 20.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="openai_timeout"><?php esc_html_e( 'OpenAI timeout (sec)', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="openai_timeout" name="openai_timeout" value="<?php echo esc_attr( $s['openai_timeout'] ?? 120 ); ?>" min="30" max="300" step="5" class="small-text" />
							<p class="description"><?php esc_html_e( 'Timeout pentru request-uri OpenAI (secunde). Default 120.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="openai_retry_count"><?php esc_html_e( 'Retry count', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="openai_retry_count" name="openai_retry_count" value="<?php echo esc_attr( $s['openai_retry_count'] ?? 2 ); ?>" min="0" max="5" step="1" class="small-text" />
							<p class="description"><?php esc_html_e( 'Numărul de reîncercări la timeout sau 5xx/429. Default 2.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pg_outline_simhash_threshold"><?php esc_html_e( 'Outline similarity threshold', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="pg_outline_simhash_threshold" name="pg_outline_simhash_threshold" value="<?php echo esc_attr( $s['pg_outline_simhash_threshold'] ?? 10 ); ?>" min="0" max="32" step="1" class="small-text" />
							<p class="description"><?php esc_html_e( 'Hamming distance threshold: outline cu distanță ≤ acest număr față de unul recent e considerat prea similar (regenerează cu alt profile). Default 10.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pg_simhash_max_similarity"><?php esc_html_e( 'Draft similarity threshold', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="pg_simhash_max_similarity" name="pg_simhash_max_similarity" value="<?php echo esc_attr( $s['pg_simhash_max_similarity'] ?? 10 ); ?>" min="0" max="32" step="1" class="small-text" />
							<p class="description"><?php esc_html_e( 'Uniqueness gate: conținut cu simhash distance ≤ acest număr față de un articol existent = TOO_SIMILAR. Default 10.', 'posts-generator' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="pg_embedding_cosine_threshold"><?php esc_html_e( 'Cosine similarity threshold', 'posts-generator' ); ?></label></th>
						<td>
							<input type="number" id="pg_embedding_cosine_threshold" name="pg_embedding_cosine_threshold" value="<?php echo esc_attr( $s['pg_embedding_cosine_threshold'] ?? 0.94 ); ?>" min="0.8" max="1" step="0.01" class="small-text" />
							<p class="description"><?php esc_html_e( 'Uniqueness gate: embedding cosine ≥ acest prag = prea similar. 0.94 = doar articole foarte apropiate respinse; 0.88–0.92 = mai strict. Default 0.94.', 'posts-generator' ); ?></p>
						</td>
					</tr>
				</table>
				<p class="submit">
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Salvează setările', 'posts-generator' ); ?></button>
				</p>
			</form>

			<hr style="margin: 2rem 0;" />

			<h2><?php esc_html_e( 'Reset istoric similaritate', 'posts-generator' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Șterge baseline-ul de fingerprint-uri. După reset, uniqueness_gate nu mai compară cu articole vechi (ex. după ștergere posturi sau reset DB).', 'posts-generator' ); ?></p>
			<p>
				<button type="button" id="pg-reset-similarity-btn" class="button button-secondary"><?php esc_html_e( 'Reset similarity history', 'posts-generator' ); ?></button>
				<span id="pg-reset-similarity-result" style="margin-left: 8px;"></span>
			</p>
		</div>
		<script>
		(function() {
			var form = document.getElementById('pg-settings-form');
			var msg = document.getElementById('pg-settings-message');
			if (form) {
				form.addEventListener('submit', function(e) {
					e.preventDefault();
					var data = {
						pg_howto_title_max_ratio: parseFloat(document.getElementById('pg_howto_title_max_ratio').value) || 0.35,
						pg_title_rolling_window: parseInt(document.getElementById('pg_title_rolling_window').value, 10) || 20,
						openai_timeout: parseInt(document.getElementById('openai_timeout').value, 10) || 120,
						openai_retry_count: parseInt(document.getElementById('openai_retry_count').value, 10) || 2,
						pg_outline_simhash_threshold: parseInt(document.getElementById('pg_outline_simhash_threshold').value, 10) || 10,
						pg_simhash_max_similarity: parseInt(document.getElementById('pg_simhash_max_similarity').value, 10) || 10,
						pg_embedding_cosine_threshold: parseFloat(document.getElementById('pg_embedding_cosine_threshold').value) || 0.94
					};
					msg.style.display = 'block';
					msg.className = 'notice notice-info';
					msg.textContent = 'Se salvează...';
					fetch('<?php echo esc_url( rest_url( 'posts-generator/v1/settings' ) ); ?>', {
						method: 'POST',
						headers: { 'X-WP-Nonce': '<?php echo esc_js( $nonce ); ?>', 'Content-Type': 'application/json' },
						body: JSON.stringify(data)
					}).then(function(r) { return r.json(); }).then(function() {
						msg.className = 'notice notice-success';
						msg.textContent = 'Setările au fost salvate.';
					}).catch(function() {
						msg.className = 'notice notice-error';
						msg.textContent = 'Eroare la salvare.';
					});
				});
			}
			var resetBtn = document.getElementById('pg-reset-similarity-btn');
			var resetResult = document.getElementById('pg-reset-similarity-result');
			if (resetBtn) {
				resetBtn.addEventListener('click', function() {
					resetBtn.disabled = true;
					resetResult.textContent = '';
					fetch('<?php echo esc_url( rest_url( 'posts-generator/v1/reset-similarity' ) ); ?>', {
						method: 'POST',
						headers: { 'X-WP-Nonce': '<?php echo esc_js( $nonce ); ?>' }
					}).then(function(r) { return r.json(); }).then(function(res) {
						resetResult.textContent = res.message && res.rows_deleted !== undefined ? res.message + ' (' + res.rows_deleted + ' șterse)' : (res.message || 'OK');
						resetBtn.disabled = false;
					}).catch(function() {
						resetResult.textContent = 'Eroare';
						resetBtn.disabled = false;
					});
				});
			}
		})();
		</script>
		<?php
	}

	private static function get_admin_ui_fallback_css() {
		return '
		#pg-admin-root { margin-top: 1.5rem; }
		#pg-admin-root .pg-nav { display: flex !important; flex-wrap: wrap; gap: 0.5rem 1rem; margin-top: 0; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid #c3c4c7; }
		#pg-admin-root .pg-nav a { display: inline-block !important; margin-right: 0.5rem; padding: 0.35rem 0.75rem; text-decoration: none; color: #1d2327; border-radius: 3px; white-space: nowrap; }
		#pg-admin-root .pg-nav a:hover { background: #f0f0f1; color: #1d2327; }
		#pg-admin-root .pg-nav a.active { background: #2271b1; color: #fff; }
		#pg-admin-root .pg-page { max-width: 1200px; }
		#pg-admin-root .pg-page h2 { margin-top: 0; }
		#pg-admin-root .pg-card { background: #fff; border: 1px solid #c3c4c7; border-radius: 4px; padding: 1rem 1.5rem; margin-bottom: 1rem; box-shadow: 0 1px 1px rgba(0,0,0,0.04); }
		#pg-admin-root .pg-card p { margin: 0.5rem 0; }
		#pg-admin-root .pg-card h3 { margin-top: 0; }
		';
	}

	public static function enqueue( $hook ) {
		if ( strpos( $hook, 'posts-generator' ) === false ) {
			return;
		}
		$asset = PG_POSTS_GENERATOR_PATH . 'admin-ui/build/index.asset.php';
		if ( ! file_exists( $asset ) ) {
			$asset = PG_POSTS_GENERATOR_PATH . 'admin-ui/admin.asset.php';
		}
		$info = file_exists( $asset ) ? include $asset : [ 'dependencies' => [], 'version' => PG_POSTS_GENERATOR_VERSION ];
		$ver = $info['version'] ?? PG_POSTS_GENERATOR_VERSION;
		$deps = $info['dependencies'] ?? [];

		$css_path = PG_POSTS_GENERATOR_PATH . 'admin-ui/build/index.css';
		if ( file_exists( $css_path ) ) {
			wp_enqueue_style(
				'pg-admin-ui',
				PG_POSTS_GENERATOR_URL . 'admin-ui/build/index.css',
				[],
				$ver
			);
		} else {
			wp_register_style( 'pg-admin-ui', false, [], $ver );
			wp_enqueue_style( 'pg-admin-ui' );
		}
		wp_add_inline_style( 'pg-admin-ui', self::get_admin_ui_fallback_css() );
		wp_enqueue_script(
			'pg-admin-ui',
			PG_POSTS_GENERATOR_URL . 'admin-ui/build/index.js',
			$deps,
			$ver,
			true
		);

		$current_page = isset( $_GET['page'] ) ? sanitize_text_field( $_GET['page'] ) : self::SLUG;
		if ( $current_page === self::SLUG ) {
			$current_page = 'pg-dashboard';
		}
		// Doar calea relativă la REST root; wp.apiFetch adaugă singur domeniul/wp-json.
		wp_add_inline_script( 'pg-admin-ui', 'window.pgAdmin = ' . wp_json_encode( [
			'restUrl'       => '/posts-generator/v1',
			'nonce'         => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
			'batchNonce'    => wp_create_nonce( 'posts_generator_batch' ),
			'pluginBaseUrl' => PG_POSTS_GENERATOR_URL,
			'timezone'      => wp_timezone_string(),
			'config'        => [
				'categories'  => TopicBank::get_available_category_slugs(),
				'defaultPage' => $current_page,
			],
		] ), 'before' );

		// Build from @wordpress/scripts expects window.React; wp-element exposes wp.element.
		wp_add_inline_script( 'pg-admin-ui', "if (window.wp && window.wp.element && !window.React) { window.React = window.wp.element; }", 'before' );
	}
}
