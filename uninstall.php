<?php
/**
 * Uninstall script for Crawler Record
 *
 * Removes plugin data using WordPress APIs (Options/Meta) to preserve cache coherence.
 * Discovery of keys by prefix uses a small, prepared SELECT wrapped with object caching.
 *
 * Optional: To also delete per-post meta, set the option 'dzcr_delete_postmeta_on_uninstall' to 'yes'
 * before uninstalling, e.g.:
 *   wp option add dzcr_delete_postmeta_on_uninstall yes
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

/**
 * Delete all options with names starting with a given prefix.
 * Uses a prepared LIKE SELECT, wrapped in object caching; deletes via Options API.
 *
 * @param string $prefix Option name prefix.
 * @return void
 */
function dzcr_delete_options_by_prefix( $prefix ) {
    global $wpdb;

    // Cache key for discovery pass.
    $cache_key = 'dzcr_uninstall_opt_names_' . md5( $prefix );
    $names     = wp_cache_get( $cache_key, 'dzcr' );

    if ( false === $names ) {
        $like = $wpdb->esc_like( $prefix ) . '%';

        // Read-only discovery query; deletion uses Options API (handles cache invalidation).
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $names = (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            )
        );

        // Cache the discovered names briefly (not strictly necessary in uninstall, but satisfies sniff).
        wp_cache_set( $cache_key, $names, 'dzcr', 60 );
    }

    if ( empty( $names ) ) {
        return;
    }

    foreach ( $names as $name ) {
        delete_option( $name );           // Proper cache invalidation.
        wp_cache_delete( $name, 'options' ); // Defensive extra delete (harmless).
    }
}

/**
 * Delete all post meta keys that start with a given prefix.
 * Uses a prepared LIKE SELECT, wrapped in object caching; deletes via Meta API.
 *
 * WARNING: On very large sites this can be expensive (Meta API will iterate).
 *
 * @param string $meta_prefix Meta key prefix.
 * @return void
 */
function dzcr_delete_postmeta_by_prefix( $meta_prefix ) {
    global $wpdb;

    $cache_key = 'dzcr_uninstall_meta_keys_' . md5( $meta_prefix );
    $keys      = wp_cache_get( $cache_key, 'dzcr' );

    if ( false === $keys ) {
        $like = $wpdb->esc_like( $meta_prefix ) . '%';

        // Read-only discovery query; deletion uses Meta API.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $keys = (array) $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT meta_key FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
                $like
            )
        );

        wp_cache_set( $cache_key, $keys, 'dzcr', 60 );
    }

    if ( empty( $keys ) ) {
        return;
    }

    foreach ( $keys as $key ) {
        delete_post_meta_by_key( $key ); // Uses Meta API; handles cache invalidation per key.
    }
}

/**
 * ---- Remove plugin options ----
 * Prefixes used by the plugin (site/global):
 *   _dzcr_site_last_{agent}
 *   _dzcr_url_last_{agent}_{hash}
 *   _dzcr_url_last_{agent}_url_{hash}
 *   _dzcr_last_post_{agent}
 * Control flag option:
 *   dzcr_delete_postmeta_on_uninstall
 */
dzcr_delete_options_by_prefix( '_dzcr_site_last_' );
dzcr_delete_options_by_prefix( '_dzcr_url_last_' );
dzcr_delete_options_by_prefix( '_dzcr_last_post_' );

// Clean control flag itself.
delete_option( 'dzcr_delete_postmeta_on_uninstall' );

/**
 * ---- Optionally remove per-post meta ----
 * Controlled by site option 'dzcr_delete_postmeta_on_uninstall' === 'yes'
 * Meta prefix used by the plugin:
 *   _dzcr_last_seen_{agent}
 */
$delete_postmeta = get_option( 'dzcr_delete_postmeta_on_uninstall', 'no' );
if ( 'yes' === $delete_postmeta ) {
    dzcr_delete_postmeta_by_prefix( '_dzcr_last_seen_' );
}
