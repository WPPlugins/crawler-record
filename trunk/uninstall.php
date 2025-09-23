<?php
/**
 * Uninstall cleanup for Crawler Record.
 *
 * Removes plugin options created with the dzcr_ prefix.
 * Optionally (disabled by default) purges per-post meta keys.
 *
 * @package CrawlerRecord
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

global $wpdb;

/**
 * Delete all options that start with the given prefixes.
 *
 * @param string[] $prefixes Array of option-name prefixes to remove.
 * @return void
 */
function dzcr_uninstall_delete_options_by_prefixes( array $prefixes ) {
    global $wpdb;

    foreach ( $prefixes as $prefix ) {
        // Build a LIKE pattern safely.
        $like = $wpdb->esc_like( $prefix ) . '%';

        // Fetch matching option names, then delete via delete_option() for proper caching hooks.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $option_names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            )
        );

        if ( $option_names && is_array( $option_names ) ) {
            foreach ( $option_names as $name ) {
                delete_option( $name );
            }
        }
    }
}

// 1) Remove all known dzcr_* option groups created by the plugin.
dzcr_uninstall_delete_options_by_prefixes(
    array(
        // Sitewide "last seen" timestamps per agent.
        'dzcr_site_last_',

        // Per-URL "last seen" timestamps per agent (hash-suffixed).
        'dzcr_url_last_',

        // Companions saved for per-URL records (url_*, ua_*).
        'dzcr_url_last_', // covered by the same prefix; kept explicitly for clarity.

        // Last post ID per agent (used to resolve sitewide latest visit efficiently).
        'dzcr_lastpost_',
    )
);

// 2) Remove any known discrete options (if you introduced settings later).
$discrete_options = array(
    'dzcr_settings',       // reserved for future settings array.
    'dzcr_agents_custom',  // reserved if you ever allow custom agent configs.
);

foreach ( $discrete_options as $opt ) {
    delete_option( $opt );
}

// 3) Optional: purge post meta set by the plugin (disabled by default).
// Enable by defining DZCR_PURGE_POSTMETA true in wp-config.php OR using the filter below.
$purge_postmeta = ( defined( 'DZCR_PURGE_POSTMETA' ) && DZCR_PURGE_POSTMETA )
    || apply_filters( 'dzcr_uninstall_purge_postmeta', false );

if ( $purge_postmeta ) {
    // Delete meta keys written per post:
    //  - _dzcr_last_seen_{agent}
    //  - _dzcr_lastua_{agent}
    // Done with a direct DELETE for performance; guarded by the opt-in flag above.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->postmeta}
             WHERE meta_key LIKE %s
                OR meta_key LIKE %s",
            $wpdb->esc_like( '_dzcr_last_seen_' ) . '%',
            $wpdb->esc_like( '_dzcr_lastua_' ) . '%'
        )
    );
}
