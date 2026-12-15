<?php
/**
 * Site-local consent, scheduling and transport for optional monthly reports.
 *
 * @package CrawlerRecord
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Keeps email failures and subscription state separate from crawler recording. */
class DZCR_Monthly_Email {
	const SETTINGS = 'dzcr_monthly_email_settings';
	const EVENT = 'dzcr_monthly_email_send';
	const RETRY = 'dzcr_monthly_email_retry';
	const SLUG = 'dzcr-crawler-record-settings';
	/** @var callable Core-owned normalized dashboard input provider. */
	private $provider;
	/** @var string WordPress hook suffix for the Settings submenu. */
	private $admin_hook = '';
	/** @var array<string,array{user_id:int,blog_id:int}> User changes awaiting final-state reconciliation. */
	private $queued_user_changes = array();
	/** @var bool Whether this request has registered the deferred user-change callback. */
	private $user_reconcile_registered = false;

	/**
	 * Registers event-driven handlers without reading email state on ordinary requests.
	 *
	 * Schedule reconciliation is limited to configuration, account, membership, and
	 * delivery events. Role changes are deferred until shutdown because WordPress can
	 * emit intermediate remove/add hooks before a compound role update is complete.
	 *
	 * @param callable $provider       Returns aggregates and current crawler states.
	 * @param bool     $register_hooks Whether to attach direct WordPress hooks. Lazy
	 *                                 event proxies disable registration and invoke the
	 *                                 applicable method once for their current event.
	 */
	public function __construct( $provider, $register_hooks = true ) {
		$this->provider = $provider;
		if ( ! $register_hooks ) {
			return;
		}
		add_action( 'admin_menu', array( $this, 'menu' ), 20 );
		add_action( 'admin_post_dzcr_email_settings', array( $this, 'save' ) );
		add_action( 'admin_post_dzcr_email_token', array( $this, 'token_page' ) );
		add_action( 'admin_post_nopriv_dzcr_email_token', array( $this, 'token_page' ) );
		add_action( self::EVENT, array( $this, 'monthly' ) );
		add_action( self::RETRY, array( $this, 'retry' ) );
		add_action( 'update_option_timezone_string', array( $this, 'timezone_changed' ) );
		add_action( 'update_option_gmt_offset', array( $this, 'timezone_changed' ) );
		add_action( 'add_option_timezone_string', array( $this, 'timezone_changed' ) );
		add_action( 'add_option_gmt_offset', array( $this, 'timezone_changed' ) );
		add_action( 'profile_update', array( $this, 'user_changed' ) );
		add_action( 'set_user_role', array( $this, 'user_changed' ) );
		add_action( 'add_user_role', array( $this, 'user_changed' ) );
		add_action( 'remove_user_role', array( $this, 'user_changed' ) );
		add_action( 'added_user_meta', array( $this, 'user_capabilities_changed' ), 10, 3 );
		add_action( 'updated_user_meta', array( $this, 'user_capabilities_changed' ), 10, 3 );
		add_action( 'deleted_user_meta', array( $this, 'user_capabilities_changed' ), 10, 3 );
		add_action( 'delete_user', array( $this, 'user_changed' ) );
		add_action( 'wpmu_delete_user', array( $this, 'user_changed' ) );
		add_action( 'make_spam_user', array( $this, 'user_changed' ) );
		add_action( 'make_ham_user', array( $this, 'user_changed' ) );
		add_action( 'make_delete_user', array( $this, 'user_changed' ) );
		add_action( 'make_undelete_user', array( $this, 'user_changed' ) );
		add_action( 'remove_user_from_blog', array( $this, 'user_removed_from_blog' ), 10, 2 );
	}

	/** Reconciles the current site after its effective timezone changes. */
	public function timezone_changed() {
		$this->reconcile();
	}

	/**
	 * Queues each affected site after an account or role change.
	 *
	 * Multisite account fields are shared, so a changed email or capability can
	 * invalidate consent on more than the site where the update originated.
	 *
	 * @param int $user_id Changed WordPress user ID.
	 */
	public function user_changed( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id < 1 ) {
			return;
		}

		$site_ids = array( get_current_blog_id() );
		if ( is_multisite() ) {
			$sites = get_blogs_of_user( $user_id, true );
			foreach ( is_array( $sites ) ? array_keys( $sites ) : array() as $site_id ) {
				$site_ids[] = (int) $site_id;
			}
		}
		foreach ( array_unique( array_map( 'intval', $site_ids ) ) as $site_id ) {
			$this->queue_user_change( $user_id, $site_id );
		}
	}

	/**
	 * Queues direct per-user capability changes not expressed through role hooks.
	 *
	 * @param int|int[] $meta_id  Changed user-meta row identifier or identifiers.
	 * @param int       $user_id  Changed WordPress user ID.
	 * @param string    $meta_key Changed user-meta key.
	 */
	public function user_capabilities_changed( $meta_id, $user_id, $meta_key ) {
		global $wpdb;
		if ( is_string( $meta_key ) && ( $wpdb->get_blog_prefix() . 'capabilities' ) === $meta_key ) {
			$this->queue_user_change( (int) $user_id, get_current_blog_id() );
		}
	}

	/**
	 * Queues the site whose membership was removed, even after it disappears from
	 * get_blogs_of_user().
	 *
	 * @param int $user_id Removed WordPress user ID.
	 * @param int $blog_id Site that lost the user.
	 */
	public function user_removed_from_blog( $user_id, $blog_id ) {
		$this->queue_user_change( (int) $user_id, (int) $blog_id );
	}

	/**
	 * Defers eligibility checks until WordPress has completed compound user changes.
	 *
	 * @param int $user_id Changed WordPress user ID.
	 * @param int $blog_id Site whose consent may be invalid.
	 */
	private function queue_user_change( $user_id, $blog_id ) {
		if ( $user_id < 1 || $blog_id < 1 ) {
			return;
		}
		$key = $blog_id . ':' . $user_id;
		$this->queued_user_changes[ $key ] = array( 'user_id' => $user_id, 'blog_id' => $blog_id );
		if ( ! $this->user_reconcile_registered ) {
			$this->user_reconcile_registered = true;
			add_action( 'shutdown', array( $this, 'reconcile_user_changes' ), PHP_INT_MAX );
		}
	}

	/**
	 * Reconciles only sites where the changed user has stored subscription state.
	 *
	 * Sites are always restored after multisite switching. Inactive per-site plugin
	 * installations are ignored so an account change cannot recreate their cron jobs.
	 */
	public function reconcile_user_changes() {
		$changes = $this->queued_user_changes;
		$this->queued_user_changes = array();
		$this->user_reconcile_registered = false;
		remove_action( 'shutdown', array( $this, 'reconcile_user_changes' ), PHP_INT_MAX );

		$users_by_blog = array();
		foreach ( $changes as $change ) {
			$blog_id = (int) $change['blog_id'];
			$users_by_blog[ $blog_id ][ (int) $change['user_id'] ] = true;
		}

		foreach ( $users_by_blog as $blog_id => $user_ids ) {
			$blog_id  = (int) $blog_id;
			$switched = is_multisite() && $blog_id !== get_current_blog_id();
			if ( $switched && ! get_site( $blog_id ) ) {
				continue;
			}
			if ( $switched ) {
				switch_to_blog( $blog_id );
			}
			try {
				if ( $switched && ! $this->plugin_active_for_current_site() ) {
					continue;
				}
				$settings = $this->settings();
				if ( array_intersect_key( $settings['users'], $user_ids ) ) {
					$this->reconcile();
				}
			} finally {
				if ( $switched ) {
					restore_current_blog();
				}
			}
		}
	}

	/** Returns whether Crawler Record is active for the currently selected site. */
	private function plugin_active_for_current_site() {
		$basename = plugin_basename( dirname( __DIR__ ) . '/crawler-record.php' );
		$network  = is_multisite() ? get_site_option( 'active_sitewide_plugins', array() ) : array();
		if ( is_array( $network ) && isset( $network[ $basename ] ) ) {
			return true;
		}
		$active = get_option( 'active_plugins', array() );
		return is_array( $active ) && in_array( $basename, $active, true );
	}

	/** Returns the Settings section URL for dashboard navigation. */
	public static function settings_url() {
		return admin_url( 'admin.php?page=' . self::SLUG . '#monthly-email-reports' );
	}

	/**
	 * Registers Settings after the core parent menu exists.
	 *
	 * WordPress derives submenu callback hooks from the registered parent title;
	 * registering early gives the callback a different hook from page dispatch.
	 */
	public function menu() {
		$hook = add_submenu_page( DZCR_ADMIN_SLUG, __( 'Settings', 'crawler-record' ), __( 'Settings', 'crawler-record' ), 'manage_options', self::SLUG, array( $this, 'page' ) );
		$this->admin_hook = is_string( $hook ) ? $hook : '';
	}

	/** Returns the registered Settings hook so the core asset loader can scope its CSS. */
	public function admin_hook() {
		return $this->admin_hook;
	}

	/**
	 * Validates active account status, membership, and capability at the current site,
	 * never by role name.
	 *
	 * @param int $id WordPress user ID.
	 * @return WP_User|false Eligible account or false.
	 */
	public function eligible( $id ) {
		$user = get_userdata( (int) $id );
		$active = $user && ( ! is_multisite() || ( empty( $user->spam ) && empty( $user->deleted ) && is_user_member_of_blog( $user->ID, get_current_blog_id() ) ) );
		return $active && user_can( $user, 'manage_options' ) && is_email( $user->user_email ) ? $user : false;
	}

	/** Returns validated subscriptions from the WordPress option cache. */
	public function settings() {
		return self::normalize_settings( get_option( self::SETTINGS, array() ) );
	}

	/** Validates persisted consent fields, including subscription-specific invite outcomes. */
	private static function normalize_settings( $raw ) {
		$raw = is_array( $raw ) ? $raw : array();
		$result = array( 'users' => array() );
		foreach ( ( isset( $raw['users'] ) && is_array( $raw['users'] ) ? $raw['users'] : array() ) as $id => $row ) {
			if ( ! is_array( $row ) || ! ctype_digit( (string) $id ) || (int) $id < 1 || ! isset( $row['email'], $row['hash'], $row['state'] ) || ! is_string( $row['email'] ) || ! is_string( $row['hash'] ) || ! preg_match( '/^[a-f0-9]{64}$/D', $row['hash'] ) || ! in_array( $row['state'], array( 'pending', 'confirmed' ), true ) ) {
				continue;
			}
			$result['users'][ (int) $id ] = array( 'email' => sanitize_email( $row['email'] ), 'hash' => $row['hash'], 'state' => $row['state'], 'expires' => is_numeric( $row['expires'] ?? null ) ? max( 0, (int) $row['expires'] ) : 0, 'invited' => is_numeric( $row['invited'] ?? null ) ? max( 0, (int) $row['invited'] ) : 0, 'invitation' => in_array( $row['invitation'] ?? '', array( 'accepted', 'failed' ), true ) ? $row['invitation'] : '' );
		}
		return $result;
	}

	/**
	 * Applies consent changes against fresh database state using compare-and-swap.
	 *
	 * All subscription writers use this boundary, so a concurrent removal cannot
	 * be resurrected by an old confirmation or reconciliation read. The callback
	 * must be repeat-safe: conflicts are retried up to five times without side effects.
	 *
	 * @param callable $change Receives current normalized settings; returns new settings or false.
	 * @return bool Whether the requested change was committed.
	 */
	private function change_settings( $change ) {
		global $wpdb;
		for ( $try = 0; $try < 5; ++$try ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap requires fresh database state rather than a potentially stale option-cache value.
			$stored = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::SETTINGS ) );
			$current = self::normalize_settings( null === $stored ? array() : maybe_unserialize( $stored ) );
			$next = call_user_func( $change, $current );
			if ( false === $next ) {
				return false;
			}
			$next = self::normalize_settings( $next );
			if ( null === $stored ) {
				if ( add_option( self::SETTINGS, $next, '', false ) ) {
					return true;
				}
			} elseif ( maybe_serialize( $next ) === $stored ) {
				return true;
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The conditional update is the atomic compare-and-swap boundary; option caches are cleared after success.
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = %s", maybe_serialize( $next ), self::SETTINGS, $stored ) );
				if ( 1 === $updated ) {
					wp_cache_delete( self::SETTINGS, 'options' );
					wp_cache_delete( 'alloptions', 'options' );
					wp_cache_delete( 'notoptions', 'options' );
					return true;
				}
			}
		}
		return false;
	}

	/** Saves small options without adding autoloaded state. */
	public static function put( $name, $value ) {
		if ( ! add_option( $name, $value, '', false ) ) {
			update_option( $name, $value, false );
		}
	}

	/**
	 * Removes invalid subscriptions and reconciles one first-of-month noon event.
	 * Confirmed recipients alone control scheduling; legacy enable flags are discarded.
	 * Email changes remove consent rather than automatically inviting a new address.
	 */
	public function reconcile() {
		$this->change_settings( function ( $s ) {
			$seen = array();
			foreach ( $s['users'] as $id => $row ) {
				$user = $this->eligible( $id );
				$email = $user ? strtolower( $user->user_email ) : '';
				if ( ! $user || $email !== strtolower( $row['email'] ) || isset( $seen[ $email ] ) ) {
					unset( $s['users'][ $id ] );
					continue;
				}
				$seen[ $email ] = true;
			}
			return $s;
		} );
		$s = $this->settings();
		$confirmed = in_array( 'confirmed', array_column( $s['users'], 'state' ), true );
		if ( ! $confirmed ) {
			self::clear_events();
			return;
		}
		$zone = wp_timezone()->getName();
		if ( get_option( 'dzcr_monthly_email_timezone' ) !== $zone ) {
			wp_clear_scheduled_hook( self::EVENT );
			self::put( 'dzcr_monthly_email_timezone', $zone );
		}
		$scheduled       = wp_next_scheduled( self::EVENT );
		$scheduled_local = $scheduled ? ( new DateTimeImmutable( '@' . $scheduled ) )->setTimezone( wp_timezone() ) : null;
		if ( $scheduled_local && ( '1' !== $scheduled_local->format( 'j' ) || '12:00' !== $scheduled_local->format( 'H:i' ) ) ) {
			wp_clear_scheduled_hook( self::EVENT );
			$scheduled = false;
		}
		if ( ! $scheduled ) {
			$now       = new DateTimeImmutable( 'now', wp_timezone() );
			$this_month = $now->modify( 'first day of this month' )->setTime( 12, 0 );
			$next      = ( $now < $this_month ? $this_month : $now->modify( 'first day of next month' )->setTime( 12, 0 ) )->getTimestamp();
			wp_schedule_single_event( $next, self::EVENT );
		}
	}

	/** Clears events and retry payloads without removing subscription consent. */
	public static function clear_events() {
		wp_clear_scheduled_hook( self::EVENT );
		wp_clear_scheduled_hook( self::RETRY );
		delete_option( 'dzcr_monthly_email_retry_payload' );
	}

	/** Renders concise recipient management without nested forms or JavaScript. */
	public function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to change these settings.', 'crawler-record' ), '', array( 'response' => 403 ) );
		}
		$s = $this->settings();
		echo '<div class="wrap"><h1>' . esc_html__( 'Crawler Record Settings', 'crawler-record' ) . '</h1><section id="monthly-email-reports"><h2>' . esc_html__( 'Monthly Email Reports', 'crawler-record' ) . '</h2>';
		$notices = array( 'saved' => __( 'Recipients saved.', 'crawler-record' ), 'invited' => __( 'Check your inbox and spam/junk folder to confirm.', 'crawler-record' ), 'failed' => __( 'Some invitations could not be sent. Check the recipient statuses and email configuration.', 'crawler-record' ), 'limited' => __( 'Some invitations could not be sent yet. Check recipient statuses and try again.', 'crawler-record' ), 'invalid' => __( 'Choose eligible report recipients.', 'crawler-record' ), 'incomplete' => __( 'The recipient list was incomplete. No changes were saved.', 'crawler-record' ), 'https' => __( 'Configure HTTPS for WordPress administration before sending invitations.', 'crawler-record' ), 'conflict' => __( 'Recipients changed while saving. Please try again.', 'crawler-record' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status supplied by this page's post-action redirect; the allowlist below controls output.
		$notice = isset( $_GET['dzcr_notice'] ) && is_string( $_GET['dzcr_notice'] ) ? sanitize_key( wp_unslash( $_GET['dzcr_notice'] ) ) : '';
		if ( isset( $notices[ $notice ] ) ) {
			echo '<div class="notice ' . esc_attr( in_array( $notice, array( 'saved', 'invited' ), true ) ? 'notice-success' : 'notice-warning' ) . '"><p role="status">' . esc_html( $notices[ $notice ] ) . '</p></div>';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status supplied by this page's post-action redirect.
		$invited = isset( $_GET['dzcr_invited'] ) && is_string( $_GET['dzcr_invited'] ) ? sanitize_key( wp_unslash( $_GET['dzcr_invited'] ) ) : '';
		if ( 'invited' !== $notice && '1' === $invited ) {
			echo '<div class="notice notice-success"><p role="status">' . esc_html__( 'Check your inbox and spam/junk folder to confirm.', 'crawler-record' ) . '</p></div>';
		}
		$next = wp_next_scheduled( self::EVENT );
		echo '<p><strong>' . esc_html__( 'Next report:', 'crawler-record' ) . '</strong> ' . esc_html( $next ? wp_date( 'Y-m-d H:i T', $next ) : __( 'Not scheduled', 'crawler-record' ) ) . '</p>';
		$outcome = get_option( 'dzcr_monthly_email_outcome', array() );
		if ( is_array( $outcome ) && isset( $outcome['at'], $outcome['accepted'] ) ) {
			echo '<p><strong>' . esc_html__( 'Latest report attempt:', 'crawler-record' ) . '</strong> ' . esc_html( wp_date( 'Y-m-d H:i', (int) $outcome['at'] ) ) . ' — ' . esc_html( $outcome['accepted'] ? __( 'Accepted for sending', 'crawler-record' ) : __( 'Send failed. Check email configuration.', 'crawler-record' ) ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Select users to receive monthly reports. New recipients must confirm by email.', 'crawler-record' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dzcr_email_settings">';
		wp_nonce_field( 'dzcr_email_settings' );
		echo '<div class="dzcr-recipient-table-wrap"><table class="widefat striped dzcr-recipient-table"><caption class="screen-reader-text">' . esc_html__( 'Monthly report recipients', 'crawler-record' ) . '</caption><thead><tr>';
		$headings = array( 'select' => __( 'Receive reports', 'crawler-record' ), 'user' => __( 'User', 'crawler-record' ), 'email' => __( 'Email', 'crawler-record' ), 'status' => __( 'Status', 'crawler-record' ), 'actions' => __( 'Actions', 'crawler-record' ) );
		foreach ( $headings as $class => $heading ) {
			echo '<th scope="col" class="dzcr-recipient-' . esc_attr( $class ) . '">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$forms = array();
		$found = false;
		foreach ( get_users( array( 'blog_id' => get_current_blog_id(), 'capability' => 'manage_options', 'orderby' => 'display_name', 'order' => 'ASC' ) ) as $user ) {
			if ( ! $this->eligible( $user->ID ) ) {
				continue;
			}
			$found = true;
			$row = $s['users'][ $user->ID ] ?? null;
			$status = __( 'Not selected', 'crawler-record' );
			$status_key = 'not-selected';
			if ( $row ) {
				if ( 'confirmed' === $row['state'] ) {
					$status = __( 'Confirmed', 'crawler-record' );
					$status_key = 'confirmed';
				} elseif ( $row['expires'] < time() ) {
					$status = __( 'Expired', 'crawler-record' );
					$status_key = 'expired';
				} elseif ( 'failed' === $row['invitation'] ) {
					$status = __( 'Send failed', 'crawler-record' );
					$status_key = 'failed';
				} else {
					$status = __( 'Awaiting confirmation', 'crawler-record' );
					$status_key = 'pending';
				}
			}
			$edit_url = get_edit_user_link( $user->ID );
			$user_name = $edit_url ? '<a href="' . esc_url( $edit_url ) . '">' . esc_html( $user->display_name ) . '</a>' : esc_html( $user->display_name );
			/* translators: %s: user display name. */
			echo '<tr><td class="dzcr-recipient-select"><input type="checkbox" name="users[]" value="' . esc_attr( $user->ID ) . '" aria-label="' . esc_attr( sprintf( __( 'Send reports to %s', 'crawler-record' ), $user->display_name ) ) . '" ' . checked( null !== $row, true, false ) . '></td><th scope="row" class="dzcr-recipient-user">' . wp_kses( $user_name, array( 'a' => array( 'href' => true ) ) ) . '</th><td class="dzcr-recipient-email">' . esc_html( $user->user_email ) . '</td><td class="dzcr-recipient-status"><span class="dzcr-recipient-badge dzcr-recipient-badge-' . esc_attr( $status_key ) . '">' . esc_html( $status ) . '</span>';
			if ( $row && 'pending' === $row['state'] ) {
				$available = $this->resend_available( $user->ID );
				if ( $available > time() ) {
					$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
					echo '<span class="dzcr-recipient-available">' . esc_html__( 'Resend available', 'crawler-record' ) . ' ' . esc_html( wp_date( $date_format, $available ) ) . '</span>';
				}
			}
			echo '</td><td class="dzcr-recipient-actions">';
			if ( $row && 'pending' === $row['state'] ) {
				$form = 'dzcr-recipient-' . $user->ID;
				$forms[] = $user->ID;
				echo '<button type="submit" class="button" form="' . esc_attr( $form ) . '" name="operation" value="resend" ' . disabled( $available > time(), true, false ) . '>' . esc_html__( 'Resend invitation', 'crawler-record' ) . '</button>';
			} else {
				echo '—';
			}
			echo '</td></tr>';
		}
		if ( ! $found ) {
			echo '<tr><td colspan="5">' . esc_html__( 'No eligible users.', 'crawler-record' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		submit_button( __( 'Save recipients', 'crawler-record' ) );
		echo '<input type="hidden" name="selection_complete" value="1">';
		echo '</form>';
		foreach ( $forms as $id ) {
			echo '<form id="' . esc_attr( 'dzcr-recipient-' . $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dzcr_email_settings"><input type="hidden" name="user" value="' . esc_attr( $id ) . '">';
			wp_nonce_field( 'dzcr_email_settings' );
			echo '</form>';
		}
		/** Allows separately installed development tooling to render a preview form. */
		echo '<div class="dzcr-email-preview">';
		do_action( 'dzcr_settings_email_preview' );
		echo '</div></section></div>';
	}

	/** Computes the recipient-specific cooldown from current and retained invitation state. */
	public function resend_available( $id ) {
		$times = $this->invitation_times();
		$available = isset( $times[ (int) $id ] ) ? $times[ (int) $id ] + HOUR_IN_SECONDS : 0;
		$row = $this->settings()['users'][ $id ] ?? null;
		if ( $row ) {
			$available = max( $available, $row['invited'] + HOUR_IN_SECONDS );
		}
		return $available;
	}

	/**
	 * Returns the latest active cooldown for each recipient.
	 *
	 * Legacy lists are accepted so upgrading cannot let removal and reselection
	 * bypass an invitation cooldown. Expired entries are discarded on the next send.
	 *
	 * @return array<int,int> User IDs mapped to latest invitation timestamps.
	 */
	private function invitation_times() {
		$raw = get_option( 'dzcr_monthly_email_invitation_times', array() );
		$result = array();
		foreach ( is_array( $raw ) ? $raw : array() as $key => $entry ) {
			if ( is_array( $entry ) && isset( $entry['at'], $entry['user'] ) ) {
				$user = is_numeric( $entry['user'] ) ? (int) $entry['user'] : 0;
				$at = is_numeric( $entry['at'] ) ? (int) $entry['at'] : 0;
			} else {
				$user = ctype_digit( (string) $key ) ? (int) $key : 0;
				$at = is_numeric( $entry ) ? (int) $entry : 0;
			}
			if ( $user > 0 && $at > time() - HOUR_IN_SECONDS ) {
				$result[ $user ] = max( $result[ $user ] ?? 0, $at );
			}
		}
		return $result;
	}

	/** Checks the configured admin endpoint without rewriting schemes or making requests. */
	public function https_endpoint() {
		return 'https' === strtolower( (string) wp_parse_url( admin_url( 'admin-post.php' ), PHP_URL_SCHEME ) );
	}

	/**
	 * Reads a complete checkbox submission without accepting PHP-truncated input.
	 *
	 * The marker is rendered after every checkbox, so max_input_vars truncation drops
	 * it before an incomplete selection can remove existing consent.
	 *
	 * Inputs are unslashed and sanitized by save() after nonce verification so this
	 * parser has no direct dependency on request globals.
	 *
	 * @param string     $selection_complete Validated completion marker.
	 * @param array|null $users              Sanitized submitted user values, null when absent or malformed.
	 * @param bool       $users_supplied     Whether the request contained a users field.
	 * @return int[]|null Selected user IDs, or null for incomplete or malformed input.
	 */
	private function requested_users( $selection_complete, $users, $users_supplied ) {
		if ( '1' !== $selection_complete ) {
			return null;
		}
		if ( ! $users_supplied ) {
			return array();
		}
		if ( ! is_array( $users ) ) {
			return null;
		}
		$ids = array();
		foreach ( $users as $id ) {
			$id = is_string( $id ) ? $id : '';
			if ( ! preg_match( '/^[1-9][0-9]*$/D', $id ) ) {
				return null;
			}
			$ids[] = (int) $id;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Applies the complete checked set and returns users who still need invitations.
	 *
	 * @param int[] $ids Eligible selected user IDs.
	 * @return int[]|false Newly selected users, or false after a storage conflict.
	 */
	private function apply_selection( array $ids ) {
		if ( ! $this->change_settings( function ( $s ) use ( $ids ) { $s['users'] = array_intersect_key( $s['users'], array_flip( $ids ) ); return $s; } ) ) {
			return false;
		}
		return array_values( array_diff( $ids, array_keys( $this->settings()['users'] ) ) );
	}

	/** Applies explicit nonce-protected user selection; notices contain no private data. */
	public function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Forbidden', 'crawler-record' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'dzcr_email_settings' );
		$notice       = 'saved';
		$accepted_any = false;
		$id_value     = isset( $_POST['user'] ) && is_string( $_POST['user'] ) ? sanitize_text_field( wp_unslash( $_POST['user'] ) ) : '';
		$id           = ctype_digit( $id_value ) ? (int) $id_value : 0;
		$op           = isset( $_POST['operation'] ) && is_string( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		$marker       = isset( $_POST['selection_complete'] ) && is_string( $_POST['selection_complete'] ) ? sanitize_text_field( wp_unslash( $_POST['selection_complete'] ) ) : '';
		$has_users    = isset( $_POST['users'] );
		$users        = $has_users && is_array( $_POST['users'] ) ? map_deep( wp_unslash( $_POST['users'] ), 'sanitize_text_field' ) : null;
		$invite       = array();
		if ( 'resend' === $op ) {
			$invite = array( $id );
		} elseif ( '' === $op ) {
			$ids = $this->requested_users( $marker, $users, $has_users );
			$complete = is_array( $ids );
			$ids = $complete ? $ids : array();
			$valid = $complete;
			foreach ( $ids as $uid ) {
				$valid = $valid && (bool) $this->eligible( $uid );
			}
			if ( ! $complete ) {
				$notice = 'incomplete';
			} elseif ( ! $valid ) {
				$notice = 'invalid';
			} else {
				$invite = $this->apply_selection( $ids );
				if ( false === $invite ) {
					$notice = 'conflict';
					$invite = array();
				}
			}
		} else {
			$notice = 'invalid';
		}
		$inviter = $this->eligible( get_current_user_id() );
		if ( $invite && ! $inviter ) {
			$notice = 'failed';
			$invite = array();
		}
		foreach ( $invite as $uid ) {
			if ( ! $this->https_endpoint() ) {
				$notice = 'https';
				break;
			}
			if ( ! $this->invite( $uid, $inviter ) ) {
				$notice = 'limited';
				continue;
			}
			$row = $this->settings()['users'][ $uid ] ?? null;
			if ( $row && 'failed' === $row['invitation'] ) {
				$notice = 'failed';
			} elseif ( $row && 'accepted' === $row['invitation'] ) {
				$accepted_any = true;
				if ( 'saved' === $notice ) { $notice = 'invited'; }
			}
		}
		if ( 'incomplete' !== $notice ) {
			$this->reconcile();
		}
		wp_safe_redirect( add_query_arg( array( 'dzcr_notice' => $notice, 'dzcr_invited' => $accepted_any ? '1' : '0' ), admin_url( 'admin.php?page=' . self::SLUG ) ) . '#monthly-email-reports' );
		exit;
	}

	/**
	 * Sends a rate-limited invitation; stores only its digest even after failure.
	 *
	 * The administrator who initiates this specific send is identified in the
	 * message but is not added to persistent subscription state. Resends therefore
	 * identify the administrator who performed the resend rather than an earlier
	 * inviter whose account details may have changed.
	 *
	 * @param int          $id      Eligible recipient user ID.
	 * @param WP_User|null $inviter Eligible initiating administrator. Defaults to the current user.
	 * @return bool Whether an invitation attempt was permitted.
	 */
	public function invite( $id, $inviter = null ) {
		if ( ! $this->https_endpoint() ) {
			return false;
		}
		$user    = $this->eligible( $id );
		$inviter = $inviter instanceof WP_User ? $this->eligible( $inviter->ID ) : $this->eligible( get_current_user_id() );
		$s = $this->settings();
		if ( ! $user || ! $inviter || ( isset( $s['users'][ $id ] ) && ( 'confirmed' === $s['users'][ $id ]['state'] || time() < $s['users'][ $id ]['invited'] + HOUR_IN_SECONDS ) ) ) {
			return false;
		}
		foreach ( $s['users'] as $other => $row ) {
			if ( (int) $other !== (int) $id && strtolower( $row['email'] ) === strtolower( $user->user_email ) ) {
				return false;
			}
		}
		if ( ! $this->lock( 'dzcr_monthly_email_invitation_lock' ) ) {
			return false;
		}
		try {
			$times = $this->invitation_times();
			if ( isset( $times[ (int) $id ] ) ) {
				return false;
			}
			$token = bin2hex( random_bytes( 32 ) );
			$times[ (int) $id ] = time();
			self::put( 'dzcr_monthly_email_invitation_times', $times );
			$row = array( 'email' => $user->user_email, 'hash' => hash( 'sha256', $token ), 'state' => 'pending', 'expires' => time() + 7 * DAY_IN_SECONDS, 'invited' => time(), 'invitation' => '' );
			$committed = $this->change_settings( function ( $s ) use ( $id, $row, $inviter ) {
				if ( ! $this->eligible( $id ) || ! $this->eligible( $inviter->ID ) || ( isset( $s['users'][ $id ] ) && ( 'confirmed' === $s['users'][ $id ]['state'] || time() < $s['users'][ $id ]['invited'] + HOUR_IN_SECONDS ) ) ) {
					return false;
				}
				foreach ( $s['users'] as $other => $existing ) {
					if ( (int) $other !== (int) $id && strtolower( $existing['email'] ) === strtolower( $row['email'] ) ) {
						return false;
					}
				}
				$s['users'][ $id ] = $row;
				return $s;
			} );
			if ( ! $committed ) {
				return false;
			}
			$inviter = $this->eligible( $inviter->ID );
			if ( ! $inviter ) {
				return false;
			}
			$link = $this->validated_local_url( $this->link( $id, 'confirm', $token ), true );
			if ( ! $link ) {
				return false;
			}
			$message  = $this->invitation_message( $user, $inviter, $link );
			$accepted = $this->mail( $user->user_email, $message['subject'], $message['body'], 'invitation' );
			$this->change_settings( function ( $s ) use ( $id, $row, $accepted ) {
				if ( ! isset( $s['users'][ $id ] ) || $s['users'][ $id ]['hash'] !== $row['hash'] ) { return false; }
				$s['users'][ $id ]['invitation'] = $accepted ? 'accepted' : 'failed';
				return $s;
			} );
			return true;
		} catch ( Throwable $error ) {
			return false;
		} finally {
			delete_option( 'dzcr_monthly_email_invitation_lock' );
		}
	}

	/**
	 * Builds the approved invitation copy from current WordPress account details.
	 *
	 * The visible fallback repeats the same single-use confirmation URL as the
	 * linked action. It adds no second credential and helps clients that suppress
	 * styled links. WordPress and mail-transport sender headers remain untouched.
	 *
	 * @param WP_User $recipient Selected report recipient.
	 * @param WP_User $inviter  Authorized user initiating this send.
	 * @param string  $link     Validated local HTTPS confirmation URL.
	 * @return array{subject:string,body:string} Email fields ready for wp_mail().
	 */
	private function invitation_message( WP_User $recipient, WP_User $inviter, $link ) {
		$site_name   = wp_strip_all_tags( (string) get_option( 'blogname', '' ) );
		$settings    = $this->validated_local_url( self::settings_url(), true );
		$home        = $this->validated_local_url( home_url( '/' ), false );
		$subject     = sprintf(
			/* translators: %s: website name. */
			__( 'Please Confirm: Monthly Crawler Record Reports - %s', 'crawler-record' ),
			$site_name
		);
		$body  = '<p>' . sprintf(
			/* translators: %s: recipient display name. */
			esc_html__( 'Hello %s,', 'crawler-record' ),
			esc_html( $recipient->display_name )
		) . '</p>';
		$body .= '<p>' . sprintf(
			/* translators: 1: inviting administrator display name, 2: administrator email, 3: website name. */
			esc_html__( '%1$s (%2$s) invited you to receive a monthly Crawler Record report for %3$s.', 'crawler-record' ),
			'<strong>' . esc_html( $inviter->display_name ) . '</strong>',
			esc_html( $inviter->user_email ),
			'<strong>' . esc_html( $site_name ) . '</strong>'
		) . '</p>';
		$body .= '<p>' . esc_html__( 'The report helps you stay informed about:', 'crawler-record' ) . '</p><ul>';
		$body .= '<li>' . esc_html__( 'Which crawlers are active, stale, or haven’t been seen', 'crawler-record' ) . '</li>';
		$body .= '<li>' . esc_html__( 'Unsuccessful responses that may need attention', 'crawler-record' ) . '</li>';
		$body .= '<li>' . esc_html__( 'Crawler visits and response totals from the previous month', 'crawler-record' ) . '</li></ul>';
		$body .= '<p><a href="' . esc_url( $link ) . '" style="display:inline-block;padding:10px 16px;border-radius:4px;background:#2271b1;color:#ffffff;text-decoration:none;font-weight:600;">' . esc_html__( 'Confirm subscription', 'crawler-record' ) . '</a></p>';
		if ( $settings ) {
			$body .= '<p>' . sprintf(
				/* translators: %s: link to the plugin's monthly email settings. */
				esc_html__( 'You can %s from Crawler Record Settings.', 'crawler-record' ),
				'<a href="' . esc_url( $settings ) . '">' . esc_html__( 'manage or stop these emails', 'crawler-record' ) . '</a>'
			) . '</p>';
		}
		$body .= '<p>' . esc_html__( 'If the confirmation button doesn’t work, copy and paste this address into your browser:', 'crawler-record' ) . '</p><p><code style="overflow-wrap:anywhere;word-break:break-word;">' . esc_html( $link ) . '</code></p>';
		if ( $home ) {
			$body .= '<p><a href="' . esc_url( $home ) . '">' . esc_html( $site_name ) . '</a></p>';
		}
		return array( 'subject' => $subject, 'body' => $body );
	}

	/**
	 * Accepts only host-approved HTTP(S) URLs and optionally requires HTTPS.
	 *
	 * @param string $url Candidate locally generated URL.
	 * @param bool   $https Whether transport confidentiality is required.
	 * @return string Valid URL, or an empty string when WordPress rejects it.
	 */
	private function validated_local_url( $url, $https ) {
		$url = is_string( $url ) ? $url : '';
		if ( ! $url || ( $https && 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ) ) {
			return '';
		}
		return wp_validate_redirect( $url, '' ) === $url ? $url : '';
	}

	/** Builds a site-local bearer link with no report information. */
	private function link( $id, $operation, $token ) {
		return add_query_arg( array( 'action' => 'dzcr_email_token', 'user' => (int) $id, 'operation' => $operation, 'token' => $token ), admin_url( 'admin-post.php' ) );
	}

	/**
	 * Derives a stable unsubscribe bearer from random subscription material and a
	 * server secret. No recoverable confirmation bearer is retained in the database.
	 */
	private function unsubscribe_token( $id, array $row ) {
		return hash_hmac( 'sha256', get_current_blog_id() . ':' . $id . ':' . $row['hash'], wp_salt( 'auth' ) );
	}

	/** Validates a site-local bearer without changing subscription state. */
	public function valid_token( $id, $op, $token, $s = null ) {
		if ( ! is_int( $id ) || $id < 1 || ! is_string( $token ) || 64 !== strlen( $token ) || ! is_string( $op ) || ! in_array( $op, array( 'confirm', 'unsubscribe' ), true ) || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) ) { return false; }
		$s = null === $s ? $this->settings() : $s;
		$row = $s['users'][ $id ] ?? null;
		$user = $this->eligible( $id );
		$valid = $row && $user && strtolower( $user->user_email ) === strtolower( $row['email'] ) && preg_match( '/^[a-f0-9]{64}$/D', $token );
		$valid = $valid && ( ( 'confirm' === $op && 'pending' === $row['state'] && $row['expires'] >= time() && hash_equals( $row['hash'], hash( 'sha256', $token ) ) ) || ( 'unsubscribe' === $op && 'confirmed' === $row['state'] && hash_equals( hash( 'sha256', $this->unsubscribe_token( $id, $row ) ), hash( 'sha256', $token ) ) ) );
		return (bool) $valid;
	}

	/**
	 * Commits a bearer-authorized change only against current consent and account state.
	 * Confirmation transitions invalidate its bearer for future confirmation attempts.
	 *
	 * @return bool Whether the change was committed without a stale-state overwrite.
	 */
	public function apply_token( $id, $op, $token ) {
		$changed = $this->change_settings( function ( $s ) use ( $id, $op, $token ) {
			if ( ! $this->valid_token( $id, $op, $token, $s ) ) { return false; }
			if ( 'confirm' === $op ) { $s['users'][ $id ]['state'] = 'confirmed'; }
			else { unset( $s['users'][ $id ] ); }
			return $s;
		} );
		if ( $changed ) { $this->reconcile(); }
		return $changed;
	}

	/**
	 * Handles GET previews and explicit POST changes without loading theme assets.
	 * Unsupported methods and malformed parameters never change subscription state.
	 */
	public function token_page() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$nonce = base64_encode( random_bytes( 18 ) );
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Frame-Options: DENY' );
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'nonce-" . $nonce . "'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
		if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			header( 'Allow: GET, POST' );
			status_header( 405 );
			$this->public_page( __( 'Request not supported.', 'crawler-record' ), '', '', '', $nonce );
			exit;
		}
		if ( 'POST' === $method ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The emailed bearer token authorizes logged-out recipients and is revalidated immediately below.
			$data = map_deep( wp_unslash( $_POST ), 'sanitize_text_field' );
		} else {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET only previews the bearer-authorized action and cannot change consent.
			$data = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
		}
		$id = isset( $data['user'] ) && is_string( $data['user'] ) && preg_match( '/^[1-9][0-9]{0,17}$/D', $data['user'] ) ? (int) $data['user'] : 0;
		$op = isset( $data['operation'] ) && is_string( $data['operation'] ) ? sanitize_key( $data['operation'] ) : '';
		$token = isset( $data['token'] ) && is_string( $data['token'] ) ? sanitize_text_field( $data['token'] ) : '';
		$valid = $this->valid_token( $id, $op, $token );
		if ( $valid && 'POST' === $method ) { $valid = $this->apply_token( $id, $op, $token ); }
		$form = '';
		$home = '';
		$description = '';
		if ( ! $valid ) {
			status_header( 400 );
			$title = __( 'Link unavailable', 'crawler-record' );
			$description = __( 'This link is invalid or expired. Ask your site administrator for a new invitation.', 'crawler-record' );
		} elseif ( 'POST' === $method ) {
			$title = 'confirm' === $op ? __( 'You’re subscribed.', 'crawler-record' ) : __( 'You’re unsubscribed.', 'crawler-record' );
			$url = home_url( '/' );
			if ( in_array( wp_parse_url( $url, PHP_URL_SCHEME ), array( 'http', 'https' ), true ) ) {
				$home = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Visit site', 'crawler-record' ) . '</a>';
			}
		} else {
			$title = 'confirm' === $op ? __( 'Confirm your monthly crawler report', 'crawler-record' ) : __( 'Stop monthly reports?', 'crawler-record' );
			$description = 'confirm' === $op ? __( 'Receive a monthly summary of crawler activity for this site.', 'crawler-record' ) : '';
			$form = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dzcr_email_token"><input type="hidden" name="user" value="' . esc_attr( $id ) . '"><input type="hidden" name="operation" value="' . esc_attr( $op ) . '"><input type="hidden" name="token" value="' . esc_attr( $token ) . '"><button type="submit">' . esc_html( 'confirm' === $op ? __( 'Confirm subscription', 'crawler-record' ) : __( 'Unsubscribe', 'crawler-record' ) ) . '</button></form>';
		}
		$this->public_page( $title, $description, $form, $home, $nonce );
		exit;
	}

	/** Outputs escaped standalone HTML; constrained form and link markup is built only by this class. */
	private function public_page( $title, $description, $form, $home, $nonce ) {
		$form_tags = array(
			'form'   => array( 'method' => true, 'action' => true ),
			'input'  => array( 'type' => true, 'name' => true, 'value' => true ),
			'button' => array( 'type' => true ),
		);
		echo '<!doctype html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>' . esc_html( $title ) . '</title><style nonce="' . esc_attr( $nonce ) . '">body{margin:0;background:#f0f0f1;color:#1d2327;font:16px/1.6 system-ui,sans-serif}main{box-sizing:border-box;max-width:480px;margin:10vh auto;padding:32px;background:#fff;border:1px solid #dcdcde;border-radius:8px;overflow-wrap:anywhere}.site{color:#50575e;margin-top:0}h1{font-size:26px;line-height:1.3}button{font:inherit;background:#2271b1;color:#fff;border:0;border-radius:4px;padding:12px 20px;cursor:pointer}a{color:#135e96}button:focus-visible,a:focus-visible{outline:3px solid #1d2327;outline-offset:4px}@media(max-width:520px){main{margin:24px 16px;padding:24px}}</style></head><body><main><p class="site">' . esc_html( get_bloginfo( 'name' ) ) . '</p><h1>' . esc_html( $title ) . '</h1>';
		if ( $description ) {
			echo '<p>' . esc_html( $description ) . '</p>';
		}
		echo wp_kses( $form, $form_tags );
		if ( $home ) {
			echo '<p>' . wp_kses( $home, array( 'a' => array( 'href' => true ) ) ) . '</p>';
		}
		echo '</main></body></html>';
	}

	/**
	 * Uses the configured transport without retaining raw errors or mail contents.
	 *
	 * Invitation outcomes belong to subscriptions; they do not overwrite report status.
	 *
	 * @param string $email Recipient address.
	 * @param string $subject Header-safe subject.
	 * @param string $body Rendered HTML.
	 * @param string $purpose Invitation or report delivery.
	 * @return bool Transport acceptance, not proof of inbox delivery.
	 */
	public function mail( $email, $subject, $body, $purpose = 'report' ) {
		$accepted = false;
		$failed = false;
		$failure_handler = function () use ( &$failed ) { $failed = true; };
		add_action( 'wp_mail_failed', $failure_handler );
		try {
			$subject = preg_replace( '/[\r\n]+/', ' ', wp_strip_all_tags( $subject ) );
			$accepted = (bool) wp_mail( $email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
		} catch ( Throwable $error ) {
			$accepted = false;
		}
		remove_action( 'wp_mail_failed', $failure_handler );
		$accepted = $accepted && ! $failed;
		if ( 'report' === $purpose ) {
			self::put( 'dzcr_monthly_email_outcome', array( 'at' => time(), 'accepted' => $accepted ) );
		}
		return $accepted;
	}

	/** Acquires a short-lived non-autoloaded lock; stale locks are recoverable. */
	private function lock( $name ) {
		$until = (int) get_option( $name, 0 );
		if ( $until && $until < time() ) {
			delete_option( $name );
		}
		return add_option( $name, time() + 10 * MINUTE_IN_SECONDS, '', false );
	}

	/**
	 * Generates from the same core data source without changing delivery state.
	 *
	 * @return array Previous-calendar-month activity and current crawler status.
	 */
	public function report() {
		return DZCR_Monthly_Report::calculate( call_user_func( $this->provider ) );
	}

	/** Performs one monthly generation before sending separately to each recipient. */
	public function monthly() {
		$this->reconcile();
		$s = $this->settings();
		if ( ! in_array( 'confirmed', array_column( $s['users'], 'state' ), true ) || ! $this->lock( 'dzcr_monthly_email_run_lock' ) ) {
			return;
		}
		try {
			$report = $this->report();
			$attempt = get_option( 'dzcr_monthly_email_attempt', array() );
			if ( is_array( $attempt ) && ( $attempt['month'] ?? '' ) === $report['month'] ) {
				return;
			}
			self::put( 'dzcr_monthly_email_attempt', array( 'month' => $report['month'], 'users' => array() ) );
			$failed = array();
			foreach ( $s['users'] as $id => $row ) {
				if ( 'confirmed' !== $row['state'] ) {
					continue;
				}
				if ( ! $this->send_report( $id, $row['hash'], $report ) ) {
					$failed[ $id ] = $row['hash'];
				}
			}
			if ( $failed ) {
				self::put( 'dzcr_monthly_email_retry_payload', array( 'report' => $report, 'users' => $failed, 'expires' => time() + DAY_IN_SECONDS ) );
				wp_schedule_single_event( time() + HOUR_IN_SECONDS, self::RETRY );
			}
		} catch ( Throwable $error ) {
			self::put( 'dzcr_monthly_email_outcome', array( 'at' => time(), 'accepted' => false ) );
		} finally {
			delete_option( 'dzcr_monthly_email_run_lock' );
			$this->reconcile();
		}
	}

	/**
	 * Sends only if current account and subscription still match this generation.
	 *
	 * @param int    $id     Recipient user ID.
	 * @param string $hash   Active subscription digest.
	 * @param array  $report Bounded monthly report summary.
	 * @return bool Whether no retry is needed for this recipient.
	 */
	private function send_report( $id, $hash, array $report ) {
		$s = $this->settings();
		$row = $s['users'][ $id ] ?? null;
		$user = $this->eligible( $id );
		if ( ! $row || 'confirmed' !== $row['state'] || $hash !== $row['hash'] || ! $user || strtolower( $user->user_email ) !== strtolower( $row['email'] ) ) {
			return true;
		}
		$attempt = get_option( 'dzcr_monthly_email_attempt', array() );
		$attempt = is_array( $attempt ) ? $attempt : array();
		$attempt['users'] = isset( $attempt['users'] ) && is_array( $attempt['users'] ) ? $attempt['users'] : array();
		$attempt['users'][ $id ] = 'attempted';
		self::put( 'dzcr_monthly_email_attempt', $attempt );
		$link = $this->link( $id, 'unsubscribe', $this->unsubscribe_token( $id, $row ) );
		$ok = $this->mail( $user->user_email, DZCR_Monthly_Report::subject( $report ), DZCR_Monthly_Report::render( $report, $link ) );
		$attempt['users'][ $id ] = array( 'state' => $ok ? 'accepted' : 'failed', 'at' => time() );
		self::put( 'dzcr_monthly_email_attempt', $attempt );
		return $ok;
	}

	/** Consumes one bounded retry payload; it cannot become a missed-month backlog. */
	public function retry() {
		$this->reconcile();
		if ( ! $this->lock( 'dzcr_monthly_email_run_lock' ) ) {
			return;
		}
		try {
			$p = get_option( 'dzcr_monthly_email_retry_payload', null );
			delete_option( 'dzcr_monthly_email_retry_payload' );
			$current_month = new DateTimeImmutable( 'first day of this month', wp_timezone() );
			$report_month  = $current_month->modify( '-1 month' )->format( 'Y-m' );
			if ( ! is_array( $p ) || empty( $p['expires'] ) || $p['expires'] < time() || ! isset( $p['report'], $p['users'] ) || ! is_array( $p['report'] ) || ! is_array( $p['users'] ) || ( $p['report']['month'] ?? '' ) !== $report_month ) {
				return;
			}
			foreach ( $p['users'] as $id => $hash ) {
				$this->send_report( (int) $id, $hash, $p['report'] );
			}
		} catch ( Throwable $error ) {
			self::put( 'dzcr_monthly_email_outcome', array( 'at' => time(), 'accepted' => false ) );
		} finally {
			delete_option( 'dzcr_monthly_email_run_lock' );
		}
	}
}
