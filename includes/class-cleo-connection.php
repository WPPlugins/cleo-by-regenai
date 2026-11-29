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
	 * @return array[] Each: user_id, display_name, name, last_used (int|null), read_only.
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
				$meta    = isset( $item['uuid'] ) ? get_user_meta( (int) $id, '_' . $item['uuid'] . '_rest_api_permissions', true ) : '';
				$found[] = array(
					'user_id'      => (int) $id,
					'display_name' => (string) $user->display_name,
					'name'         => isset( $item['name'] ) ? (string) $item['name'] : '',
					'last_used'    => empty( $item['last_used'] ) ? null : (int) $item['last_used'],
					'read_only'    => self::is_read_only( $meta, $item ),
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
	 * The security plugins whose own setting is blocking Application Passwords
	 * right now, in SECURITY_PLUGINS order. Installed is not enough.
	 *
	 * @param array $facts Plugin key => whether its setting blocks.
	 * @return string[]
	 */
	public static function responsible( array $facts ): array {
		$out = array();
		foreach ( self::SECURITY_PLUGINS as $key ) {
			if ( ! empty( $facts[ $key ] ) ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Kadence Security limits Application Passwords to chosen user groups, and
	 * only while its two-factor module is on. It is the cause when the site
	 * allows them but this user is refused.
	 */
	public static function kadence_blocks( bool $two_factor_on, bool $site_allows, bool $user_allowed ): bool {
		return $two_factor_on && $site_allows && ! $user_allowed;
	}

	/**
	 * Whether Kadence Security marked an Application Password read-only: its
	 * user meta says 'read', or (before Kadence copied it there) the item does.
	 *
	 * @param mixed $meta The `_{uuid}_rest_api_permissions` user meta.
	 * @param array $item The stored Application Password.
	 */
	public static function is_read_only( $meta, array $item ): bool {
		if ( is_string( $meta ) && '' !== $meta ) {
			return 'read' === $meta;
		}
		return isset( $item['rest_api_permissions'] ) && 'read' === $item['rest_api_permissions'];
	}

	/** Read each plugin's own setting in the running site. Call only after plugins_loaded. */
	public static function detect_responsible(): array {
		$facts = array();
		try {
			$facts['wordfence'] = defined( 'WORDFENCE_VERSION' ) && class_exists( 'wfConfig', false )
				&& (bool) wfConfig::get( 'loginSec_disableApplicationPasswords', false );
		} catch ( \Throwable $e ) {
			$facts['wordfence'] = false;
		}
		try {
			$facts['solid_security'] = class_exists( 'ITSEC_Modules', false ) && self::kadence_blocks(
				(bool) ITSEC_Modules::is_active( 'two-factor' ),
				wp_is_application_passwords_available(),
				wp_is_application_passwords_available_for_user( wp_get_current_user() )
			);
		} catch ( \Throwable $e ) {
			$facts['solid_security'] = false;
		}
		$hostinger          = get_option( 'hostinger_tools' );
		$facts['hostinger'] = defined( 'HOSTINGER_WORDPRESS_PLUGIN_VERSION' ) && is_array( $hostinger ) && ! empty( $hostinger['disable_authentication_password'] );
		return self::responsible( $facts );
	}

	/** The core checks, run for the signed-in user. */
	public static function current_blockers(): array {
		return self::blockers(
			wp_is_application_passwords_supported(),
			wp_is_application_passwords_available(),
			wp_is_application_passwords_available_for_user( wp_get_current_user() )
		);
	}

	/**
	 * True while core's "Application Password Created" email is hooked on
	 * password creation (WordPress 7.2 and later). Connecting CLEO usually adds
	 * two passwords, so the Connection panel warns about the emails while this
	 * holds. It cannot see the wp_send_application_password_created_email
	 * filter (that needs the user and the new password), which is why the
	 * panel's copy says "unless ... turned those emails off".
	 */
	public static function creation_emails_on(): bool {
		return false !== has_action( 'wp_create_application_password', 'wp_application_password_created_notification' );
	}

	/** Link to the connect page on CLEO for this site. A plain link, no request. */
	public static function connect_url(): string {
		return add_query_arg( 'site', rawurlencode( home_url() ), CLEO_APP_CONNECT_URL );
	}
}
