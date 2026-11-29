<?php
/**
 * Applies the stored site-wide settings on the front end (1.6.0).
 *
 * Every callback reads its stored value, re-checks the blocking conflicts on
 * this request (a plugin activated later wins at once and CLEO's value goes
 * dormant) and acts through a core hook. None reads a switch, the connection
 * or a CLEO plan, and none prints markup, buffers output, sends a header,
 * writes an option or makes an HTTP request. The canonical and icon links are
 * core's own printers, put back on wp_head only when nothing has hooked them.
 *
 * The decisions are static functions of the stored value and an environment
 * array, so they run without WordPress.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Site_Settings_Render {

	/**
	 * After every SEO plugin's robots filter (Rank Math 10, All in One SEO
	 * 10000, Yoast 99999) and CLEO's own legacy snippet (20), so this sees the
	 * final output and adds a line only when none is there.
	 */
	const ROBOTS_PRIORITY = 100001;

	/**
	 * Before the legacy snippets check has_action() at priority 9 (canonical)
	 * and 99 (icon), so during a move they see core's printer hooked and stay
	 * silent. WordPress runs a callback added for a later priority of the hook
	 * that is running.
	 */
	const HEAD_PRIORITY = 1;

	/**
	 * After the default 10: the setting exists to switch core's sitemaps back on
	 * after a theme or snippet answered false there. Sitemap and SEO plugins are
	 * stepped around by their conflict tokens instead, and a filter after 20
	 * still wins.
	 */
	const SITEMAPS_PRIORITY = 20;

	public static function register(): void {
		add_filter( 'robots_txt', array( __CLASS__, 'filter_robots' ), self::ROBOTS_PRIORITY, 2 );
		add_filter( 'wp_sitemaps_enabled', array( __CLASS__, 'filter_sitemaps' ), self::SITEMAPS_PRIORITY );
		add_action( 'wp_head', array( __CLASS__, 'hook_canonical' ), self::HEAD_PRIORITY );
		add_action( 'wp_head', array( __CLASS__, 'hook_icon' ), self::HEAD_PRIORITY );
	}

	// -------------------------------------------------------------------------
	// Decisions
	// -------------------------------------------------------------------------

	/**
	 * robots.txt with one Sitemap line added, or exactly as given.
	 *
	 * `$public` is the option string ('0' or '1') before WordPress 6.8 and a
	 * boolean from 6.8, so it is compared with empty(), never with '0' ===.
	 *
	 * @param mixed      $output robots.txt so far.
	 * @param mixed      $public Whether the site is public.
	 * @param array|null $value  The stored robots_sitemap value.
	 * @param array      $env    Facts from Cleo_Site_Settings::env_for().
	 * @param string     $home   The home URL for the sitemap address.
	 * @return mixed
	 */
	public static function robots( $output, $public, ?array $value, array $env, string $home ) {
		if ( null === $value || ! is_string( $output ) || empty( $public ) ) {
			return $output;
		}
		if ( array() !== Cleo_Site_Settings::blocking( 'robots_sitemap', $env ) || 1 === preg_match( '/^\s*sitemap\s*:/im', $output ) ) {
			return $output;
		}
		$url = esc_url_raw( rtrim( $home, '/' ) . '/' . $value['sitemap_path'] );
		if ( '' === $url ) {
			return $output;
		}
		// D1: every existing line stays, blank ones included; only a missing final newline is added.
		$base = '' === $output || "\n" === substr( $output, -1 ) ? $output : $output . "\n";
		return $base . 'Sitemap: ' . $url . "\n";
	}

	/**
	 * What wp_sitemaps_enabled answers. True only for a stored value with no
	 * SEO or sitemap plugin and a public site; otherwise exactly what it was
	 * given, so a detected sitemap or SEO plugin's false stands. It runs at
	 * SITEMAPS_PRIORITY, so a filter after it still wins.
	 *
	 * @param mixed      $enabled The value so far.
	 * @param array|null $value   The stored xml_sitemap value.
	 * @param array      $env     Facts from Cleo_Site_Settings::env_for().
	 * @return mixed
	 */
	public static function sitemaps_enabled( $enabled, ?array $value, array $env ) {
		if ( null === $value || array() !== Cleo_Site_Settings::blocking( 'xml_sitemap', $env ) || ! empty( $env['discouraged'] ) ) {
			return $enabled;
		}
		return true;
	}

	/** Whether core's canonical printer should be put back on wp_head. */
	public static function wants_canonical( ?array $value, array $env, bool $hooked ): bool {
		return null !== $value && ! $hooked && array() === Cleo_Site_Settings::blocking( 'canonical_link', $env );
	}

	/** Whether core's site icon printer should be put back on wp_head. */
	public static function wants_icon( ?array $value, array $env, bool $hooked ): bool {
		return null !== $value && ! $hooked && ! empty( $env['site_icon'] );
	}

	// -------------------------------------------------------------------------
	// Hook callbacks
	// -------------------------------------------------------------------------

	/**
	 * @param mixed $output robots.txt so far.
	 * @param mixed $public Whether the site is public.
	 * @return mixed
	 */
	public static function filter_robots( $output, $public = true ) {
		$out = cleo_safely(
			function () use ( $output, $public ) {
				$value = Cleo_Site_Settings::read( cleo_store(), 'robots_sitemap' );
				if ( null === $value ) {
					return $output;
				}
				return self::robots( $output, $public, $value, Cleo_Site_Settings::env_for( 'robots_sitemap' ), home_url() );
			}
		);
		return null === $out ? $output : $out;
	}

	/**
	 * @param mixed $enabled The value so far.
	 * @return mixed
	 */
	public static function filter_sitemaps( $enabled ) {
		$out = cleo_safely(
			function () use ( $enabled ) {
				$value = Cleo_Site_Settings::read( cleo_store(), 'xml_sitemap' );
				if ( null === $value ) {
					return $enabled;
				}
				return self::sitemaps_enabled( $enabled, $value, Cleo_Site_Settings::env_for( 'xml_sitemap' ) );
			}
		);
		return null === $out ? $enabled : $out;
	}

	/** On wp_head: hook core's rel_canonical when a theme or plugin unhooked it and no SEO plugin is active. */
	public static function hook_canonical(): void {
		cleo_safely(
			function () {
				$value = Cleo_Site_Settings::read( cleo_store(), 'canonical_link' );
				if ( null !== $value && self::wants_canonical( $value, Cleo_Site_Settings::env_for( 'canonical_link' ), false !== has_action( 'wp_head', 'rel_canonical' ) ) ) {
					add_action( 'wp_head', 'rel_canonical', 10 );
				}
			}
		);
	}

	/** On wp_head: hook core's wp_site_icon when it is unhooked and an icon is chosen. */
	public static function hook_icon(): void {
		cleo_safely(
			function () {
				$value = Cleo_Site_Settings::read( cleo_store(), 'favicon' );
				if ( null !== $value && self::wants_icon( $value, Cleo_Site_Settings::env_for( 'favicon' ), false !== has_action( 'wp_head', 'wp_site_icon' ) ) ) {
					add_action( 'wp_head', 'wp_site_icon', 99 );
				}
			}
		);
	}
}
