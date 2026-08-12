<?php
/**
 * Clean up plugin options on uninstall.
 *
 * User content (posts, media) is deliberately left intact.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'seo_ladders_settings' );
