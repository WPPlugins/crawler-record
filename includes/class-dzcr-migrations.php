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
		const VERSION        = 4;

		/** Non-autoloaded cursor for bounded post-metadata migration batches. */
		const PROGRESS_OPTION = 'dzcr_data_migration_progress';

		/** Non-autoloaded short-lived lock preventing concurrent migration batches. */
		const LOCK_OPTION = 'dzcr_data_migration_lock';

		/** Maximum affected posts processed for one crawler identity in a request. */
		const POST_BATCH_SIZE = 100;

		/** Maximum crawler-identity batches processed by one maintenance request. */
		const MAX_BATCHES_PER_RUN = 2;

		/**
		 * Runs a bounded, mutually exclusive correction pass for the current site.
		 *
		 * Lightweight historical corrections complete immediately. Post-metadata
		 * consolidation advances through a non-autoloaded cursor so one administrator
		 * or cron request never loads an unbounded result set.
		 *
		 * @since 1.0.0
		 *
		 * @return bool Whether every current correction is complete.
		 */
		public static function maybe_run() {
			$current = (int) get_option( self::VERSION_OPTION, 0 );
			if ( $current >= self::VERSION ) {
				return true;
			}

			if ( ! self::acquire_lock() ) {
				return false;
			}

			try {
				$current = (int) get_option( self::VERSION_OPTION, 0 );
				if ( $current < 1 ) {
					self::remove_robots_only_visit_data();
					update_option( self::VERSION_OPTION, 1, true );
					$current = 1;
				}
				if ( $current < 2 ) {
					self::autoload_request_flags();
					update_option( self::VERSION_OPTION, 2, true );
					$current = 2;
				}

				$batches = 0;
				while ( $current < self::VERSION && $batches < self::MAX_BATCHES_PER_RUN ) {
					$next_version = $current + 1;
					if ( 3 === $next_version ) {
						$target  = 'bingbot';
						$sources = array( 'bingbot_mobile', 'bingbot_desktop' );
					} elseif ( 4 === $next_version ) {
						$target  = 'googlebot_rare';
						$sources = array( 'googlebot_legacy', 'googlebot_legacy_mozilla' );
					} else {
						return false;
					}

					if ( ! self::consolidate_agent_state( $target, $sources ) ) {
						return false;
					}
					$batch_complete = self::consolidate_agent_post_meta( $target, $sources, $next_version );
					++$batches;
					if ( true !== $batch_complete ) {
						return false;
					}

					update_option( self::VERSION_OPTION, $next_version, true );
					delete_option( self::PROGRESS_OPTION );
					$current = $next_version;
				}

				return $current >= self::VERSION;
			} finally {
				delete_option( self::LOCK_OPTION );
			}
		}

		/** Acquires a recoverable five-minute migration lock. */
		private static function acquire_lock() {
			$expires = (int) get_option( self::LOCK_OPTION, 0 );
			if ( $expires > 0 && $expires < time() ) {
				delete_option( self::LOCK_OPTION );
			}
			return add_option( self::LOCK_OPTION, time() + 5 * MINUTE_IN_SECONDS, '', false );
		}

		/**
		 * Consolidates retired crawler records under one documented identity.
		 *
		 * Existing source options and metadata remain available for legacy readers.
		 * Missing or incomplete canonical state is replaced, while a complete state with
		 * newer activity is preserved. Exactly two source keys are accepted, and neither
		 * may be the canonical key.
		 * Completion is withheld unless every required canonical state write can be read back.
		 *
		 * @since 1.2.0
		 *
		 * @param string   $target_key  Canonical crawler key.
		 * @param string[] $source_keys Retired crawler keys to combine.
		 * @return bool Whether the canonical state is complete and readable.
		 */
		private static function consolidate_agent_state( $target_key, array $source_keys ) {
			if ( 2 !== count( $source_keys ) || in_array( $target_key, $source_keys, true ) ) {
				return false;
			}
			$target_name = DZCR_Storage::STATE_PREFIX . $target_key;
			$states      = array();
			foreach ( $source_keys as $key ) {
				$state = get_option( DZCR_Storage::STATE_PREFIX . $key, null );
				if ( ! is_array( $state ) ) {
					$state = self::legacy_agent_state( $key );
				}
				if ( empty( $state['daily'] ) && ! empty( $state['history'] ) && is_array( $state['history'] ) ) {
					$state['daily'] = self::daily_from_history( $state['history'] );
				}
				if ( self::state_has_activity( $state ) ) {
					$states[] = $state;
				}
			}
			if ( ! empty( $states ) ) {
				$expected = self::merge_states( $states );
				$current  = get_option( $target_name, null );
				if ( ! self::state_covers( $current, $expected ) ) {
					update_option( $target_name, $expected, false );
					if ( $expected !== get_option( $target_name, null ) ) {
						return false;
					}
				}
			}

			return true;
		}

		/**
		 * Confirms an existing canonical state preserves every legacy aggregate.
		 *
		 * A newer canonical visit may have displaced the oldest retained history row.
		 * Missing rows are accepted only when a full retained history contains rows at
		 * least as new; daily counters must still cover every legacy status count.
		 *
		 * @since 1.2.0
		 *
		 * @param mixed               $current  Candidate canonical state.
		 * @param array<string,mixed> $expected Expected legacy merge.
		 * @return bool Whether the canonical state demonstrably preserves the legacy data.
		 */
		private static function state_covers( $current, array $expected ) {
			if ( ! is_array( $current ) || DZCR_Storage::SCHEMA_VERSION !== (int) ( $current['schema'] ?? 0 ) ) {
				return false;
			}
			$current_seen  = isset( $current['last_seen'] ) && is_scalar( $current['last_seen'] ) && is_numeric( $current['last_seen'] ) ? (float) $current['last_seen'] : 0.0;
			$expected_seen = isset( $expected['last_seen'] ) && is_scalar( $expected['last_seen'] ) && is_numeric( $expected['last_seen'] ) ? (float) $expected['last_seen'] : 0.0;
			if ( $current_seen < $expected_seen ) {
				return false;
			}
			$expected_latest_ts = isset( $expected['latest']['ts'] ) && is_scalar( $expected['latest']['ts'] ) && is_numeric( $expected['latest']['ts'] ) ? (float) $expected['latest']['ts'] : 0.0;
			$current_latest_ts  = isset( $current['latest']['ts'] ) && is_scalar( $current['latest']['ts'] ) && is_numeric( $current['latest']['ts'] ) ? (float) $current['latest']['ts'] : 0.0;
			if ( $current_latest_ts < $expected_latest_ts ) {
				return false;
			}
			if ( $current_latest_ts === $expected_latest_ts && ! self::row_covers( isset( $current['latest'] ) ? $current['latest'] : array(), isset( $expected['latest'] ) ? $expected['latest'] : array() ) ) {
				return false;
			}
			foreach ( isset( $expected['daily'] ) && is_array( $expected['daily'] ) ? $expected['daily'] : array() as $date => $bucket ) {
				foreach ( isset( $bucket['statuses'] ) && is_array( $bucket['statuses'] ) ? $bucket['statuses'] : array() as $status => $count ) {
					$current_count = isset( $current['daily'][ $date ]['statuses'][ $status ] ) && is_scalar( $current['daily'][ $date ]['statuses'][ $status ] ) ? (int) $current['daily'][ $date ]['statuses'][ $status ] : 0;
					if ( $current_count < (int) $count ) {
						return false;
					}
				}
			}
			if ( $current_seen === $expected_seen ) {
				$expected_ua = isset( $expected['last_ua'] ) && is_scalar( $expected['last_ua'] ) ? (string) $expected['last_ua'] : '';
				$current_ua  = isset( $current['last_ua'] ) && is_scalar( $current['last_ua'] ) ? (string) $current['last_ua'] : '';
				if ( $expected_ua !== $current_ua || (int) ( $current['last_post_id'] ?? 0 ) !== (int) ( $expected['last_post_id'] ?? 0 ) ) {
					return false;
				}
			}
			$current_history = isset( $current['history'] ) && is_array( $current['history'] ) ? $current['history'] : array();
			foreach ( isset( $expected['history'] ) && is_array( $expected['history'] ) ? $expected['history'] : array() as $expected_row ) {
				$covered = false;
				foreach ( $current_history as $current_row ) {
					if ( self::row_covers( $current_row, $expected_row ) ) {
						$covered = true;
						break;
					}
				}
				if ( ! $covered && ! self::history_demonstrates_eviction( $current_history, $expected_row ) ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Checks that one retained diagnostic contains every field from a legacy row.
		 *
		 * @since 1.2.0
		 *
		 * @param mixed $current  Candidate canonical row.
		 * @param mixed $expected Expected legacy row.
		 * @return bool Whether the expected diagnostic fields are preserved.
		 */
		private static function row_covers( $current, $expected ) {
			if ( ! is_array( $current ) || ! is_array( $expected ) ) {
				return empty( $expected );
			}
			foreach ( $expected as $key => $value ) {
				if ( ! array_key_exists( $key, $current ) || $current[ $key ] !== $value ) {
					return false;
				}
			}
			return true;
		}

		/**
		 * Confirms a missing legacy row was displaced by a full set of newer rows.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int,mixed> $current_history Current bounded history.
		 * @param mixed            $expected_row   Missing legacy row.
		 * @return bool Whether normal bounded retention explains the missing row.
		 */
		private static function history_demonstrates_eviction( array $current_history, $expected_row ) {
			if ( ! is_array( $expected_row ) || ! isset( $expected_row['ts'] ) || ! is_numeric( $expected_row['ts'] ) || count( $current_history ) < self::history_limit() ) {
				return false;
			}
			$oldest_current = null;
			foreach ( $current_history as $row ) {
				if ( ! is_array( $row ) || ! isset( $row['ts'] ) || ! is_numeric( $row['ts'] ) ) {
					return false;
				}
				$timestamp      = (float) $row['ts'];
				$oldest_current = null === $oldest_current ? $timestamp : min( $oldest_current, $timestamp );
			}
			return null !== $oldest_current && $oldest_current >= (float) $expected_row['ts'];
		}

		/**
		 * Returns the same validated retained-history bound used by the controller.
		 *
		 * @since 1.2.0
		 *
		 * @return int Maximum detailed rows retained for one crawler.
		 */
		private static function history_limit() {
			try {
				$limit = apply_filters( 'dzcr_recent_pages_limit', 50 );
			} catch ( Throwable $error ) {
				$limit = 50;
			}
			$limit = is_scalar( $limit ) && is_numeric( $limit ) ? (int) $limit : 50;
			return max( 1, min( 500, $limit ) );
		}

		/**
		 * Reconstructs legacy fields needed for crawler-key consolidation.
		 *
		 * @since 1.2.0
		 *
		 * @param string $key Legacy crawler key.
		 * @return array<string,mixed> Untrusted legacy state for later normalization.
		 */
		private static function legacy_agent_state( $key ) {
			$last_seen = get_option( '_dzcr_site_last_' . $key, 0 );
			$last_ua   = get_option( '_dzcr_lastua_' . $key, '' );
			$last_post = get_option( '_dzcr_last_post_' . $key, 0 );
			$history   = get_option( '_dzcr_recent_pages_' . $key, array() );
			$legacy_latest = get_option( 'dzcr_latest_url_' . $key, array() );
			$latest = array();
			if ( is_array( $legacy_latest ) && ! empty( $legacy_latest['ts'] ) && ! empty( $legacy_latest['url'] ) ) {
				$latest = array(
					'ts'        => $legacy_latest['ts'],
					'url'       => $legacy_latest['url'],
					'ua'        => is_scalar( $last_ua ) ? (string) $last_ua : '',
					'status'    => 0,
					'excessive' => ! empty( $legacy_latest['url_excessive'] ),
					'post_id'   => 0,
				);
			}

			return array(
				'schema'       => DZCR_Storage::SCHEMA_VERSION,
				'last_seen'    => is_scalar( $last_seen ) ? (string) $last_seen : '0',
				'last_ua'      => is_scalar( $last_ua ) ? (string) $last_ua : '',
				'last_post_id' => is_scalar( $last_post ) ? (int) $last_post : 0,
				'latest'       => $latest,
				'history'      => is_array( $history ) ? $history : array(),
				'daily'        => is_array( $history ) ? self::daily_from_history( $history ) : array(),
			);
		}

		/**
		 * Reconstructs bounded daily counters from retained legacy crawler history.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int,mixed> $history Candidate retained visits.
		 * @return array<string,array<string,mixed>> Site-local daily status counts.
		 */
		private static function daily_from_history( array $history ) {
			$daily = array();
			foreach ( $history as $row ) {
				if ( ! is_array( $row ) || empty( $row['ts'] ) || ! is_scalar( $row['ts'] ) || ! is_numeric( $row['ts'] ) ) {
					continue;
				}
				$date       = wp_date( 'Y-m-d', (int) floor( (float) $row['ts'] ), wp_timezone() );
				$status     = isset( $row['status'] ) && is_scalar( $row['status'] ) ? (int) $row['status'] : 0;
				$status_key = $status >= 100 && $status <= 599 ? (string) $status : '0';
				if ( ! isset( $daily[ $date ] ) ) {
					$daily[ $date ] = array( 'total' => 0, 'statuses' => array() );
				}
				$daily[ $date ]['total']++;
				$daily[ $date ]['statuses'][ $status_key ] = isset( $daily[ $date ]['statuses'][ $status_key ] ) ? $daily[ $date ]['statuses'][ $status_key ] + 1 : 1;
			}
			return $daily;
		}

		/**
		 * Reports whether one current or legacy state contains crawler activity.
		 *
		 * @since 1.2.0
		 *
		 * @param array<string,mixed> $state Candidate crawler state.
		 * @return bool Whether the state has data worth preserving.
		 */
		private static function state_has_activity( array $state ) {
			return ! empty( $state['history'] ) || ! empty( $state['latest'] ) || ( isset( $state['last_seen'] ) && is_scalar( $state['last_seen'] ) && (float) $state['last_seen'] > 0 ) || ! empty( $state['daily'] );
		}

		/**
		 * Merges retired crawler states without discarding retained diagnostics.
		 *
		 * The storage service performs the final URL, history, and counter validation on
		 * first read. This migration only combines known state fields and orders history
		 * so the normal bounded-history pass retains the newest observations.
		 *
		 * @since 1.2.0
		 *
		 * @param array<int,array<string,mixed>> $states Source states.
		 * @return array<string,mixed> Combined canonical crawler state.
		 */
		private static function merge_states( array $states ) {
			$merged = array(
				'schema'       => DZCR_Storage::SCHEMA_VERSION,
				'last_seen'    => '0',
				'last_ua'      => '',
				'last_post_id' => 0,
				'latest'       => array(),
				'history'      => array(),
				'daily'        => array(),
			);

			foreach ( $states as $state ) {
				$last_seen = isset( $state['last_seen'] ) && is_scalar( $state['last_seen'] ) && is_numeric( $state['last_seen'] ) ? (float) $state['last_seen'] : 0.0;
				if ( $last_seen > (float) $merged['last_seen'] ) {
					$merged['last_seen']    = (string) $state['last_seen'];
					$merged['last_ua']      = isset( $state['last_ua'] ) && is_scalar( $state['last_ua'] ) ? (string) $state['last_ua'] : '';
					$merged['last_post_id'] = isset( $state['last_post_id'] ) && is_scalar( $state['last_post_id'] ) ? (int) $state['last_post_id'] : 0;
				}

				$latest_ts = isset( $state['latest']['ts'] ) && is_scalar( $state['latest']['ts'] ) && is_numeric( $state['latest']['ts'] ) ? (float) $state['latest']['ts'] : 0.0;
				$merged_latest_ts = isset( $merged['latest']['ts'] ) && is_scalar( $merged['latest']['ts'] ) && is_numeric( $merged['latest']['ts'] ) ? (float) $merged['latest']['ts'] : 0.0;
				if ( $latest_ts > $merged_latest_ts ) {
					$merged['latest'] = $state['latest'];
				}

				if ( isset( $state['history'] ) && is_array( $state['history'] ) ) {
					$merged['history'] = array_merge( $merged['history'], $state['history'] );
				}
				foreach ( isset( $state['daily'] ) && is_array( $state['daily'] ) ? $state['daily'] : array() as $date => $bucket ) {
					if ( ! is_string( $date ) || ! is_array( $bucket ) ) {
						continue;
					}
					if ( ! isset( $merged['daily'][ $date ] ) ) {
						$merged['daily'][ $date ] = array( 'total' => 0, 'statuses' => array() );
					}
					foreach ( isset( $bucket['statuses'] ) && is_array( $bucket['statuses'] ) ? $bucket['statuses'] : array() as $status => $count ) {
						if ( is_scalar( $count ) && is_numeric( $count ) && (int) $count > 0 ) {
							$status_key = (string) $status;
							$merged['daily'][ $date ]['statuses'][ $status_key ] = isset( $merged['daily'][ $date ]['statuses'][ $status_key ] ) ? $merged['daily'][ $date ]['statuses'][ $status_key ] + (int) $count : (int) $count;
						}
					}
					$merged['daily'][ $date ]['total'] = array_sum( $merged['daily'][ $date ]['statuses'] );
				}
			}

			usort(
				$merged['history'],
				static function ( $left, $right ) {
					$left_ts  = is_array( $left ) && isset( $left['ts'] ) && is_scalar( $left['ts'] ) && is_numeric( $left['ts'] ) ? (float) $left['ts'] : 0.0;
					$right_ts = is_array( $right ) && isset( $right['ts'] ) && is_scalar( $right['ts'] ) && is_numeric( $right['ts'] ) ? (float) $right['ts'] : 0.0;
					return $right_ts <=> $left_ts;
				}
			);
			$merged['history'] = array_slice( $merged['history'], 0, self::history_limit() );
			return $merged;
		}

		/**
		 * Copies a bounded batch of retired per-post observations to one canonical key.
		 *
		 * The cursor advances by affected post ID rather than raw metadata rows, keeping
		 * all timestamp and user-agent values for a post in the same repeat-safe batch.
		 *
		 * @since 1.2.0
		 *
		 * @param string   $target_key       Canonical crawler key.
		 * @param string[] $source_keys      Retired crawler keys to combine.
		 * @param int      $migration_version Version owning this cursor.
		 * @return bool Whether the identity's post metadata is fully consolidated.
		 */
		private static function consolidate_agent_post_meta( $target_key, array $source_keys, $migration_version ) {
			global $wpdb;

			if ( 2 !== count( $source_keys ) || in_array( $target_key, $source_keys, true ) ) {
				return false;
			}

			$seen_keys = array();
			$ua_keys   = array();
			$key_map   = array();
			foreach ( $source_keys as $source_key ) {
				$seen_key             = '_dzcr_last_seen_' . $source_key;
				$ua_key               = '_dzcr_lastua_' . $source_key;
				$seen_keys[]          = $seen_key;
				$ua_keys[]            = $ua_key;
				$key_map[ $seen_key ] = $source_key;
				$key_map[ $ua_key ]   = $source_key;
			}
			$all_keys = array_merge( $seen_keys, $ua_keys );
			$progress = get_option( self::PROGRESS_OPTION, array() );
			$cursor   = is_array( $progress )
				&& (int) ( $progress['version'] ?? 0 ) === (int) $migration_version
				&& ( $progress['target'] ?? '' ) === $target_key
				&& is_numeric( $progress['cursor'] ?? null )
				? max( 0, (int) $progress['cursor'] )
				: 0;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Exact-key discovery is bounded to one migration batch.
			$post_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE post_id > %d AND meta_key IN ( %s, %s, %s, %s ) ORDER BY post_id ASC LIMIT %d",
					$cursor,
					$all_keys[0],
					$all_keys[1],
					$all_keys[2],
					$all_keys[3],
					self::POST_BATCH_SIZE
				)
			);
			if ( ! is_array( $post_ids ) ) {
				return false;
			}
			$post_ids = array_values( array_filter( array_map( 'intval', $post_ids ) ) );
			if ( empty( $post_ids ) ) {
				delete_option( self::PROGRESS_OPTION );
				return true;
			}

			$last_post_id = max( $post_ids );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The cursor bounds this exact-key read to the discovered post batch.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id > %d AND post_id <= %d AND meta_key IN ( %s, %s, %s, %s ) ORDER BY post_id ASC, meta_id ASC",
					$cursor,
					$last_post_id,
					$all_keys[0],
					$all_keys[1],
					$all_keys[2],
					$all_keys[3]
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				return false;
			}

			$posts = array();
			foreach ( $rows as $row ) {
				$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
				$key     = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
				if ( $post_id < 1 || ! isset( $key_map[ $key ] ) ) {
					continue;
				}
				$variant = $key_map[ $key ];
				if ( in_array( $key, $seen_keys, true ) ) {
					$posts[ $post_id ][ $variant ]['seen'] = isset( $row['meta_value'] ) && is_numeric( $row['meta_value'] ) ? (float) $row['meta_value'] : 0.0;
				} elseif ( in_array( $key, $ua_keys, true ) ) {
					$posts[ $post_id ][ $variant ]['ua'] = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
				}
			}

			foreach ( $posts as $post_id => $variants ) {
				$newest = array( 'seen' => 0.0, 'ua' => '' );
				foreach ( $variants as $variant ) {
					if ( isset( $variant['seen'] ) && (float) $variant['seen'] > $newest['seen'] ) {
						$newest = array( 'seen' => (float) $variant['seen'], 'ua' => isset( $variant['ua'] ) ? (string) $variant['ua'] : '' );
					}
				}
				$current_seen = (float) get_post_meta( $post_id, '_dzcr_last_seen_' . $target_key, true );
				$current_ua   = (string) get_post_meta( $post_id, '_dzcr_lastua_' . $target_key, true );
				if ( $newest['seen'] > $current_seen ) {
					update_post_meta( $post_id, '_dzcr_last_seen_' . $target_key, (string) $newest['seen'] );
					update_post_meta( $post_id, '_dzcr_lastua_' . $target_key, $newest['ua'] );
				} elseif ( $newest['seen'] === $current_seen && $newest['ua'] !== $current_ua ) {
					update_post_meta( $post_id, '_dzcr_lastua_' . $target_key, $newest['ua'] );
				}

				$stored_seen = (float) get_post_meta( $post_id, '_dzcr_last_seen_' . $target_key, true );
				$stored_ua   = (string) get_post_meta( $post_id, '_dzcr_lastua_' . $target_key, true );
				if ( $newest['seen'] > $stored_seen || ( $newest['seen'] === $stored_seen && $newest['ua'] !== $stored_ua ) ) {
					return false;
				}
			}

			if ( count( $post_ids ) < self::POST_BATCH_SIZE ) {
				delete_option( self::PROGRESS_OPTION );
				return true;
			}
			if ( ! add_option( self::PROGRESS_OPTION, array( 'version' => (int) $migration_version, 'target' => $target_key, 'cursor' => $last_post_id ), '', false ) ) {
				update_option( self::PROGRESS_OPTION, array( 'version' => (int) $migration_version, 'target' => $target_key, 'cursor' => $last_post_id ), false );
			}
			return false;
		}

		/**
		 * Moves small request-frequency flags into WordPress's normal autoload cache.
		 *
		 * Existing option values remain unchanged. Direct SQL is required because
		 * update_option() cannot change only the autoload field.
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
