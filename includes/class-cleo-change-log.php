<?php
/**
 * The change log: one receipt per remote change, the target lock, replays and undo.
 *
 * Every mutating route hands run() an adapter for its feature. run() takes a
 * MySQL named lock on the target, returns the stored receipt when the same
 * operation arrives again (so a resend after a timeout never writes twice),
 * stores a `prepared` receipt with the before values ahead of the write, and
 * stores the final state once the adapter has read the target back. A request
 * that dies between the two leaves `prepared`, which the next resend settles
 * through the adapter's reconcile() without writing.
 *
 * Receipts live in {prefix}cleo_changes, one table per blog, until an admin
 * clears history (which keeps the IDs, hashes and states) or uninstalls.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Change_Log {

	const TABLE_SUFFIX = 'cleo_changes';

	/** Seconds GET_LOCK waits before the target counts as held. */
	const LOCK_TIMEOUT = 5;

	const MAX_AFFECTED_URLS = 50;

	/**
	 * Feature key => the adapter class undo builds through for_undo(). Read
	 * through static:: so a subclass can name its own adapters.
	 */
	const ADAPTERS = array(
		'term_description_html' => 'Cleo_Term_Description',
		'elementor_document'    => 'Cleo_Elementor_Documents',
		'cache_purge'           => 'Cleo_Cache_Purge',
		'seo_fields'            => 'Cleo_SEO_Change',
		'robots_sitemap'        => 'Cleo_Site_Setting_Change',
		'xml_sitemap'           => 'Cleo_Site_Setting_Change',
		'canonical_link'        => 'Cleo_Site_Setting_Change',
		'favicon'               => 'Cleo_Site_Setting_Change',
	);

	/** States read_back() may report. Anything else is stored as partial. */
	const READ_BACK_STATES = array( 'saved', 'unchanged', 'partial' );

	/**
	 * States reconcile() may report. Never unchanged: the write had started.
	 * Anything else is stored as partial.
	 */
	const RECONCILED_STATES = array( 'saved', 'partial', 'rejected' );

	/**
	 * States undo() reverses. A partial change blocks further writes to its
	 * target until an admin resolves it or it is undone (SC6).
	 */
	const UNDOABLE_STATES = array( 'saved', 'partial' );

	/**
	 * Stored JSON keeps non-ASCII characters escaped. An older table in 3-byte
	 * utf8 cannot hold a 4-byte character, and wpdb refuses the whole insert,
	 * which would fail the prepared receipt and with it the write.
	 */
	const STORE_JSON_FLAGS = JSON_UNESCAPED_SLASHES;

	/**
	 * SC6's table, plus error_reason for the receipt's error.reason.
	 *
	 * Laid out for dbDelta: one column per line, two spaces after PRIMARY KEY.
	 *
	 * @param string $table   Full table name.
	 * @param string $collate $wpdb->get_charset_collate().
	 */
	public static function create_table_sql( string $table, string $collate ): string {
		return implode(
			"\n",
			array(
				"CREATE TABLE {$table} (",
				'  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,',
				'  operation_id char(36) NOT NULL,',
				'  request_hash char(64) NOT NULL,',
				'  feature varchar(64) NOT NULL,',
				'  state varchar(16) NOT NULL,',
				'  source varchar(8) NOT NULL,',
				'  target_kind varchar(32) NOT NULL,',
				'  target_id bigint(20) unsigned NULL,',
				'  target_subtype varchar(64) NULL,',
				'  actor_user_id bigint(20) unsigned NOT NULL,',
				'  app_password_uuid char(36) NULL,',
				'  before_json longtext NULL,',
				'  after_json longtext NULL,',
				'  affected_urls longtext NULL,',
				'  undo_of char(36) NULL,',
				'  undone_by char(36) NULL,',
				'  error_code varchar(64) NULL,',
				'  error_reason varchar(64) NULL,',
				'  created_at datetime NOT NULL,',
				'  updated_at datetime NOT NULL,',
				'  PRIMARY KEY  (id),',
				'  UNIQUE KEY operation_id (operation_id),',
				'  KEY target (target_kind, target_id, created_at),',
				'  KEY state (state, created_at)',
				") {$collate};",
			)
		);
	}

	/**
	 * Create or upgrade this blog's table, then record the schema version so
	 * Cleo_Lifecycle::maybe_upgrade_db() stops calling. Autoloaded: that check
	 * reads it on every request.
	 */
	public static function maybe_install(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta( self::create_table_sql( self::table(), $wpdb->get_charset_collate() ) );
		cleo_store()->set( 'cleo_db_version', CLEO_DB_VERSION, true );
	}

	/**
	 * SHA-256 of "METHOD\nroute\n" and the body's JSON, object keys sorted at
	 * every depth and lists left in order, so key order never changes the hash.
	 *
	 * @param string $method HTTP method.
	 * @param string $route  Route as WP_REST_Request::get_route() gives it.
	 * @param array  $body   Validated request body.
	 */
	public static function request_hash( string $method, string $route, array $body ): string {
		$json = wp_json_encode( self::sorted( $body ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return hash( 'sha256', strtoupper( $method ) . "\n" . $route . "\n" . $json );
	}

	/**
	 * Run one operation through its adapter, in SC6's order.
	 *
	 * @param array               $op      feature, operation_id, request_hash,
	 *                                     target {kind, id, subtype}, source
	 *                                     (remote|local, default remote), lock
	 *                                     (default true), undo_of (default null),
	 *                                     extra_lock (optional string; a second
	 *                                     lock taken after the target's, for a
	 *                                     resource shared by many targets).
	 * @param Cleo_Change_Adapter $adapter The feature's adapter for this request.
	 * @return array|WP_Error The public receipt plus `http_status`, or the error
	 *                        to return (data.operation_id always set).
	 */
	public static function run( array $op, Cleo_Change_Adapter $adapter ) {
		$op = array_merge(
			array(
				'source'  => 'remote',
				'lock'    => true,
				'undo_of' => null,
			),
			$op
		);

		$lock = $op['lock'] ? self::lock_name( $op['feature'], $op['target'] ) : null;
		if ( null !== $lock && ! self::acquire( $lock ) ) {
			return Cleo_REST::error( 'cleo_locked', 423, array( 'operation_id' => $op['operation_id'] ) );
		}

		$extra = isset( $op['extra_lock'] ) && '' !== (string) $op['extra_lock']
			? 'cleo_' . sha1( get_current_blog_id() . '|' . $op['extra_lock'] )
			: null;

		try {
			if ( null !== $extra && ! self::acquire( $extra ) ) {
				$extra = null; // Not ours: never release it.
				return Cleo_REST::error( 'cleo_locked', 423, array( 'operation_id' => $op['operation_id'] ) );
			}
			$result = cleo_safely(
				function () use ( $op, $adapter ) {
					return self::run_locked( $op, $adapter );
				}
			);
		} finally {
			if ( null !== $extra ) {
				self::release( $extra );
			}
			if ( null !== $lock ) {
				self::release( $lock );
			}
		}

		if ( null === $result ) {
			// Something threw. A receipt already stored stays prepared, and the
			// backend's resend settles it through reconcile().
			return Cleo_REST::error( 'cleo_internal_error', 500, array( 'operation_id' => $op['operation_id'] ) );
		}
		return $result;
	}

	/**
	 * The public receipt for an operation, or null when there is none.
	 *
	 * @param string $operation_id Operation UUID.
	 */
	public static function get( string $operation_id ): ?array {
		$row = self::find_row( $operation_id );
		return null === $row ? null : self::to_receipt( $row );
	}

	/**
	 * Reverse a saved or partial operation as a new operation with undo_of set.
	 *
	 * Refused with 422 cleo_unsupported (reason `change`) when the original is
	 * neither `saved` nor `partial`, its history was cleared, or its adapter
	 * cannot undo (purges).
	 * The undo adapter's check_expected() refuses with 409 cleo_stale_value when
	 * the target changed since. A resend of an undo already recorded returns
	 * its receipt, as any replay does.
	 *
	 * @param string $operation_id     The operation to reverse.
	 * @param string $new_operation_id The undo's own operation UUID.
	 * @param string $source           remote (REST) or local (wp-admin).
	 * @return array|WP_Error As run().
	 */
	public static function undo( string $operation_id, string $new_operation_id, string $source ) {
		$row = self::find_row( $operation_id );
		if ( null === $row ) {
			return Cleo_REST::error( 'cleo_not_found', 404, array( 'operation_id' => $operation_id ) );
		}

		$unsupported = Cleo_REST::error(
			'cleo_unsupported',
			422,
			array(
				'reason'       => 'change',
				'operation_id' => $operation_id,
			)
		);
		$class       = static::adapter_class( $row['feature'] );
		if ( null === $class ) {
			return $unsupported;
		}
		// A resend of an undo already recorded skips these checks (the original
		// is undone by now) and run() returns its receipt. A receipt whose
		// history was cleared has no before to restore.
		$replay = null !== self::find_row( $new_operation_id );
		if ( ! $replay && ( ! in_array( $row['state'], self::UNDOABLE_STATES, true ) || null === $row['before_json'] ) ) {
			return $unsupported;
		}

		$original = self::to_receipt( $row );
		$adapter  = $class::for_undo( $original );
		if ( ! $replay && ! $adapter->undoable() ) {
			return $unsupported;
		}

		$result = self::run(
			array(
				'feature'      => $row['feature'],
				'operation_id' => $new_operation_id,
				'request_hash' => self::request_hash(
					'POST',
					'/' . Cleo_REST::NAMESPACE_V1 . '/changes/' . $operation_id . '/undo',
					array( 'operation_id' => $new_operation_id )
				),
				'target'       => $original['target'],
				'source'       => $source,
				'undo_of'      => $operation_id,
				// The shared resource the forward write locked, when the adapter names one.
				'extra_lock'   => method_exists( $adapter, 'extra_lock' ) ? $adapter->extra_lock() : null,
			),
			$adapter
		);

		// Only while the original still holds the state undo was allowed from: a
		// resend of an undo already marked leaves it alone, and one whose mark
		// failed marks it now.
		if ( ! is_wp_error( $result ) && in_array( $result['state'], array( 'saved', 'unchanged' ), true )
			&& in_array( $row['state'], self::UNDOABLE_STATES, true ) ) {
			self::mark_undone( $operation_id, $row['state'], $new_operation_id );
		}
		return $result;
	}

	/**
	 * The adapter class for a feature, or null when its class is not loaded.
	 *
	 * @param string $feature Feature key.
	 */
	public static function adapter_class( string $feature ): ?string {
		if ( ! array_key_exists( $feature, static::ADAPTERS ) ) {
			return null;
		}
		$class = static::ADAPTERS[ $feature ];
		return class_exists( $class ) && is_subclass_of( $class, 'Cleo_Change_Adapter' ) ? $class : null;
	}

	/**
	 * Receipts for a feature created in the last $seconds, rejected ones
	 * excluded, so a refused request costs no quota.
	 *
	 * @param string      $feature        Feature key.
	 * @param string|null $target_kind    Only this target kind; null for any.
	 * @param int         $seconds        Window length.
	 * @param string|null $target_subtype Only this subtype; null for any.
	 */
	public static function count_since( string $feature, ?string $target_kind, int $seconds, ?string $target_subtype = null ): int {
		global $wpdb;
		$table = self::table();
		$sql   = "SELECT COUNT(*) FROM {$table} WHERE feature = %s AND state <> %s AND created_at >= %s";
		$args  = array( $feature, 'rejected', gmdate( 'Y-m-d H:i:s', time() - $seconds ) );
		if ( null !== $target_kind ) {
			$sql   .= ' AND target_kind = %s';
			$args[] = $target_kind;
		}
		if ( null !== $target_subtype ) {
			$sql   .= ' AND target_subtype = %s';
			$args[] = $target_subtype;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- built from fixed fragments above; every value is a placeholder.
	}

	/**
	 * One page of receipts, newest first, for the "CLEO changes" screen.
	 *
	 * @param int $page     1-based page.
	 * @param int $per_page Rows per page.
	 * @return array {items: receipt[] each with actor_user_id, source and history_cleared added, total: int}
	 */
	public static function list( int $page, int $per_page = 50 ): array {
		global $wpdb;
		$table    = self::table();
		$per_page = max( 1, $per_page );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$per_page,
				( max( 1, $page ) - 1 ) * $per_page
			),
			ARRAY_A
		);

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = array_merge(
				self::to_receipt( $row ),
				array(
					'actor_user_id'   => (int) $row['actor_user_id'],
					'source'          => $row['source'],
					// before_json is NULL only after clear_history(); a fresh row holds {}.
					'history_cleared' => null === $row['before_json'],
				)
			);
		}
		return array(
			'items' => $items,
			'total' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * Every id a receipt for this target lists as added: the nodes CLEO itself put on
	 * the page through this plugin, so a later removal may take them. Receipts whose
	 * history was cleared no longer count. The newest 500 receipts are read.
	 *
	 * @param string $feature     Feature key.
	 * @param string $target_kind Target kind.
	 * @param int    $target_id   Target id.
	 * @return string[]
	 */
	public static function added_ids( string $feature, string $target_kind, int $target_id ): array {
		global $wpdb;
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE feature = %s AND target_kind = %s AND target_id = %s ORDER BY id DESC LIMIT 500", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$feature,
				$target_kind,
				(string) $target_id
			),
			ARRAY_A
		);
		$ids = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) || null === $row['before_json'] ) {
				continue;
			}
			$before = json_decode( (string) $row['before_json'], true );
			if ( is_array( $before ) && isset( $before['added'] ) && is_array( $before['added'] ) ) {
				foreach ( $before['added'] as $id ) {
					if ( is_string( $id ) && '' !== $id ) {
						$ids[ $id ] = true;
					}
				}
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Drop every receipt's before, after and affected URLs. operation_id,
	 * request_hash and state stay, so an old request still never runs twice,
	 * and so do feature, target and times, which the quotas count.
	 *
	 * @return int Receipts cleared.
	 */
	public static function clear_history(): int {
		global $wpdb;
		$table = self::table();
		return (int) $wpdb->query( "UPDATE {$table} SET before_json = NULL, after_json = NULL, affected_urls = NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	// -------------------------------------------------------------------------
	// run() internals
	// -------------------------------------------------------------------------

	private static function run_locked( array $op, Cleo_Change_Adapter $adapter ) {
		global $wpdb;

		$row = self::find_row( $op['operation_id'] );
		if ( null !== $row ) {
			if ( ! hash_equals( $row['request_hash'], $op['request_hash'] ) ) {
				return Cleo_REST::error( 'cleo_operation_conflict', 409, array( 'operation_id' => $op['operation_id'] ) );
			}
			if ( 'prepared' === $row['state'] ) {
				$row = self::settle( $row, $adapter->reconcile( self::to_receipt( $row ) ), self::RECONCILED_STATES );
			}
			return self::result( $row );
		}

		// A half-written target takes no new write until it is undone. Undo itself
		// is how it gets out, so it is exempt.
		if ( null === $op['undo_of'] && self::target_is_partial( $op ) ) {
			return Cleo_REST::error(
				'cleo_stale_value',
				409,
				array(
					'reason'       => 'partial',
					'operation_id' => $op['operation_id'],
				)
			);
		}

		$expected = $adapter->check_expected();
		if ( is_wp_error( $expected ) ) {
			$row = array_merge( self::new_row( $op ), self::rejected_columns( $expected ) );
			// Not checked: nothing was written, and a resend simply checks again.
			$wpdb->insert( self::table(), $row );
			return self::rejection( $row, self::error_data( $expected ) );
		}

		$row                = self::new_row( $op );
		$row['before_json'] = self::encode_map( $adapter->before() );
		if ( ! $wpdb->insert( self::table(), $row ) ) {
			// No prepared receipt, no write: a crash after it would be unrecoverable.
			return Cleo_REST::error( 'cleo_internal_error', 500, array( 'operation_id' => $op['operation_id'] ) );
		}

		$written = $adapter->write();
		if ( is_wp_error( $written ) ) {
			$columns = self::rejected_columns( $written );
			self::update( $row, $columns );
			return self::rejection( array_merge( $row, $columns ), self::error_data( $written ) );
		}

		$read = $adapter->read_back();
		return self::result( self::settle( $row, $read, self::READ_BACK_STATES ), ! empty( $read['created'] ) );
	}

	/**
	 * Whether any receipt for the target is partial, not yet undone and still
	 * undoable. Later rejected receipts (a refused undo) do not resolve it.
	 * Clearing history is the admin's way to release the target: a partial
	 * with no before left can never be undone, so it no longer blocks.
	 */
	private static function target_is_partial( array $op ): bool {
		global $wpdb;
		$table  = self::table();
		$target = $op['target'];
		$sql    = "SELECT * FROM {$table} WHERE feature = %s AND target_kind = %s AND state = %s";
		$args   = array( $op['feature'], $target['kind'], 'partial' );
		if ( isset( $target['id'] ) ) {
			$sql   .= ' AND target_id = %s';
			$args[] = (string) $target['id'];
		} else {
			$sql .= ' AND target_id IS NULL';
		}
		$sql .= ' AND undone_by IS NULL AND before_json IS NOT NULL LIMIT 1';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed fragments; every value is a placeholder.
		return is_array( $rows ) && ! empty( $rows );
	}

	/** A new receipt row in state prepared, before/after empty. */
	private static function new_row( array $op ): array {
		$now    = gmdate( 'Y-m-d H:i:s' );
		$target = $op['target'];
		return array(
			'operation_id'      => $op['operation_id'],
			'request_hash'      => $op['request_hash'],
			'feature'           => $op['feature'],
			'state'             => 'prepared',
			'source'            => $op['source'],
			'target_kind'       => $target['kind'],
			'target_id'         => isset( $target['id'] ) ? (int) $target['id'] : null,
			'target_subtype'    => isset( $target['subtype'] ) ? $target['subtype'] : null,
			'actor_user_id'     => get_current_user_id(),
			'app_password_uuid' => function_exists( 'rest_get_authenticated_app_password' ) ? rest_get_authenticated_app_password() : null,
			'before_json'       => self::encode_map( array() ),
			'after_json'        => self::encode_map( array() ),
			'affected_urls'     => '[]',
			'undo_of'           => $op['undo_of'],
			'undone_by'         => null,
			'error_code'        => null,
			'error_reason'      => null,
			'created_at'        => $now,
			'updated_at'        => $now,
		);
	}

	/**
	 * Store what read_back() or reconcile() found.
	 *
	 * @param array    $row    The prepared row.
	 * @param array    $read   {state, after, affected_urls, error}.
	 * @param string[] $states States the caller may report; anything else is partial.
	 */
	private static function settle( array $row, array $read, array $states ): array {
		$state = isset( $read['state'] ) && in_array( $read['state'], $states, true ) ? $read['state'] : 'partial';
		$error = isset( $read['error']['code'] ) ? $read['error'] : null;
		if ( 'rejected' === $state ) {
			// Reconcile found every touched field still at before: the write never landed.
			$error = array(
				'code'   => 'cleo_save_failed',
				'reason' => 'not_written',
			);
		}
		$urls  = isset( $read['affected_urls'] ) ? array_values( (array) $read['affected_urls'] ) : array();
		return self::update(
			$row,
			array(
				'state'         => $state,
				'after_json'    => self::encode_map( isset( $read['after'] ) ? (array) $read['after'] : array() ),
				'affected_urls' => wp_json_encode( array_slice( $urls, 0, self::MAX_AFFECTED_URLS ), self::STORE_JSON_FLAGS ),
				'error_code'    => null === $error ? null : substr( (string) $error['code'], 0, 64 ),
				'error_reason'  => isset( $error['reason'] ) ? substr( (string) $error['reason'], 0, 64 ) : null,
			)
		);
	}

	/**
	 * Write changes to a stored row. Returns the row as the table now holds
	 * it: unchanged when the update failed, so a receipt that could not be
	 * settled is reported as still prepared and the backend reconciles it.
	 */
	private static function update( array $row, array $changes ): array {
		global $wpdb;
		$changes['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$stored                = $wpdb->update( self::table(), $changes, array( 'operation_id' => $row['operation_id'] ) );
		return false === $stored ? $row : array_merge( $row, $changes );
	}

	/**
	 * Mark the original undone, only if it still holds $from_state, so two
	 * undos racing for one original cannot both claim it.
	 */
	private static function mark_undone( string $operation_id, string $from_state, string $undone_by ): void {
		global $wpdb;
		$wpdb->update(
			self::table(),
			array(
				'state'      => 'undone',
				'undone_by'  => $undone_by,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'operation_id' => $operation_id,
				'state'        => $from_state,
			)
		);
	}

	/** The receipt with its status, or for a rejected one the error it was refused with. */
	private static function result( array $row, bool $created = false ) {
		if ( 'rejected' === $row['state'] ) {
			return self::rejection( $row );
		}
		$receipt = self::to_receipt( $row );
		if ( 'prepared' === $row['state'] || 'partial' === $row['state'] ) {
			$receipt['http_status'] = 202;
		} else {
			$receipt['http_status'] = $created && 'saved' === $row['state'] ? 201 : 200;
		}
		return $receipt;
	}

	private static function rejected_columns( WP_Error $error ): array {
		$data = self::error_data( $error );
		return array(
			'state'        => 'rejected',
			'error_code'   => substr( (string) $error->get_error_code(), 0, 64 ),
			'error_reason' => isset( $data['reason'] ) && is_string( $data['reason'] ) ? substr( $data['reason'], 0, 64 ) : null,
		);
	}

	/**
	 * The error a rejected row answers with, its message and SC4 status fixed by
	 * code, so the first answer and every replay match.
	 *
	 * @param array $row  Rejected row.
	 * @param array $data Extra data from the adapter's error (element_id); status is recomputed.
	 */
	private static function rejection( array $row, array $data = array() ): WP_Error {
		$code                 = (string) $row['error_code'];
		$data['operation_id'] = $row['operation_id'];
		if ( null !== $row['error_reason'] ) {
			$data['reason'] = $row['error_reason'];
		}
		return Cleo_REST::error( $code, Cleo_REST::status( $code ), $data );
	}

	private static function error_data( WP_Error $error ): array {
		$data = $error->get_error_data();
		return is_array( $data ) ? $data : array();
	}

	// -------------------------------------------------------------------------
	// Storage helpers
	// -------------------------------------------------------------------------

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE_SUFFIX;
	}

	private static function find_row( string $operation_id ): ?array {
		global $wpdb;
		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE operation_id = %s LIMIT 1", $operation_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/** SC6's public receipt shape, identical for a fresh row and a stored one. */
	private static function to_receipt( array $row ): array {
		return array(
			'operation_id'  => $row['operation_id'],
			'feature'       => $row['feature'],
			'state'         => $row['state'],
			'request_hash'  => $row['request_hash'],
			'target'        => array(
				'kind'    => $row['target_kind'],
				'id'      => null === $row['target_id'] ? null : (int) $row['target_id'],
				'subtype' => $row['target_subtype'],
			),
			'before'        => self::decode_map( $row['before_json'] ),
			'after'         => self::decode_map( $row['after_json'] ),
			'affected_urls' => self::decode_list( $row['affected_urls'] ),
			'undo_of'       => $row['undo_of'],
			'undone_by'     => $row['undone_by'],
			'error'         => null === $row['error_code'] ? null : array(
				'code'   => $row['error_code'],
				'reason' => $row['error_reason'],
			),
			'created_at'    => self::iso( $row['created_at'] ),
			'updated_at'    => self::iso( $row['updated_at'] ),
		);
	}

	/** before/after are always JSON objects: {} when empty, never []. */
	private static function encode_map( array $map ): string {
		return wp_json_encode( (object) $map, self::STORE_JSON_FLAGS );
	}

	/**
	 * A stored before/after as an array, or an empty stdClass when empty or
	 * cleared, so it encodes back as {}.
	 *
	 * @param string|null $json Stored JSON.
	 * @return array|stdClass
	 */
	private static function decode_map( $json ) {
		$map = null === $json ? null : json_decode( $json, true );
		return is_array( $map ) && array() !== $map ? $map : new stdClass();
	}

	/** @param string|null $json Stored JSON list. */
	private static function decode_list( $json ): array {
		$list = null === $json ? null : json_decode( $json, true );
		return is_array( $list ) ? array_values( $list ) : array();
	}

	/** MySQL DATETIME (UTC) to ISO-8601 with Z. */
	private static function iso( string $datetime ): string {
		return str_replace( ' ', 'T', $datetime ) . 'Z';
	}

	/** Object keys sorted at every depth; lists keep their order. */
	private static function sorted( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		if ( array() !== $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			ksort( $value, SORT_STRING );
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::sorted( $item );
		}
		return $value;
	}

	// -------------------------------------------------------------------------
	// Target lock
	// -------------------------------------------------------------------------

	private static function lock_name( string $feature, array $target ): string {
		$id = isset( $target['id'] ) ? $target['id'] : '';
		return 'cleo_' . sha1( get_current_blog_id() . '|' . $feature . '|' . $target['kind'] . '|' . $id );
	}

	private static function acquire( string $name ): bool {
		global $wpdb;
		return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, self::LOCK_TIMEOUT ) );
	}

	private static function release( string $name ): void {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}
}
