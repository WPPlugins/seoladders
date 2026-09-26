<?php
/**
 * Admin settings screen: pair, configure publishing, disconnect.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Ladders_Settings
 */
class SEO_Ladders_Settings {

	const MENU_SLUG = 'seo-ladders';

	/**
	 * Notices to render on the page.
	 *
	 * @var array
	 */
	private $notices = array();

	/**
	 * Hook the admin UI.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_post' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( SEO_LADDERS_PLUGIN_FILE ), array( $this, 'action_links' ) );
	}

	/**
	 * Add the top-level menu.
	 *
	 * @return void
	 */
	public function add_menu() {
		add_menu_page(
			__( 'SEOLadders', 'seoladders' ),
			__( 'SEOLadders', 'seoladders' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' ),
			self::menu_icon(),
			58
		);
	}

	/**
	 * Build the admin-menu icon.
	 *
	 * WordPress sizes `data:image/svg+xml` icons to 20px, but renders a raw PNG
	 * URL at full resolution (which overflows). So we embed a small PNG inside a
	 * tiny SVG data URI. Falls back to a dashicon if the asset is missing.
	 *
	 * @return string
	 */
	private static function menu_icon() {
		$png_path = SEO_LADDERS_PLUGIN_DIR . 'assets/logo-icon.png';
		if ( ! is_readable( $png_path ) ) {
			return 'dashicons-chart-line';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading our own bundled asset.
		$png = base64_encode( file_get_contents( $png_path ) );
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 48 48">'
			. '<image xlink:href="data:image/png;base64,' . $png . '" width="48" height="48"/>'
			. '</svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * "Settings" link on the plugins list.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function action_links( $links ) {
		$url  = admin_url( 'admin.php?page=' . self::MENU_SLUG );
		$link = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'seoladders' ) . '</a>';
		array_unshift( $links, $link );
		return $links;
	}

	/**
	 * Enqueue admin styles only on our page.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'seo-ladders-admin', SEO_LADDERS_PLUGIN_URL . 'assets/admin.css', array(), SEO_LADDERS_VERSION );
		wp_enqueue_script( 'seo-ladders-admin', SEO_LADDERS_PLUGIN_URL . 'assets/admin.js', array(), SEO_LADDERS_VERSION, true );
	}

	/**
	 * Handle form submissions.
	 *
	 * @return void
	 */
	public function handle_post() {
		if ( empty( $_POST['seo_ladders_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$action = sanitize_key( wp_unslash( $_POST['seo_ladders_action'] ) );
		check_admin_referer( 'seo_ladders_' . $action );

		switch ( $action ) {
			case 'pair':
				$code   = isset( $_POST['pairing_code'] ) ? sanitize_text_field( wp_unslash( $_POST['pairing_code'] ) ) : '';
				$result = SEO_Ladders_Connection::pair( $code );
				if ( is_wp_error( $result ) ) {
					$this->notices[] = array( 'error', $result->get_error_message() );
				} else {
					$name            = ! empty( $result['product_name'] ) ? $result['product_name'] : get_bloginfo( 'name' );
					$this->notices[] = array(
						'success',
						sprintf(
							/* translators: %s: connected product/site name */
							__( 'Connected to SEOLadders (%s). New articles will now publish here automatically.', 'seoladders' ),
							esc_html( $name )
						),
					);
				}
				break;

			case 'disconnect':
				SEO_Ladders_Connection::disconnect();
				$this->notices[] = array( 'success', __( 'Disconnected from SEOLadders. This site will no longer receive articles.', 'seoladders' ) );
				break;

			case 'save_prefs':
				$status  = isset( $_POST['default_status'] ) ? sanitize_key( wp_unslash( $_POST['default_status'] ) ) : 'draft';
				$allowed = array( 'draft', 'pending', 'publish' );
				SEO_Ladders_Connection::update(
					array(
						'default_status'        => in_array( $status, $allowed, true ) ? $status : 'draft',
						'respect_remote_status' => ! empty( $_POST['respect_remote_status'] ),
						'default_category'      => isset( $_POST['default_category'] ) ? absint( wp_unslash( $_POST['default_category'] ) ) : 0,
						'default_author'        => isset( $_POST['default_author'] ) ? absint( wp_unslash( $_POST['default_author'] ) ) : 0,
					)
				);
				$this->notices[] = array( 'success', __( 'Publishing preferences saved.', 'seoladders' ) );
				break;
		}
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$connected = SEO_Ladders_Connection::is_connected();
		$settings  = SEO_Ladders_Connection::get_settings();
		?>
		<div class="wrap seo-ladders-wrap">
			<div class="seo-ladders-header">
				<h1 class="seo-ladders-title">
					<img
						class="seo-ladders-logo"
						src="<?php echo esc_url( SEO_LADDERS_PLUGIN_URL . 'assets/logo.png' ); ?>"
						alt=""
						width="28"
						height="28"
					/>
					<?php esc_html_e( 'SEOLadders', 'seoladders' ); ?>
				</h1>
				<span class="seo-ladders-status seo-ladders-status--<?php echo $connected ? 'on' : 'off'; ?>">
					<?php echo $connected ? esc_html__( 'Connected', 'seoladders' ) : esc_html__( 'Not connected', 'seoladders' ); ?>
				</span>
			</div>

			<?php $this->render_notices(); ?>

			<?php if ( $connected ) : ?>
				<?php $this->render_connected( $settings ); ?>
			<?php else : ?>
				<?php $this->render_pairing(); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render queued admin notices.
	 *
	 * @return void
	 */
	private function render_notices() {
		foreach ( $this->notices as $notice ) {
			list( $type, $message ) = $notice;
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $type ),
				wp_kses_post( $message )
			);
		}
	}

	/**
	 * Render the "connect" (not paired) state.
	 *
	 * @return void
	 */
	private function render_pairing() {
		$app_url = SEO_Ladders_Connection::app_url();

		// Pre-fill the code when the user arrived from a "Connect" deep link
		// (…/admin.php?page=seo-ladders&pair=CODE). This is a read-only prefill —
		// pairing itself is still the nonce-protected POST below.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only prefill; POST is nonce-checked.
		$prefill = isset( $_GET['pair'] ) ? sanitize_text_field( wp_unslash( $_GET['pair'] ) ) : '';
		?>
		<div class="seo-ladders-card">
			<h2><?php esc_html_e( 'Connect your site', 'seoladders' ); ?></h2>

			<?php if ( '' !== $prefill ) : ?>
				<div class="notice notice-info inline seo-ladders-prefill">
					<p><?php esc_html_e( 'We filled in your pairing code — just click Connect below.', 'seoladders' ); ?></p>
				</div>
			<?php else : ?>
				<ol class="seo-ladders-steps">
					<li>
						<?php
						printf(
							/* translators: %s: link to the SEOLadders CMS integration page */
							wp_kses_post( __( 'Open <a href="%s" target="_blank" rel="noopener">SEOLadders → CMS Integration</a> and choose "WordPress → Plugin".', 'seoladders' ) ),
							esc_url( $app_url . '/dashboard/cms-integration' )
						);
						?>
					</li>
					<li><?php esc_html_e( 'Copy the pairing code it shows you.', 'seoladders' ); ?></li>
					<li><?php esc_html_e( 'Paste it below and click Connect.', 'seoladders' ); ?></li>
				</ol>
			<?php endif; ?>

			<form method="post" class="seo-ladders-form">
				<?php wp_nonce_field( 'seo_ladders_pair' ); ?>
				<input type="hidden" name="seo_ladders_action" value="pair" />
				<label for="seo-ladders-pairing-code" class="seo-ladders-label">
					<?php esc_html_e( 'Pairing code', 'seoladders' ); ?>
				</label>
				<input
					type="text"
					id="seo-ladders-pairing-code"
					name="pairing_code"
					class="regular-text seo-ladders-input"
					value="<?php echo esc_attr( $prefill ); ?>"
					placeholder="<?php esc_attr_e( 'Paste your pairing code', 'seoladders' ); ?>"
					autocomplete="off"
					spellcheck="false"
					required
				/>
				<p>
					<button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Connect', 'seoladders' ); ?></button>
				</p>
			</form>
		</div>

		<div class="seo-ladders-card seo-ladders-card--muted">
			<h3><?php esc_html_e( 'What this does', 'seoladders' ); ?></h3>
			<p><?php esc_html_e( 'Once connected, articles you generate in SEOLadders publish straight to this site — with featured images, categories, tags, and SEO meta. No application passwords required. You can disconnect any time.', 'seoladders' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the connected state (publishing preferences + disconnect).
	 *
	 * @param array $settings Plugin settings.
	 * @return void
	 */
	private function render_connected( array $settings ) {
		?>
		<div class="seo-ladders-card">
			<h2><?php esc_html_e( 'Publishing preferences', 'seoladders' ); ?></h2>
			<form method="post" class="seo-ladders-form">
				<?php wp_nonce_field( 'seo_ladders_save_prefs' ); ?>
				<input type="hidden" name="seo_ladders_action" value="save_prefs" />

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="seo-ladders-default-status"><?php esc_html_e( 'Publish as', 'seoladders' ); ?></label></th>
						<td>
							<select id="seo-ladders-default-status" name="default_status">
								<?php
								$statuses = array(
									'draft'   => __( 'Draft (review before publishing)', 'seoladders' ),
									'pending' => __( 'Pending review', 'seoladders' ),
									'publish' => __( 'Publish immediately', 'seoladders' ),
								);
								foreach ( $statuses as $value => $label ) {
									printf(
										'<option value="%1$s" %2$s>%3$s</option>',
										esc_attr( $value ),
										selected( $settings['default_status'], $value, false ),
										esc_html( $label )
									);
								}
								?>
							</select>
							<p class="description"><?php esc_html_e( 'How incoming articles land when the box below is unticked. While it is ticked, SEOLadders decides and this is ignored.', 'seoladders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Honor SEOLadders status', 'seoladders' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="respect_remote_status" value="1" <?php checked( ! empty( $settings['respect_remote_status'] ) ); ?> />
								<?php esc_html_e( 'Let SEOLadders decide draft vs. publish per article (overrides the setting above). Recommended: keep this on, so review mode in SEOLadders is the only switch you need.', 'seoladders' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="seo-ladders-default-category"><?php esc_html_e( 'Default category', 'seoladders' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'name'             => 'default_category',
									'id'               => 'seo-ladders-default-category',
									'selected'         => (int) $settings['default_category'],
									'show_option_none' => __( '— Leave uncategorized —', 'seoladders' ),
									'option_none_value' => 0,
									'hide_empty'       => false,
								)
							);
							?>
							<?php
							/*
							 * This used to read "Used only when an article arrives without
							 * categories of its own", which implied articles sometimes carry
							 * their own. Through this plugin they never do — the payload has
							 * no categories key — so the condition was always true and the
							 * old "— Use article categories —" option pointed at categories
							 * that don't exist. Left alone, every article silently filed
							 * itself under Uncategorized and neither screen said why.
							 */
							?>
							<p class="description"><?php esc_html_e( 'Pick the category incoming articles should be filed under. SEOLadders doesn\'t send categories of its own, so without one they\'ll sit in Uncategorized.', 'seoladders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tags', 'seoladders' ); ?></th>
						<td>
							<?php /* Informational: a tag appearing on a post with nothing to explain it reads as the plugin inventing things. */ ?>
							<p class="description"><?php esc_html_e( 'Set for you from each article\'s target keyword. Nothing to configure.', 'seoladders' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="seo-ladders-default-author"><?php esc_html_e( 'Default author', 'seoladders' ); ?></label></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'             => 'default_author',
									'id'               => 'seo-ladders-default-author',
									'selected'         => (int) $settings['default_author'],
									'show_option_none' => __( '— First administrator —', 'seoladders' ),
									'option_none_value' => 0,
									// 'who' => 'authors' was deprecated in WP 5.9; use capability.
									'capability'       => array( 'edit_posts' ),
								)
							);
							?>
						</td>
					</tr>
				</table>

				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save preferences', 'seoladders' ); ?></button></p>
			</form>
		</div>

		<div class="seo-ladders-card seo-ladders-card--muted">
			<h3><?php esc_html_e( 'Connection', 'seoladders' ); ?></h3>
			<ul class="seo-ladders-meta">
				<?php if ( ! empty( $settings['product_name'] ) ) : ?>
					<li><strong><?php esc_html_e( 'Account:', 'seoladders' ); ?></strong> <?php echo esc_html( $settings['product_name'] ); ?></li>
				<?php endif; ?>
				<?php if ( ! empty( $settings['connected_at'] ) ) : ?>
					<li><strong><?php esc_html_e( 'Connected:', 'seoladders' ); ?></strong> <?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $settings['connected_at'] ) ); ?></li>
				<?php endif; ?>
				<?php if ( ! empty( $settings['last_publish_at'] ) ) : ?>
					<li><strong><?php esc_html_e( 'Last article received:', 'seoladders' ); ?></strong> <?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $settings['last_publish_at'] ) ); ?></li>
				<?php endif; ?>
				<?php if ( ! empty( $settings['last_error'] ) ) : ?>
					<li class="seo-ladders-error"><strong><?php esc_html_e( 'Last error:', 'seoladders' ); ?></strong> <?php echo esc_html( $settings['last_error'] ); ?></li>
				<?php endif; ?>
			</ul>

			<form method="post" onsubmit="return confirm('<?php echo esc_js( __( 'Disconnect from SEOLadders? New articles will stop publishing here.', 'seoladders' ) ); ?>');">
				<?php wp_nonce_field( 'seo_ladders_disconnect' ); ?>
				<input type="hidden" name="seo_ladders_action" value="disconnect" />
				<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Disconnect', 'seoladders' ); ?></button>
			</form>
		</div>
		<?php
	}
}
