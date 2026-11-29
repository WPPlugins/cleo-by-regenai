<?php
/**
 * The plugin's tables and its scheduled task, on every blog it runs on.
 *
 * Both are per blog. On a network the activation hook runs on one blog only,
 * so nothing here relies on it: the tables are created by the version check
 * that runs on each blog's first request, and the task is scheduled by the
 * init check on that blog once it has a key. Network deactivation is the one
 * place that has to visit every blog itself.
 *
 * @package Cleo
 */

defined( 'ABSPATH' ) || exit;

class Cleo_Lifecycle {

	/**
	 * Create or upgrade this blog's tables when its stored version is behind.
	 * Cheap otherwise: one read of an autoloaded option.
	 */
	public static function maybe_upgrade_db() {
		if ( get_option( 'cleo_db_version' ) !== CLEO_DB_VERSION ) {
			self::install_tables();
		}
	}

	/** dbDelta both tables on this blog; Cleo_Change_Log records the version last. */
	public static function install_tables() {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		dbDelta(
			Cleo_Queue::create_table_sql(
				$wpdb->prefix . CLEO_QUEUE_TABLE_SUFFIX,
				$wpdb->get_charset_collate()
			)
		);
		Cleo_Change_Log::maybe_install();
	}

	/**
	 * Keep the every-minute task scheduled exactly while this blog has a key.
	 *
	 * Re-adds it when it has gone missing, which happens outside this plugin's
	 * control (a WP-CLI run, another plugin clearing the cron array, a restored
	 * options table) and would otherwise leave rows piling up unsent. Removes it
	 * when there is no key, so a site that never connected, or whose admin
	 * cleared the key, runs nothing in the background.
	 *
	 * @param bool $ready Whether this blog has a site key.
	 */
	public static function sync_schedule( $ready ) {
		$scheduled = (bool) wp_next_scheduled( CLEO_CRON_HOOK );
		if ( $ready && ! $scheduled ) {
			wp_schedule_event( time() + 60, 'cleo_minute', CLEO_CRON_HOOK );
		} elseif ( ! $ready && $scheduled ) {
			wp_clear_scheduled_hook( CLEO_CRON_HOOK );
		}
	}

	/**
	 * Deactivation: clear the task on this blog, and on network deactivation on
	 * every other blog too, running $on_other_blog there as well.
	 *
	 * @param bool          $network_wide  As the deactivation hook passes it.
	 * @param callable|null $on_other_blog Extra per-blog cleanup, run switched to each other blog.
	 */
	public static function deactivate( $network_wide, $on_other_blog = null ) {
		wp_clear_scheduled_hook( CLEO_CRON_HOOK );
		if ( ! $network_wide || ! is_multisite() ) {
			return;
		}
		self::for_each_other_blog(
			function ( $blog_id ) use ( $on_other_blog ) {
				wp_clear_scheduled_hook( CLEO_CRON_HOOK );
				if ( null !== $on_other_blog ) {
					$on_other_blog( $blog_id );
				}
			}
		);
	}

	/**
	 * Run $fn on every blog of the network except the current one, switched to
	 * that blog, in pages of 100.
	 */
	public static function for_each_other_blog( callable $fn ) {
		$current = get_current_blog_id();
		$offset  = 0;
		do {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 100,
					'offset' => $offset,
				)
			);
			foreach ( $ids as $blog_id ) {
				if ( (int) $blog_id === (int) $current ) {
					continue;
				}
				switch_to_blog( (int) $blog_id );
				try {
					$fn( (int) $blog_id );
				} finally {
					restore_current_blog();
				}
			}
			$offset += 100;
		} while ( count( $ids ) === 100 );
	}
}
