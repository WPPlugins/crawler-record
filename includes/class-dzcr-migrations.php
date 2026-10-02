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
	 * Coordinates one-time site corrections that are separate from storage-schema upgrades.
	 *
	 * Schema conversion happens lazily in DZCR_Storage. This class handles versioned
	 * data and option-metadata corrections once per site and records their completion.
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
		const VERSION        = 2;

		/**
		 * Runs outstanding data corrections for the currently selected site.
		 *
		 * @since 1.0.0
		 */
		public static function maybe_run() {
			$current = (int) get_option( self::VERSION_OPTION, 0 );
			if ( $current >= self::VERSION ) {
				return;
			}

			if ( $current < 1 ) {
				self::remove_robots_only_visit_data();
			}
			if ( $current < 2 ) {
				self::autoload_request_flags();
			}
			update_option( self::VERSION_OPTION, self::VERSION, true );
		}

		/**
		 * Moves small request-frequency flags into WordPress's normal autoload cache.
		 *
		 * Existing option values remain unchanged. Direct SQL is required for WordPress
		 * 6.0 compatibility because update_option() cannot change only the autoload field.
		 *
		 * @since 1.1.0
		 */
		private static function autoload_request_flags() {
			global $wpdb;

			$names = array( self::VERSION_OPTION, DZCR_Storage::SCHEMA_OPTION, 'dzcr_first_activity_at' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time option metadata migration; caches are cleared immediately below.
			$wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->options} SET autoload = 'yes' WHERE option_name IN ( %s, %s, %s )",
					$names[0],
					$names[1],
					$names[2]
				)
			);
			foreach ( $names as $name ) {
				wp_cache_delete( $name, 'options' );
			}
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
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
