<?php
/**
 * Turns an incoming SEOLadders article payload into a WordPress post.
 *
 * @package SEO_Ladders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class SEO_Ladders_Publisher
 */
class SEO_Ladders_Publisher {

	/**
	 * Post meta key that ties a WordPress post back to a SEOLadders article.
	 */
	const ARTICLE_ID_META = '_seo_ladders_article_id';

	/**
	 * Create or update a post from a validated payload.
	 *
	 * @param array $payload Decoded request body.
	 * @return array|WP_Error { post_id, url, status, updated }.
	 */
	public static function publish( array $payload ) {
		$article_id = isset( $payload['article_id'] ) ? sanitize_text_field( (string) $payload['article_id'] ) : '';
		$title      = isset( $payload['title'] ) ? sanitize_text_field( wp_unslash( (string) $payload['title'] ) ) : '';

		if ( '' === $title ) {
			return new WP_Error( 'missing_title', __( 'Article title is required.', 'seoladders' ), array( 'status' => 422 ) );
		}

		$content = self::resolve_content( $payload );
		if ( '' === $content ) {
			return new WP_Error( 'missing_content', __( 'Article content is required.', 'seoladders' ), array( 'status' => 422 ) );
		}

		$settings = SEO_Ladders_Connection::get_settings();
		$existing = self::find_existing( $article_id );
		$status   = self::resolve_status( $payload, $settings, $existing );

		$postarr = array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => $status,
			'post_type'    => 'post',
		);

		if ( ! empty( $payload['slug'] ) ) {
			$postarr['post_name'] = sanitize_title( (string) $payload['slug'] );
		}

		if ( ! empty( $payload['excerpt'] ) ) {
			$postarr['post_excerpt'] = sanitize_text_field( wp_unslash( (string) $payload['excerpt'] ) );
		} elseif ( ! empty( $payload['meta_description'] ) ) {
			$postarr['post_excerpt'] = sanitize_text_field( wp_unslash( (string) $payload['meta_description'] ) );
		}

		$author = self::resolve_author( $payload, $settings );
		if ( $author ) {
			$postarr['post_author'] = $author;
		}

		if ( $existing ) {
			$postarr['ID'] = $existing;
			$post_id       = wp_update_post( $postarr, true );
		} else {
			$post_id = wp_insert_post( $postarr, true );
		}

		if ( is_wp_error( $post_id ) ) {
			return new WP_Error( 'insert_failed', $post_id->get_error_message(), array( 'status' => 500 ) );
		}

		// Link post <-> article for future updates.
		if ( '' !== $article_id ) {
			update_post_meta( $post_id, self::ARTICLE_ID_META, $article_id );
		}

		self::assign_terms( $post_id, $payload, $settings );
		self::apply_seo_meta( $post_id, $payload );
		self::apply_schema( $post_id, $payload );
		self::maybe_set_featured_image( $post_id, $payload );

		SEO_Ladders_Connection::update(
			array(
				'last_publish_at' => time(),
				'last_error'      => '',
			)
		);

		return array(
			'post_id' => (int) $post_id,
			'url'     => get_permalink( $post_id ),
			'status'  => get_post_status( $post_id ),
			'updated' => (bool) $existing,
		);
	}

	/**
	 * Prefer Gutenberg block HTML; fall back to markdown/plain HTML.
	 *
	 * @param array $payload Request body.
	 * @return string
	 */
	private static function resolve_content( array $payload ) {
		if ( ! empty( $payload['content_html'] ) && is_string( $payload['content_html'] ) ) {
			// SEOLadders sends Gutenberg block markup — keep it intact.
			return self::sanitize_post_content( $payload['content_html'] );
		}
		if ( ! empty( $payload['content'] ) && is_string( $payload['content'] ) ) {
			return self::sanitize_post_content( $payload['content'] );
		}
		if ( ! empty( $payload['content_markdown'] ) && is_string( $payload['content_markdown'] ) ) {
			return wp_kses_post( wpautop( wp_unslash( $payload['content_markdown'] ) ) );
		}
		return '';
	}

	/**
	 * Sanitize post body while preserving Gutenberg block comments.
	 *
	 * wp_kses_post() strips HTML comments, which would destroy block markup,
	 * so we protect the wp:* comments, sanitize, then restore them.
	 *
	 * @param string $html Raw content.
	 * @return string
	 */
	private static function sanitize_post_content( $html ) {
		$html = wp_unslash( (string) $html );

		$placeholders = array();
		$html         = preg_replace_callback(
			'/<!--\s*\/?wp:.*?-->/s',
			static function ( $m ) use ( &$placeholders ) {
				$key                  = '@@SEOLADDERS_BLOCK_' . count( $placeholders ) . '@@';
				$placeholders[ $key ] = $m[0];
				return $key;
			},
			$html
		);

		$html = wp_kses_post( $html );

		if ( $placeholders ) {
			$html = str_replace( array_keys( $placeholders ), array_values( $placeholders ), $html );
		}

		return $html;
	}

	/**
	 * The post SEOLadders published for an article, if any (for /post/status).
	 *
	 * @param string $article_id SEOLadders article id.
	 * @return int|null Post ID.
	 */
	public static function find_by_article( $article_id ) {
		return self::find_existing( (string) $article_id );
	}

	/**
	 * Locate a post previously published for this article.
	 *
	 * @param string $article_id SEOLadders article id.
	 * @return int|null Post ID.
	 */
	private static function find_existing( $article_id ) {
		if ( '' === $article_id ) {
			return null;
		}

		// A single-row lookup by our own article-ID meta, run only when
		// publishing, to update the existing post instead of duplicating it.
		// The meta query is unavoidable (there's no non-meta key for this) and
		// the cost is negligible at this frequency.
		$query = new WP_Query(
			array(
				'post_type'      => 'post',
				'post_status'    => 'any',
				'meta_key'       => self::ARTICLE_ID_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $article_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);

		return ! empty( $query->posts ) ? (int) $query->posts[0] : null;
	}

	/**
	 * Decide the post status.
	 *
	 * @param array    $payload     Request body.
	 * @param array    $settings    Plugin settings.
	 * @param int|null $existing_id Post ID being updated, if any.
	 * @return string
	 */
	private static function resolve_status( array $payload, array $settings, $existing_id ) {
		$allowed = array( 'draft', 'pending', 'publish' );

		// When updating an already-published post, don't silently unpublish it.
		if ( $existing_id && 'publish' === get_post_status( $existing_id ) ) {
			return 'publish';
		}

		if ( ! empty( $settings['respect_remote_status'] ) && ! empty( $payload['status'] ) ) {
			$requested = sanitize_key( (string) $payload['status'] );
			if ( in_array( $requested, $allowed, true ) ) {
				return $requested;
			}
		}

		$default = isset( $settings['default_status'] ) ? sanitize_key( (string) $settings['default_status'] ) : 'draft';
		return in_array( $default, $allowed, true ) ? $default : 'draft';
	}

	/**
	 * Resolve the post author.
	 *
	 * @param array $payload  Request body.
	 * @param array $settings Plugin settings.
	 * @return int
	 */
	public static function resolve_author( array $payload, array $settings ) {
		if ( ! empty( $payload['author_login'] ) ) {
			$user = get_user_by( 'login', sanitize_user( (string) $payload['author_login'] ) );
			if ( $user ) {
				return (int) $user->ID;
			}
		}

		if ( ! empty( $settings['default_author'] ) ) {
			return (int) $settings['default_author'];
		}

		$admins = get_users(
			array(
				'role'    => 'administrator',
				'number'  => 1,
				'fields'  => 'ID',
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);

		return ! empty( $admins ) ? (int) $admins[0] : 0;
	}

	/**
	 * Assign categories and tags by name (creating them if needed).
	 *
	 * @param int   $post_id  Post ID.
	 * @param array $payload  Request body.
	 * @param array $settings Plugin settings.
	 * @return void
	 */
	private static function assign_terms( $post_id, array $payload, array $settings ) {
		// Categories.
		$category_ids = array();
		if ( ! empty( $payload['categories'] ) && is_array( $payload['categories'] ) ) {
			foreach ( $payload['categories'] as $name ) {
				$name = sanitize_text_field( (string) $name );
				if ( '' === $name ) {
					continue;
				}
				$term = term_exists( $name, 'category' );
				if ( ! $term ) {
					$term = wp_insert_term( $name, 'category' );
				}
				if ( ! is_wp_error( $term ) && ! empty( $term['term_id'] ) ) {
					$category_ids[] = (int) $term['term_id'];
				}
			}
		}
		if ( empty( $category_ids ) && ! empty( $settings['default_category'] ) ) {
			$category_ids[] = (int) $settings['default_category'];
		}
		if ( ! empty( $category_ids ) ) {
			wp_set_post_terms( $post_id, $category_ids, 'category', false );
		}

		// Tags (by name — WordPress accepts strings here).
		if ( ! empty( $payload['tags'] ) && is_array( $payload['tags'] ) ) {
			$tags = array_filter( array_map( 'sanitize_text_field', $payload['tags'] ) );
			if ( ! empty( $tags ) ) {
				wp_set_post_terms( $post_id, $tags, 'post_tag', false );
			}
		}
	}

	/**
	 * Write SEO meta for whichever SEO plugin is present (Yoast / Rank Math / AIOSEO).
	 *
	 * Setting unused keys is harmless, so we set all of them.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $payload Request body.
	 * @return void
	 */
	private static function apply_seo_meta( $post_id, array $payload ) {
		$description = ! empty( $payload['meta_description'] ) ? sanitize_text_field( wp_unslash( (string) $payload['meta_description'] ) ) : '';
		$meta_title = ! empty( $payload['meta_title'] ) ? sanitize_text_field( wp_unslash( (string) $payload['meta_title'] ) ) : '';
		$canonical  = ! empty( $payload['canonical_url'] ) ? esc_url_raw( (string) $payload['canonical_url'] ) : '';

		if ( '' !== $description ) {
			update_post_meta( $post_id, '_yoast_wpseo_metadesc', $description );
			update_post_meta( $post_id, 'rank_math_description', $description );
			update_post_meta( $post_id, '_aioseo_description', $description );
		}
		if ( '' !== $meta_title ) {
			update_post_meta( $post_id, '_yoast_wpseo_title', $meta_title );
			update_post_meta( $post_id, 'rank_math_title', $meta_title );
			update_post_meta( $post_id, '_aioseo_title', $meta_title );
		}
		if ( '' !== $canonical ) {
			update_post_meta( $post_id, '_yoast_wpseo_canonical', $canonical );
			update_post_meta( $post_id, 'rank_math_canonical_url', $canonical );
		}

		// No SEO plugin: the plugin's own fields, which SEO_Ladders_Fixes prints
		// (pre_get_document_title and the meta description in wp_head).
		if ( 'none' === SEO_Ladders_Fixes::seo_plugin() ) {
			if ( '' !== $meta_title ) {
				update_post_meta( $post_id, SEO_Ladders_Fixes::META_PREFIX . 'title', $meta_title );
			}
			if ( '' !== $description ) {
				update_post_meta( $post_id, SEO_Ladders_Fixes::META_PREFIX . 'description', $description );
			}
		}
	}

	/**
	 * Store the article's JSON-LD where SEO_Ladders_Fixes::print_head prints
	 * it (the same post meta POST /fix/schema writes).
	 *
	 * It arrives as its own field rather than inside content_html because
	 * wp_kses_post strips <script> from the body and would leave the JSON on
	 * the page as text. A payload without json_ld leaves any stored schema
	 * alone.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $payload Request body.
	 * @return void
	 */
	private static function apply_schema( $post_id, array $payload ) {
		if ( empty( $payload['json_ld'] ) ) {
			return;
		}
		$raw     = is_string( $payload['json_ld'] ) ? $payload['json_ld'] : wp_json_encode( $payload['json_ld'] );
		$decoded = json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) ) {
			return;
		}
		$json = wp_json_encode( $decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		update_post_meta( $post_id, SEO_Ladders_Fixes::SCHEMA_META, wp_slash( $json ) );
	}

	/**
	 * Download and attach the featured image.
	 *
	 * @param int   $post_id Post ID.
	 * @param array $payload Request body.
	 * @return void
	 */
	private static function maybe_set_featured_image( $post_id, array $payload ) {
		if ( empty( $payload['featured_image'] ) || ! is_array( $payload['featured_image'] ) ) {
			return;
		}

		$image = $payload['featured_image'];
		$alt   = ! empty( $image['alt'] ) ? sanitize_text_field( (string) $image['alt'] ) : get_the_title( $post_id );

		/*
		 * Re-publishing used to sideload the image again every single time, so
		 * a post updated three times left two orphaned copies behind in the
		 * media library — invisible to the user, growing with every refresh,
		 * and costing a full download each time.
		 *
		 * Each upload we make is stamped with the source it came from. If the
		 * current thumbnail already carries that stamp, the bytes on disk are
		 * the ones being asked for and there is nothing to do.
		 */
		$source = ! empty( $image['url'] )
			? (string) $image['url']
			// base64 payloads have no URL to compare, so fingerprint the bytes.
			: ( ! empty( $image['base64'] ) ? 'sha256:' . hash( 'sha256', (string) $image['base64'] ) : '' );

		$existing_id = (int) get_post_thumbnail_id( $post_id );
		if ( $existing_id && '' !== $source ) {
			$existing_source = (string) get_post_meta( $existing_id, '_seo_ladders_source', true );
			$existing_file   = get_attached_file( $existing_id );

			/*
			 * The stamp says which image this is meant to be; it does not say
			 * the bytes are still on disk. A file can go missing underneath an
			 * intact attachment row — a restore from a partial backup, a
			 * migration that moved the database but not uploads, someone
			 * deleting it from the media library. Skipping on the stamp alone
			 * made those posts permanently unfixable: every re-publish saw a
			 * matching stamp and returned without repairing anything, when
			 * repairing the post is the whole point of re-publishing.
			 */
			if ( $existing_source === $source && $existing_file && file_exists( $existing_file ) ) {
				// Alt text can change without the image changing.
				update_post_meta( $existing_id, '_wp_attachment_image_alt', $alt );
				return;
			}
		}

		self::require_media_functions();

		$attachment_id = 0;

		if ( ! empty( $image['url'] ) ) {
			$attachment_id = self::sideload_from_url( (string) $image['url'], $post_id, $alt );
		} elseif ( ! empty( $image['base64'] ) ) {
			$attachment_id = self::sideload_from_base64( (string) $image['base64'], $post_id, $alt );
		}

		if ( $attachment_id && ! is_wp_error( $attachment_id ) ) {
			set_post_thumbnail( $post_id, $attachment_id );
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', $alt );
			if ( '' !== $source ) {
				update_post_meta( $attachment_id, '_seo_ladders_source', $source );
			}

			/*
			 * Clean up the copy we are replacing — but only one we created
			 * ourselves, identified by the stamp above. An image the user
			 * chose by hand, or reused elsewhere, has no stamp and is left
			 * alone. Deleting the wrong file here would be unrecoverable.
			 */
			if ( $existing_id && $existing_id !== (int) $attachment_id ) {
				$was_ours = (string) get_post_meta( $existing_id, '_seo_ladders_source', true );
				if ( '' !== $was_ours && (int) wp_get_post_parent_id( $existing_id ) === (int) $post_id ) {
					wp_delete_attachment( $existing_id, true );
				}
			}
		}
	}

	/**
	 * Load WordPress media helper functions on demand.
	 *
	 * @return void
	 */
	private static function require_media_functions() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/**
	 * Sideload a remote image into the media library.
	 *
	 * @param string $url     Image URL.
	 * @param int    $post_id Parent post.
	 * @param string $alt     Alt/description.
	 * @return int|WP_Error Attachment ID.
	 */
	private static function sideload_from_url( $url, $post_id, $alt ) {
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return 0;
		}

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$filename  = self::filename_from_url( $url, $alt );
		$file_array = array(
			'name'     => $filename,
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload( $file_array, $post_id, $alt );

		if ( is_wp_error( $attachment_id ) && file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}

		return $attachment_id;
	}

	/**
	 * Sideload a base64-encoded image.
	 *
	 * @param string $base64  Data (with or without data URI prefix).
	 * @param int    $post_id Parent post.
	 * @param string $alt     Alt/description.
	 * @return int|WP_Error Attachment ID.
	 */
	private static function sideload_from_base64( $base64, $post_id, $alt ) {
		$ext = 'webp';
		if ( preg_match( '#^data:image/(\w+);base64,#i', $base64, $m ) ) {
			$ext    = strtolower( $m[1] );
			$base64 = substr( $base64, strpos( $base64, ',' ) + 1 );
		}

		$decoded = base64_decode( $base64, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a trusted, authenticated payload.
		if ( false === $decoded ) {
			return new WP_Error( 'bad_base64', 'Invalid image data.' );
		}

		$allowed = array( 'jpg', 'jpeg', 'png', 'webp', 'gif' );
		if ( ! in_array( $ext, $allowed, true ) ) {
			$ext = 'webp';
		}

		$upload = wp_upload_bits( sanitize_file_name( self::filename_from_url( '', $alt, $ext ) ), null, $decoded );
		if ( ! empty( $upload['error'] ) ) {
			return new WP_Error( 'upload_failed', $upload['error'] );
		}

		$filetype   = wp_check_filetype( $upload['file'] );
		$attachment = array(
			'post_mime_type' => $filetype['type'],
			'post_title'     => $alt,
			'post_content'   => '',
			'post_status'    => 'inherit',
		);

		$attachment_id = wp_insert_attachment( $attachment, $upload['file'], $post_id );
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		$metadata = wp_generate_attachment_metadata( $attachment_id, $upload['file'] );
		wp_update_attachment_metadata( $attachment_id, $metadata );

		return $attachment_id;
	}

	/**
	 * Build a clean filename.
	 *
	 * @param string $url URL to guess the extension from.
	 * @param string $alt Alt text (becomes the slug).
	 * @param string $ext Optional explicit extension.
	 * @return string
	 */
	private static function filename_from_url( $url, $alt, $ext = '' ) {
		if ( '' === $ext && '' !== $url ) {
			$path      = wp_parse_url( $url, PHP_URL_PATH );
			$candidate = $path ? strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) : '';
			$allowed   = array( 'jpg', 'jpeg', 'png', 'webp', 'gif' );
			$ext       = in_array( $candidate, $allowed, true ) ? $candidate : 'jpg';
		}
		$slug = sanitize_title( $alt );
		if ( '' === $slug ) {
			$slug = 'seo-ladders-image';
		}
		return $slug . '.' . ( $ext ? $ext : 'jpg' );
	}
}
