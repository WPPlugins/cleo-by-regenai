<?php
/**
 * The /site-settings/{key} routes (1.6.0): read a site-wide setting and the hash
 * a write must send back, and write it through the change log.
 *
 * The key is part of the path pattern, so any other key is core's own
 * rest_no_route 404. The server can only store a typed value here: nothing in
 * these routes changes a feature switch.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Site_Settings_Routes {

	const UUID_PATTERN = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';

	/** A write body is an ID, a hash and a tiny value. */
	const MAX_BODY_BYTES = 16384;

	public static function register() {
		$route = '/site-settings/(?P<key>' . implode( '|', Cleo_Site_Settings::keys() ) . ')';
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			$route,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_setting' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'set_setting' ),
					'permission_callback' => array( __CLASS__, 'permission' ),
				),
			)
		);
	}

	/**
	 * Signed in and a member, an administrator, then the key's switch.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function permission( $request ) {
		$key = self::key( $request );
		if ( null === $key ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		$gate = Cleo_REST::feature_permission(
			$key,
			function () {
				return current_user_can( 'manage_options' );
			}
		);
		return $gate( $request );
	}

	/**
	 * The key captured from the path. get_param() would let a body field of the
	 * same name win, so the path is read on its own.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private static function key( $request ): ?string {
		$params = $request->get_url_params();
		return isset( $params['key'] ) && Cleo_Site_Settings::is_key( $params['key'] ) ? (string) $params['key'] : null;
	}

	/**
	 * GET: the stored value (null when off) and its hash.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_setting( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$key = self::key( $request );
				if ( null === $key ) {
					return Cleo_REST::error( 'cleo_not_found', 404 );
				}
				if ( array_diff( array_keys( $request->get_query_params() ), array( 'rest_route' ) ) ) {
					return Cleo_REST::error( 'cleo_invalid_request', 400 );
				}
				// Checked again just before answering, as every feature route does.
				if ( ! Cleo_REST::switch_on( $key ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$value = Cleo_Site_Settings::read( cleo_store(), $key );
				return Cleo_REST::respond(
					array(
						'key'   => $key,
						'value' => $value,
						'hash'  => Cleo_Site_Settings::hash_for( get_current_blog_id(), $key, $value ),
					)
				);
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/** The write body: all three fields, nothing else. */
	private static function schema( string $key ): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'operation_id', 'expected_hash', 'value' ),
			'additionalProperties' => false,
			'properties'           => array(
				'operation_id'  => array(
					'type'    => 'string',
					'pattern' => self::UUID_PATTERN,
				),
				'expected_hash' => array(
					'type'    => 'string',
					'pattern' => '^[0-9a-f]{64}$',
				),
				'value'         => Cleo_Site_Settings::value_schema( $key ),
			),
		);
	}

	/**
	 * POST: store the value (or turn the setting off with null), if the caller
	 * read the current one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function set_setting( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$key = self::key( $request );
				if ( null === $key ) {
					return Cleo_REST::error( 'cleo_not_found', 404 );
				}
				$body = Cleo_Schema::body( $request, self::MAX_BODY_BYTES );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$valid = Cleo_Schema::validate( $body, self::schema( $key ) );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				// Checked again just before writing, as every feature route does.
				if ( ! Cleo_REST::switch_on( $key ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$receipt = Cleo_Change_Log::run(
					array(
						'feature'      => $key,
						'operation_id' => $body['operation_id'],
						'request_hash' => Cleo_Change_Log::request_hash( 'POST', 'site-settings/' . $key, $body ),
						'target'       => array(
							'kind'    => 'site',
							'id'      => null,
							'subtype' => $key,
						),
						'source'       => 'remote',
					),
					new Cleo_Site_Setting_Change( $key, $body['value'], $body['expected_hash'], true )
				);
				if ( is_wp_error( $receipt ) ) {
					return 'cleo_rate_limited' === $receipt->get_error_code() ? Cleo_Helper_Routes::rate_limited( $receipt ) : $receipt;
				}
				$status = isset( $receipt['http_status'] ) ? (int) $receipt['http_status'] : 200;
				unset( $receipt['http_status'] );
				return Cleo_REST::respond( $receipt, $status );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}
}
