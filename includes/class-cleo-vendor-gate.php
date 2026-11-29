<?php
/**
 * Whether CLEO may work through another plugin (Elementor, an SEO plugin) at
 * the version the site runs.
 *
 * Three checks, each of which can only say no:
 *
 * - Bounds. A floor (the oldest version run through the integration harness)
 *   and, where the vendor numbers its releases by semantic major, a ceiling at
 *   the next major. Yoast's first number is a release counter (28.9, then
 *   29.0 two weeks later), so it has a floor only.
 * - API. Every vendor class, method and function CLEO calls must exist. A
 *   vendor that renames one is refused before a write starts, not halfway.
 * - Server refusals. CLEO can name vendor versions to refuse, in the config
 *   this plugin already polls (`refused_versions`, Cleo_Config). The list can
 *   only refuse. It never turns a feature or a switch on, so it keeps the
 *   WordPress.org rule that nothing remote enables functionality.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Vendor_Gate {

	/**
	 * Test seam: id => list of [from, below|null]. Null reads the live list
	 * from the polled config.
	 *
	 * @var array|null
	 */
	public static $refusals = null;

	/** Whether $version is at least $min and, when $below is set, below it. */
	public static function in_bounds( ?string $version, string $min, ?string $below ): bool {
		return null !== $version
			&& version_compare( $version, $min, '>=' )
			&& ( null === $below || version_compare( $version, $below, '<' ) );
	}

	/** Whether CLEO's server has asked this site to refuse $id at $version. */
	public static function refused( string $id, ?string $version ): bool {
		if ( null === $version ) {
			return false;
		}
		$all = null !== self::$refusals ? self::$refusals : self::live_refusals();
		if ( ! isset( $all[ $id ] ) ) {
			return false;
		}
		foreach ( $all[ $id ] as $range ) {
			if ( self::in_bounds( $version, $range[0], $range[1] ) ) {
				return true;
			}
		}
		return false;
	}

	/** The polled list. An unreadable config refuses nothing beyond the plugin's own checks. */
	private static function live_refusals(): array {
		if ( ! function_exists( 'cleo_config' ) ) {
			return array();
		}
		try {
			return cleo_config()->refused_versions();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * The names in $names that do not exist: `fn()` is a function,
	 * `Class::method` a method (inherited ones count), anything else a class.
	 * Classes may autoload: some vendors load theirs on first use.
	 *
	 * @param string[] $names
	 * @return string[]
	 */
	public static function missing( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			if ( '()' === substr( $name, -2 ) ) {
				$ok = function_exists( substr( $name, 0, -2 ) );
			} elseif ( false !== strpos( $name, '::' ) ) {
				list( $class, $method ) = explode( '::', $name, 2 );
				$ok                     = class_exists( $class ) && method_exists( $class, $method );
			} else {
				$ok = class_exists( $name );
			}
			if ( ! $ok ) {
				$out[] = $name;
			}
		}
		return $out;
	}
}
