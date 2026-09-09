<?php
/**
 * Versioned crawler state storage and legacy-data compatibility.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'DZCR_Storage', false ) ) {
	/**
	 * Owns the persistent state boundary for one crawler definition at a time.
	 *
	 * The tracker supplies URL and history normalizers so this class can validate both
	 * current and legacy records without depending on the main controller. Every read
	 * returns the current schema, and every write uses a non-autoloaded WordPress option.
	 *
	 * @since 1.0.0
	 */
	final class DZCR_Storage {
		/**
		 * Current shape of each consolidated crawler-state option.
		 *
		 * @since 1.0.0
		 */
		const SCHEMA_VERSION = 2;

		/**
		 * Prefix shared by all per-crawler consolidated options.
		 *
		 * @since 1.0.0
		 */
		const STATE_PREFIX   = '_dzcr_agent_state_';

		/**
		 * Option recording the latest storage schema written on this site.
		 *
		 * @since 1.0.0
		 */
		const SCHEMA_OPTION  = 'dzcr_schema_version';

		/**
		 * Converts untrusted current or legacy history into bounded rows.
		 *
		 * @since 1.0.0
		 * @var callable History normalization callback.
		 */
		private $normalize_history;

		/**
		 * Sanitizes and length-bounds one URL before persistence.
		 *
		 * @since 1.0.0
		 * @var callable URL normalization callback.
		 */
		private $normalize_url;

		/**
		 * Injects controller-owned normalization rules used by all storage paths.
		 *
		 * @since 1.0.0
		 *
		 * @param callable $normalize_history Normalizes and bounds a history array.
		 * @param callable $normalize_url     Sanitizes and bounds one URL.
		 */
		public function __construct( $normalize_history, $normalize_url ) {
			$this->normalize_history = $normalize_history;
			$this->normalize_url     = $normalize_url;
		}

		/**
		 * Builds the option name used to isolate one crawler's state.
		 *
		 * @since 1.0.0
		 *
		 * @param string $key Registry key for a crawler definition.
		 * @return string Sanitized, plugin-owned option name.
		 */
		public function option_name( $key ) {
			return self::STATE_PREFIX . sanitize_key( $key );
		}

		/**
		 * Reads one crawler state and upgrades older representations when necessary.
		 *
		 * This is the single read entry point used by tracking and reporting. Invalid
		 * consolidated data falls back to legacy options, while all failures return a
		 * complete empty state so analytics can never interrupt page delivery.
		 *
		 * @since 1.0.0
		 *
		 * @param string $key Registry key for a crawler definition.
		 * @return array<string,mixed> Normalized state using the current schema.
		 */
		public function get_state( $key ) {
			$key   = sanitize_key( $key );
			$state = get_option( $this->option_name( $key ), null );
			if ( is_array( $state ) && isset( $state['schema'] ) && self::SCHEMA_VERSION === (int) $state['schema'] ) {
				try {
					$normalized = $this->normalize_state( $state );
					if ( $normalized !== $state ) {
						$this->save_state( $key, $normalized );
					}
					return $normalized;
				} catch ( Throwable $error ) {
					// Fall through to legacy sources if the versioned record cannot be read.
				}
			}
			if ( is_array( $state ) && isset( $state['schema'] ) && 1 === (int) $state['schema'] ) {
				try {
					$migrated = $this->migrate_state_with_daily_aggregates( $state );
					$this->save_state( $key, $migrated );
					return $migrated;
				} catch ( Throwable $error ) {
					// Fall through to older storage when a schema-one record is unreadable.
				}
			}

			try {
				$legacy = $this->migrate_state_with_daily_aggregates( $this->legacy_state( $key ) );
				$this->save_state( $key, $legacy );
				return $legacy;
			} catch ( Throwable $error ) {
				// Analytics migration is nonessential and must not break page delivery.
				return $this->empty_state();
			}
		}

		/**
		 * Validates and writes one crawler's complete consolidated state.
		 *
		 * This sequential whole-state boundary does not coordinate overlapping requests.
		 * Concurrent writes for the same crawler may therefore replace one another; callers
		 * treat the resulting analytics as approximate and never block page delivery.
		 *
		 * @since 1.0.0
		 *
		 * @param string              $key   Registry key for a crawler definition.
		 * @param array<string,mixed> $state Candidate state assembled by the tracker.
		 * @return bool Whether a valid option exists after the operation.
		 */
		public function save_state( $key, array $state ) {
			$key = sanitize_key( $key );
			if ( '' === $key ) {
				return false;
			}
			$option_name = $this->option_name( $key );
			$saved = update_option( $option_name, $this->normalize_state( $state ), false );
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
			return $saved || false !== get_option( $option_name, false );
		}

		/**
		 * Supplies the canonical state shape used by new crawlers and error fallbacks.
		 *
		 * @since 1.0.0
		 *
		 * @return array<string,mixed> Empty state using the current schema.
		 */
		private function empty_state() {
			return array(
				'schema'       => self::SCHEMA_VERSION,
				'last_seen'    => '0',
				'last_ua'      => '',
				'last_post_id' => 0,
				'latest'       => array(),
				'history'      => array(),
				'daily'         => array(),
			);
		}

		/**
		 * Normalizes every state field before it crosses the storage boundary.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,mixed> $state Candidate current or migrated state.
		 * @return array<string,mixed> Safe, bounded current-schema state.
		 */
		private function normalize_state( array $state ) {
			$clean                 = $this->empty_state();
			$clean['last_seen']    = isset( $state['last_seen'] ) && is_scalar( $state['last_seen'] ) && is_numeric( $state['last_seen'] ) ? (string) $state['last_seen'] : '0';
			$clean['last_ua']      = isset( $state['last_ua'] ) && is_scalar( $state['last_ua'] ) ? substr( (string) $state['last_ua'], 0, 512 ) : '';
			$clean['last_post_id'] = isset( $state['last_post_id'] ) && is_scalar( $state['last_post_id'] ) ? max( 0, (int) $state['last_post_id'] ) : 0;
			$clean['history']      = call_user_func( $this->normalize_history, isset( $state['history'] ) && is_array( $state['history'] ) ? $state['history'] : array() );
			$clean['daily']         = $this->normalize_daily( isset( $state['daily'] ) && is_array( $state['daily'] ) ? $state['daily'] : array() );

			if ( isset( $state['latest'] ) && is_array( $state['latest'] ) ) {
				$raw_latest_url = isset( $state['latest']['url'] ) && is_scalar( $state['latest']['url'] ) ? (string) $state['latest']['url'] : '';
				$latest_url = '' !== $raw_latest_url
					? call_user_func( $this->normalize_url, $raw_latest_url )
					: '';
				$status = isset( $state['latest']['status'] ) && is_scalar( $state['latest']['status'] ) ? (int) $state['latest']['status'] : 0;
				if ( $status < 100 || $status > 599 ) {
					$status = 0;
				}
				if ( '' !== $latest_url && ! empty( $state['latest']['ts'] ) && is_scalar( $state['latest']['ts'] ) && is_numeric( $state['latest']['ts'] ) ) {
					$clean['latest'] = array(
						'ts'            => (string) $state['latest']['ts'],
						'url'           => $latest_url,
						'ua'            => isset( $state['latest']['ua'] ) && is_scalar( $state['latest']['ua'] ) ? substr( (string) $state['latest']['ua'], 0, 512 ) : '',
						'status'        => $status,
						'excessive'     => ! empty( $state['latest']['excessive'] ) || strlen( $raw_latest_url ) >= 115,
						'post_id'       => isset( $state['latest']['post_id'] ) && is_scalar( $state['latest']['post_id'] ) ? max( 0, (int) $state['latest']['post_id'] ) : 0,
					);
					if ( $status >= 300 && $status < 400 && 304 !== $status ) {
						$raw_redirect = isset( $state['latest']['redirect_url'] ) && is_scalar( $state['latest']['redirect_url'] ) ? (string) $state['latest']['redirect_url'] : '';
						$redirect_url = '' !== $raw_redirect
							? call_user_func( $this->normalize_url, $raw_redirect )
							: '';
						if ( ! empty( $state['latest']['redirect_omitted'] ) ) {
							$clean['latest']['redirect_omitted'] = true;
						} elseif ( '' !== $redirect_url ) {
							$clean['latest']['redirect_url']       = $redirect_url;
							$clean['latest']['redirect_excessive'] = ! empty( $state['latest']['redirect_excessive'] ) || strlen( $raw_redirect ) >= 115;
						}
					}
				}
			}
			return $clean;
		}

		/**
		 * Rebuilds 28-day counters when upgrading state created before schema two.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,mixed> $state Older state containing retained history.
		 * @return array<string,mixed> Current-schema state with reconstructed counters.
		 */
		private function migrate_state_with_daily_aggregates( array $state ) {
			$state['schema']        = self::SCHEMA_VERSION;
			$state['daily']         = array();
			$history                = call_user_func( $this->normalize_history, isset( $state['history'] ) && is_array( $state['history'] ) ? $state['history'] : array() );
			foreach ( $history as $row ) {
				if ( empty( $row['ts'] ) || ! is_numeric( $row['ts'] ) ) {
					continue;
				}
				$date   = wp_date( 'Y-m-d', (int) floor( (float) $row['ts'] ), wp_timezone() );
				$status = isset( $row['status'] ) ? (int) $row['status'] : 0;
				$this->increment_daily_bucket( $state['daily'], $date, $status );
			}
			return $this->normalize_state( $state );
		}

		/**
		 * Increments a daily status bucket while reconstructing historical totals.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,mixed> $daily  Daily buckets, modified in place.
		 * @param string              $date   Site-local date in Y-m-d form.
		 * @param int                 $status HTTP response code, or zero if unknown.
		 */
		private function increment_daily_bucket( array &$daily, $date, $status ) {
			if ( ! isset( $daily[ $date ] ) || ! is_array( $daily[ $date ] ) ) {
				$daily[ $date ] = array( 'total' => 0, 'statuses' => array() );
			}
			$daily[ $date ]['total']++;
			$status_key = $status >= 100 && $status <= 599 ? (string) $status : '0';
			$daily[ $date ]['statuses'][ $status_key ] = isset( $daily[ $date ]['statuses'][ $status_key ] ) ? $daily[ $date ]['statuses'][ $status_key ] + 1 : 1;
		}

		/**
		 * Validates counters and retains today plus the preceding 27 local dates.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,mixed> $daily Candidate daily buckets.
		 * @return array<string,array<string,mixed>> Chronological bounded buckets.
		 */
		private function normalize_daily( array $daily ) {
			$timezone = wp_timezone();
			$today    = new DateTimeImmutable( 'today', $timezone );
			$oldest   = $today->modify( '-27 days' )->format( 'Y-m-d' );
			$newest   = $today->format( 'Y-m-d' );
			$clean    = array();
			foreach ( $daily as $date => $bucket ) {
				$parsed_date = is_string( $date ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $timezone ) : false;
				if ( false === $parsed_date || $parsed_date->format( 'Y-m-d' ) !== $date || $date < $oldest || $date > $newest || ! is_array( $bucket ) ) {
					continue;
				}
				$statuses = array();
				foreach ( isset( $bucket['statuses'] ) && is_array( $bucket['statuses'] ) ? $bucket['statuses'] : array() as $status => $count ) {
					$status_key = (string) $status;
					if ( ( '0' === $status_key || ( preg_match( '/^\d+$/', $status_key ) && (int) $status_key >= 100 && (int) $status_key <= 599 ) ) && is_scalar( $count ) && is_numeric( $count ) && (int) $count > 0 ) {
						$statuses[ $status_key ] = (int) $count;
					}
				}
				$total = array_sum( $statuses );
				if ( $total > 0 ) {
					$clean[ $date ] = array( 'total' => $total, 'statuses' => $statuses );
				}
			}
			ksort( $clean );
			return $clean;
		}

		/**
		 * Reconstructs one state record from pre-consolidation option namespaces.
		 *
		 * Legacy data is read but not deleted here, allowing uninstall and dedicated
		 * migrations to remain the only destructive data-management paths.
		 *
		 * @since 1.0.0
		 *
		 * @param string $key Sanitized crawler registry key.
		 * @return array<string,mixed> State assembled from all available legacy values.
		 */
		private function legacy_state( $key ) {
			$state                 = $this->empty_state();
			$legacy_last_seen      = get_option( '_dzcr_site_last_' . $key, 0 );
			$state['last_seen']    = is_scalar( $legacy_last_seen ) && is_numeric( $legacy_last_seen ) ? (string) $legacy_last_seen : '0';
			$state['last_ua']      = (string) get_option( '_dzcr_lastua_' . $key, '' );
			$legacy_last_post      = get_option( '_dzcr_last_post_' . $key, 0 );
			$state['last_post_id'] = is_scalar( $legacy_last_post ) ? max( 0, (int) $legacy_last_post ) : 0;
			$state['history']      = call_user_func( $this->normalize_history, get_option( '_dzcr_recent_pages_' . $key, array() ) );

			$legacy_latest = get_option( 'dzcr_latest_url_' . $key, array() );
			if ( is_array( $legacy_latest ) && ! empty( $legacy_latest['ts'] ) && is_scalar( $legacy_latest['ts'] ) && is_numeric( $legacy_latest['ts'] ) && ! empty( $legacy_latest['url'] ) && is_scalar( $legacy_latest['url'] ) ) {
				$state['latest'] = array(
					'ts'        => (string) $legacy_latest['ts'],
					'url'       => (string) $legacy_latest['url'],
					'ua'        => isset( $legacy_latest['ua'] ) && is_scalar( $legacy_latest['ua'] ) ? (string) $legacy_latest['ua'] : $state['last_ua'],
					'status'    => 0,
					'excessive' => ! empty( $legacy_latest['url_excessive'] ),
					'post_id'   => 0,
				);
			}

			if ( ! empty( $state['history'][0] ) && (float) $state['history'][0]['ts'] >= (float) ( isset( $state['latest']['ts'] ) ? $state['latest']['ts'] : 0 ) ) {
				$state['latest'] = array(
					'ts'        => (string) $state['history'][0]['ts'],
					'url'       => (string) $state['history'][0]['url'],
					'ua'        => $state['last_ua'],
					'status'    => (int) $state['history'][0]['status'],
					'excessive' => ! empty( $state['history'][0]['excessive'] ),
					'post_id'   => 0,
				);
				if ( ! empty( $state['history'][0]['redirect_omitted'] ) ) {
					$state['latest']['redirect_omitted'] = true;
				} elseif ( ! empty( $state['history'][0]['redirect_url'] ) ) {
					$state['latest']['redirect_url']       = (string) $state['history'][0]['redirect_url'];
					$state['latest']['redirect_excessive'] = ! empty( $state['history'][0]['redirect_excessive'] );
				}
			}

			$post_id = $state['last_post_id'];
			$post_ts = $post_id ? (float) get_post_meta( $post_id, '_dzcr_last_seen_' . $key, true ) : 0;
			if ( $post_ts > (float) ( isset( $state['latest']['ts'] ) ? $state['latest']['ts'] : 0 ) ) {
				$url = call_user_func( $this->normalize_url, (string) get_permalink( $post_id ) );
				if ( '' !== $url ) {
					$state['latest'] = array(
						'ts'        => (string) $post_ts,
						'url'       => $url,
						'ua'        => (string) get_post_meta( $post_id, '_dzcr_lastua_' . $key, true ),
						'status'    => 0,
						'excessive' => false,
						'post_id'   => $post_id,
					);
				}
			}

			return $this->normalize_state( $state );
		}

	}
}
