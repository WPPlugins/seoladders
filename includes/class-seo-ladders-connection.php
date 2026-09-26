<?php
/**
 * Connection & settings storage for the SEOLadders plugin.
 *
 * Owns the site secret (the bearer token SEOLadders uses to publish),
 * the pairing handshake, and the on/off state of the connection.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Ladders_Connection
 */
class SEO_Ladders_Connection {

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'site_secret'          => '',
			'connected'            => false,
			'connected_at'         => 0,
			'product_name'         => '',
			'default_status'       => 'draft',   // draft | publish | pending. Only used when NOT honoring remote.
			/*
			 * SEOLADDERS DECIDES DRAFT VS PUBLISH BY DEFAULT.
			 *
			 * This defaulted to false, which meant the plugin ignored the status
			 * SEOLadders sent and fell back to 'draft' above. The result was that
			 * auto-publish — which is ON as soon as a CMS is connected — pushed
			 * every article across and then parked it as a draft, so customers
			 * who had bought an automatic product quietly accumulated unpublished
			 * posts.
			 *
			 * Honoring the remote status makes SEOLadders the single switch:
			 * review mode there holds the article, auto-publish there puts it
			 * live. Unticking this box hands the decision back to the dropdown
			 * above.
			 *
			 * Existing installs are unaffected: get_settings() merges saved
			 * values OVER these defaults, so any site that has ever saved its
			 * preferences keeps whatever it chose.
			 */
			'respect_remote_status' => true,
			'default_category'     => 0,          // term_id, 0 = Uncategorized.
			'default_author'       => 0,          // user_id, 0 = current/first admin.
			'last_publish_at'      => 0,
			'last_error'           => '',
		);
	}

	/**
	 * Read the full settings array (merged over defaults).
	 *
	 * @return array
	 */
	public static function get_settings() {
		$saved = get_option( SEO_LADDERS_OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::defaults() );
	}

	/**
	 * Read a single setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback.
	 * @return mixed
	 */
	public static function get( $key, $default = null ) {
		$settings = self::get_settings();
		return array_key_exists( $key, $settings ) ? $settings[ $key ] : $default;
	}

	/**
	 * Persist a partial update.
	 *
	 * @param array $changes Keys to merge.
	 * @return void
	 */
	public static function update( array $changes ) {
		$settings = self::get_settings();
		$settings = array_merge( $settings, $changes );
		update_option( SEO_LADDERS_OPTION, $settings, false );
	}

	/**
	 * Whether the site is currently paired with SEOLadders.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$settings = self::get_settings();
		return ! empty( $settings['connected'] ) && ! empty( $settings['site_secret'] );
	}

	/**
	 * The base URL of the SEOLadders app (filterable).
	 *
	 * @return string
	 */
	public static function app_url() {
		return untrailingslashit( apply_filters( 'seo_ladders_app_url', SEO_LADDERS_APP_URL ) );
	}

	/**
	 * Generate a fresh site secret (the bearer SEOLadders sends on publish).
	 *
	 * @return string 64-char hex.
	 */
	public static function generate_site_secret() {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Constant-time verification of an incoming bearer token.
	 *
	 * @param string $candidate Token from the request.
	 * @return bool
	 */
	public static function verify_token( $candidate ) {
		$secret = (string) self::get( 'site_secret', '' );
		if ( '' === $secret || ! is_string( $candidate ) || '' === $candidate ) {
			return false;
		}
		return hash_equals( $secret, $candidate );
	}

	/**
	 * Complete the pairing handshake with SEOLadders.
	 *
	 * Generates a site secret, tells SEOLadders where to publish and how to
	 * authenticate, and — on success — records the connection locally.
	 *
	 * @param string $pairing_code One-time code copied from the SEOLadders dashboard.
	 * @return array|WP_Error { product_name } on success.
	 */
	public static function pair( $pairing_code ) {
		$pairing_code = trim( (string) $pairing_code );
		if ( '' === $pairing_code ) {
			return new WP_Error( 'missing_code', __( 'Enter the pairing code from your SEOLadders dashboard.', 'seoladders' ) );
		}

		$site_secret = self::generate_site_secret();

		$response = wp_remote_post(
			self::app_url() . '/api/integrations/wordpress/register',
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'pairing_code'   => $pairing_code,
						'site_url'       => untrailingslashit( home_url() ),
						'rest_url'       => untrailingslashit( rest_url( SEO_LADDERS_REST_NAMESPACE ) ),
						'site_name'      => get_bloginfo( 'name' ),
						'site_secret'    => $site_secret,
						'wp_version'     => get_bloginfo( 'version' ),
						'plugin_version' => SEO_LADDERS_VERSION,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'request_failed',
				sprintf(
					/* translators: %s: error detail */
					__( 'Could not reach SEOLadders: %s', 'seoladders' ),
					$response->get_error_message()
				)
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $body ) && ! empty( $body['error'] )
				? $body['error']
				: __( 'Pairing failed. Double-check the code — it may have expired. Generate a fresh one in SEOLadders.', 'seoladders' );
			return new WP_Error( 'pairing_failed', $message );
		}

		$product_name = is_array( $body ) && ! empty( $body['product_name'] ) ? sanitize_text_field( $body['product_name'] ) : '';

		self::update(
			array(
				'site_secret'  => $site_secret,
				'connected'    => true,
				'connected_at' => time(),
				'product_name' => $product_name,
				'last_error'   => '',
			)
		);

		return array( 'product_name' => $product_name );
	}

	/**
	 * Tear down the connection locally and notify SEOLadders (best effort).
	 *
	 * @return void
	 */
	public static function disconnect() {
		// Best-effort notify so the dashboard reflects the disconnect too.
		wp_remote_post(
			self::app_url() . '/api/integrations/wordpress/register',
			array(
				'timeout'  => 10,
				'blocking' => false,
				'headers'  => array( 'Content-Type' => 'application/json' ),
				'body'     => wp_json_encode(
					array(
						'action'      => 'disconnect',
						'site_url'    => untrailingslashit( home_url() ),
						'site_secret' => self::get( 'site_secret', '' ),
					)
				),
			)
		);

		self::update(
			array(
				'site_secret'  => '',
				'connected'    => false,
				'connected_at' => 0,
				'product_name' => '',
			)
		);
	}
}
