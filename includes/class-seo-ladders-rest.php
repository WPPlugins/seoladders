<?php
/**
 * REST endpoints the SEOLadders app talks to.
 *
 *   POST /wp-json/seo-ladders/v1/publish   Create/update a post from an article.
 *   GET  /wp-json/seo-ladders/v1/status    Connection test + site info.
 *   GET  /wp-json/seo-ladders/v1/posts     Published-post inventory (Content Radar).
 *
 * All routes are guarded by the site secret exchanged during pairing.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Ladders_REST
 */
class SEO_Ladders_REST {

	/**
	 * Hook route registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register all routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			SEO_LADDERS_REST_NAMESPACE,
			'/publish',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'handle_publish' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);

		register_rest_route(
			SEO_LADDERS_REST_NAMESPACE,
			'/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_status' ),
				'permission_callback' => array( $this, 'authorize' ),
			)
		);

		register_rest_route(
			SEO_LADDERS_REST_NAMESPACE,
			'/posts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'handle_posts' ),
				'permission_callback' => array( $this, 'authorize' ),
				'args'                => array(
					'per_page' => array(
						'default'           => 50,
						'sanitize_callback' => 'absint',
					),
					'page'     => array(
						'default'           => 1,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Bearer-token gate for every route.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function authorize( WP_REST_Request $request ) {
		$token = $this->extract_token( $request );

		if ( ! SEO_Ladders_Connection::verify_token( $token ) ) {
			return new WP_Error(
				'seo_ladders_unauthorized',
				__( 'Invalid or missing SEOLadders token.', 'seoladders' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Pull the token from the header (Bearer or X-SEO-Ladders-Token).
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return string
	 */
	private function extract_token( WP_REST_Request $request ) {
		$header = $request->get_header( 'x_seo_ladders_token' );
		if ( ! empty( $header ) ) {
			return trim( $header );
		}

		$auth = $request->get_header( 'authorization' );
		if ( ! empty( $auth ) && preg_match( '/Bearer\s+(.+)/i', $auth, $m ) ) {
			return trim( $m[1] );
		}

		return '';
	}

	/**
	 * POST /publish
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function handle_publish( WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			return new WP_Error( 'invalid_payload', __( 'Expected a JSON body.', 'seoladders' ), array( 'status' => 400 ) );
		}

		$result = SEO_Ladders_Publisher::publish( $payload );

		if ( is_wp_error( $result ) ) {
			$status = $result->get_error_data();
			$status = is_array( $status ) && ! empty( $status['status'] ) ? (int) $status['status'] : 500;
			SEO_Ladders_Connection::update( array( 'last_error' => $result->get_error_message() ) );
			return new WP_REST_Response(
				array(
					'success' => false,
					'error'   => $result->get_error_message(),
				),
				$status
			);
		}

		return new WP_REST_Response(
			array(
				'success' => true,
				'post_id' => $result['post_id'],
				'url'     => $result['url'],
				'status'  => $result['status'],
				'updated' => $result['updated'],
			),
			200
		);
	}

	/**
	 * GET /status
	 *
	 * @return WP_REST_Response
	 */
	public function handle_status() {
		return new WP_REST_Response(
			array(
				'success'        => true,
				'connected'      => SEO_Ladders_Connection::is_connected(),
				'site_name'      => get_bloginfo( 'name' ),
				'site_url'       => untrailingslashit( home_url() ),
				'plugin_version' => SEO_LADDERS_VERSION,
				'wp_version'     => get_bloginfo( 'version' ),
				'post_count'     => (int) wp_count_posts()->publish,
			),
			200
		);
	}

	/**
	 * GET /posts — lightweight inventory of published posts.
	 *
	 * @param WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function handle_posts( WP_REST_Request $request ) {
		$per_page = min( 100, max( 1, (int) $request->get_param( 'per_page' ) ) );
		$page     = max( 1, (int) $request->get_param( 'page' ) );

		$query = new WP_Query(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => $per_page,
				'paged'          => $page,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		$posts = array();
		foreach ( $query->posts as $post ) {
			$posts[] = array(
				'id'         => $post->ID,
				'article_id' => get_post_meta( $post->ID, SEO_Ladders_Publisher::ARTICLE_ID_META, true ),
				'title'      => get_the_title( $post ),
				'url'        => get_permalink( $post ),
				'slug'       => $post->post_name,
				'modified'   => get_post_modified_time( 'c', true, $post ),
				'word_count' => str_word_count( wp_strip_all_tags( $post->post_content ) ),
			);
		}

		return new WP_REST_Response(
			array(
				'success'     => true,
				'posts'       => $posts,
				'total'       => (int) $query->found_posts,
				'total_pages' => (int) $query->max_num_pages,
				'page'        => $page,
			),
			200
		);
	}
}
