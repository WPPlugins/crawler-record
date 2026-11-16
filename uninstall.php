<?php
/**
 * Removes all database data created by Crawler Record on single-site and multisite.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Deletes options whose names begin with plugin-owned current or historical prefixes.
 *
 * Prefix discovery is required because crawler IDs and legacy URL hashes form part of
 * option names. Callers provide only fixed plugin namespaces; values are escaped for
 * LIKE queries and each discovered option is removed through the WordPress API.
 *
 * @since 1.0.0
 *
 * @param string[] $prefixes Exact option-name prefixes owned by this plugin.
 */
function dzcr_uninstall_delete_options_by_prefixes( array $prefixes ) {
	global $wpdb;
	foreach ( $prefixes as $prefix ) {
		$like = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) );
		foreach ( is_array( $names ) ? $names : array() as $name ) {
			delete_option( $name );
		}
	}
}

/**
 * Deletes post metadata whose keys begin with plugin-owned prefixes.
 *
 * Metadata keys are discovered in one bounded namespace query, then removed through
 * the WordPress metadata API so persistent object caches are invalidated correctly.
 * The plugin currently owns `_dzcr_last_seen_*` and `_dzcr_lastua_*`; reserving the
 * complete `_dzcr_` namespace also prevents future plugin data from being orphaned.
 *
 * @since 1.0.0
 *
 * @param string[] $prefixes Exact post-meta key prefixes owned by this plugin.
 */
function dzcr_uninstall_delete_post_meta_by_prefixes( array $prefixes ) {
	global $wpdb;
	foreach ( $prefixes as $prefix ) {
		$like = $wpdb->esc_like( $prefix ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s", $like ) );
		foreach ( is_array( $keys ) ? $keys : array() as $key ) {
			delete_post_meta_by_key( $key );
		}
	}
}

/**
 * Removes every current and legacy Crawler Record value for the selected site.
 *
 * Multisite orchestration below switches sites before invoking this function, so all
 * WordPress option and metadata APIs operate against the correct site tables.
 *
 * @since 1.0.0
 */
function dzcr_uninstall_site_data() {
	// Cron events live in WordPress's shared cron option rather than the plugin's
	// option namespace, so they must be removed explicitly before site data is deleted.
	wp_clear_scheduled_hook( 'dzcr_monthly_email_send' );
	wp_clear_scheduled_hook( 'dzcr_monthly_email_retry' );
	wp_clear_scheduled_hook( 'dzcr_data_migration_batch' );

	// These prefixes are reserved exclusively for Crawler Record. Namespace cleanup
	// covers consolidated state, legacy records, settings, migration markers, and both
	// database-backed halves of every historical transient.
	dzcr_uninstall_delete_options_by_prefixes(
		array(
			'_dzcr_',
			'dzcr_',
			'_transient_dzcr_',
			'_transient_timeout_dzcr_',
		)
	);
	dzcr_uninstall_delete_post_meta_by_prefixes( array( '_dzcr_' ) );
}

// WordPress invokes this file once for the network. Process sites in bounded batches
// so large networks do not load every site object into memory at the same time.
if ( is_multisite() ) {
	$dzcr_offset = 0;
	$dzcr_batch_size = 100;
	do {
		$dzcr_site_ids = get_sites( array( 'fields' => 'ids', 'number' => $dzcr_batch_size, 'offset' => $dzcr_offset, 'orderby' => 'id', 'order' => 'ASC' ) );
		foreach ( $dzcr_site_ids as $dzcr_site_id ) {
			switch_to_blog( (int) $dzcr_site_id );
			try {
				dzcr_uninstall_site_data();
			} finally {
				restore_current_blog();
			}
		}
		$dzcr_offset += $dzcr_batch_size;
	} while ( count( $dzcr_site_ids ) === $dzcr_batch_size );
} else {
	dzcr_uninstall_site_data();
}
