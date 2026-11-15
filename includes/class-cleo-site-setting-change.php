<?php
/**
 * One site-wide setting write as the change log drives it (the four
 * Cleo_Site_Settings keys, one adapter for all).
 *
 * `before` and `after` are {value}: the setting's value, or null for off.
 * Turning off is always allowed. Turning on is refused while a conflict token
 * applies, and a remote forward write is rate limited. Undo writes `before`
 * back and refuses when the stored value is no longer `after`; undoing a
 * turn-off is a turn-on and passes the same conflict checks as a forward write.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Site_Setting_Change implements Cleo_Change_Adapter {

	/** Saved writes of one key allowed in an hour, over remote requests. */
	const HOURLY_LIMIT = 6;
	const WINDOW       = 3600;

	/** @var string */
	private $key;

	/** @var array|null The value to store; null turns the setting off. */
	private $value;

	/** @var string|null Hash the caller read (a forward write). */
	private $expected_hash;

	/** @var array|null An undo's `after`: what the setting must still hold. */
	private $guard = null;

	/** @var bool Whether a remote request's quota applies. */
	private $limited;

	/** @var bool False for an undo built from a receipt it cannot reverse. */
	private $undoable = true;

	/** @var array|null The value as before() read it. */
	private $start = null;

	/** @var bool Whether write() changed the option. */
	private $wrote = false;

	/**
	 * @param string      $key           A Cleo_Site_Settings key.
	 * @param array|null  $value         The value to store, or null for off.
	 * @param string|null $expected_hash The hash the caller read.
	 * @param bool        $limited       Whether the hourly limit applies (a remote request).
	 */
	public function __construct( string $key, ?array $value, ?string $expected_hash, bool $limited = false ) {
		$this->key           = $key;
		$this->value         = $value;
		$this->expected_hash = $expected_hash;
		$this->limited       = $limited;
	}

	/** The hash a write to this key must carry now. */
	public static function current_hash( string $key ): string {
		return Cleo_Site_Settings::hash_for( get_current_blog_id(), $key, Cleo_Site_Settings::read( cleo_store(), $key ) );
	}

	/** A turn-off made on this site: nothing to compare, so it carries the current hash. */
	public static function local_off( string $key ): self {
		return new self( $key, null, self::current_hash( $key ), false );
	}

	public function check_expected() {
		if ( ! Cleo_Site_Settings::is_key( $this->key ) ) {
			return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'change' ) );
		}
		$current = Cleo_Site_Settings::read( cleo_store(), $this->key );
		if ( null !== $this->guard ) {
			if ( $current !== $this->guard['value'] ) {
				return Cleo_REST::error( 'cleo_stale_value', 409, array( 'reason' => 'value' ) );
			}
		} elseif ( null === $this->expected_hash || ! hash_equals( self::current_hash( $this->key ), $this->expected_hash ) ) {
			return Cleo_REST::error( 'cleo_stale_value', 409, array( 'reason' => 'value' ) );
		}
		if ( null !== $this->value ) {
			$env = Cleo_Site_Settings::env_for( $this->key );
			if ( array() !== Cleo_Site_Settings::blocking( $this->key, $env ) ) {
				return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => 'owner_conflict' ) );
			}
			$soft = Cleo_Site_Settings::non_blocking( $this->key, $env );
			if ( array() !== $soft ) {
				return Cleo_REST::error( 'cleo_unsupported', 422, array( 'reason' => $soft[0] ) );
			}
		}
		if ( $this->limited && null === $this->guard
			&& Cleo_Change_Log::count_since( $this->key, 'site', self::WINDOW, $this->key ) >= self::HOURLY_LIMIT ) {
			return Cleo_REST::error( 'cleo_rate_limited', 429, array( 'retry_after' => self::WINDOW ) );
		}
		return true;
	}

	public function before(): array {
		$this->start = Cleo_Site_Settings::read( cleo_store(), $this->key );
		return array( 'value' => $this->start );
	}

	public function write() {
		if ( Cleo_Site_Settings::read( cleo_store(), $this->key ) === $this->value ) {
			return true;
		}
		$this->wrote = true;
		Cleo_Site_Settings::write( cleo_store(), $this->key, $this->value );
		return true;
	}

	public function read_back(): array {
		$now = Cleo_Site_Settings::read( cleo_store(), $this->key );
		if ( null === $this->start && ! $this->wrote ) {
			$this->before();
		}
		$state = 'partial';
		$error = array(
			'code'   => 'cleo_save_failed',
			'reason' => $now === $this->start ? 'not_written' : 'altered',
		);
		if ( $now === $this->value ) {
			$state = $this->wrote ? 'saved' : 'unchanged';
			$error = null;
		}
		return $this->result( $state, $now, $error );
	}

	public function reconcile( array $receipt ): array {
		$now    = Cleo_Site_Settings::read( cleo_store(), $this->key );
		$before = isset( $receipt['before'] ) ? (array) $receipt['before'] : array();
		$state  = 'partial';
		if ( $now === $this->value ) {
			$state = 'saved';
		} elseif ( array_key_exists( 'value', $before ) && $now === $before['value'] ) {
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
		$key    = isset( $target['subtype'] ) && is_string( $target['subtype'] ) ? $target['subtype'] : '';
		$ready  = Cleo_Site_Settings::is_key( $key ) && array_key_exists( 'value', $before ) && array_key_exists( 'value', $after )
			&& self::valid_or_off( $key, $before['value'] ) && self::valid_or_off( $key, $after['value'] );
		if ( ! $ready ) {
			$change           = new self( '', null, null );
			$change->undoable = false;
			return $change;
		}
		$change        = new self( $key, $before['value'], null );
		$change->guard = array( 'value' => $after['value'] );
		return $change;
	}

	private static function valid_or_off( string $key, $value ): bool {
		return null === $value || Cleo_Site_Settings::valid_value( $key, $value );
	}

	private function result( string $state, ?array $now, ?array $error ): array {
		return array(
			'state'         => $state,
			'after'         => array( 'value' => $now ),
			'affected_urls' => Cleo_Site_Settings::affected_urls( $this->key ),
			'error'         => $error,
		);
	}
}
