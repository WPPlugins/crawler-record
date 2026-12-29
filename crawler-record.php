<?php
/**
 * Plugin Name: Crawler Record
 * Plugin URI:  https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/
 * Description: See when common search and AI crawlers visit your WordPress site, which pages they request, and how your site responds.
 * Version:     1.4.0
 * Requires at least: 6.4
 * Requires PHP: 8.2
 * Author:      dizzysoft
 * Author URI:  https://www.dizzysoft.com/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: crawler-record
 * Domain Path: /languages
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'DZCR_CRAWLER_RECORD_VERSION' ) ) {
	define( 'DZCR_CRAWLER_RECORD_VERSION', '1.4.0' );
}
if ( ! defined( 'DZCR_PLUGIN_FILE' ) ) {
	define( 'DZCR_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'DZCR_DATA_MIGRATION_VERSION' ) ) {
	define( 'DZCR_DATA_MIGRATION_VERSION', 4 );
}
if ( ! defined( 'DZCR_ADMIN_SLUG' ) ) {
	define( 'DZCR_ADMIN_SLUG', 'dzcr-crawler-record' );
}
if ( ! defined( 'DZCR_AGENT_DETAIL_SLUG' ) ) {
	define( 'DZCR_AGENT_DETAIL_SLUG', 'dzcr-crawler-record-agent-history' );
}
if ( ! defined( 'DZCR_REDIRECTS_SLUG' ) ) {
	define( 'DZCR_REDIRECTS_SLUG', 'dzcr-crawler-record-redirects' );
}
if ( ! defined( 'DZCR_SUCCESSES_SLUG' ) ) {
	define( 'DZCR_SUCCESSES_SLUG', 'dzcr-crawler-record-successes' );
}
if ( ! defined( 'DZCR_STATUSES_SLUG' ) ) {
	define( 'DZCR_STATUSES_SLUG', 'dzcr-crawler-record-statuses' );
}

if ( ! defined( 'DZCR_RESPONSES_SLUG' ) ) {
	define( 'DZCR_RESPONSES_SLUG', DZCR_STATUSES_SLUG );
}
if ( ! defined( 'DZCR_ERRORS_SLUG' ) ) {
	define( 'DZCR_ERRORS_SLUG', DZCR_STATUSES_SLUG );
}

/**
 * Returns request-local crawler definitions registered for this site.
 *
 * Definitions include stable identifiers, labels, literal user-agent markers,
 * optional purposes, and named patterns. The separate filter preserves the
 * inexpensive anonymous-request prefilter. No state is read or stored here.
 *
 * @return array Validated crawler definitions keyed by identifier.
 */
function dzcr_companion_definitions() {
	if ( false === has_filter( 'dzcr_private_companions' ) ) {
		return array();
	}
	$valid = array();
	try {
		$items = apply_filters( 'dzcr_private_companions', array() );
	} catch ( Throwable $error ) {
		$items = array();
	}
	foreach ( is_array( $items ) ? array_slice( $items, 0, 20, true ) : array() as $id => $item ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[a-z][a-z0-9_]{0,23}$/D', $id ) || ! is_array( $item ) || empty( $item['label'] ) || ! is_string( $item['label'] ) || empty( $item['markers'] ) || ! is_array( $item['markers'] ) || empty( $item['agents'] ) || ! is_array( $item['agents'] ) ) {
			continue;
		}
		$markers = array();
		foreach ( array_slice( $item['markers'], 0, 32 ) as $marker ) {
			if ( is_string( $marker ) && preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $marker ) ) {
				$markers[] = $marker;
			}
		}
		if ( empty( $markers ) ) {
			continue;
		}
		$purposes = array();
		foreach ( isset( $item['purposes'] ) && is_array( $item['purposes'] ) ? array_slice( $item['purposes'], 0, 15, true ) : array() as $key => $label ) {
			if ( is_string( $key ) && preg_match( '/^[a-z][a-z0-9_]{0,40}$/D', $key ) && 0 === strpos( $key, $id . '_' ) && is_string( $label ) && '' !== trim( $label ) ) {
				$purposes[ $key ] = sanitize_text_field( $label );
			}
		}
		$agents = array();
		foreach ( array_slice( $item['agents'], 0, 100, true ) as $key => $agent ) {
			// Invalid extension patterns are rejected without emitting warnings on public requests.
			if ( ! is_string( $key ) || ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/D', $key ) || 0 !== strpos( $key, $id . '_' ) || ! is_array( $agent ) || empty( $agent['pattern'] ) || ! is_string( $agent['pattern'] ) || strlen( $agent['pattern'] ) > 512 || '#' !== substr( $agent['pattern'], 0, 1 ) || false === @preg_match( $agent['pattern'], '' ) || empty( $agent['examples'] ) || ! is_array( $agent['examples'] ) || count( $agent['examples'] ) > 10 ) {
				continue;
			}
			$examples_valid = true;
			foreach ( $agent['examples'] as $example ) {
				$has_marker = false;
				foreach ( $markers as $marker ) {
					$has_marker = $has_marker || ( is_string( $example ) && false !== stripos( $example, $marker ) );
				}
				if ( ! is_string( $example ) || strlen( $example ) > 512 || ! $has_marker || 1 !== @preg_match( $agent['pattern'], $example ) ) {
					$examples_valid = false;
					break;
				}
			}
			if ( ! $examples_valid ) {
				continue;
			}
			$agents[ $key ] = $agent;
		}
		if ( $agents ) {
			$valid[ $id ] = array( 'label' => sanitize_text_field( $item['label'] ), 'markers' => $markers, 'purposes' => $purposes, 'agents' => $agents );
		}
	}
	return $valid;
}

/**
 * Checks a bounded user-agent for a registered literal prefilter marker.
 *
 * @param string $user_agent Candidate user-agent value.
 * @return bool Whether any registered marker occurs in the value.
 */
function dzcr_companion_marker_matches( $user_agent ) {
	if ( false === has_filter( 'dzcr_private_companions' ) ) {
		return false;
	}
	try {
		$companions = apply_filters( 'dzcr_private_companions', array() );
	} catch ( Throwable $error ) {
		return false;
	}
	foreach ( is_array( $companions ) ? array_slice( $companions, 0, 20, true ) : array() as $companion ) {
		$markers = is_array( $companion ) && isset( $companion['markers'] ) && is_array( $companion['markers'] ) ? array_slice( $companion['markers'], 0, 32 ) : array();
		foreach ( $markers as $marker ) {
			if ( is_string( $marker ) && preg_match( '/^[A-Za-z0-9_-]{3,64}$/D', $marker ) && false !== stripos( $user_agent, $marker ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Loads one request-context dependency set without allowing an optional service
 * failure to interrupt page delivery.
 *
 * @since 1.2.0
 *
 * @param string[] $relative_paths Plugin-relative PHP paths.
 * @return bool Whether every requested dependency is available.
 */
function dzcr_load_dependencies( array $relative_paths ) {
	foreach ( $relative_paths as $relative_path ) {
		$path = __DIR__ . $relative_path;
		if ( ! is_readable( $path ) ) {
			return false;
		}
		try {
			require_once $path;
		} catch ( Throwable $error ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A class name identifies the failed optional service without exposing request data.
				@error_log( 'Crawler Record dependency failed: ' . get_class( $error ) );
			}
			return false;
		}
	}
	return true;
}

/**
 * Returns whether the public request may use a tracked crawler identity.
 *
 * The inexpensive marker check prevents ordinary anonymous browsers from loading
 * the crawler registry and reporting controller. Extension-defined agents retain
 * the full matching path after all plugins have registered their filters.
 *
 * @since 1.2.0
 *
 * @return bool Whether crawler tracking services may be needed.
 */
function dzcr_request_may_match_crawler() {
	if ( false !== has_filter( 'dzcr_agent_groups' ) ) {
		return true;
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The bounded value is used only by a fixed marker expression; the tracker performs final sanitization and matching.
	$raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? wp_unslash( $_SERVER['REQUEST_METHOD'] ) : 'GET';
	$method     = strtoupper( sanitize_text_field( $raw_method ) );
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return false;
	}

	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The value is length-bounded before the fixed non-persisting marker check.
	$raw_user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
	if ( '' === $raw_user_agent ) {
		return false;
	}
	$raw_user_agent = substr( $raw_user_agent, 0, 512 );

	return 1 === preg_match( '/(?:Googlebot|Google-Agent|bingbot|OAI-SearchBot|ChatGPT-User|GPTBot|ClaudeBot|Claude-User|Claude-SearchBot|Claude-Agent|PerplexityBot|Perplexity-User|meta-externalagent|meta-externalfetcher|meta-webindexer|Applebot|Amazonbot|Amzn-SearchBot|Amzn-User|DuckDuckBot|DuckAssistBot|CCBot)/i', $raw_user_agent ) || dzcr_companion_marker_matches( $raw_user_agent );
}

/**
 * Loads and creates the controller only for requests that use tracking or reports.
 *
 * @since 1.2.0
 *
 * @param bool $administrator Whether administrator-only presentation services are needed.
 * @return dzcr_Crawler_Record|null Active controller, or null after a contained failure.
 */
function dzcr_load_controller( $administrator = false ) {
	if ( isset( $GLOBALS['dzcr_crawler_record'] ) && $GLOBALS['dzcr_crawler_record'] instanceof dzcr_Crawler_Record ) {
		if ( $administrator && ! dzcr_load_dependencies( array( '/includes/class-dzcr-robots-evaluator.php', '/includes/class-dzcr-admin-presenter.php' ) ) ) {
			return null;
		}
		return $GLOBALS['dzcr_crawler_record'];
	}

	$dependencies = array(
		'/includes/class-dzcr-agent-definitions.php',
		'/includes/class-dzcr-agent-registry.php',
		'/includes/class-dzcr-storage.php',
	);
	if ( $administrator ) {
		$dependencies[] = '/includes/class-dzcr-robots-evaluator.php';
		$dependencies[] = '/includes/class-dzcr-admin-presenter.php';
	}
	$dependencies[] = '/includes/class-dzcr-crawler-record.php';

	if ( ! dzcr_load_dependencies( $dependencies ) || ! class_exists( 'dzcr_Crawler_Record', false ) ) {
		return null;
	}

	try {
		$GLOBALS['dzcr_crawler_record'] = new dzcr_Crawler_Record();
	} catch ( Throwable $error ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A class name identifies the contained bootstrap failure without exposing request data.
			@error_log( 'Crawler Record disabled for this request: ' . get_class( $error ) );
		}
		return null;
	}
	return $GLOBALS['dzcr_crawler_record'];
}

/**
 * Loads consent and delivery services only for account, administration, and cron work.
 *
 * @since 1.2.0
 *
 * @param dzcr_Crawler_Record $controller     Active report-data provider.
 * @param bool                $register_hooks Whether the service should attach its direct hooks.
 * @return DZCR_Monthly_Email|null Active email service.
 */
function dzcr_load_monthly_email( $controller, $register_hooks = true ) {
	if ( isset( $GLOBALS['dzcr_monthly_email'] ) && $GLOBALS['dzcr_monthly_email'] instanceof DZCR_Monthly_Email ) {
		return $GLOBALS['dzcr_monthly_email'];
	}
	if ( ! $controller instanceof dzcr_Crawler_Record ) {
		return null;
	}
	if ( ! dzcr_load_dependencies( array( '/includes/class-dzcr-monthly-report.php', '/includes/class-dzcr-monthly-email.php' ) ) || ! class_exists( 'DZCR_Monthly_Email', false ) ) {
		return null;
	}
	try {
		$GLOBALS['dzcr_monthly_email'] = new DZCR_Monthly_Email( array( $controller, 'monthly_report_input' ), $register_hooks );
	} catch ( Throwable $error ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- A class name identifies the contained bootstrap failure without exposing request data.
			@error_log( 'Crawler Record email service disabled for this request: ' . get_class( $error ) );
		}
		return null;
	}
	$GLOBALS['dzcr_monthly_email_direct_hooks'] = (bool) $register_hooks;
	return $GLOBALS['dzcr_monthly_email'];
}

/**
 * Maps infrequent email, consent, and account events to their lazy service method.
 *
 * @since 1.2.0
 *
 * @return array<string,array{method:string,args:int}> Hook routing metadata.
 */
function dzcr_monthly_email_event_map() {
	return array(
		'admin_menu'                       => array( 'method' => 'menu', 'args' => 0 ),
		'admin_post_dzcr_email_settings'   => array( 'method' => 'save', 'args' => 0 ),
		'admin_post_dzcr_email_token'      => array( 'method' => 'token_page', 'args' => 0 ),
		'admin_post_nopriv_dzcr_email_token' => array( 'method' => 'token_page', 'args' => 0 ),
		'dzcr_monthly_email_send'          => array( 'method' => 'monthly', 'args' => 0 ),
		'dzcr_monthly_email_retry'         => array( 'method' => 'retry', 'args' => 0 ),
		'update_option_timezone_string'    => array( 'method' => 'timezone_changed', 'args' => 0 ),
		'update_option_gmt_offset'         => array( 'method' => 'timezone_changed', 'args' => 0 ),
		'add_option_timezone_string'       => array( 'method' => 'timezone_changed', 'args' => 0 ),
		'add_option_gmt_offset'            => array( 'method' => 'timezone_changed', 'args' => 0 ),
		'profile_update'                   => array( 'method' => 'user_changed', 'args' => 1 ),
		'set_user_role'                    => array( 'method' => 'user_changed', 'args' => 1 ),
		'add_user_role'                    => array( 'method' => 'user_changed', 'args' => 1 ),
		'remove_user_role'                 => array( 'method' => 'user_changed', 'args' => 1 ),
		'added_user_meta'                  => array( 'method' => 'user_capabilities_changed', 'args' => 3 ),
		'updated_user_meta'                => array( 'method' => 'user_capabilities_changed', 'args' => 3 ),
		'deleted_user_meta'                => array( 'method' => 'user_capabilities_changed', 'args' => 3 ),
		'delete_user'                      => array( 'method' => 'user_changed', 'args' => 1 ),
		'wpmu_delete_user'                 => array( 'method' => 'user_changed', 'args' => 1 ),
		'make_spam_user'                   => array( 'method' => 'user_changed', 'args' => 1 ),
		'make_ham_user'                    => array( 'method' => 'user_changed', 'args' => 1 ),
		'make_delete_user'                 => array( 'method' => 'user_changed', 'args' => 1 ),
		'make_undelete_user'               => array( 'method' => 'user_changed', 'args' => 1 ),
		'remove_user_from_blog'            => array( 'method' => 'user_removed_from_blog', 'args' => 2 ),
	);
}

/**
 * Loads the email service only when one of its infrequent events actually fires.
 *
 * Directly registered services remain responsible for administrator requests. The
 * proxy preserves account-change reconciliation in front-end, REST, CLI, cron, and
 * extension-driven contexts without loading email code for ordinary visitors.
 *
 * @since 1.2.0
 *
 * @param mixed ...$args WordPress hook arguments.
 */
function dzcr_proxy_monthly_email_event( ...$args ) {
	if ( ! empty( $GLOBALS['dzcr_monthly_email_direct_hooks'] ) ) {
		return;
	}
	$routes = dzcr_monthly_email_event_map();
	$hook   = current_filter();
	if ( ! isset( $routes[ $hook ] ) ) {
		return;
	}
	$controller = dzcr_load_controller( is_admin() );
	$service    = dzcr_load_monthly_email( $controller, false );
	$route      = $routes[ $hook ];
	if ( $service instanceof DZCR_Monthly_Email && is_callable( array( $service, $route['method'] ) ) ) {
		call_user_func_array( array( $service, $route['method'] ), array_slice( $args, 0, $route['args'] ) );
	}
}

$dzcr_email_proxy_routes = dzcr_monthly_email_event_map();
foreach ( $dzcr_email_proxy_routes as $dzcr_email_proxy_hook => $dzcr_email_proxy_route ) {
	add_action( $dzcr_email_proxy_hook, 'dzcr_proxy_monthly_email_event', 5, $dzcr_email_proxy_route['args'] );
}
unset( $dzcr_email_proxy_routes, $dzcr_email_proxy_hook, $dzcr_email_proxy_route );

/**
 * Routes the current request after all plugins have registered crawler filters.
 *
 * Ordinary anonymous browsers return without loading crawler definitions, state,
 * robots evaluation, administrator presentation, or email delivery code.
 *
 * @since 1.2.0
 */
function dzcr_bootstrap_request_services() {
	$administrator    = is_admin();
	$cli              = defined( 'WP_CLI' ) && WP_CLI;
	$has_login_cookie = defined( 'LOGGED_IN_COOKIE' ) && isset( $_COOKIE[ LOGGED_IN_COOKIE ] );
	$logged_in         = $has_login_cookie && function_exists( 'is_user_logged_in' ) && is_user_logged_in();

	if ( ! $administrator && ! $cli && ! $logged_in && ! dzcr_request_may_match_crawler() ) {
		return;
	}

	if ( ! $administrator && ! $cli && ! $logged_in && (int) get_option( 'dzcr_data_migration_version', 0 ) < DZCR_DATA_MIGRATION_VERSION ) {
		dzcr_schedule_data_migration();
		return;
	}

	$controller = dzcr_load_controller( $administrator || $logged_in || $cli );
	if ( $administrator && $controller ) {
		dzcr_load_monthly_email( $controller );
	}
}
add_action( 'plugins_loaded', 'dzcr_bootstrap_request_services', PHP_INT_MAX );

/**
 * Schedules one background correction pass without repeating an existing event.
 *
 * @since 1.2.0
 */
function dzcr_schedule_data_migration() {
	if ( ! wp_next_scheduled( 'dzcr_data_migration_batch' ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'dzcr_data_migration_batch' );
	}
}

/**
 * Runs one bounded, locked migration pass outside anonymous public traffic.
 *
 * @since 1.2.0
 *
 * @return bool Whether every current migration is complete.
 */
function dzcr_maybe_run_data_migrations() {
	if ( ! dzcr_load_dependencies( array( '/includes/class-dzcr-storage.php', '/includes/class-dzcr-migrations.php' ) ) || ! class_exists( 'DZCR_Migrations', false ) ) {
		return false;
	}
	$complete = DZCR_Migrations::maybe_run();
	if ( ! $complete ) {
		dzcr_schedule_data_migration();
	}
	return $complete;
}

/** Runs the next scheduled migration batch. */
function dzcr_run_scheduled_data_migration() {
	dzcr_maybe_run_data_migrations();
}
add_action( 'dzcr_data_migration_batch', 'dzcr_run_scheduled_data_migration' );

/** Runs bounded upgrade work only during administrator requests. */
function dzcr_run_admin_data_migration() {
	dzcr_maybe_run_data_migrations();
}
add_action( 'admin_init', 'dzcr_run_admin_data_migration', 1 );

/**
 * Reconciles monthly delivery after explicit activation restores its service.
 *
 * Kept as a small compatibility boundary for local integrations that previously
 * invoked activation reconciliation directly.
 *
 * @since 1.1.0
 */
function dzcr_reconcile_monthly_email_on_activation() {
	$email = isset( $GLOBALS['dzcr_monthly_email'] ) ? $GLOBALS['dzcr_monthly_email'] : null;
	if ( $email instanceof DZCR_Monthly_Email ) {
		$email->reconcile();
	}
}

/**
 * Restores site-local data and email scheduling during explicit activation.
 *
 * @param bool $network_wide Whether WordPress is activating network-wide.
 */
function dzcr_activate( $network_wide ) {
	$site_ids = is_multisite() && $network_wide
		? get_sites( array( 'fields' => 'ids', 'number' => 0 ) )
		: array( get_current_blog_id() );
	foreach ( $site_ids as $site_id ) {
		$switched = (int) $site_id !== get_current_blog_id();
		if ( $switched ) {
			switch_to_blog( (int) $site_id );
		}
		try {
			dzcr_maybe_run_data_migrations();
			$controller = dzcr_load_controller( true );
			dzcr_load_monthly_email( $controller );
			dzcr_reconcile_monthly_email_on_activation();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
}
register_activation_hook( __FILE__, 'dzcr_activate' );

/**
 * Cancels scheduled work without deleting subscription consent.
 *
 * @param bool $network_wide Whether WordPress is deactivating network-wide.
 */
function dzcr_deactivate( $network_wide ) {
	$email_available = dzcr_load_dependencies( array( '/includes/class-dzcr-monthly-email.php' ) ) && class_exists( 'DZCR_Monthly_Email', false );
	$site_ids = is_multisite() && $network_wide
		? get_sites( array( 'fields' => 'ids', 'number' => 0 ) )
		: array( get_current_blog_id() );
	foreach ( $site_ids as $site_id ) {
		$switched = (int) $site_id !== get_current_blog_id();
		if ( $switched ) {
			switch_to_blog( (int) $site_id );
		}
		try {
			if ( $email_available ) {
				DZCR_Monthly_Email::clear_events();
			}
			wp_clear_scheduled_hook( 'dzcr_data_migration_batch' );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
}
register_deactivation_hook( __FILE__, 'dzcr_deactivate' );
