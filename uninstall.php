<?php
/**
 * Uninstall: leave no trace.
 *
 * Two things matter here beyond the obvious cleanup.
 *
 * The cache exclusion rules are added through runtime filters rather than
 * written into another plugin's stored options, so removing this plugin removes
 * them automatically — there is nothing left behind in someone's caching
 * configuration to confuse whoever debugs it next. That was a deliberate design
 * choice, made for exactly this reason, and it is why this file has no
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
 */
function cleo_by_regenai_uninstall() {
	global $wpdb;

	$table = $wpdb->prefix . 'cleo_queue';
	// The table name is built from $wpdb->prefix and a literal, never from
	// input, and a table name cannot be a prepared placeholder.
	$wpdb->query( "DROP TABLE IF EXISTS `" . esc_sql( $table ) . "`" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

	$options = array(
		'cleo_secret_key',
		'cleo_api_base',
		'cleo_config',
		'cleo_config_fetched_at',
		'cleo_sender_state',
		'cleo_auth_failed',
		'cleo_coverage',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	$timestamp = wp_next_scheduled( 'cleo_flush_queue' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'cleo_flush_queue' );
	}
}

cleo_by_regenai_uninstall();
