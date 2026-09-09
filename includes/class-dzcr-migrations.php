<?php
/**
 * Versioned data corrections for Crawler Record upgrades.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'DZCR_Migrations', false ) ) {
	/**
	 * Coordinates one-time corrections that are separate from storage-schema upgrades.
	 *
	 * Schema conversion happens lazily in DZCR_Storage. This class handles destructive
	 * corrections that must run once per site and records completion independently.
	 *
	 * @since 1.0.0
	 */
	final class DZCR_Migrations {
		/**
		 * Per-site option containing the last completed correction version.
		 *
		 * @since 1.0.0
		 */
		const VERSION_OPTION = 'dzcr_data_migration_version';

		/**
		 * Latest correction version implemented by this release.
		 *
		 * @since 1.0.0
		 */
		const VERSION        = 1;

		/**
		 * Runs outstanding data corrections for the currently selected site.
		 *
		 * @since 1.0.0
		 */
		public static function maybe_run() {
			if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
				return;
			}

			self::remove_robots_only_visit_data();
			update_option( self::VERSION_OPTION, self::VERSION, false );
		}

		/**
		 * Removes records that could only have resulted from robots-only definitions
		 * being evaluated as HTTP user-agent patterns.
		 *
		 * @since 1.0.0
		 */
		private static function remove_robots_only_visit_data() {
			global $wpdb;

			$keys = array( 'google_extended', 'applebot_extended' );
			foreach ( $keys as $key ) {
				foreach (
					array(
						'_dzcr_agent_state_' . $key,
						'_dzcr_site_last_' . $key,
						'_dzcr_last_post_' . $key,
						'dzcr_latest_url_' . $key,
						'_dzcr_recent_pages_' . $key,
						'_dzcr_lastua_' . $key,
					) as $option_name
				) {
					delete_option( $option_name );
				}

				$prefixes = array(
					'_dzcr_url_last_' . $key . '_',
					'_transient_dzcr_seen_' . $key . '_',
					'_transient_timeout_dzcr_seen_' . $key . '_',
				);
				foreach ( $prefixes as $prefix ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$names = $wpdb->get_col(
						$wpdb->prepare(
							"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
							$wpdb->esc_like( $prefix ) . '%'
						)
					);
					foreach ( is_array( $names ) ? $names : array() as $name ) {
						delete_option( $name );
					}
				}

				delete_post_meta_by_key( '_dzcr_last_seen_' . $key );
				delete_post_meta_by_key( '_dzcr_lastua_' . $key );
			}
		}
	}
}
