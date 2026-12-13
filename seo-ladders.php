<?php
/**
 * Plugin Name:       SEOLadders
 * Plugin URI:        https://www.seoladders.com/integrations/wordpress
 * Description:       One-click connect to SEOLadders and auto-publish AI-generated, SEO-optimized articles straight to your WordPress site — no application passwords, no copy-paste.
 * Version:           1.4.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            SEOLadders
 * Author URI:        https://www.seoladders.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       seoladders
 *
 * @package SEO_Ladders
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SEO_LADDERS_VERSION', '1.4.0' );
define( 'SEO_LADDERS_PLUGIN_FILE', __FILE__ );
define( 'SEO_LADDERS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SEO_LADDERS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SEO_LADDERS_REST_NAMESPACE', 'seo-ladders/v1' );
define( 'SEO_LADDERS_OPTION', 'seo_ladders_settings' );

/**
 * Base URL of the SEOLadders app the plugin talks to during pairing.
 *
 * Override for local/staging by defining SEO_LADDERS_APP_URL in wp-config.php
 * or via the `seo_ladders_app_url` filter.
 */
if ( ! defined( 'SEO_LADDERS_APP_URL' ) ) {
	define( 'SEO_LADDERS_APP_URL', 'https://www.seoladders.com' );
}

require_once SEO_LADDERS_PLUGIN_DIR . 'includes/class-seo-ladders-connection.php';
require_once SEO_LADDERS_PLUGIN_DIR . 'includes/class-seo-ladders-publisher.php';
require_once SEO_LADDERS_PLUGIN_DIR . 'includes/class-seo-ladders-rest.php';
require_once SEO_LADDERS_PLUGIN_DIR . 'includes/class-seo-ladders-fixes.php';
require_once SEO_LADDERS_PLUGIN_DIR . 'includes/class-seo-ladders-settings.php';
require_once SEO_LADDERS_PLUGIN_DIR . 'includes/class-seo-ladders-plugin.php';

/**
 * Boot the plugin.
 *
 * @return SEO_Ladders_Plugin
 */
function seo_ladders() {
	static $instance = null;
	if ( null === $instance ) {
		$instance = new SEO_Ladders_Plugin();
	}
	return $instance;
}

seo_ladders();

// Activation: make sure our REST routes are reachable immediately.
register_activation_hook(
	__FILE__,
	static function () {
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	static function () {
		flush_rewrite_rules();
	}
);
