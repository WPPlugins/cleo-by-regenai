<?php
/**
 * REST routes. The single place routes are registered.
 *
 * Authentication is WordPress core's and nothing else: an Application Password,
 * or a wp-admin cookie with a REST nonce. This class never sets the current
 * user, reads credentials or accepts a signed header. Every route goes through
 * check_permission().
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_REST {

	const NAMESPACE_V1 = 'cleo-wp/v1';

	/** SC4: the HTTP status of every cleo_* code. Messages are in error(). */
	const ERROR_STATUS = array(
		'cleo_invalid_request'        => 400,
		'cleo_forbidden'              => 403,
		'cleo_feature_disabled'       => 403,
		'cleo_not_found'              => 404,
		'cleo_stale_value'            => 409,
		'cleo_operation_conflict'     => 409,
		'cleo_payload_too_large'      => 413,
		'cleo_unsupported'            => 422,
		'cleo_unsafe_html'            => 422,
		'cleo_locked'                 => 423,
		'cleo_rate_limited'           => 429,
		'cleo_internal_error'         => 500,
		'cleo_save_failed'            => 500,
		'cleo_dependency_unavailable' => 503,
	);

	public static function register() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/capabilities',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_capabilities' ),
				'permission_callback' => function () {
					return self::check_permission( 'manage_options' );
				},
			)
		);
		Cleo_Helper_Routes::register();
		Cleo_Site_Settings_Routes::register();
		Cleo_SEO_REST::register();
	}

	/**
	 * The shared permission check for every route.
	 *
	 * 1. Logged in, else 401 (403 is core's answer for a logged-in user, but an
	 *    anonymous caller gets rest_authorization_required_code()).
	 * 2. On multisite, a member of this blog or a super admin, else 403.
	 * 3. The route's capability, else 403.
	 *
	 * @param string $capability Capability the route needs.
	 * @return true|WP_Error
	 */
	public static function check_permission( string $capability ) {
		if ( ! is_user_logged_in() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You must be signed in to use this endpoint.', 'cleo-by-regenai' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		$forbidden = new WP_Error(
			'cleo_forbidden',
			__( 'Your account is not allowed to use this endpoint.', 'cleo-by-regenai' ),
			array( 'status' => 403 )
		);
		if ( is_multisite() && ! is_user_member_of_blog( get_current_user_id() ) && ! is_super_admin() ) {
			return $forbidden;
		}
		if ( ! current_user_can( $capability ) ) {
			return $forbidden;
		}
		return true;
	}

	/**
	 * A WP_Error with the fixed message for its code.
	 *
	 * One message per code and never input or exception text, so a route can
	 * pass any code without leaking what the caller sent.
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status.
	 * @param array  $data   Extra data (field, reason, element_id). Status wins.
	 */
	public static function error( string $code, int $status, array $data = array() ): WP_Error {
		$messages = array(
			'cleo_invalid_request'        => __( 'The request is not valid.', 'cleo-by-regenai' ),
			'cleo_forbidden'              => __( 'Your account is not allowed to use this endpoint.', 'cleo-by-regenai' ),
			'cleo_feature_disabled'       => __( 'This CLEO feature is switched off on this site.', 'cleo-by-regenai' ),
			'cleo_not_found'              => __( 'The requested item was not found.', 'cleo-by-regenai' ),
			'cleo_stale_value'            => __( 'The content changed since CLEO last read it.', 'cleo-by-regenai' ),
			'cleo_operation_conflict'     => __( 'This operation ID was already used for a different request.', 'cleo-by-regenai' ),
			'cleo_payload_too_large'      => __( 'The request body is too large.', 'cleo-by-regenai' ),
			'cleo_unsupported'            => __( 'CLEO cannot make this change on this site.', 'cleo-by-regenai' ),
			'cleo_unsafe_html'            => __( 'The HTML would be altered by WordPress filtering.', 'cleo-by-regenai' ),
			'cleo_locked'                 => __( 'The item is being edited by someone else.', 'cleo-by-regenai' ),
			'cleo_rate_limited'           => __( 'Too many requests. Try again shortly.', 'cleo-by-regenai' ),
			'cleo_internal_error'         => __( 'CLEO could not complete the request.', 'cleo-by-regenai' ),
			'cleo_save_failed'            => __( 'The change could not be saved.', 'cleo-by-regenai' ),
			'cleo_dependency_unavailable' => __( 'A plugin CLEO depends on is unavailable.', 'cleo-by-regenai' ),
		);
		$message  = isset( $messages[ $code ] ) ? $messages[ $code ] : $messages['cleo_internal_error'];
		return new WP_Error( $code, $message, array_merge( $data, array( 'status' => $status ) ) );
	}

	/**
	 * The SC4 status for a code, for answering with a code stored earlier.
	 * A code SC4 does not list is 500, matching error()'s internal-error message.
	 *
	 * @param string $code Error code.
	 */
	public static function status( string $code ): int {
		return array_key_exists( $code, self::ERROR_STATUS ) ? self::ERROR_STATUS[ $code ] : 500;
	}

	/**
	 * A successful response. Never cacheable: every body is per-site state.
	 *
	 * @param mixed $body   Response body.
	 * @param int   $status HTTP status.
	 */
	public static function respond( $body, int $status = 200 ): WP_REST_Response {
		$response = new WP_REST_Response( $body, $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Whether a feature's switch is on. Off by default; only the wp-admin form writes it.
	 *
	 * @param string $feature Feature key.
	 */
	public static function switch_on( string $feature ): bool {
		$switches = Cleo_Capabilities::read_switches( cleo_store() );
		return ! empty( $switches[ $feature ] );
	}

	/**
	 * Build a route permission callback: signed in and a member of this blog,
	 * then the route's per-object check, then the feature switch.
	 *
	 * The order matters. A caller who may not touch the object learns nothing
	 * about the switch, and an anonymous caller learns nothing about either.
	 *
	 * @param string   $feature      Feature key.
	 * @param callable $object_check Receives the request; true, false or WP_Error.
	 */
	public static function feature_permission( string $feature, callable $object_check ): callable {
		return function ( $request ) use ( $feature, $object_check ) {
			$allowed = self::check_permission( 'read' );
			if ( true !== $allowed ) {
				return $allowed;
			}
			$checked = call_user_func( $object_check, $request );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			if ( true !== $checked ) {
				return self::error( 'cleo_forbidden', 403 );
			}
			if ( ! self::switch_on( $feature ) ) {
				return self::error( 'cleo_feature_disabled', 403 );
			}
			return true;
		};
	}

	/**
	 * GET /capabilities. Reads versions, one option, and the public state of any
	 * other llms.txt owner (Cleo_Llms::detect_env()); writes nothing.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_capabilities( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				if ( Cleo_Capabilities::has_unknown_params( $request->get_query_params() ) ) {
					return new WP_Error(
						'cleo_invalid_request',
						__( 'This endpoint takes no query parameters.', 'cleo-by-regenai' ),
						array( 'status' => 400 )
					);
				}
				$body     = Cleo_Capabilities::build(
					cleo_store(),
					array(
						'plugin_version'    => CLEO_WP_VERSION,
						'wordpress_version' => get_bloginfo( 'version' ),
						'home_url'          => home_url(),
						'site_url'          => site_url(),
						'blog_id'           => get_current_blog_id(),
						'multisite'         => is_multisite(),
						'llms_owner'        => Cleo_Llms::owner( Cleo_Llms::detect_env() ),
						'markdown_state'    => Cleo_Markdown::state( Cleo_Markdown::detect_env() ),
					)
				);
				$response = new WP_REST_Response( $body, 200 );
				$response->header( 'Cache-Control', 'no-store' );
				return $response;
			}
		);
		if ( null === $result ) {
			return new WP_Error(
				'cleo_internal_error',
				__( 'CLEO could not report capabilities.', 'cleo-by-regenai' ),
				array( 'status' => 500 )
			);
		}
		return $result;
	}
}
