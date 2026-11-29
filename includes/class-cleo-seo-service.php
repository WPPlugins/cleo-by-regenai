<?php
/**
 * Reads and writes one target's SEO title, description and canonical through
 * the SEO plugin that owns them (or CLEO's own storage when none does).
 *
 * The routes in Cleo_SEO_REST resolve the target and check the caller and the
 * switch; everything else that can refuse a write is checked here, before the
 * change log runs the write in Cleo_SEO_Change.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Service {

	const FEATURE = 'seo_fields';

	/** The patch body: three short fields and their hashes. */
	const MAX_BODY_BYTES = 16384;

	/** External hosts an admin allows as canonical targets: lowercase hosts. */
	const OPTION_CANONICAL_HOSTS = 'cleo_seo_canonical_hosts';

	/**
	 * The class that says which SEO plugin owns the fields. Tests point this
	 * at a subclass that chooses the active plugins.
	 *
	 * @var string
	 */
	public static $owners = 'Cleo_SEO_Owners';

	/**
	 * The adapter to read and write through, or why there is none: two owners,
	 * an owner version outside the bounds or refused by CLEO, a vendor call
	 * that is gone, or SEOPress with its Titles module off.
	 *
	 * @return Cleo_SEO_Adapter|WP_Error
	 */
	public static function adapter() {
		$owners = self::$owners;
		$owner  = $owners::owner();
		if ( 'conflict' === $owner ) {
			return self::unsupported( 'owner_conflict' );
		}
		if ( 'none' !== $owner ) {
			$found = $owners::detected();
			$state = $owners::state( $owner, $found[0]['version'] );
			if ( 'no_adapter' === $state ) {
				// A plugin or theme printing every field itself (Cleo_SEO_Neighbours).
				return self::unsupported( 'owner_conflict' );
			}
			if ( 'api_missing' === $state ) {
				return self::unsupported( 'unsupported_api' );
			}
			if ( 'ok' !== $state ) {
				return self::unsupported( 'unsupported_version' );
			}
		}
		if ( 'seopress' === $owner && ! Cleo_SEO_SEOPress::titles_enabled() ) {
			return self::unsupported( 'owner_output_disabled' );
		}
		$adapter = $owners::adapter();
		return null === $adapter ? self::unsupported( 'unsupported_version' ) : $adapter;
	}

	/**
	 * The snapshot a PATCH is built from: each field as stored, with its hash.
	 *
	 * @param array $target Resolved target.
	 * @return array|WP_Error
	 */
	public static function snapshot( array $target ) {
		$adapter = self::adapter();
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}
		$stored = $adapter->read( $target );
		$fields = array();
		foreach ( Cleo_SEO_Core::FIELDS as $field ) {
			$state            = Cleo_SEO_Change::state( $stored, $field );
			$fields[ $field ] = array(
				'supported' => $adapter->supports( $target['kind'], $target['subtype'], $field ),
				'exists'    => $state['exists'],
				'value'     => $state['value'],
				'hash'      => Cleo_SEO_Change::hash( $target, $field, $state ),
			);
		}
		return array(
			'target'    => array(
				'kind'    => $target['kind'],
				'id'      => $target['id'],
				'subtype' => $target['subtype'],
			),
			'permalink' => Cleo_SEO_Targets::permalink( $target ),
			'owner'     => array(
				'id'      => $adapter->id(),
				'version' => $adapter->version(),
			),
			'fields'    => $fields,
		);
	}

	/**
	 * The answer to a resend of an operation the log already holds, or null
	 * when it holds none.
	 *
	 * Runs before the target, the owner and the values are checked, so a later
	 * change (a second SEO plugin, an untested update, the page unpublished)
	 * cannot turn a write that landed into a refusal. The log answers from the
	 * stored receipt for the same body and 409 cleo_operation_conflict for a
	 * different one. A receipt still `prepared` is settled by reading the target
	 * through the current owner; with no usable owner it stays prepared and the
	 * answer is 500, so the backend resends later.
	 *
	 * @param string $route The route path after the namespace, for the request hash.
	 * @param array  $body  Body that passed Cleo_SEO_Values::patch_schema().
	 * @return array|WP_Error|null
	 */
	public static function replay( string $route, array $body ) {
		$receipt = Cleo_Change_Log::get( $body['operation_id'] );
		if ( null === $receipt ) {
			return null;
		}
		$owners  = self::$owners;
		$adapter = $owners::adapter();
		$target  = $receipt['target'];
		return Cleo_Change_Log::run(
			array(
				'feature'      => self::FEATURE,
				'operation_id' => $body['operation_id'],
				'request_hash' => Cleo_Change_Log::request_hash( 'PATCH', $route, $body ),
				'target'       => $target,
				'source'       => 'remote',
				'extra_lock'   => null === $adapter ? null : $adapter->extra_lock( $target ),
			),
			new Cleo_SEO_Change( $adapter, $target, $body['fields'], $body['expected'] )
		);
	}

	/**
	 * Check a validated patch body, then run it through the change log.
	 *
	 * A resend of an operation the log already holds is answered by replay().
	 *
	 * @param array  $target Resolved target.
	 * @param string $route  The route path after the namespace, for the request hash.
	 * @param array  $body   Body that passed Cleo_SEO_Values::patch_schema().
	 * @return array|WP_Error The receipt plus http_status, or the refusal.
	 */
	public static function patch( array $target, string $route, array $body ) {
		$replayed = self::replay( $route, $body );
		if ( null !== $replayed ) {
			return $replayed;
		}
		$adapter = self::adapter();
		if ( is_wp_error( $adapter ) ) {
			return $adapter;
		}
		$fields  = $body['fields'];
		$refused = self::refusal( $adapter, $target, $fields );
		if ( null !== $refused ) {
			return $refused;
		}
		return Cleo_Change_Log::run(
			array(
				'feature'      => self::FEATURE,
				'operation_id' => $body['operation_id'],
				'request_hash' => Cleo_Change_Log::request_hash( 'PATCH', $route, $body ),
				'target'       => $target,
				'source'       => 'remote',
				'extra_lock'   => $adapter->extra_lock( $target ),
			),
			new Cleo_SEO_Change( $adapter, $target, $fields, $body['expected'] )
		);
	}

	/**
	 * Whether the caller holds the owner's own field capability for the fields
	 * a receipt touched, as the forward PATCH required. Checked by the REST undo
	 * route only; wp-admin undo needs manage_options and its nonce.
	 *
	 * True when there is no owner or nothing to restore: the undo then refuses
	 * on its own (409 owner, 422 change).
	 *
	 * @param array $receipt A seo_fields receipt.
	 */
	public static function may_undo( array $receipt ): bool {
		$before = is_array( $receipt['before'] ) ? $receipt['before'] : array();
		$fields = isset( $before['fields'] ) && is_array( $before['fields'] ) ? $before['fields'] : array();
		$owners = self::$owners;
		$owner  = array() === $fields ? null : $owners::adapter();
		return null === $owner || $owner->capability_ok( $receipt['target'], $fields );
	}

	/**
	 * Why these values cannot be written here, or null: literal-value rules,
	 * then fields the owner cannot store on this target, then the owner's own
	 * field capability.
	 */
	private static function refusal( Cleo_SEO_Adapter $adapter, array $target, array $fields ): ?WP_Error {
		$hosts = get_option( self::OPTION_CANONICAL_HOSTS, array() );
		$hosts = is_array( $hosts ) ? array_values( array_filter( $hosts, 'is_string' ) ) : array();
		foreach ( $fields as $field => $value ) {
			if ( null === $value ) {
				continue;
			}
			if ( 'canonical' === $field ) {
				// WordPress would rewrite or drop spaces, backslashes and control
				// bytes, and the stored URL must be the one CLEO approved.
				$checked = esc_url_raw( $value ) === $value
					? Cleo_SEO_Values::check_canonical( $value, $hosts )
					: Cleo_REST::error( 'cleo_invalid_request', 400 );
			} else {
				$checked = Cleo_SEO_Values::check_text( $field, $value );
			}
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
		}
		foreach ( array_keys( $fields ) as $field ) {
			if ( ! $adapter->supports( $target['kind'], $target['subtype'], $field ) ) {
				return self::unsupported( 'target' );
			}
		}
		if ( ! $adapter->capability_ok( $target, $fields ) ) {
			return Cleo_REST::error( 'cleo_forbidden', 403 );
		}
		return null;
	}

	private static function unsupported( string $reason ): WP_Error {
		return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => $reason ) );
	}
}
