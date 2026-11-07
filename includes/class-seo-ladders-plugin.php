<?php
/**
 * Main plugin bootstrapper — wires the REST API and admin settings together.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Ladders_Plugin
 */
class SEO_Ladders_Plugin {

	/**
	 * REST controller.
	 *
	 * @var SEO_Ladders_REST
	 */
	private $rest;

	/**
	 * Settings screen.
	 *
	 * @var SEO_Ladders_Settings
	 */
	private $settings;

	/**
	 * Site fixes (SEO settings, alt text, schema, site files, redirects).
	 *
	 * @var SEO_Ladders_Fixes
	 */
	private $fixes;

	/**
	 * Wire up subsystems.
	 */
	public function __construct() {
		$this->rest     = new SEO_Ladders_REST();
		$this->settings = new SEO_Ladders_Settings();

		$this->rest->register();

		$this->fixes = new SEO_Ladders_Fixes();
		$this->fixes->register();

		if ( is_admin() ) {
			$this->settings->register();
		}

		// Translations load automatically for plugins hosted on WordPress.org
		// (WP 4.6+), so no load_plugin_textdomain() call is needed.
	}
}
