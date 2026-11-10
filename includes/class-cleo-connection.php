<?php
/**
 * Connection facts for the wp-admin Connection panel.
 *
 * CLEO connects with a core Application Password. This class only looks at
 * what core already stores (and what core's availability functions say); it
 * keeps no data of its own, makes no request, and never changes another
 * plugin or a filter.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Connection {

	/** Security plugins with a hint on the panel (Cleo_Settings::security_hint()), in display order. */
	const SECURITY_PLUGINS = array( 'wordfence', 'solid_security', 'hostinger' );

	/** Keep only the Application Passwords CLEO created. */
	public static function filter_cleo_items( array $items ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['app_id'] ) && CLEO_APP_ID === $item['app_id'] ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * The get_users() query for find(): only users whose stored Application
	 * Passwords mention CLEO's app id, so a site with many Application Password
	 * users cannot push CLEO's out of the result. filter_cleo_items() still
	 * checks each item exactly.
	 */
	public static function finder_query(): array {
		return array(
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin-only lookup on the settings page.
			'meta_query' => array(
				array(
					'key'     => '_application_passwords', // WP_Application_Passwords::USERMETA_KEY_APPLICATION_PASSWORDS.
					'value'   => CLEO_APP_ID,
					'compare' => 'LIKE',
				),
			),
			'fields'     => 'ID',
			'number'     => 50,
		);
	}

	/**
	 * Where WordPress's own Revoke button for this user's Application Passwords
	 * is. Empty when the viewer cannot edit that user (on multisite, a site admin
	 * looking at another site's user), so the panel shows no dead link.
	 */
	public static function revoke_url( int $user_id ): string {
		$link = (string) get_edit_user_link( $user_id );
		return '' === $link ? '' : $link . '#application-passwords-section';
	}

	/**
	 * CLEO's Application Passwords on this blog.
	 *
	 * @return array[] Each: user_id, display_name, name, last_used (int|null).
	 */
	public static function find(): array {
		if ( ! class_exists( 'WP_Application_Passwords' ) ) {
			return array();
		}
		$ids   = get_users( self::finder_query() );
		$found = array();
		foreach ( $ids as $id ) {
			$user = get_userdata( (int) $id );
			if ( ! $user ) {
				continue;
			}
			foreach ( self::filter_cleo_items( WP_Application_Passwords::get_user_application_passwords( (int) $id ) ) as $item ) {
				$found[] = array(
					'user_id'      => (int) $id,
					'display_name' => (string) $user->display_name,
					'name'         => isset( $item['name'] ) ? (string) $item['name'] : '',
					'last_used'    => empty( $item['last_used'] ) ? null : (int) $item['last_used'],
				);
			}
		}
		return $found;
	}

	/**
	 * What blocks connecting, from the three core checks.
	 *
	 * Core's checks are nested: without HTTPS the site-wide check fails too, and
	 * a site-wide "off" makes the per-user check fail too. Only the outermost
	 * cause is reported, so the message names the thing to fix.
	 *
	 * @return string[] Empty, or one of: not_supported, not_available, not_for_user.
	 */
	public static function blockers( bool $supported, bool $available, bool $for_user ): array {
		if ( ! $supported ) {
			return array( 'not_supported' );
		}
		if ( ! $available ) {
			return array( 'not_available' );
		}
		return $for_user ? array() : array( 'not_for_user' );
	}

	/**
	 * Security plugins known to switch Application Passwords off, detected by a
	 * runtime constant or class. Call only after plugins_loaded.
	 *
	 * @return string[] Any of: wordfence, solid_security, hostinger.
	 */
	public static function security_plugins( array $present ): array {
		$out = array();
		foreach ( self::SECURITY_PLUGINS as $key ) {
			if ( ! empty( $present[ $key ] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/** Detect the plugins above in the running site. */
	public static function detect_security_plugins(): array {
		return self::security_plugins(
			array(
				'wordfence'      => defined( 'WORDFENCE_VERSION' ),
				'solid_security' => class_exists( 'ITSEC_Core' ),
				'hostinger'      => defined( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ),
			)
		);
	}

	/** The core checks, run for the signed-in user. */
	public static function current_blockers(): array {
		return self::blockers(
			wp_is_application_passwords_supported(),
			wp_is_application_passwords_available(),
			wp_is_application_passwords_available_for_user( wp_get_current_user() )
		);
	}

	/** Link to the connect page on CLEO for this site. A plain link, no request. */
	public static function connect_url(): string {
		return add_query_arg( 'site', rawurlencode( home_url() ), CLEO_APP_CONNECT_URL );
	}
}
