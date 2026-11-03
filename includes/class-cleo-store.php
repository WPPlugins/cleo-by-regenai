<?php
/**
 * Thin adapter over the WordPress options API.
 *
 * Exists so every other class can be constructed with an injected store and
 * therefore tested with a plain array, without booting WordPress. It is the only
 * place in the plugin that touches get_option/update_option.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Store {

	public function get( $key, $default = null ) {
		$value = get_option( $key, $default );
		return ( false === $value && null !== $default ) ? $default : $value;
	}

	public function set( $key, $value ) {
		// autoload=false: these are read on the cron path and the settings
		// screen, not on every page load, and the config blob is large enough
		// that autoloading it would be a per-request cost for no benefit.
		return update_option( $key, $value, false );
	}

	public function delete( $key ) {
		return delete_option( $key );
	}
}

/**
 * In-memory store used by the test suite.
 */
class Cleo_Array_Store {

	private $data = array();

	public function __construct( array $data = array() ) {
		$this->data = $data;
	}

	public function get( $key, $default = null ) {
		return array_key_exists( $key, $this->data ) ? $this->data[ $key ] : $default;
	}

	public function set( $key, $value ) {
		$this->data[ $key ] = $value;
		return true;
	}

	public function delete( $key ) {
		unset( $this->data[ $key ] );
		return true;
	}

	public function all() {
		return $this->data;
	}
}
