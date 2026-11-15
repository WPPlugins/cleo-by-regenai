<?php
/**
 * One SEO field write as the change log drives it (feature `seo_fields`).
 *
 * `before` and `after` are {owner, fields, aux}: fields lists only the touched
 * fields as {exists, value}, and aux the owner flags changed with them (TSF's
 * "no site name" flag). A field counts as holding a value when it exists with
 * that value; absent and empty are the same, because AIOSEO, TSF and Yoast
 * cannot keep an empty override.
 *
 * Undo is the same class pointed the other way: it writes `before` back and
 * refuses when the owner, any touched field or any aux flag moved since `after`.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_SEO_Change implements Cleo_Change_Adapter {

	/** @var Cleo_SEO_Adapter|null Null only on an undo whose owner is gone. */
	private $adapter;

	/** @var array {kind, id, subtype}. */
	private $target;

	/** @var array field => ?string, the values to write. */
	private $fields;

	/** @var array Owner flags to set with the fields. */
	private $aux;

	/** @var array|null A forward write's {permalink, owner, hashes}. */
	private $expected;

	/** @var array|null An undo's `after`: what the target must still hold. */
	private $guard = null;

	/** @var bool False for an undo built from a receipt it cannot reverse. */
	private $undoable = true;

	/** @var array|null The target as before() read it. */
	private $start = null;

	/** @var bool Every touched field already held its value: nothing was written. */
	private $unchanged = false;

	/** @var bool The owner threw part-way through write(). */
	private $threw = false;

	/**
	 * @param Cleo_SEO_Adapter|null $adapter  The owner's adapter.
	 * @param array                 $target   Resolved target.
	 * @param array                 $fields   field => ?string.
	 * @param array|null            $expected {permalink, owner, hashes} from the request; null for undo.
	 */
	public function __construct( ?Cleo_SEO_Adapter $adapter, array $target, array $fields, ?array $expected ) {
		$this->adapter  = $adapter;
		$this->target   = $target;
		$this->fields   = $fields;
		$this->expected = $expected;
		$this->aux      = null !== $adapter && method_exists( $adapter, 'aux_for_write' ) ? (array) $adapter->aux_for_write( $target, $fields ) : array();
	}

	/**
	 * One field's stored state, absent and empty folded together.
	 *
	 * @param array  $stored An adapter read().
	 * @param string $field  Field.
	 * @return array {exists: bool, value: ?string}
	 */
	public static function state( array $stored, string $field ): array {
		$value = isset( $stored[ $field ]['value'] ) && ! empty( $stored[ $field ]['exists'] ) ? $stored[ $field ]['value'] : null;
		return is_string( $value ) && '' !== $value
			? array( 'exists' => true, 'value' => $value )
			: array( 'exists' => false, 'value' => null );
	}

	/** The hash the snapshot reports and a PATCH must send back. */
	public static function hash( array $target, string $field, array $state ): string {
		return Cleo_SEO_Values::field_hash(
			get_current_blog_id(),
			(string) $target['kind'],
			null === $target['id'] ? null : (int) $target['id'],
			$field,
			$state['exists'],
			$state['value']
		);
	}

	public function check_expected() {
		if ( null !== $this->guard ) {
			return $this->check_undo();
		}
		$expected = $this->expected;
		if ( $this->adapter->id() !== $expected['owner'] ) {
			return self::stale( 'owner' );
		}
		if ( ! Cleo_SEO_Targets::same_permalink( Cleo_SEO_Targets::permalink( $this->target ), (string) $expected['permalink'] ) ) {
			return self::stale( 'permalink' );
		}
		$stored = $this->adapter->read( $this->target );
		$hashes = isset( $expected['hashes'] ) && is_array( $expected['hashes'] ) ? $expected['hashes'] : array();
		foreach ( array_keys( $this->fields ) as $field ) {
			$now = self::hash( $this->target, $field, self::state( $stored, $field ) );
			if ( ! isset( $hashes[ $field ] ) || ! is_string( $hashes[ $field ] ) || ! hash_equals( $now, $hashes[ $field ] ) ) {
				return self::stale( 'value' );
			}
		}
		return true;
	}

	public function before(): array {
		$this->start = $this->snapshot();
		return $this->start;
	}

	public function write() {
		$start = null === $this->start ? $this->snapshot() : $this->start;
		if ( $this->holds( $start ) ) {
			$this->unchanged = true;
			return true;
		}
		try {
			$this->adapter->write( $this->target, $this->fields );
			if ( array() !== $this->aux ) {
				$this->adapter->aux_write( $this->target, $this->aux );
			}
		} catch ( \Throwable $e ) {
			// The owner refused part-way (Yoast cannot read a term's map). If
			// nothing landed the receipt is rejected; otherwise read_back() says
			// partial. The exception text is never stored or returned.
			if ( self::same( $this->snapshot(), $start ) ) {
				return Cleo_REST::error( 'cleo_internal_error', 500 );
			}
			$this->threw = true;
		}
		return true;
	}

	public function read_back(): array {
		$now = $this->snapshot();
		if ( $this->unchanged ) {
			return $this->result( 'unchanged', $now, null );
		}
		if ( $this->holds( $now ) ) {
			return $this->result( 'saved', $now, null );
		}
		return $this->result(
			'partial',
			$now,
			array(
				'code'   => 'cleo_save_failed',
				// Written without a fault and still not what was sent: the owner changed it on save.
				'reason' => $this->threw ? null : 'owner_altered',
			)
		);
	}

	public function reconcile( array $receipt ): array {
		if ( null === $this->adapter ) {
			// The owner is gone, so the target cannot be read. Claiming any state
			// would be a guess; the log keeps the receipt prepared for a later resend.
			throw new RuntimeException( 'seo_owner_unavailable' );
		}
		$now    = $this->snapshot();
		$before = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$state  = 'partial';
		if ( $this->holds( $now ) ) {
			$state = 'saved';
		} elseif ( isset( $before['fields'] ) && is_array( $before['fields'] ) && $this->matches( $now, $before ) ) {
			$state = 'rejected';
		}
		return $this->result( $state, $now, null );
	}

	public function undoable(): bool {
		return $this->undoable;
	}

	public static function for_undo( array $receipt ): Cleo_Change_Adapter {
		$target = isset( $receipt['target'] ) && is_array( $receipt['target'] ) ? $receipt['target'] : array();
		$before = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$after  = isset( $receipt['after'] ) ? (array) $receipt['after'] : array();
		$fields = self::values( $before );
		$ready  = isset( $target['kind'] ) && in_array( $target['kind'], array( 'post', 'term', 'home' ), true )
			&& array_key_exists( 'id', $target ) && array_key_exists( 'subtype', $target )
			&& null !== $fields && array() !== $fields && null !== self::values( $after )
			&& isset( $after['owner'] ) && is_string( $after['owner'] );

		$adapter = null;
		if ( $ready ) {
			try {
				$owners  = Cleo_SEO_Service::$owners;
				$adapter = $owners::adapter();
			} catch ( \Throwable $e ) {
				$adapter = null;
			}
		}
		$change = new self(
			$adapter,
			$ready ? $target : array( 'kind' => '', 'id' => null, 'subtype' => null ),
			$ready ? $fields : array(),
			null
		);
		$change->aux      = isset( $before['aux'] ) && is_array( $before['aux'] ) ? $before['aux'] : array();
		$change->guard    = $after;
		$change->undoable = $ready;
		return $change;
	}

	/** Undo only: the extra lock the forward write held, for Cleo_Change_Log::undo(). */
	public function extra_lock(): ?string {
		return null === $this->adapter || ! $this->undoable ? null : $this->adapter->extra_lock( $this->target );
	}

	// -------------------------------------------------------------------------
	// Internals
	// -------------------------------------------------------------------------

	/** An undo refuses once the owner, a touched field or an aux flag moved since `after`. */
	private function check_undo() {
		if ( null === $this->adapter || $this->adapter->id() !== $this->guard['owner'] ) {
			return self::stale( 'owner' );
		}
		if ( ! $this->matches( $this->snapshot(), $this->guard ) ) {
			return self::stale( 'value' );
		}
		return true;
	}

	/** {owner, fields: touched only, aux}, in the receipt's shape. */
	private function snapshot(): array {
		$stored = $this->adapter->read( $this->target );
		$fields = array();
		foreach ( array_keys( $this->fields ) as $field ) {
			$fields[ $field ] = self::state( $stored, $field );
		}
		$aux = $this->adapter->aux_read( $this->target, $this->fields );
		return array(
			'owner'  => $this->adapter->id(),
			'fields' => $fields,
			// An object on the wire, never [].
			'aux'    => array() === $aux ? new stdClass() : $aux,
		);
	}

	/** Whether the target holds every value and flag this change writes. */
	private function holds( array $now ): bool {
		foreach ( $this->fields as $field => $value ) {
			$want = is_string( $value ) && '' !== $value ? $value : null;
			if ( ! isset( $now['fields'][ $field ] ) || $now['fields'][ $field ]['value'] !== $want ) {
				return false;
			}
		}
		$aux = (array) $now['aux'];
		foreach ( $this->aux as $key => $value ) {
			if ( ! array_key_exists( $key, $aux ) || (int) $aux[ $key ] !== (int) $value ) {
				return false;
			}
		}
		return true;
	}

	/** Whether the target holds a stored {fields, aux} map (a receipt's before or after). */
	private function matches( array $now, array $map ): bool {
		$values = self::values( $map );
		if ( null === $values ) {
			return false;
		}
		foreach ( array_keys( $this->fields ) as $field ) {
			$want = array_key_exists( $field, $values ) ? $values[ $field ] : null;
			if ( $now['fields'][ $field ]['value'] !== $want ) {
				return false;
			}
		}
		$have = (array) $now['aux'];
		$want = isset( $map['aux'] ) ? (array) $map['aux'] : array();
		foreach ( $want as $key => $value ) {
			if ( ! array_key_exists( $key, $have ) || (int) $have[ $key ] !== (int) $value ) {
				return false;
			}
		}
		return true;
	}

	/** Two snapshots hold the same fields and flags. */
	private static function same( array $a, array $b ): bool {
		return $a['fields'] === $b['fields'] && (array) $a['aux'] == (array) $b['aux']; // phpcs:ignore Universal.Operators.StrictComparisons -- flags read back as int or numeric string.
	}

	/**
	 * A receipt map's fields as field => ?string, or null when malformed.
	 *
	 * @param array $map A receipt's before or after.
	 */
	private static function values( array $map ): ?array {
		if ( ! isset( $map['fields'] ) || ! is_array( $map['fields'] ) ) {
			return null;
		}
		$out = array();
		foreach ( $map['fields'] as $field => $state ) {
			if ( ! in_array( $field, Cleo_SEO_Core::FIELDS, true ) || ! is_array( $state ) ) {
				return null;
			}
			$out[ $field ] = self::state( array( $field => $state ), $field )['value'];
		}
		return $out;
	}

	private function result( string $state, array $after, ?array $error ): array {
		return array(
			'state'         => $state,
			'after'         => $after,
			'affected_urls' => '' === $this->target['kind'] ? array() : Cleo_SEO_Targets::affected_urls( $this->target ),
			'error'         => $error,
		);
	}

	private static function stale( string $reason ): WP_Error {
		return Cleo_REST::error( 'cleo_stale_value', 409, array( 'reason' => $reason ) );
	}
}
