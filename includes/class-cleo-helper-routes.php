<?php
/**
 * Routes shared by every remote helper: reading a change receipt and undoing it.
 *
 * A receipt belongs to the feature that made it, so both routes find the
 * feature from the stored receipt and never trust a feature named in the
 * request. A caller who may not touch the receipt's object is told the receipt
 * does not exist, so a hidden receipt is not revealed.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Helper_Routes {

	const UUID_PATTERN = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';

	/** The undo body is one UUID. */
	const MAX_BODY_BYTES = 1024;

	/** The longest URL resolve-url accepts. */
	const MAX_URL_BYTES = 2048;

	/** A cache purge body: an ID and up to 20 post IDs or URLs. */
	const MAX_PURGE_BYTES = 16384;
	const MAX_PURGE_ITEMS = 20;

	/** A term description: at most 64 KiB, which JSON escaping can grow six-fold. */
	const MAX_TERM_BODY_BYTES = 6 * Cleo_Term_Description::MAX_BYTES + 4096;

	/** An Elementor save: the whole tree, at most 4 MiB. */
	const MAX_ELEMENTOR_BODY_BYTES = 4194304;

	public static function register() {
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			'/changes/(?P<operation_id>[^/]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'get_change' ),
				'permission_callback' => function ( $request ) {
					return self::permission( $request, false );
				},
			)
		);
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			'/changes/(?P<operation_id>[^/]+)/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'undo_change' ),
				'permission_callback' => function ( $request ) {
					return self::permission( $request, true );
				},
			)
		);
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			'/resolve-url',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'resolve_url' ),
				'permission_callback' => Cleo_REST::feature_permission(
					'resolve_url',
					function () {
						return current_user_can( 'edit_posts' );
					}
				),
			)
		);
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			'/cache/purge',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'purge_cache' ),
				'permission_callback' => Cleo_REST::feature_permission( 'cache_purge', array( __CLASS__, 'may_purge' ) ),
			)
		);
		$term_route = '/terms/(?P<taxonomy>[a-z0-9_-]{1,32})/(?P<term_id>\d+)/description';
		$term_gate  = Cleo_REST::feature_permission( Cleo_Term_Description::FEATURE, array( __CLASS__, 'may_edit_term' ) );
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			$term_route,
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_term_description' ),
					'permission_callback' => $term_gate,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'set_term_description' ),
					'permission_callback' => $term_gate,
				),
			)
		);
		$document_gate = Cleo_REST::feature_permission( Cleo_Elementor_Documents::FEATURE, array( __CLASS__, 'may_edit_document' ) );
		register_rest_route(
			Cleo_REST::NAMESPACE_V1,
			'/elementor/documents/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'get_elementor_document' ),
					'permission_callback' => $document_gate,
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'save_elementor_document' ),
					'permission_callback' => $document_gate,
				),
			)
		);
	}

	/**
	 * Signed in and a member, then the receipt's object capability, then (for
	 * undo only) the receipt's feature switch.
	 *
	 * @param WP_REST_Request $request      Request.
	 * @param bool            $needs_switch Whether the feature switch must be on.
	 * @return true|WP_Error
	 */
	private static function permission( $request, bool $needs_switch ) {
		$allowed = Cleo_REST::check_permission( 'read' );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$receipt = self::visible_receipt( $request );
		if ( is_wp_error( $receipt ) ) {
			return $receipt;
		}
		if ( $needs_switch && ! Cleo_REST::switch_on( $receipt['feature'] ) ) {
			return Cleo_REST::error( 'cleo_feature_disabled', 403 );
		}
		return true;
	}

	/**
	 * The receipt named in the path, when this caller may see it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error
	 */
	private static function visible_receipt( $request ) {
		$id = self::path_param( $request, 'operation_id' );
		if ( 1 !== preg_match( '/' . self::UUID_PATTERN . '/D', $id ) ) {
			return Cleo_REST::error( 'cleo_invalid_request', 400, array( 'field' => '/operation_id' ) );
		}
		$receipt = Cleo_Change_Log::get( $id );
		if ( null === $receipt || ! self::may_touch( $receipt['target'] ) ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		return $receipt;
	}

	/**
	 * A value captured from the route's path. get_param() would let a body or
	 * query field of the same name win (the undo body carries its own
	 * operation_id), so the path is read on its own.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Capture name.
	 */
	private static function path_param( $request, string $name ): string {
		$params = $request->get_url_params();
		return isset( $params[ $name ] ) ? (string) $params[ $name ] : '';
	}

	/**
	 * An administrator, or someone who could make the change themselves. A
	 * target with no object capability (a cache purge) is for administrators.
	 *
	 * @param array $target Receipt target: kind, id, subtype.
	 */
	private static function may_touch( array $target ): bool {
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		if ( empty( $target['id'] ) ) {
			return false;
		}
		$capabilities = array(
			'post' => 'edit_post',
			'term' => 'edit_term',
		);
		return isset( $capabilities[ $target['kind'] ] ) && current_user_can( $capabilities[ $target['kind'] ], (int) $target['id'] );
	}

	/**
	 * GET /changes/{id}. Works with the feature switch off.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_change( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$receipt = self::visible_receipt( $request );
				return is_wp_error( $receipt ) ? $receipt : Cleo_REST::respond( $receipt );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/**
	 * POST /changes/{id}/undo. The body's operation_id is the undo's own ID.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function undo_change( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$receipt = self::visible_receipt( $request );
				if ( is_wp_error( $receipt ) ) {
					return $receipt;
				}
				$body = Cleo_Schema::body( $request, self::MAX_BODY_BYTES );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$valid = Cleo_Schema::validate(
					$body,
					array(
						'type'                 => 'object',
						'required'             => array( 'operation_id' ),
						'additionalProperties' => false,
						'properties'           => array(
							'operation_id' => array(
								'type'    => 'string',
								'pattern' => self::UUID_PATTERN,
							),
						),
					)
				);
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				// Checked again just before writing, as every feature route does.
				if ( ! Cleo_REST::switch_on( $receipt['feature'] ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				// SEO fields also need the owner's own field capability, as the
				// forward write did. A resend of a recorded undo is answered as is.
				if ( Cleo_SEO_Service::FEATURE === $receipt['feature']
					&& null === Cleo_Change_Log::get( $body['operation_id'] )
					&& ! Cleo_SEO_Service::may_undo( $receipt ) ) {
					return Cleo_REST::error( 'cleo_forbidden', 403 );
				}
				$undone = Cleo_Change_Log::undo( $receipt['operation_id'], $body['operation_id'], 'remote' );
				if ( is_wp_error( $undone ) ) {
					return $undone;
				}
				$status = isset( $undone['http_status'] ) ? (int) $undone['http_status'] : 200;
				unset( $undone['http_status'] );
				return Cleo_REST::respond( $undone, $status );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/**
	 * GET /resolve-url?url=... Read-only: no body, no receipt.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function resolve_url( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$query = $request->get_query_params();
				$url   = isset( $query['url'] ) ? $query['url'] : null;
				if ( array_diff( array_keys( $query ), array( 'url', 'rest_route' ) ) || ! is_string( $url ) || '' === $url || strlen( $url ) > self::MAX_URL_BYTES ) {
					return Cleo_REST::error( 'cleo_invalid_request', 400, array( 'field' => '/url' ) );
				}
				// Checked again just before answering, as every feature route does.
				if ( ! Cleo_REST::switch_on( 'resolve_url' ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				return Cleo_REST::respond( Cleo_URL_Resolver::resolve( $url ) );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	// -------------------------------------------------------------------------
	// POST /cache/purge
	// -------------------------------------------------------------------------

	/**
	 * Per-object check: edit_post on every post named, manage_options for URLs
	 * and the whole site. A body that cannot be read here is left to the
	 * handler to refuse, once the caller is known to be an editor at least.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function may_purge( $request ): bool {
		$body = Cleo_Schema::body( $request, self::MAX_PURGE_BYTES );
		if ( ! is_wp_error( $body ) && isset( $body['scope'] ) ) {
			if ( 'urls' === $body['scope'] || 'site' === $body['scope'] ) {
				return current_user_can( 'manage_options' );
			}
			if ( 'posts' === $body['scope'] && isset( $body['post_ids'] ) && is_array( $body['post_ids'] ) && $body['post_ids'] ) {
				foreach ( $body['post_ids'] as $post_id ) {
					if ( ! is_int( $post_id ) || $post_id < 1 || ! current_user_can( 'edit_post', $post_id ) ) {
						return false;
					}
				}
				return true;
			}
		}
		return current_user_can( 'edit_posts' );
	}

	/** The body schema: one of three shapes, each closed. */
	private static function purge_schema(): array {
		$operation_id = array(
			'type'    => 'string',
			'pattern' => self::UUID_PATTERN,
		);
		return array(
			'oneOf' => array(
				array(
					'type'                 => 'object',
					'required'             => array( 'operation_id', 'scope', 'post_ids' ),
					'additionalProperties' => false,
					'properties'           => array(
						'operation_id' => $operation_id,
						'scope'        => array(
							'type' => 'string',
							'enum' => array( 'posts' ),
						),
						'post_ids'     => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::MAX_PURGE_ITEMS,
							'uniqueItems' => true,
							'items'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
				),
				array(
					'type'                 => 'object',
					'required'             => array( 'operation_id', 'scope', 'urls' ),
					'additionalProperties' => false,
					'properties'           => array(
						'operation_id' => $operation_id,
						'scope'        => array(
							'type' => 'string',
							'enum' => array( 'urls' ),
						),
						'urls'         => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::MAX_PURGE_ITEMS,
							'uniqueItems' => true,
							'items'       => array(
								'type'      => 'string',
								'maxLength' => self::MAX_URL_BYTES,
							),
						),
					),
				),
				array(
					'type'                 => 'object',
					'required'             => array( 'operation_id', 'scope' ),
					'additionalProperties' => false,
					'properties'           => array(
						'operation_id' => $operation_id,
						'scope'        => array(
							'type' => 'string',
							'enum' => array( 'site' ),
						),
					),
				),
			),
		);
	}

	/**
	 * POST /cache/purge. Clears the page cache through each cache plugin's
	 * documented function. Over quota answers 429 with Retry-After.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function purge_cache( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$body = Cleo_Schema::body( $request, self::MAX_PURGE_BYTES );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$valid = Cleo_Schema::validate( $body, self::purge_schema() );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				$items = array();
				if ( 'posts' === $body['scope'] ) {
					$items = $body['post_ids'];
				} elseif ( 'urls' === $body['scope'] ) {
					foreach ( $body['urls'] as $index => $url ) {
						$same_site = Cleo_URL_Resolver::same_site( $url );
						if ( null === $same_site ) {
							return Cleo_REST::error( 'cleo_invalid_request', 400, array( 'field' => '/urls/' . $index ) );
						}
						$items[] = $same_site;
					}
					$items = array_values( array_unique( $items ) );
				}
				// Checked again just before writing, as every feature route does.
				if ( ! Cleo_REST::switch_on( 'cache_purge' ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				if ( ! Cleo_Cache_Purge::any_supported() ) {
					return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'dependency_missing' ) );
				}
				$receipt = Cleo_Change_Log::run(
					array(
						'feature'      => 'cache_purge',
						'operation_id' => $body['operation_id'],
						'request_hash' => Cleo_Change_Log::request_hash( 'POST', 'cache/purge', $body ),
						'target'       => array(
							'kind'    => 'site',
							'id'      => null,
							'subtype' => $body['scope'],
						),
						'source'       => 'remote',
					),
					new Cleo_Cache_Purge( $body['scope'], $items )
				);
				if ( is_wp_error( $receipt ) ) {
					return 'cleo_rate_limited' === $receipt->get_error_code() ? self::rate_limited( $receipt ) : $receipt;
				}
				$status = isset( $receipt['http_status'] ) ? (int) $receipt['http_status'] : 200;
				unset( $receipt['http_status'] );
				return Cleo_REST::respond( $receipt, $status );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/**
	 * A 429 the client can wait out: the error body plus Retry-After. A replayed
	 * refusal has no stored wait, so it falls back to a minute.
	 *
	 * @param WP_Error $error A cleo_rate_limited error.
	 */
	public static function rate_limited( WP_Error $error ): WP_REST_Response {
		$data                = $error->get_error_data();
		$data                = is_array( $data ) ? $data : array();
		$wait                = isset( $data['retry_after'] ) ? max( 1, (int) $data['retry_after'] ) : Cleo_Cache_Purge::TARGETED_WINDOW;
		$data['retry_after'] = $wait;
		$data['status']      = 429;
		$response            = new WP_REST_Response(
			array(
				'code'    => $error->get_error_code(),
				'message' => $error->get_error_message(),
				'data'    => $data,
			),
			429
		);
		$response->header( 'Retry-After', (string) $wait );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	// -------------------------------------------------------------------------
	// GET and POST /elementor/documents/{post_id}
	// -------------------------------------------------------------------------

	/**
	 * Per-object check: the post exists (404 otherwise) and the caller may edit it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|false|WP_Error
	 */
	public static function may_edit_document( $request ) {
		$post_id = (int) self::path_param( $request, 'post_id' );
		if ( $post_id < 1 || false === get_post_type( $post_id ) ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		return current_user_can( 'edit_post', $post_id );
	}

	/**
	 * GET: the stored layout and the hash a later save must send back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_elementor_document( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				if ( array_diff( array_keys( $request->get_query_params() ), array( 'rest_route' ) ) ) {
					return Cleo_REST::error( 'cleo_invalid_request', 400 );
				}
				// Checked again just before answering, as every feature route does.
				if ( ! Cleo_REST::switch_on( Cleo_Elementor_Documents::FEATURE ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$document = Cleo_Elementor_Documents::read( (int) self::path_param( $request, 'post_id' ) );
				return is_wp_error( $document ) ? $document : Cleo_REST::respond( $document );
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/** The save body: all three fields, nothing else. The validator checks each node. */
	private static function elementor_schema(): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'operation_id', 'expected_hash', 'elements' ),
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
				'elements'      => array( 'type' => 'array' ),
			),
		);
	}

	/**
	 * POST: save the page's new tree through Elementor's own save, if the caller
	 * read the current one.
	 *
	 * A new operation is refused before the change log sees it, so it leaves
	 * no receipt, when Elementor's save would harm the page or the new tree is
	 * over the limits. A resend of an operation already logged skips those
	 * checks and gets its receipt, whatever happened to the page since.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function save_elementor_document( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$body = Cleo_Schema::body( $request, self::MAX_ELEMENTOR_BODY_BYTES );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$valid = Cleo_Schema::validate( $body, self::elementor_schema() );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				$post_id = (int) self::path_param( $request, 'post_id' );
				if ( null === Cleo_Change_Log::get( $body['operation_id'] ) ) {
					$writable = Cleo_Elementor_Documents::writable( $post_id );
					if ( is_wp_error( $writable ) ) {
						return $writable;
					}
					if ( ! Cleo_Elementor_Documents::within_limits( $body['elements'] ) ) {
						return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'change' ) );
					}
				}
				// Checked again just before writing, as every feature route does.
				if ( ! Cleo_REST::switch_on( Cleo_Elementor_Documents::FEATURE ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$receipt = Cleo_Change_Log::run(
					array(
						'feature'      => Cleo_Elementor_Documents::FEATURE,
						'operation_id' => $body['operation_id'],
						'request_hash' => Cleo_Change_Log::request_hash( 'POST', 'elementor/documents/' . $post_id, $body ),
						'target'       => array(
							'kind'    => 'post',
							'id'      => $post_id,
							'subtype' => (string) get_post_type( $post_id ),
						),
						'source'       => 'remote',
					),
					new Cleo_Elementor_Documents( $post_id, $body['elements'], $body['expected_hash'] )
				);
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

	// -------------------------------------------------------------------------
	// GET and POST /terms/{taxonomy}/{term_id}/description
	// -------------------------------------------------------------------------

	/**
	 * Per-object check: the term exists in the taxonomy named in the path
	 * (404 otherwise), and the caller may edit that term.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|false|WP_Error
	 */
	public static function may_edit_term( $request ) {
		$term_id = (int) self::path_param( $request, 'term_id' );
		if ( null === Cleo_Term_Description::raw_description( self::path_param( $request, 'taxonomy' ), $term_id ) ) {
			return Cleo_REST::error( 'cleo_not_found', 404 );
		}
		return current_user_can( 'edit_term', $term_id );
	}

	/**
	 * The taxonomy and term ID in the path, or the error to answer with when
	 * the taxonomy is not one whose descriptions CLEO edits.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error {taxonomy, term_id}
	 */
	private static function term_target( $request ) {
		$taxonomy = self::path_param( $request, 'taxonomy' );
		if ( ! Cleo_Term_Description::supports_taxonomy( $taxonomy ) ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'target' ) );
		}
		return array(
			'taxonomy' => $taxonomy,
			'term_id'  => (int) self::path_param( $request, 'term_id' ),
		);
	}

	/**
	 * GET: the description as stored, with the hash a later POST must send back.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function get_term_description( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$query = $request->get_query_params();
				if ( array_diff( array_keys( $query ), array( 'rest_route' ) ) ) {
					return Cleo_REST::error( 'cleo_invalid_request', 400 );
				}
				$target = self::term_target( $request );
				if ( is_wp_error( $target ) ) {
					return $target;
				}
				// Checked again just before answering, as every feature route does.
				if ( ! Cleo_REST::switch_on( Cleo_Term_Description::FEATURE ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$raw = Cleo_Term_Description::raw_description( $target['taxonomy'], $target['term_id'] );
				if ( null === $raw ) {
					return Cleo_REST::error( 'cleo_not_found', 404 );
				}
				return Cleo_REST::respond(
					array(
						'taxonomy'    => $target['taxonomy'],
						'term_id'     => $target['term_id'],
						'description' => $raw,
						'hash'        => Cleo_Term_Description::hash_for( get_current_blog_id(), $target['taxonomy'], $target['term_id'], $raw ),
					)
				);
			}
		);
		return null === $result ? Cleo_REST::error( 'cleo_internal_error', 500 ) : $result;
	}

	/** The save body: all three fields, nothing else. */
	private static function term_schema(): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'operation_id', 'expected_hash', 'description' ),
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
				'description'   => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * POST: replace the description, if the caller read the current one.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function set_term_description( $request ) {
		$result = cleo_safely(
			function () use ( $request ) {
				$body = Cleo_Schema::body( $request, self::MAX_TERM_BODY_BYTES );
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$valid = Cleo_Schema::validate( $body, self::term_schema() );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
				if ( strlen( $body['description'] ) > Cleo_Term_Description::MAX_BYTES ) {
					return Cleo_REST::error( 'cleo_payload_too_large', 413 );
				}
				$target = self::term_target( $request );
				if ( is_wp_error( $target ) ) {
					return $target;
				}
				// Checked again just before writing, as every feature route does.
				if ( ! Cleo_REST::switch_on( Cleo_Term_Description::FEATURE ) ) {
					return Cleo_REST::error( 'cleo_feature_disabled', 403 );
				}
				$receipt = Cleo_Change_Log::run(
					array(
						'feature'      => Cleo_Term_Description::FEATURE,
						'operation_id' => $body['operation_id'],
						'request_hash' => Cleo_Change_Log::request_hash( 'POST', 'terms/' . $target['taxonomy'] . '/' . $target['term_id'] . '/description', $body ),
						'target'       => array(
							'kind'    => 'term',
							'id'      => $target['term_id'],
							'subtype' => $target['taxonomy'],
						),
						'source'       => 'remote',
					),
					new Cleo_Term_Description( $target['taxonomy'], $target['term_id'], $body['description'], $body['expected_hash'] )
				);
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
}
