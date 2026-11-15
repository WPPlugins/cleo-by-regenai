<?php
/**
 * The /seo/* routes: read and change one page's SEO title, description and
 * canonical. GET returns the snapshot a PATCH is built from; PATCH answers
 * with the change log's receipt.
 *
 * A static front page reached through /seo/home is the page itself: the same
 * target, hashes, lock and receipts as /seo/posts/{page_on_front}.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_REST {

	public static function register() {
		$routes = array(
			'/seo/posts/(?P<id>\d+)'                            => array( 'post', array( __CLASS__, 'may_edit_post' ) ),
			'/seo/terms/(?P<taxonomy>[a-z0-9_-]+)/(?P<id>\d+)' => array( 'term', array( __CLASS__, 'may_edit_term' ) ),
			'/seo/home'                                         => array( 'home', array( __CLASS__, 'may_edit_home' ) ),
		);
		foreach ( $routes as $route => $spec ) {
			$gate = Cleo_REST::feature_permission( Cleo_SEO_Service::FEATURE, $spec[1] );
			register_rest_route(
				Cleo_REST::NAMESPACE_V1,
				$route,
				array(
					array(
						'methods'             => 'GET',
						'callback'            => array( __CLASS__, 'get_' . $spec[0] ),
						'permission_callback' => $gate,
					),
					array(
						'methods'             => 'PATCH',
						'callback'            => array( __CLASS__, 'patch_' . $spec[0] ),
						'permission_callback' => $gate,
					),
				)
			);
		}
	}

	// -------------------------------------------------------------------------
	// Per-object permission checks
	// -------------------------------------------------------------------------

	/** @param WP_REST_Request $request Request. */
	public static function may_edit_post( $request ): bool {
		$id = self::id( $request );
		return $id >= 1 && current_user_can( 'edit_post', $id );
	}

	/**
	 * edit_term on a term that belongs to the taxonomy in the path.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public static function may_edit_term( $request ) {
		$id   = self::id( $request );
		$term = $id >= 1 ? get_term( $id, self::path_param( $request, 'taxonomy' ) ) : null;
		if ( ! $term || is_wp_error( $term ) || ( isset( $term->taxonomy ) && $term->taxonomy !== self::path_param( $request, 'taxonomy' ) ) ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		return current_user_can( 'edit_term', $id );
	}

	/** manage_options, and edit_post on a static front page. */
	public static function may_edit_home( $request ): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$home = Cleo_SEO_Targets::home();
		return 'post' !== $home['kind'] || current_user_can( 'edit_post', (int) $home['id'] );
	}

	// -------------------------------------------------------------------------
	// Handlers
	// -------------------------------------------------------------------------

	/** @param WP_REST_Request $request Request. */
	public static function get_post( $request ) {
		return self::read( $request, 'post' );
	}

	/** @param WP_REST_Request $request Request. */
	public static function get_term( $request ) {
		return self::read( $request, 'term' );
	}

	/** @param WP_REST_Request $request Request. */
	public static function get_home( $request ) {
		return self::read( $request, 'home' );
	}

	/** @param WP_REST_Request $request Request. */
	public static function patch_post( $request ) {
		return self::write( $request, 'post' );
	}

	/** @param WP_REST_Request $request Request. */
	public static function patch_term( $request ) {
		return self::write( $request, 'term' );
	}

	/** @param WP_REST_Request $request Request. */
	public static function patch_home( $request ) {
		return self::write( $request, 'home' );
	}

	/**
	 * GET: the snapshot. Takes no query parameters.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $kind    post, term or home.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function read( $request, string $kind ) {
		$result = cleo_safely(
			function () use ( $request, $kind ) {
				if ( array_diff( array_keys( $request->get_query_params() ), array( 'rest_route' ) ) ) {
					return Cleo_REST::error( 'cleo_invalid_request', 400 );
				}
				$target = self::target( $request, $kind );
				if ( is_wp_error( $target ) ) {
					return $target;
				}
				// Checked again just before answering, as every feature route does.
				if ( ! Cleo_REST::switch_on( Cleo_SEO_Service::FEATURE ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$snapshot = Cleo_SEO_Service::snapshot( $target );
				return is_wp_error( $snapshot ) ? $snapshot : Cleo_REST::respond( $snapshot );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/**
	 * PATCH: change one to three fields, if the caller read the current ones.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $kind    post, term or home.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function write( $request, string $kind ) {
		$result = cleo_safely(
			function () use ( $request, $kind ) {
				$body = Cleo_Schema::body( $request, Cleo_SEO_Service::MAX_BODY_BYTES );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$valid = Cleo_Schema::validate( $body, Cleo_SEO_Values::patch_schema() );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				// Checked again just before writing, as every feature route does.
				// A resend needs the switch too.
				if ( ! Cleo_REST::switch_on( Cleo_SEO_Service::FEATURE ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$route = self::route( $request, $kind );
				// A resend is answered from its receipt before the target is
				// resolved: the page may have been unpublished since it landed.
				$receipt = Cleo_SEO_Service::replay( $route, $body );
				if ( null === $receipt ) {
					$target = self::target( $request, $kind );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					$receipt = Cleo_SEO_Service::patch( $target, $route, $body );
				}
				if ( is_wp_error( $receipt ) ) {
					return $receipt;
				}
				$status = isset( $receipt['http_status'] ) ? (int) $receipt['http_status'] : 200;
				unset( $receipt['http_status'] );
				return Cleo_REST::respond( $receipt, $status );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/**
	 * The target the path names, or why it is not one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $kind    post, term or home.
	 * @return array|WP_Error
	 */
	private static function target( $request, string $kind ) {
		if ( 'post' === $kind ) {
			return Cleo_SEO_Targets::post( self::id( $request ) );
		}
		if ( 'term' === $kind ) {
			return Cleo_SEO_Targets::term( self::path_param( $request, 'taxonomy' ), self::id( $request ) );
		}
		$home = Cleo_SEO_Targets::home();
		return 'post' === $home['kind'] ? Cleo_SEO_Targets::post( (int) $home['id'] ) : $home;
	}

	/** The route path after the namespace, as the request hash reads it. */
	private static function route( $request, string $kind ): string {
		if ( 'post' === $kind ) {
			return 'seo/posts/' . self::id( $request );
		}
		if ( 'term' === $kind ) {
			return 'seo/terms/' . self::path_param( $request, 'taxonomy' ) . '/' . self::id( $request );
		}
		return 'seo/home';
	}

	/** @param WP_REST_Request $request Request. */
	private static function id( $request ): int {
		$id = self::path_param( $request, 'id' );
		return 1 === preg_match( '/^\d{1,19}$/', $id ) ? (int) $id : 0;
	}

	/**
	 * A path capture, read on its own so a body or query field of the same
	 * name cannot stand in for it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Capture name.
	 */
	private static function path_param( $request, string $name ): string {
		$params = $request->get_url_params();
		return isset( $params[ $name ] ) && is_string( $params[ $name ] ) ? $params[ $name ] : '';
	}
}
