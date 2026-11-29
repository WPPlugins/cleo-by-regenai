<?php
/**
 * Uninstall: leave no trace.
 *
 * Two things matter here beyond the obvious cleanup.
 *
 * Nothing is ever written into another plugin's settings. The one cache rule
 * that outlives a request is WP Rocket's: it bakes our crawler names into its
 * config file and .htaccess when asked to rebuild. Deactivation, which always
 * runs before uninstall, asks it to rebuild without them, so this file has no
 * cache-cleanup step.
 *
 * The queue table is dropped. Any rows still in it were never delivered, and
 * keeping an orphaned table in a client's database after they removed the plugin
 * is not ours to do.
 *
 * @package Cleo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Wrapped in a function so nothing leaks into the global scope.
 *
 * At file scope these would be global variables, which Plugin Check flags and
 * which could collide with another plugin's uninstall routine running in the
 * same request.
 *
 * Removes this plugin's own data on one blog. It never touches users,
 * Application Passwords, posts or another plugin's data: WordPress keeps an
 * Application Password after the plugin is gone, and the site owner revokes it
 * on the user's profile page.
 */
function cleo_by_regenai_uninstall_blog() {
	global $wpdb;

	// Table names are built from $wpdb->prefix and literals, never from input,
	// and a table name cannot be a prepared placeholder. cleo_changes is the
	// 1.3.0 table; dropping it here is harmless before it exists.
	foreach ( array( 'cleo_queue', 'cleo_changes' ) as $suffix ) {
		$wpdb->query( "DROP TABLE IF EXISTS `" . esc_sql( $wpdb->prefix . $suffix ) . "`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	$options = array(
		'cleo_secret_key',
		'cleo_api_base',
		'cleo_config',
		'cleo_config_fetched_at',
		'cleo_sender_state',
		'cleo_auth_failed',
		'cleo_coverage',
		'cleo_cache_rocket',
		'cleo_switches',
		// Feature switches, including the 1.7.0 Markdown copies switch. The
		// copies themselves are built on request and leave nothing to remove.
		'cleo_wp_features',
		'cleo_db_version',
		'cleo_llms_copy',
		'cleo_llms_sync',
		'cleo_llms_rules',
		// 1.6.4: the last settings check and the queue's row count.
		'cleo_config_attempt',
		'cleo_queue_rows',
	);

	// SEO fields (1.5.0): the values CLEO stored itself while no SEO plugin was
	// active. Each delete_metadata() call with $delete_all removes one key from
	// every post or term in one statement, so there is no per-object loop to
	// bound. Values CLEO wrote into an SEO plugin's own fields belong to that
	// plugin and stay, and nothing in Code Snippets is touched.
	foreach ( array( 'post', 'term' ) as $type ) {
		foreach ( array( 'title', 'description', 'canonical' ) as $field ) {
			delete_metadata( $type, 0, '_cleo_seo_' . $field, '', true );
		}
	}
	$options[] = 'cleo_seo_home';
	$options[] = 'cleo_seo_canonical_hosts';

	// Site-wide settings (1.6.0): the stored values only. The core options
	// they act on (blog_public, the site icon) and every other plugin's data
	// were never written by CLEO and stay.
	$options[] = 'cleo_site_robots_sitemap';
	$options[] = 'cleo_site_xml_sitemap';
	$options[] = 'cleo_site_canonical_link';
	$options[] = 'cleo_site_favicon';

	foreach ( $options as $option ) {
		delete_option( $option );
	}

	wp_clear_scheduled_hook( 'cleo_flush_queue' );
}

/**
 * Every blog on a network, in pages of 100; just this one on a single site.
 */
function cleo_by_regenai_uninstall() {
	if ( ! is_multisite() ) {
		cleo_by_regenai_uninstall_blog();
		return;
	}
	$offset = 0;
	do {
		$ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 100,
				'offset' => $offset,
			)
		);
		foreach ( $ids as $blog_id ) {
			switch_to_blog( (int) $blog_id );
			cleo_by_regenai_uninstall_blog();
			restore_current_blog();
		}
		$offset += 100;
	} while ( ! empty( $ids ) );
}

cleo_by_regenai_uninstall();
