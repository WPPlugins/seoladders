<?php
/**
 * Site fixes: the SEOLadders app proposes a fix for an audit finding, the site
 * owner presses Apply in SEOLadders, and these endpoints write it.
 *
 *   POST /fix/resolve   URL -> the post, page, product or front page it is.
 *   POST /fix/seo       Read or write title, description, social tags,
 *                       canonical and noindex in the active SEO plugin
 *                       (Yoast, Rank Math, All in One SEO), or print them
 *                       itself when there is none.
 *   POST /fix/alt       Alt text for images, by image URL.
 *   POST /fix/schema    JSON-LD for one page, printed in wp_head.
 *   POST /fix/content   Read or replace the text of a post or page made in
 *                       the WordPress editor (never one made with a builder).
 *   POST /fix/robots    The virtual robots.txt.
 *   POST /fix/llms      An llms.txt served at the site root.
 *   POST /fix/redirect  Simple 301 redirects.
 *   POST /page/create   A new page, always as a DRAFT (1.3.0): text, address,
 *                       title and description in the SEO plugin, and schema.
 *                       The owner lays it out and publishes it themselves.
 *
 * Every write returns the value it replaced, so the app can undo it.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Ladders_Fixes
 */
class SEO_Ladders_Fixes {

	const META_PREFIX    = '_seo_ladders_';
	const SCHEMA_META    = '_seo_ladders_schema';
	const OPT_SITE_SEO   = 'seo_ladders_front_seo';
	const OPT_ROBOTS     = 'seo_ladders_robots_txt';
	const OPT_LLMS       = 'seo_ladders_llms_txt';
	const OPT_REDIRECTS  = 'seo_ladders_redirects';
	const OPT_FRONT_JSON = 'seo_ladders_front_schema';

	/**
	 * Hook routes and front-end output.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );

		// Output for what the plugin owns: schema always, SEO tags only when
		// no SEO plugin is active (so a page never gets two titles).
		add_action( 'wp_head', array( $this, 'print_head' ), 1 );
		add_filter( 'pre_get_document_title', array( $this, 'filter_title' ), 20 );
		add_filter( 'wp_robots', array( $this, 'filter_wp_robots' ), 20 );
		add_filter( 'get_canonical_url', array( $this, 'filter_canonical' ), 20, 2 );
		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 20, 2 );
		add_action( 'parse_request', array( $this, 'serve_llms_txt' ), 1 );
		add_action( 'template_redirect', array( $this, 'apply_redirects' ), 1 );
	}

	/**
	 * Register the routes. All POST, all behind the pairing token.
	 *
	 * @return void
	 */
	public function register_routes() {
		$routes = array(
			'/fix/resolve'  => 'handle_resolve',
			'/fix/seo'      => 'handle_seo',
			'/fix/alt'      => 'handle_alt',
			'/fix/schema'   => 'handle_schema',
			'/fix/content'  => 'handle_content',
			'/fix/robots'   => 'handle_robots',
			'/fix/llms'     => 'handle_llms',
			'/fix/redirect' => 'handle_redirect',
			'/page/create'  => 'handle_create_page',
		);
		$rest   = new SEO_Ladders_REST();
		foreach ( $routes as $path => $method ) {
			register_rest_route(
				SEO_LADDERS_REST_NAMESPACE,
				$path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $method ),
					'permission_callback' => array( $rest, 'authorize' ),
				)
			);
		}
	}

	// ---------------------------------------------------------------------
	// What is active on this site.
	// ---------------------------------------------------------------------

	/**
	 * The SEO plugin that owns titles and descriptions, if any.
	 *
	 * @return string yoast|rankmath|aioseo|none
	 */
	public static function seo_plugin() {
		if ( defined( 'WPSEO_VERSION' ) ) {
			return 'yoast';
		}
		if ( class_exists( 'RankMath' ) || defined( 'RANK_MATH_VERSION' ) ) {
			return 'rankmath';
		}
		if ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) ) {
			return 'aioseo';
		}
		return 'none';
	}

	/**
	 * The page builder a post was made with, if any. Builder content is not
	 * plain post_content, so the plugin never rewrites it.
	 *
	 * @param int $post_id Post ID.
	 * @return string|null
	 */
	public static function builder_for( $post_id ) {
		if ( 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return 'elementor';
		}
		if ( 'on' === get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
			return 'divi';
		}
		if ( get_post_meta( $post_id, '_bricks_page_content_2', true ) ) {
			return 'bricks';
		}
		if ( get_post_meta( $post_id, '_fl_builder_enabled', true ) ) {
			return 'beaver';
		}
		if ( get_post_meta( $post_id, 'ct_builder_shortcodes', true ) || get_post_meta( $post_id, '_ct_builder_json', true ) ) {
			return 'oxygen';
		}
		return null;
	}

	/**
	 * URL -> what it is. Front page with a latest-posts home is "front".
	 *
	 * @param string $url Absolute URL.
	 * @return array|WP_Error
	 */
	public static function resolve_url( $url ) {
		$url = esc_url_raw( (string) $url );
		if ( ! $url ) {
			return new WP_Error( 'bad_url', __( 'A page URL is required.', 'seoladders' ), array( 'status' => 400 ) );
		}
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );

		if ( $path === $home ) {
			if ( 'page' === get_option( 'show_on_front' ) && get_option( 'page_on_front' ) ) {
				$id = (int) get_option( 'page_on_front' );
				return self::describe_post( $id );
			}
			return array(
				'object'    => 'front',
				'id'        => 0,
				'post_type' => null,
				'title'     => get_bloginfo( 'name' ),
				'builder'   => null,
			);
		}

		$id = url_to_postid( $url );
		if ( ! $id && function_exists( 'wc_get_page_id' ) ) {
			// WooCommerce's shop page is an archive url_to_postid can't see.
			$shop = (int) wc_get_page_id( 'shop' );
			if ( $shop > 0 && untrailingslashit( get_permalink( $shop ) ) === untrailingslashit( $url ) ) {
				$id = $shop;
			}
		}
		if ( ! $id ) {
			return new WP_Error(
				'not_found',
				__( 'This URL is not a post, page or product on this site (it may be a category or archive page).', 'seoladders' ),
				array( 'status' => 404 )
			);
		}
		return self::describe_post( $id );
	}

	/**
	 * Describe one post.
	 *
	 * @param int $id Post ID.
	 * @return array
	 */
	private static function describe_post( $id ) {
		return array(
			'object'    => 'post',
			'id'        => (int) $id,
			'post_type' => get_post_type( $id ),
			'title'     => get_the_title( $id ),
			'builder'   => self::builder_for( $id ),
		);
	}

	/**
	 * Resolve from a request or fail.
	 *
	 * @param array $p Params.
	 * @return array|WP_Error
	 */
	private function target( $p ) {
		return self::resolve_url( isset( $p['url'] ) ? $p['url'] : '' );
	}

	/**
	 * JSON body as an array.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 */
	private function body( WP_REST_Request $request ) {
		$p = $request->get_json_params();
		return is_array( $p ) ? $p : array();
	}

	// ---------------------------------------------------------------------
	// POST /fix/resolve
	// ---------------------------------------------------------------------

	/**
	 * Resolve a URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_resolve( WP_REST_Request $request ) {
		$t = $this->target( $this->body( $request ) );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$t['seo_plugin'] = self::seo_plugin();
		return new WP_REST_Response( array( 'success' => true ) + $t, 200 );
	}

	// ---------------------------------------------------------------------
	// SEO fields: title, description, og_title, og_description, canonical,
	// noindex (bool). One read and one write per SEO plugin.
	// ---------------------------------------------------------------------

	const SEO_FIELDS = array( 'title', 'description', 'og_title', 'og_description', 'canonical', 'noindex' );

	/**
	 * Read the SEO fields for a target.
	 *
	 * @param array $t Target.
	 * @return array
	 */
	public static function read_seo( $t ) {
		$plugin = self::seo_plugin();
		$out    = array_fill_keys( self::SEO_FIELDS, null );

		if ( 'front' === $t['object'] ) {
			$front = get_option( self::OPT_SITE_SEO, array() );
			foreach ( self::SEO_FIELDS as $f ) {
				$out[ $f ] = isset( $front[ $f ] ) ? $front[ $f ] : null;
			}
			return $out;
		}
		$id = (int) $t['id'];

		if ( 'yoast' === $plugin ) {
			$out['title']          = get_post_meta( $id, '_yoast_wpseo_title', true );
			$out['description']    = get_post_meta( $id, '_yoast_wpseo_metadesc', true );
			$out['og_title']       = get_post_meta( $id, '_yoast_wpseo_opengraph-title', true );
			$out['og_description'] = get_post_meta( $id, '_yoast_wpseo_opengraph-description', true );
			$out['canonical']      = get_post_meta( $id, '_yoast_wpseo_canonical', true );
			$out['noindex']        = '1' === get_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', true );
		} elseif ( 'rankmath' === $plugin ) {
			$out['title']          = get_post_meta( $id, 'rank_math_title', true );
			$out['description']    = get_post_meta( $id, 'rank_math_description', true );
			$out['og_title']       = get_post_meta( $id, 'rank_math_facebook_title', true );
			$out['og_description'] = get_post_meta( $id, 'rank_math_facebook_description', true );
			$out['canonical']      = get_post_meta( $id, 'rank_math_canonical_url', true );
			$robots                = (array) get_post_meta( $id, 'rank_math_robots', true );
			$out['noindex']        = in_array( 'noindex', $robots, true );
		} elseif ( 'aioseo' === $plugin && class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
			$row                   = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
			$out['title']          = $row->title;
			$out['description']    = $row->description;
			$out['og_title']       = $row->og_title;
			$out['og_description'] = $row->og_description;
			$out['canonical']      = $row->canonical_url;
			$out['noindex']        = ! $row->robots_default && (bool) $row->robots_noindex;
		} else {
			foreach ( self::SEO_FIELDS as $f ) {
				$v         = get_post_meta( $id, self::META_PREFIX . $f, true );
				$out[ $f ] = '' === $v ? null : $v;
			}
			$out['noindex'] = '1' === get_post_meta( $id, self::META_PREFIX . 'noindex', true );
		}

		foreach ( $out as $k => $v ) {
			if ( '' === $v ) {
				$out[ $k ] = null;
			}
		}
		$out['noindex'] = (bool) $out['noindex'];
		return $out;
	}

	/**
	 * Write the given SEO fields. Null clears a field.
	 *
	 * @param array $t      Target.
	 * @param array $fields Fields to write.
	 * @return true|WP_Error
	 */
	public static function write_seo( $t, $fields ) {
		$plugin = self::seo_plugin();
		$clean  = array();
		foreach ( self::SEO_FIELDS as $f ) {
			if ( ! array_key_exists( $f, $fields ) ) {
				continue;
			}
			if ( 'noindex' === $f ) {
				$clean[ $f ] = (bool) $fields[ $f ];
			} elseif ( 'canonical' === $f ) {
				$clean[ $f ] = null === $fields[ $f ] ? null : esc_url_raw( $fields[ $f ] );
			} else {
				$clean[ $f ] = null === $fields[ $f ] ? null : sanitize_text_field( $fields[ $f ] );
			}
		}

		if ( 'front' === $t['object'] ) {
			if ( 'none' !== $plugin && ( isset( $clean['title'] ) || isset( $clean['description'] ) ) ) {
				return new WP_Error(
					'front_owned_by_plugin',
					__( 'Your home page shows your latest posts, so its title and description are set in your SEO plugin\'s settings, not on a page.', 'seoladders' ),
					array( 'status' => 409 )
				);
			}
			$front = get_option( self::OPT_SITE_SEO, array() );
			foreach ( $clean as $k => $v ) {
				$front[ $k ] = $v;
			}
			update_option( self::OPT_SITE_SEO, $front, false );
			return true;
		}
		$id = (int) $t['id'];

		$set = function ( $key, $value ) use ( $id ) {
			if ( null === $value || '' === $value ) {
				delete_post_meta( $id, $key );
			} else {
				update_post_meta( $id, $key, $value );
			}
		};

		if ( 'yoast' === $plugin ) {
			$map = array(
				'title'          => '_yoast_wpseo_title',
				'description'    => '_yoast_wpseo_metadesc',
				'og_title'       => '_yoast_wpseo_opengraph-title',
				'og_description' => '_yoast_wpseo_opengraph-description',
				'canonical'      => '_yoast_wpseo_canonical',
			);
			foreach ( $map as $f => $key ) {
				if ( array_key_exists( $f, $clean ) ) {
					$set( $key, $clean[ $f ] );
				}
			}
			if ( array_key_exists( 'noindex', $clean ) ) {
				// Yoast: '1' noindex, '2' index regardless of the post type default.
				update_post_meta( $id, '_yoast_wpseo_meta-robots-noindex', $clean['noindex'] ? '1' : '2' );
			}
			// Yoast caches what it prints in its indexables table.
			if ( function_exists( 'YoastSEO' ) ) {
				try {
					$repo = YoastSEO()->classes->get( 'Yoast\WP\SEO\Repositories\Indexable_Repository' );
					$ind  = $repo->find_by_id_and_type( $id, 'post' );
					if ( $ind ) {
						$ind->delete();
					}
				} catch ( \Throwable $e ) {
					// The next page view rebuilds it anyway.
					unset( $e );
				}
			}
		} elseif ( 'rankmath' === $plugin ) {
			$map = array(
				'title'          => 'rank_math_title',
				'description'    => 'rank_math_description',
				'og_title'       => 'rank_math_facebook_title',
				'og_description' => 'rank_math_facebook_description',
				'canonical'      => 'rank_math_canonical_url',
			);
			foreach ( $map as $f => $key ) {
				if ( array_key_exists( $f, $clean ) ) {
					$set( $key, $clean[ $f ] );
				}
			}
			if ( array_key_exists( 'noindex', $clean ) ) {
				$robots = array_values( array_diff( (array) get_post_meta( $id, 'rank_math_robots', true ), array( 'noindex', 'index' ) ) );
				$robots[] = $clean['noindex'] ? 'noindex' : 'index';
				update_post_meta( $id, 'rank_math_robots', $robots );
			}
		} elseif ( 'aioseo' === $plugin && class_exists( '\AIOSEO\Plugin\Common\Models\Post' ) ) {
			$row = \AIOSEO\Plugin\Common\Models\Post::getPost( $id );
			if ( ! $row->exists() ) {
				$row->post_id = $id;
			}
			$map = array(
				'title'          => 'title',
				'description'    => 'description',
				'og_title'       => 'og_title',
				'og_description' => 'og_description',
				'canonical'      => 'canonical_url',
			);
			foreach ( $map as $f => $col ) {
				if ( array_key_exists( $f, $clean ) ) {
					$row->$col = $clean[ $f ];
				}
			}
			if ( array_key_exists( 'noindex', $clean ) ) {
				$row->robots_default = $clean['noindex'] ? 0 : 1;
				$row->robots_noindex = $clean['noindex'] ? 1 : 0;
			}
			$row->save();
		} else {
			foreach ( $clean as $f => $v ) {
				if ( 'noindex' === $f ) {
					$set( self::META_PREFIX . 'noindex', $v ? '1' : null );
				} else {
					$set( self::META_PREFIX . $f, $v );
				}
			}
		}

		clean_post_cache( $id );
		return true;
	}

	/**
	 * POST /fix/seo { url, fields? }. Without fields it only reads.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_seo( WP_REST_Request $request ) {
		$p = $this->body( $request );
		$t = $this->target( $p );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$previous = self::read_seo( $t );
		if ( empty( $p['fields'] ) || ! is_array( $p['fields'] ) ) {
			return new WP_REST_Response(
				array(
					'success'    => true,
					'seo_plugin' => self::seo_plugin(),
					'current'    => $previous,
				),
				200
			);
		}
		$result = self::write_seo( $t, $p['fields'] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		self::purge_cache( $t );
		return new WP_REST_Response(
			array(
				'success'    => true,
				'seo_plugin' => self::seo_plugin(),
				'previous'   => $previous,
				'current'    => self::read_seo( $t ),
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// POST /fix/alt { url?, images: [{ src, alt }] }
	// Sets the Media Library alt text, and the alt in the page's own HTML
	// when the page was made in the WordPress editor (block images keep
	// their alt in the content, not the attachment).
	// ---------------------------------------------------------------------

	/**
	 * Find an attachment by URL, including resized copies (-300x200).
	 *
	 * @param string $src Image URL.
	 * @return int
	 */
	private static function attachment_id( $src ) {
		$id = attachment_url_to_postid( $src );
		if ( ! $id ) {
			$full = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', strtok( $src, '?' ) );
			$id   = attachment_url_to_postid( $full );
		}
		if ( ! $id ) {
			$scaled = preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', strtok( $src, '?' ) ) );
			$id     = attachment_url_to_postid( $scaled );
		}
		return (int) $id;
	}

	/**
	 * Handle alt text.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_alt( WP_REST_Request $request ) {
		$p      = $this->body( $request );
		$images = isset( $p['images'] ) && is_array( $p['images'] ) ? $p['images'] : array();
		$t      = ! empty( $p['url'] ) ? self::resolve_url( $p['url'] ) : null;
		$post   = ( $t && ! is_wp_error( $t ) && 'post' === $t['object'] && ! $t['builder'] ) ? get_post( $t['id'] ) : null;
		$html   = $post ? $post->post_content : null;
		$out    = array();

		foreach ( $images as $im ) {
			$src = isset( $im['src'] ) ? esc_url_raw( $im['src'] ) : '';
			$alt = isset( $im['alt'] ) ? sanitize_text_field( $im['alt'] ) : '';
			if ( ! $src ) {
				continue;
			}
			$row = array(
				'src'        => $src,
				'previous'   => null,
				'attachment' => false,
				'in_content' => false,
			);
			$aid = self::attachment_id( $src );
			if ( $aid ) {
				$row['previous'] = (string) get_post_meta( $aid, '_wp_attachment_image_alt', true );
				update_post_meta( $aid, '_wp_attachment_image_alt', $alt );
				$row['attachment'] = true;
			}
			if ( null !== $html ) {
				$file    = preg_quote( basename( strtok( $src, '?' ) ), '/' );
				$changed = 0;
				$html    = preg_replace_callback(
					'/<img\b[^>]*' . $file . '[^>]*>/i',
					function ( $m ) use ( $alt, &$changed ) {
						$tag = $m[0];
						if ( preg_match( '/\balt=("|\')(.*?)\1/i', $tag, $a ) ) {
							if ( '' !== trim( $a[2] ) ) {
								return $tag;
							}
							$changed++;
							return preg_replace( '/\balt=("|\')(.*?)\1/i', 'alt="' . esc_attr( $alt ) . '"', $tag, 1 );
						}
						$changed++;
						return preg_replace( '/^<img\b/i', '<img alt="' . esc_attr( $alt ) . '"', $tag, 1 );
					},
					$html
				);
				$row['in_content'] = $changed > 0;
			}
			$out[] = $row;
		}

		if ( $post && null !== $html && $html !== $post->post_content ) {
			wp_update_post(
				array(
					'ID'           => $post->ID,
					'post_content' => $html,
				)
			);
		}
		if ( $t && ! is_wp_error( $t ) ) {
			self::purge_cache( $t );
		}
		return new WP_REST_Response(
			array(
				'success' => true,
				'images'  => $out,
				'builder' => ( $t && ! is_wp_error( $t ) ) ? $t['builder'] : null,
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// POST /fix/schema { url, json_ld?: string|null, read?: bool }
	// ---------------------------------------------------------------------

	/**
	 * Handle schema.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_schema( WP_REST_Request $request ) {
		$p = $this->body( $request );
		$t = $this->target( $p );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$is_front = 'front' === $t['object'] || ( 'post' === $t['object'] && (int) get_option( 'page_on_front' ) === (int) $t['id'] );
		$previous = 'front' === $t['object'] ? get_option( self::OPT_FRONT_JSON, null ) : get_post_meta( $t['id'], self::SCHEMA_META, true );
		$previous = $previous ? $previous : null;

		if ( ! array_key_exists( 'json_ld', $p ) ) {
			return new WP_REST_Response( array( 'success' => true, 'current' => $previous ), 200 );
		}
		$json = $p['json_ld'];
		if ( null !== $json ) {
			$decoded = json_decode( (string) $json, true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'bad_json', __( 'The schema is not valid JSON.', 'seoladders' ), array( 'status' => 400 ) );
			}
			$json = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}
		if ( 'front' === $t['object'] ) {
			null === $json ? delete_option( self::OPT_FRONT_JSON ) : update_option( self::OPT_FRONT_JSON, $json, false );
		} else {
			null === $json ? delete_post_meta( $t['id'], self::SCHEMA_META ) : update_post_meta( $t['id'], self::SCHEMA_META, wp_slash( $json ) );
		}
		self::purge_cache( $t );
		return new WP_REST_Response(
			array(
				'success'  => true,
				'previous' => $previous,
				'current'  => $json,
				'front'    => $is_front,
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// POST /page/create { title, slug, html, seo_title?, seo_description?, json_ld? }
	// A page SEOLadders drafted for a topic the site has no page for. Always
	// created as a draft: nothing appears on the site until the owner
	// publishes it from WordPress.
	// ---------------------------------------------------------------------

	/**
	 * Create a draft page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_create_page( WP_REST_Request $request ) {
		$p     = $this->body( $request );
		$title = isset( $p['title'] ) ? sanitize_text_field( (string) $p['title'] ) : '';
		$html  = isset( $p['html'] ) ? (string) $p['html'] : '';
		if ( '' === $title || '' === trim( $html ) ) {
			return new WP_Error( 'missing_fields', __( 'A page needs a title and text.', 'seoladders' ), array( 'status' => 422 ) );
		}
		$json = null;
		if ( ! empty( $p['json_ld'] ) ) {
			$decoded = json_decode( (string) $p['json_ld'], true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'bad_json', __( 'The schema is not valid JSON.', 'seoladders' ), array( 'status' => 400 ) );
			}
			$json = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		}

		$postarr = array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => $title,
			'post_name'    => isset( $p['slug'] ) ? sanitize_title( (string) $p['slug'] ) : '',
			'post_content' => wp_kses_post( $html ),
		);
		// The same author articles get (the default author, else the first admin):
		// the request carries a token, not a logged-in user.
		$author = SEO_Ladders_Publisher::resolve_author( array(), SEO_Ladders_Connection::get_settings() );
		if ( $author ) {
			$postarr['post_author'] = $author;
		}
		$id = wp_insert_post( $postarr, true );
		if ( is_wp_error( $id ) ) {
			return new WP_Error( 'insert_failed', $id->get_error_message(), array( 'status' => 500 ) );
		}

		$fields = array();
		if ( ! empty( $p['seo_title'] ) ) {
			$fields['title'] = (string) $p['seo_title'];
		}
		if ( ! empty( $p['seo_description'] ) ) {
			$fields['description'] = (string) $p['seo_description'];
		}
		$seo_written = true;
		if ( $fields ) {
			$written     = self::write_seo( self::describe_post( $id ), $fields );
			$seo_written = ! is_wp_error( $written );
		}
		if ( null !== $json ) {
			update_post_meta( $id, self::SCHEMA_META, wp_slash( $json ) );
		}

		return new WP_REST_Response(
			array(
				'success'     => true,
				'post_id'     => (int) $id,
				// Built directly: get_edit_post_link() returns nothing without a logged-in user.
				'edit_url'    => admin_url( 'post.php?post=' . (int) $id . '&action=edit' ),
				'seo_plugin'  => self::seo_plugin(),
				'seo_written' => $seo_written,
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// POST /fix/content { url, html?: string, expected_modified?: string }
	// Reads or replaces post_content. Refused for builder pages, and when
	// the post changed since it was read (expected_modified).
	// ---------------------------------------------------------------------

	/**
	 * Handle content.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_content( WP_REST_Request $request ) {
		$p = $this->body( $request );
		$t = $this->target( $p );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		if ( 'post' !== $t['object'] ) {
			return new WP_Error( 'not_a_post', __( 'This page has no editable text in WordPress.', 'seoladders' ), array( 'status' => 409 ) );
		}
		if ( $t['builder'] ) {
			return new WP_Error(
				'builder_page',
				/* translators: %s: page builder name */
				sprintf( __( 'This page is built with %s, so its text has to be edited there.', 'seoladders' ), $t['builder'] ),
				array( 'status' => 409 )
			);
		}
		$post     = get_post( $t['id'] );
		$modified = get_post_modified_time( 'c', true, $post );
		if ( ! array_key_exists( 'html', $p ) ) {
			return new WP_REST_Response(
				array(
					'success'  => true,
					'html'     => $post->post_content,
					'modified' => $modified,
					'blocks'   => has_blocks( $post->post_content ),
				),
				200
			);
		}
		if ( ! empty( $p['expected_modified'] ) && $p['expected_modified'] !== $modified ) {
			return new WP_Error( 'changed', __( 'This page changed since the fix was written. Write the fix again.', 'seoladders' ), array( 'status' => 409 ) );
		}
		$previous = $post->post_content;
		$updated  = wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_content' => wp_kses_post( (string) $p['html'] ),
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		self::purge_cache( $t );
		return new WP_REST_Response(
			array(
				'success'  => true,
				'previous' => $previous,
				'modified' => get_post_modified_time( 'c', true, get_post( $post->ID ) ),
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// Site files: robots.txt (WordPress's virtual file) and llms.txt.
	// A real file on the server is served before WordPress runs, so the
	// response says when one exists and the change won't show.
	// ---------------------------------------------------------------------

	/**
	 * Handle robots.txt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_robots( WP_REST_Request $request ) {
		return $this->handle_site_file( $request, self::OPT_ROBOTS, 'robots.txt' );
	}

	/**
	 * Handle llms.txt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_llms( WP_REST_Request $request ) {
		return $this->handle_site_file( $request, self::OPT_LLMS, 'llms.txt' );
	}

	/**
	 * Shared read/write for a site file.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $option  Option name.
	 * @param string          $file    File name.
	 * @return WP_REST_Response
	 */
	private function handle_site_file( WP_REST_Request $request, $option, $file ) {
		$p        = $this->body( $request );
		$previous = get_option( $option, null );
		$physical = file_exists( trailingslashit( ABSPATH ) . $file );
		if ( array_key_exists( 'content', $p ) ) {
			null === $p['content'] ? delete_option( $option ) : update_option( $option, sanitize_textarea_field( (string) $p['content'] ), false );
		}
		return new WP_REST_Response(
			array(
				'success'       => true,
				'previous'      => $previous,
				'current'       => get_option( $option, null ),
				'physical_file' => $physical,
				'blog_public'   => (bool) get_option( 'blog_public' ),
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// POST /fix/redirect { from, to?: string|null }
	// ---------------------------------------------------------------------

	/**
	 * Handle a redirect.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_redirect( WP_REST_Request $request ) {
		$p    = $this->body( $request );
		$from = '/' . trim( (string) wp_parse_url( isset( $p['from'] ) ? $p['from'] : '', PHP_URL_PATH ), '/' );
		if ( '/' === $from ) {
			return new WP_Error( 'bad_from', __( 'The home page can\'t be redirected from here.', 'seoladders' ), array( 'status' => 400 ) );
		}
		$all      = get_option( self::OPT_REDIRECTS, array() );
		$previous = isset( $all[ $from ] ) ? $all[ $from ] : null;
		if ( array_key_exists( 'to', $p ) ) {
			if ( null === $p['to'] ) {
				unset( $all[ $from ] );
			} else {
				$all[ $from ] = esc_url_raw( (string) $p['to'] );
			}
			update_option( self::OPT_REDIRECTS, $all, false );
		}
		return new WP_REST_Response(
			array(
				'success'  => true,
				'previous' => $previous,
				'current'  => isset( $all[ $from ] ) ? $all[ $from ] : null,
			),
			200
		);
	}

	// ---------------------------------------------------------------------
	// Front-end output.
	// ---------------------------------------------------------------------

	/**
	 * Our stored SEO fields for the current request, or null.
	 *
	 * @return array|null
	 */
	private function current_fields() {
		if ( ( is_front_page() && is_home() ) ) {
			$front = get_option( self::OPT_SITE_SEO, array() );
			return $front ? $front : null;
		}
		if ( is_singular() ) {
			$id  = get_queried_object_id();
			$out = array();
			foreach ( self::SEO_FIELDS as $f ) {
				$v         = get_post_meta( $id, self::META_PREFIX . $f, true );
				$out[ $f ] = '' === $v ? null : $v;
			}
			return $out;
		}
		return null;
	}

	/**
	 * Title, when no SEO plugin owns it.
	 *
	 * @param string $title Title.
	 * @return string
	 */
	public function filter_title( $title ) {
		if ( 'none' !== self::seo_plugin() ) {
			return $title;
		}
		$f = $this->current_fields();
		return ( $f && ! empty( $f['title'] ) ) ? $f['title'] : $title;
	}

	/**
	 * Robots meta, when no SEO plugin owns it.
	 *
	 * @param array $robots Directives.
	 * @return array
	 */
	public function filter_wp_robots( $robots ) {
		if ( 'none' !== self::seo_plugin() ) {
			return $robots;
		}
		$f = $this->current_fields();
		if ( $f && ! empty( $f['noindex'] ) ) {
			$robots['noindex'] = true;
		}
		return $robots;
	}

	/**
	 * Canonical, when no SEO plugin owns it.
	 *
	 * @param string  $url  Canonical.
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public function filter_canonical( $url, $post ) {
		if ( 'none' !== self::seo_plugin() || ! $post ) {
			return $url;
		}
		$c = get_post_meta( $post->ID, self::META_PREFIX . 'canonical', true );
		return $c ? $c : $url;
	}

	/**
	 * Description and social tags when no SEO plugin is active, and our
	 * JSON-LD always.
	 *
	 * @return void
	 */
	public function print_head() {
		if ( 'none' === self::seo_plugin() ) {
			$f = $this->current_fields();
			if ( $f ) {
				if ( ! empty( $f['description'] ) ) {
					echo '<meta name="description" content="' . esc_attr( $f['description'] ) . "\" />\n";
				}
				if ( ! empty( $f['og_title'] ) ) {
					echo '<meta property="og:title" content="' . esc_attr( $f['og_title'] ) . "\" />\n";
				}
				if ( ! empty( $f['og_description'] ) ) {
					echo '<meta property="og:description" content="' . esc_attr( $f['og_description'] ) . "\" />\n";
				}
				if ( is_front_page() && is_home() && ! empty( $f['canonical'] ) ) {
					echo '<link rel="canonical" href="' . esc_url( $f['canonical'] ) . "\" />\n";
				}
			}
		}

		$json = null;
		if ( is_front_page() && is_home() ) {
			$json = get_option( self::OPT_FRONT_JSON, null );
		} elseif ( is_singular() ) {
			$json = get_post_meta( get_queried_object_id(), self::SCHEMA_META, true );
		}
		if ( $json ) {
			echo '<script type="application/ld+json">' . str_replace( '</', '<\/', $json ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- validated JSON, closing tags neutralised.
		}
	}

	/**
	 * Our robots.txt replaces WordPress's virtual one when set.
	 *
	 * @param string $output Output.
	 * @param bool   $public Whether the site is public.
	 * @return string
	 */
	public function filter_robots_txt( $output, $public ) {
		unset( $public );
		$stored = get_option( self::OPT_ROBOTS, null );
		return $stored ? $stored : $output;
	}

	/**
	 * Serve /llms.txt when set.
	 *
	 * @return void
	 */
	public function serve_llms_txt() {
		$path = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';
		$home = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		if ( $path !== $home . '/llms.txt' ) {
			return;
		}
		$stored = get_option( self::OPT_LLMS, null );
		if ( ! $stored ) {
			return;
		}
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo $stored; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain text file.
		exit;
	}

	/**
	 * Apply stored 301s.
	 *
	 * @return void
	 */
	public function apply_redirects() {
		$all = get_option( self::OPT_REDIRECTS, array() );
		if ( ! $all || ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		$path = '/' . trim( (string) wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ), '/' );
		if ( isset( $all[ $path ] ) ) {
			wp_safe_redirect( $all[ $path ], 301, 'SEOLadders' );
			exit;
		}
	}

	/**
	 * Clear common page caches for a target, so a re-check sees the change.
	 *
	 * @param array $t Target.
	 * @return void
	 */
	public static function purge_cache( $t ) {
		$url = 'post' === $t['object'] ? get_permalink( $t['id'] ) : home_url( '/' );
		if ( 'post' === $t['object'] ) {
			clean_post_cache( $t['id'] );
		}
		// WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, SG Optimizer.
		if ( function_exists( 'rocket_clean_files' ) ) {
			rocket_clean_files( array( $url ) );
		}
		do_action( 'litespeed_purge_url', $url );
		if ( function_exists( 'w3tc_flush_url' ) ) {
			w3tc_flush_url( $url );
		}
		if ( function_exists( 'wpsc_delete_url_cache' ) ) {
			wpsc_delete_url_cache( $url );
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache( $url );
		}
	}
}
