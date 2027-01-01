<?php

/**
 * Slim SEO API bridge — write SEO titles and descriptions from the mobile app.
 *
 * Provides two REST endpoints under dukkan-seo/v1 that allow the app to set
 * Slim SEO meta title and meta description on any post (including products).
 *
 * @link       https://dukkanjo.com
 * @since      1.0.5
 * @package    Dukkan_Plugin
 * @subpackage Dukkan_Plugin/api
 */
class Dukkan_Plugin_Slim_SEO_API {

	/**
	 * The ID of this plugin.
	 *
	 * @since 1.0.5
	 * @var   string
	 */
	private $plugin_name;

	/**
	 * The version of this plugin.
	 *
	 * @since 1.0.5
	 * @var   string
	 */
	private $version;

	/**
	 * Slim SEO meta key used on posts.
	 *
	 * @since 1.0.5
	 * @var   string
	 */
	const META_KEY = 'slim_seo';

	/**
	 * Initialize the class and register REST routes.
	 *
	 * @since 1.0.5
	 * @param string $plugin_name  The plugin identifier.
	 * @param string $version      Current plugin version.
	 */
	public function __construct( $plugin_name, $version ) {
		$this->plugin_name = $plugin_name;
		$this->version     = $version;
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Register the two write-only REST endpoints.
	 *
	 * @since 1.0.5
	 */
	public function register_routes() {

		$id_arg = array(
			'id' => array(
				'validate_callback' => function ( $value ) {
					return is_numeric( $value ) && (int) $value > 0;
				},
			),
		);

		// Read everything Dukkan/Slim SEO stores for one post (since 1.0.85).
		register_rest_route( 'dukkan-seo/v1', '/posts/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'get_post_seo' ),
			'permission_callback' => array( $this, 'can_edit_post' ),
			'args'                => $id_arg,
		));

		// Title and description: GET reads, PUT or POST writes (POST since 1.0.85).
		register_rest_route( 'dukkan-seo/v1', '/posts/(?P<id>\d+)/title', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_post_seo' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $id_arg,
			),
			array(
				'methods'             => 'PUT, POST, PATCH',
				'callback'            => array( $this, 'update_title' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $id_arg,
			),
		));

		register_rest_route( 'dukkan-seo/v1', '/posts/(?P<id>\d+)/description', array(
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_post_seo' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $id_arg,
			),
			array(
				'methods'             => 'PUT, POST, PATCH',
				'callback'            => array( $this, 'update_description' ),
				'permission_callback' => array( $this, 'can_edit_post' ),
				'args'                => $id_arg,
			),
		));
	}

	/**
	 * Only signed-in users (store API keys or a logged-in admin) who may edit
	 * this post can read or change its SEO. Before 1.0.85 these routes were open.
	 *
	 * @since  1.0.85
	 * @param  WP_REST_Request $request Incoming request.
	 * @return true|WP_Error
	 */
	public function can_edit_post( $request ) {
		$post_id = (int) $request->get_param( 'id' );

		if ( ! is_user_logged_in() ) {
			return new WP_Error( 'rest_forbidden', 'Sign in with the store API keys.', array( 'status' => 401 ) );
		}

		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'post_not_found', 'Post not found.', array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'rest_forbidden', 'You cannot edit this post.', array( 'status' => 403 ) );
		}

		return true;
	}

	/**
	 * GET /posts/{id}[/title|/description] — current SEO values of one post.
	 *
	 * @since  1.0.85
	 * @param  WP_REST_Request $request Incoming request.
	 * @return WP_REST_Response
	 */
	public function get_post_seo( $request ) {
		$post_id = (int) $request->get_param( 'id' );
		$meta    = get_post_meta( $post_id, self::META_KEY, true );
		$meta    = is_array( $meta ) ? $meta : array();

		return new WP_REST_Response( array(
			'id'          => $post_id,
			'title'       => isset( $meta['title'] ) ? (string) $meta['title'] : '',
			'description' => isset( $meta['description'] ) ? (string) $meta['description'] : '',
			'noindex'     => ! empty( $meta['noindex'] ),
			'canonical'   => isset( $meta['canonical'] ) ? (string) $meta['canonical'] : '',
		), 200 );
	}

	/**
	 * PUT /posts/{id}/title  —  Update the Slim SEO meta title.
	 *
	 * @since  1.0.5
	 * @param  WP_REST_Request $request  Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_title( $request ) {
		$post_id = (int) $request->get_param( 'id' );

		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'post_not_found', 'Post not found.', array( 'status' => 404 ) );
		}

		$body = $request->get_json_params() ?: $request->get_body_params();

		if ( ! isset( $body['title'] ) ) {
			return new WP_Error( 'missing_title', 'Request body must contain "title".', array( 'status' => 400 ) );
		}

		$title = sanitize_text_field( $body['title'] );
		$this->set_meta_field( $post_id, 'title', $title );

		return new WP_REST_Response( array(
			'id'    => $post_id,
			'title' => $title,
		), 200 );
	}

	/**
	 * PUT /posts/{id}/description  —  Update the Slim SEO meta description.
	 *
	 * @since  1.0.5
	 * @param  WP_REST_Request $request  Incoming request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_description( $request ) {
		$post_id = (int) $request->get_param( 'id' );

		if ( ! get_post( $post_id ) ) {
			return new WP_Error( 'post_not_found', 'Post not found.', array( 'status' => 404 ) );
		}

		$body = $request->get_json_params() ?: $request->get_body_params();

		if ( ! isset( $body['description'] ) ) {
			return new WP_Error( 'missing_description', 'Request body must contain "description".', array( 'status' => 400 ) );
		}

		$description = sanitize_textarea_field( $body['description'] );
		$this->set_meta_field( $post_id, 'description', $description );

		return new WP_REST_Response( array(
			'id'          => $post_id,
			'description' => $description,
		), 200 );
	}

	/**
	 * Read Slim SEO's existing post meta, merge one field in, write it back.
	 *
	 * Slim SEO stores all SEO data in a single serialized array under the
	 * 'slim_seo' post meta key. We read the full array, change only the
	 * targeted field, and save it back — preserving images, canonical,
	 * noindex, and any other fields untouched.
	 *
	 * @since 1.0.5
	 * @param int    $post_id  Post ID.
	 * @param string $field    Field name ('title' or 'description').
	 * @param string $value    New value for the field.
	 */
	private function set_meta_field( $post_id, $field, $value ) {
		$meta = get_post_meta( $post_id, self::META_KEY, true );

		if ( ! is_array( $meta ) ) {
			$meta = array();
		}

		$meta[ $field ] = $value;
		update_post_meta( $post_id, self::META_KEY, $meta );
	}
}
