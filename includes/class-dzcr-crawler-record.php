<?php
/**
 * Coordinates crawler tracking and administrator reporting.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'dzcr_Crawler_Record', false ) ) {

/**
 * Coordinates crawler detection, visit persistence, and administrator reporting.
 *
 * The controller connects the declarative registry to WordPress request hooks. A
 * matching GET or HEAD request is staged at `wp`, committed at shutdown so its final
 * status is known, normalized by DZCR_Storage, and later rendered through protected
 * admin screens. Supporting classes keep matching, storage, robots policy, and shared
 * presentation independently testable.
 *
 * @since 1.0.0
 */
class dzcr_Crawler_Record {
	/**
	 * Identifies the cross-vendor generative-AI training preference token.
	 *
	 * The token is evaluated independently from crawler access rules because it
	 * describes intended content use rather than an HTTP crawler identity.
	 *
	 * @since 1.2.0
	 */
	private const DZCR_AI_TRAINING_POLICY_TOKEN = '__usage_ai-training';

	/**
	 * Provides the current IETF work-in-progress description of the shared signal.
	 *
	 * @since 1.2.0
	 */
	private const DZCR_AI_TRAINING_POLICY_DOC = 'https://datatracker.ietf.org/doc/draft-kelley-aipref-training-preference-signal/';

	/**
	 * Explains Google's planned support alongside Google-Extended.
	 *
	 * @since 1.2.0
	 */
	private const DZCR_GOOGLE_AI_TRAINING_CONTROL_DOC = 'https://developers.google.com/search/blog/2026/10/ai-training-control';

    /**
     * Stores the request-local crawler key-to-pattern cache.
     *
     * @since 1.0.0
     * @var array<string,string>|null Cached crawler patterns.
     */
    private $dzcr_agents_flat_cache      = null;

    /**
     * Identifies per-post last-seen metadata owned by the plugin.
     *
     * @since 1.0.0
     * @var string Per-post metadata prefix.
     */
    private $dzcr_meta_prefix     = '_dzcr_last_seen_';

    /**
     * Identifies legacy per-URL timestamps retained for read compatibility.
     *
     * @since 1.0.0
     * @var string Legacy per-URL option prefix.
     */
    private $dzcr_url_prefix      = '_dzcr_url_last_';

    /**
     * Sets the default maximum retained history rows for each crawler.
     *
     * @since 1.0.0
     * @var int Maximum history rows per crawler.
     */
    private $dzcr_recent_pages_limit = 50;

    /**
     * Sets the characters retained when a URL is too long to display as a link.
     *
     * @since 1.0.0
     * @var int Maximum stored prefix length.
     */
    private $dzcr_stored_url_prefix_length = 100;

    /**
     * Sets the URL length at which only a non-linkable prefix is retained.
     *
     * @since 1.0.0
     * @var int Non-linkable URL threshold.
     */
    private $dzcr_excessive_url_min_length = 115;

    /**
     * Sets the URL length at which URL-level storage is rejected entirely.
     *
     * @since 1.0.0
     * @var int Rejected URL threshold.
     */
    private $dzcr_rejected_url_min_length = 1029;

    /**
     * Matched crawler request held until shutdown so its final response code is available.
     *
     * @since 1.0.0
     *
     * @var array<string,mixed>|null Staged visit context.
     */
    private $dzcr_pending_visit = null;

	/**
	 * Most recent redirect destination observed through WordPress's redirect API.
	 *
	 * @since 1.0.0
	 *
	 * @var string Captured redirect destination.
	 */
	private $dzcr_redirect_location = '';

    /**
     * Stores the WordPress screen hook for the main dashboard.
     *
     * @since 1.0.0
     * @var string Main dashboard screen hook.
     */
    private $dzcr_admin_hook = '';

	/**
	 * Stores the WordPress screen hook for the hidden crawler-detail report.
	 *
	 * @since 1.0.0
	 * @var string Crawler-detail screen hook.
	 */
	private $dzcr_detail_hook = '';

	/**
	 * Stores the WordPress screen hook for the redirect report.
	 *
	 * @since 1.0.0
	 * @var string Redirect-report screen hook.
	 */
	private $dzcr_redirects_hook = '';

	/**
	 * Stores the WordPress screen hook for the successful-response report.
	 *
	 * @since 1.0.0
	 * @var string Successful-response screen hook.
	 */
	private $dzcr_successes_hook = '';

	/**
	 * Stores the WordPress screen hook for the client-error report.
	 *
	 * @since 1.0.0
	 * @var string Client-error screen hook.
	 */
	private $dzcr_statuses_hook = '';

	/**
	 * Provides normalized crawler definitions and user-agent matching.
	 *
	 * @since 1.0.0
	 * @var DZCR_Agent_Registry Crawler registry service.
	 */
	private $dzcr_registry;

	/**
	 * Provides the plugin's versioned persistence boundary.
	 *
	 * @since 1.0.0
	 * @var DZCR_Storage Persistence service.
	 */
	private $dzcr_storage;

	/**
	 * Evaluates crawler access against the selected robots.txt source.
	 *
	 * @since 1.0.0
	 * @var DZCR_Robots_Evaluator Robots policy service.
	 */
	private $dzcr_robots_evaluator;

	/**
	 * Formats shared administrator-facing values and status badges.
	 *
	 * @since 1.0.0
	 * @var DZCR_Admin_Presenter Administration presentation service.
	 */
	private $dzcr_admin_presenter;

	/**
	 * Caches the selected robots.txt source for the current request.
	 *
	 * @since 1.0.0
	 * @var array{source:?string,body:?string}|null Selected robots.txt source.
	 */
	private $dzcr_robots_source_cache = null;

    /**
     * Wires the plugin into WordPress by registering its front-end tracking and admin hooks.
     *
     * The constructor attaches the methods that record crawler visits, expose reporting UI,
     * authorize CSV downloads, and add convenience links within the plugins screen and front-end admin bar.
     *
     * @since 1.0.0
     */
	public function __construct() {
		$this->dzcr_storage = new DZCR_Storage(
			/**
			 * Delegates stored-history validation to the controller's reporting rules.
			 *
			 * @since 1.0.0
			 *
			 * @param mixed $history Candidate current or legacy history.
			 * @return array<int,array<string,mixed>> Normalized retained history.
			 */
			function ( $history ) {
				return $this->normalize_history_for_storage( $history );
			},
			/**
			 * Delegates stored-URL validation to the controller's length policy.
			 *
			 * @since 1.0.0
			 *
			 * @param mixed $url Candidate current or legacy URL.
			 * @return string Sanitized, length-bounded URL.
			 */
			function ( $url ) {
				return $this->sanitize_url_for_storage( (string) $url );
			}
		);
        add_action( 'wp', [ $this, 'maybe_record_last_seen' ] );
        add_action( 'add_meta_boxes', [ $this, 'register_meta_box' ] );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar_node' ], 100 );
        add_action( 'admin_menu', [ $this, 'register_admin_page' ] );
        add_action( 'admin_menu', [ $this, 'register_status_report_pages' ] );
		add_action( 'admin_post_dzcr_download_csv', [ $this, 'download_status_report_csv' ] );
		add_action( 'admin_menu', [ $this, 'register_agent_detail_page' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
        add_filter( 'wp_redirect', [ $this, 'capture_wp_redirect' ], PHP_INT_MAX, 2 );
	        add_filter( 'plugin_action_links_' . plugin_basename( DZCR_PLUGIN_FILE ), [ $this, 'plugin_action_links' ] );
	}

	/**
	 * Lazily creates the translated, filterable crawler registry when a request needs it.
	 *
	 * @since 1.1.0
	 *
	 * @return DZCR_Agent_Registry Registry service for this request.
	 */
	private function get_registry() {
		if ( ! $this->dzcr_registry instanceof DZCR_Agent_Registry ) {
			$this->dzcr_registry = new DZCR_Agent_Registry( DZCR_Agent_Definitions::groups() );
		}
		return $this->dzcr_registry;
	}

	/**
	 * Lazily creates the robots policy evaluator for administrator diagnostics.
	 *
	 * @since 1.1.0
	 *
	 * @return DZCR_Robots_Evaluator Robots evaluator service.
	 */
	private function get_robots_evaluator() {
		if ( ! $this->dzcr_robots_evaluator instanceof DZCR_Robots_Evaluator ) {
			$this->dzcr_robots_evaluator = new DZCR_Robots_Evaluator();
		}
		return $this->dzcr_robots_evaluator;
	}

	/**
	 * Lazily creates shared administrator value formatting.
	 *
	 * @since 1.1.0
	 *
	 * @return DZCR_Admin_Presenter Administrator presentation service.
	 */
	private function get_admin_presenter() {
		if ( ! $this->dzcr_admin_presenter instanceof DZCR_Admin_Presenter ) {
			$this->dzcr_admin_presenter = new DZCR_Admin_Presenter();
		}
		return $this->dzcr_admin_presenter;
	}

    /**
     * Exposes normalized dashboard data to local reporting extensions.
     *
     * No request data is collected here. Crawler state and aggregate validation
     * remain owned by the existing storage and reporting boundaries.
     *
	 * @since 1.1.0
	 * @since 1.2.0 Added stable purpose labels for monthly summaries.
	 *
	 * @return array Aggregates, provider and purpose labels, unique-URL count, and
	 *               timestamp-derived status, without exposing URLs or user agents.
	 */
    public function monthly_report_input() {
        $states = array();
		$groups = array();
        foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
			$group_label = is_scalar( $group_label ) ? (string) $group_label : '';
            foreach ( array_keys( $wrap['items'] ) as $key ) {
                if ( ! $this->is_robots_only_agent( $key ) ) {
					if ( '' !== $group_label ) {
						$groups[ $group_label ] = true;
					}
                    $latest = $this->compute_agent_latest( $key );
                    $states[ $key ] = array( 'status' => $this->recency_status( $latest['ts'] ), 'bucket' => $this->staleness_bucket( $latest['ts'] ) );
                }
            }
        }

		// Match the dashboard's URL-card definition without passing retained URLs
		// into the email component or persisting another copy of detailed data.
		$unique_urls = array();
		foreach ( $this->get_recent_activity_records() as $record ) {
			if ( ! isset( $record['url'] ) || ! is_scalar( $record['url'] ) ) {
				continue;
			}
			$key = wp_json_encode( array( (string) $record['url'], ! empty( $record['query_omitted'] ) ) );
			if ( is_string( $key ) ) {
				$unique_urls[ $key ] = true;
			}
		}

		return array(
			'aggregates'     => $this->get_daily_activity_aggregates( '', 32 ),
			'states'         => $states,
			'mix'            => array_keys( $groups ),
			'purpose_labels' => $this->agent_category_taxonomy(),
			'unique_urls'    => count( $unique_urls ),
		);
    }

    /**
     * Loads shared presentation styles on plugin screens and supported editors.
     * Dashboard scripts are omitted from the server-rendered Settings and editor screens.
     *
     * @since 1.0.0
     *
     * @param string $hook_suffix Current WordPress admin screen hook suffix.
     */
    public function enqueue_admin_assets( $hook_suffix ) {
		$monthly_email = isset( $GLOBALS['dzcr_monthly_email'] ) && $GLOBALS['dzcr_monthly_email'] instanceof DZCR_Monthly_Email ? $GLOBALS['dzcr_monthly_email'] : null;
		$settings_hook = $monthly_email ? $monthly_email->admin_hook() : '';
        $plugin_hooks = [ $this->dzcr_admin_hook, $this->dzcr_detail_hook, $this->dzcr_successes_hook, $this->dzcr_redirects_hook, $this->dzcr_statuses_hook ];
		$is_editor = in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true );
		if ( $settings_hook ) {
			$plugin_hooks[] = $settings_hook;
		}
		if ( ! $is_editor && ! in_array( $hook_suffix, $plugin_hooks, true ) ) {
            return;
        }

        wp_enqueue_style(
            'dzcr-admin',
            plugins_url( 'assets/admin.css', DZCR_PLUGIN_FILE ),
            [],
            DZCR_CRAWLER_RECORD_VERSION
        );
		if ( $is_editor || ( $settings_hook && $hook_suffix === $settings_hook ) ) {
			return;
		}
        wp_enqueue_script(
            'dzcr-admin',
            plugins_url( 'assets/admin.js', DZCR_PLUGIN_FILE ),
            [],
            DZCR_CRAWLER_RECORD_VERSION,
            true
        );
    }

    /**
     * Returns cached, validated crawler groups.
     *
     * The registry applies the dzcr_agent_groups and dzcr_agents_order filters before
     * caching the result for the request. Each group contains documentation metadata
     * and validated crawler definitions; malformed entries are removed automatically.
     *
     * @since 1.0.0
     *
     * @return array<string,array<string,mixed>> The fully‑validated and ordered agent groups.
     */
	private function get_agent_groups() {
			return $this->get_registry()->groups();
    }

    /**
     * Returns a flattened map of every bot key to its compiled regular‑expression pattern.
     *
     * The function iterates over the effective agent groups obtained via {@see get_agent_groups()}
     * and builds a key‑=>pattern list.  The result is cached for the current request.
     *
     * @since 1.0.0
     *
     * @return array<string,string> Bot key → regex pattern.
     */
    private function get_agents_flat() {
        if ( null !== $this->dzcr_agents_flat_cache ) {
            return $this->dzcr_agents_flat_cache;
        }
		$flat = [];
			foreach ( $this->get_registry()->flat() as $key => $definition ) {
			$flat[ $key ] = (string) $definition['pattern'];
		}
        $this->dzcr_agents_flat_cache = $flat;
        return $this->dzcr_agents_flat_cache;
    }

    /**
     * Looks up a human‑readable label for a bot key in the current agent‑group configuration.
     *
     * If the key cannot be found, its raw value is returned as a fallback.  This helper is
     * used to keep UI code terse while still presenting friendly names to site editors.
     *
     * @since 1.0.0
     *
     * @param string $key The internal identifier for a bot (e.g. 'googlebot_desktop').
     * @return string The user‑friendly label.
     */
	private function get_label_for_key( $key ) {
		foreach ( $this->get_agent_groups() as $wrap ) {
			if ( isset( $wrap['items'][ $key ]['label'] ) ) {
				return $wrap['items'][ $key ]['label'];
			}
		}
		return $key;
	}

	/**
	 * Maps retired crawler keys to their canonical reporting identity.
	 *
	 * Retired Bingbot device keys and Googlebot rare-form keys remain accepted for
	 * saved report links and public robots-status calls while new storage uses each
	 * documented consolidated identity.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key Candidate crawler key.
	 * @return string Canonical crawler key.
	 */
	private function canonical_agent_key( $key ) {
		$key = sanitize_key( $key );
		$aliases = array(
			'bingbot_mobile'          => 'bingbot',
			'bingbot_desktop'         => 'bingbot',
			'googlebot_legacy'        => 'googlebot_rare',
			'googlebot_legacy_mozilla' => 'googlebot_rare',
		);
		return isset( $aliases[ $key ] ) ? $aliases[ $key ] : $key;
	}

	/**
	 * Returns the documented purpose categories assigned to one crawler definition.
	 *
	 * Category metadata is presentation-only and never participates in request matching.
	 * Unknown keys and definitions without categories return an empty list so filtered
	 * third-party definitions remain compatible with the reporting interfaces.
	 *
	 * @since 1.2.0
	 *
	 * @param string $key Internal crawler identifier.
	 * @return string[] Translated category labels in configured order.
	 */
	private function get_categories_for_key( $key ) {
		$key         = $this->canonical_agent_key( $key );
		$definitions = $this->get_registry()->flat();
		return isset( $definitions[ $key ]['categories'] ) && is_array( $definitions[ $key ]['categories'] )
			? $definitions[ $key ]['categories']
			: array();
	}

	/**
	 * Returns the stable purpose identifiers and translated labels used in reports.
	 *
	 * Definitions expose translated category labels for backward compatibility.
	 * Registered categories use namespaced identifiers so reports do not
	 * depend on translated labels for their stable keys.
	 *
	 * @since 1.2.0
	 *
	 * @return array<string,string> Purpose identifiers mapped to display labels.
	 */
	private function agent_category_taxonomy() {
		$categories = array(
			'traditional_search'  => __( 'Traditional search', 'crawler-record' ),
			'ai_search'           => __( 'AI search', 'crawler-record' ),
			'training_datasets'   => __( 'Training & datasets', 'crawler-record' ),
			'user_triggered'      => __( 'User-triggered', 'crawler-record' ),
			'product_improvement' => __( 'Product improvement', 'crawler-record' ),
		);
		$active = array();
		foreach ( $this->get_registry()->flat() as $definition ) {
			if ( isset( $definition['_dzcr_companion_id'] ) ) {
				$active[ $definition['_dzcr_companion_id'] ] = true;
			}
		}
		foreach ( dzcr_companion_definitions() as $id => $companion ) {
			if ( ! isset( $active[ $id ] ) ) {
				continue;
			}
			foreach ( $companion['purposes'] as $key => $label ) {
				if ( count( $categories ) < 20 && ! isset( $categories[ $key ] ) && ! in_array( $label, $categories, true ) ) {
					$categories[ $key ] = $label;
				}
			}
		}
		return $categories;
	}

	/**
	 * Maps validated category labels to stable dashboard identifiers.
	 *
	 * Unknown extension-defined labels remain available for display but are omitted
	 * from the built-in purpose filter and chart.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $categories Candidate translated category labels.
	 * @return string[] Stable identifiers in public taxonomy order.
	 */
	private function category_ids_for_labels( $categories ) {
		$categories = is_array( $categories ) ? array_values( array_filter( $categories, 'is_string' ) ) : array();
		$ids        = array();
		foreach ( $this->agent_category_taxonomy() as $id => $label ) {
			if ( in_array( $label, $categories, true ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Formats crawler-purpose labels for placement beneath an agent name.
	 * Individual bordered badges visually distinguish adjacent categories.
	 *
	 * @since 1.2.0
	 *
	 * @param mixed $categories Candidate translated category labels.
	 * @return string Escaped category badge markup, or an empty string.
	 */
	private function format_agent_categories( $categories ) {
		$categories = is_array( $categories ) ? array_values( array_filter( $categories, 'is_string' ) ) : array();
		if ( empty( $categories ) ) {
			return '';
		}

		$html = '<div class="dzcr-agent-categories" aria-label="' . esc_attr__( 'Categories', 'crawler-record' ) . '">';
		foreach ( $categories as $category ) {
			$html .= '<span class="dzcr-agent-category">' . esc_html( $category ) . '</span>';
		}
		return $html . '</div>';
	}

    /**
     * Generates the canonical, normalized permalink for the queried singular post.
     *
     * The function guarantees the returned URL does not contain a query string,
     * a fragment identifier, or an empty path.  The result is suitable for storage
     * in post meta and for robots‑txt matching.
     *
     * @since 1.0.0
     *
     * @param int $post_id Optional. Receives the resolved post ID by reference. Default 0.
     * @return string The sanitized absolute URL, or an empty string when no query can be resolved.
     */
    private function current_url_for_post( &$post_id = 0 ) {
        if ( is_admin() || ! is_singular() ) {
            return '';
        }

        $post_id = (int) get_queried_object_id();
        if ( ! $post_id ) {
            return '';
        }

        $url = get_permalink( $post_id );
        if ( ! $url ) {
            return '';
        }

        // Rebuild the permalink from its origin and path so sensitive query and fragment
        // data cannot cross the storage boundary.
        $parts = wp_parse_url( $url );
        if ( empty( $parts['host'] ) || empty( $parts['path'] ) ) {
            return '';
        }

        $scheme = $parts['scheme'] ?? 'https';
        return $scheme . '://' . $parts['host'] . $parts['path'];
    }

    /**
     * Resolves the normalized URL for the current front-end request.
     *
     * Singular requests reuse the dedicated post permalink helper, while non-singular requests
     * such as archives, search results, and taxonomy pages are built from the current WordPress
     * request path. Query strings and fragments are excluded from the returned URL.
     *
     * @since 1.0.0
     *
     * @return string The sanitized absolute URL for the current request, or an empty string when unavailable.
     */
    private function current_url() {
        // Admin requests have no meaningful public crawl URL.
        if ( is_admin() ) {
            return '';
        }

        // Singular content uses its canonical permalink and resolved post identifier.
        if ( is_singular() ) {
            $post_id = 0;
            return $this->current_url_for_post( $post_id );
        }

        // Non-singular public views use WordPress's resolved request path.
        global $wp;
        if ( empty( $wp ) ) {
            return '';
        }

        $url = home_url( add_query_arg( [], $wp->request ) );

        // Rebuild from origin and path to keep this fallback consistent with singular URLs.
        $parts = wp_parse_url( $url );
        if ( empty( $parts['host'] ) || empty( $parts['path'] ) ) {
            return '';
        }

        $scheme = $parts['scheme'] ?? 'https';
        return $scheme . '://' . $parts['host'] . $parts['path'];
    }

    /**
     * Resolves the URL origin and path actually requested before a WordPress redirect.
     *
     * Only safe numeric WordPress content identifiers are retained from the query
     * string. Fragments and all other query parameters are omitted.
     *
     * @since 1.0.0
     *
	 * @param bool $query_omitted Optional. Receives whether any query parameters were omitted.
	 * @return string Validated absolute request URL, or an empty string when unavailable.
	 */
	private function current_requested_url( &$query_omitted = false ) {
		$query_omitted = false;
		if ( is_admin() || ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) || '' === $_SERVER['REQUEST_URI'] ) {
            return '';
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated as a control-character-free absolute path below; generic text sanitization could alter URL bytes.
        $request_uri = wp_unslash( $_SERVER['REQUEST_URI'] );
        if ( ! is_string( $request_uri ) || preg_match( '/[\x00-\x1F\x7F]/', $request_uri ) ) {
            return '';
        }
        $request     = wp_parse_url( $request_uri );
        if ( empty( $request['path'] ) || ! is_string( $request['path'] ) || '/' !== substr( $request['path'], 0, 1 ) ) {
            return '';
        }

        $scheme    = is_ssl() ? 'https' : 'http';
        $authority = $this->validated_request_authority();
        if ( '' === $authority ) {
            return '';
        }

        $url = $scheme . '://' . $authority . $request['path'];
        if ( isset( $request['query'] ) && is_string( $request['query'] ) ) {
            $url .= '?' . $request['query'];
        }

		return $this->filter_url_query_for_storage( $url, $query_omitted );
	}

	/**
	 * Retains only safe WordPress content-routing parameters from a URL.
	 *
	 * Crawler requests can contain private or high-cardinality query values. Numeric
	 * post, page, and attachment identifiers are useful for diagnosing WordPress
	 * canonical redirects without retaining those unrelated values.
	 *
	 * @since 1.1.0
	 *
	 * @param string $url           Candidate URL.
	 * @param bool   $query_omitted Optional. Receives whether any query parameters were omitted.
	 * @return string URL without a fragment and with only approved query parameters.
	 */
	private function filter_url_query_for_storage( string $url, &$query_omitted = false ): string {
		$query_omitted = false;
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return '';
		}

		$base_url = preg_split( '/[?#]/', $url, 2 );
		$base_url = is_array( $base_url ) && isset( $base_url[0] ) ? (string) $base_url[0] : '';
		if ( '' === $base_url || empty( $parts['query'] ) || ! is_string( $parts['query'] ) ) {
			return $base_url;
		}

		$query_values = [];
		wp_parse_str( $parts['query'], $query_values );
		if ( ! is_array( $query_values ) ) {
			return $base_url;
		}

		$approved       = [];
		$approved_keys  = [ 'p', 'page_id', 'attachment_id' ];
		foreach ( [ 'p', 'page_id', 'attachment_id' ] as $key ) {
			if ( ! isset( $query_values[ $key ] ) || ! is_string( $query_values[ $key ] ) || ! preg_match( '/^[0-9]+$/', $query_values[ $key ] ) ) {
				if ( array_key_exists( $key, $query_values ) ) {
					$query_omitted = true;
				}
				continue;
			}

			$value = ltrim( $query_values[ $key ], '0' );
			if ( '' !== $value ) {
				$approved[ $key ] = $value;
			} else {
				$query_omitted = true;
			}
		}

		$seen_keys = [];
		foreach ( explode( '&', $parts['query'] ) as $parameter ) {
			if ( '' === $parameter ) {
				$query_omitted = true;
				continue;
			}
			$pair = explode( '=', $parameter, 2 );
			$key  = urldecode( $pair[0] );
			if ( ! in_array( $key, $approved_keys, true ) ) {
				$query_omitted = true;
				continue;
			}
			if ( isset( $seen_keys[ $key ] ) ) {
				$query_omitted = true;
			}
			$seen_keys[ $key ] = true;
		}

		return $base_url . ( empty( $approved ) ? '' : '?' . http_build_query( $approved, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * Builds an RFC 9309 matching path from a WordPress content URL.
	 *
	 * Plain permalinks identify content through a query component, which participates
	 * in robots path matching. Only the existing safe numeric WordPress routing
	 * parameters are retained so editor diagnostics do not broaden URL-data handling.
	 *
	 * @since 1.2.0
	 *
	 * @param string $url Absolute WordPress content URL.
	 * @return string Absolute path with any approved content-routing query.
	 */
	private function robots_path_from_url( string $url ): string {
		$filtered = $this->filter_url_query_for_storage( $url );
		$parts    = wp_parse_url( $filtered );
		if ( ! is_array( $parts ) ) {
			return '/';
		}
		$path = isset( $parts['path'] ) && is_string( $parts['path'] ) && '' !== $parts['path'] ? $parts['path'] : '/';
		if ( isset( $parts['query'] ) && is_string( $parts['query'] ) && '' !== $parts['query'] ) {
			$path .= '?' . $parts['query'];
		}
		return $path;
	}

	/**
	 * Returns a validated request host and optional port, falling back to the site URL.
	 *
	 * The Host header is used only to describe the incoming request. It is never used
	 * for redirects, filesystem access, or outbound requests.
	 *
	 * @since 1.0.0
	 *
	 * @return string Validated host authority or an empty string.
	 */
	private function validated_request_authority(): string {
		$home      = wp_parse_url( home_url( '/' ) );
		$fallback  = $this->format_validated_authority(
			isset( $home['host'] ) ? (string) $home['host'] : '',
			isset( $home['port'] ) ? (int) $home['port'] : 0
		);
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The raw authority is length/control-character checked, parsed, and normalized by format_validated_authority(); invalid input falls back to home_url().
		$raw_host  = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : '';
		if ( ! is_string( $raw_host ) || '' === $raw_host || strlen( $raw_host ) > 261 || preg_match( '/[\x00-\x20\x7F]/', $raw_host ) ) {
			return $fallback;
		}

		$parsed = wp_parse_url( 'http://' . $raw_host );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) || isset( $parsed['query'] ) || isset( $parsed['fragment'] ) || ( isset( $parsed['path'] ) && '' !== $parsed['path'] ) ) {
			return $fallback;
		}

		$authority = $this->format_validated_authority(
			(string) $parsed['host'],
			isset( $parsed['port'] ) ? (int) $parsed['port'] : 0
		);
		if ( '' === $authority ) {
			return $fallback;
		}

		$configured_authorities = array_filter(
			array(
				$fallback,
				$this->configured_site_authority(),
			)
		);
		$allowed                = $configured_authorities;
		foreach ( $configured_authorities as $configured_authority ) {
			$counterpart = $this->www_counterpart_authority( $configured_authority );
			if ( '' !== $counterpart ) {
				$allowed[] = $counterpart;
			}
		}
		try {
			/**
			 * Filters validated host authorities that may be retained in crawler URLs.
			 *
			 * Values approve additional exact host aliases for retention, not automatic
			 * linking in reports. They must be hostnames or IP addresses with an optional
			 * port. Invalid entries are ignored. The configured home and site authorities
			 * and their leading-www counterparts remain allowed.
			 *
			 * @since 1.0.0
			 *
			 * @param string[] $allowed Allowed authorities.
			 */
			$filtered_allowed = apply_filters( 'dzcr_allowed_request_authorities', $allowed );
			if ( is_array( $filtered_allowed ) ) {
				$allowed = array_merge( $allowed, $filtered_allowed );
			}
		} catch ( Throwable $error ) {
			// Retain the configured-site allowlist if an extension fails.
		}

		$allowed = array_values( array_unique( array_filter( array_map( array( $this, 'normalize_request_authority' ), $allowed ) ) ) );
		return in_array( $authority, $allowed, true ) ? $authority : $fallback;
	}

	/**
	 * Returns the validated authority configured by site_url().
	 *
	 * @since 1.0.0
	 *
	 * @return string Normalized site host and optional port, or an empty string.
	 */
	private function configured_site_authority(): string {
		$site = wp_parse_url( site_url( '/' ) );
		return $this->format_validated_authority(
			isset( $site['host'] ) ? (string) $site['host'] : '',
			isset( $site['port'] ) ? (int) $site['port'] : 0
		);
	}

	/**
	 * Returns the leading-www counterpart of a configured hostname authority.
	 *
	 * Exactly one leading `www.` label is added or removed while preserving the
	 * configured port. IP addresses do not have automatic hostname aliases.
	 *
	 * @since 1.0.0
	 *
	 * @param string $authority Validated configured hostname and optional port.
	 * @return string Validated counterpart authority, or an empty string for IP
	 *                addresses or invalid input.
	 */
	private function www_counterpart_authority( string $authority ): string {
		$parsed = wp_parse_url( 'http://' . $authority );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return '';
		}

		$host = strtolower( trim( (string) $parsed['host'], '[]' ) );
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return '';
		}

		$counterpart = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
		return $this->format_validated_authority(
			$counterpart,
			isset( $parsed['port'] ) ? (int) $parsed['port'] : 0
		);
	}

	/**
	 * Normalizes one filtered host authority, rejecting paths and credentials.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $authority Hostname or IP address with an optional port.
	 * @return string Normalized authority, or an empty string when invalid.
	 */
	private function normalize_request_authority( $authority ): string {
		if ( ! is_string( $authority ) || '' === $authority || strlen( $authority ) > 261 || preg_match( '/[\x00-\x20\x7F]/', $authority ) ) {
			return '';
		}
		$parsed = wp_parse_url( 'http://' . $authority );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || isset( $parsed['user'] ) || isset( $parsed['pass'] ) || isset( $parsed['query'] ) || isset( $parsed['fragment'] ) || ( isset( $parsed['path'] ) && '' !== $parsed['path'] ) ) {
			return '';
		}
		return $this->format_validated_authority(
			(string) $parsed['host'],
			isset( $parsed['port'] ) ? (int) $parsed['port'] : 0
		);
	}

	/**
	 * Validates and formats a hostname or IP address plus optional port.
	 *
	 * @since 1.0.0
	 *
	 * @param string $host Candidate hostname or IP address.
	 * @param int    $port Optional. TCP port. Default 0.
	 * @return string Validated authority or an empty string.
	 */
	private function format_validated_authority( string $host, int $port = 0 ): string {
		$host = strtolower( trim( $host, '[]' ) );
		if ( '' === $host || strlen( $host ) > 253 || $port < 0 || $port > 65535 ) {
			return '';
		}

		$is_ipv4 = false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		$is_ipv6 = false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		if ( ! $is_ipv4 && ! $is_ipv6 ) {
			$labels = explode( '.', rtrim( $host, '.' ) );
			foreach ( $labels as $label ) {
				if ( '' === $label || strlen( $label ) > 63 || ! preg_match( '/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i', $label ) ) {
					return '';
				}
			}
			$host = implode( '.', $labels );
		}

		$authority = $is_ipv6 ? '[' . $host . ']' : $host;
		return $authority . ( $port > 0 ? ':' . $port : '' );
	}

	/**
	 * Observes destinations sent through wp_redirect() without modifying them.
	 *
	 * @since 1.0.0
	 *
	 * @param string $location Redirect destination.
	 * @param int    $status   Redirect response status.
	 * @return string Unmodified destination.
	 */
	public function capture_wp_redirect( $location, $status ) {
		if ( is_string( $location ) && (int) $status >= 300 && (int) $status < 400 ) {
			$this->dzcr_redirect_location = $location;
		} else {
			$this->dzcr_redirect_location = '';
		}
		return $location;
	}

	/**
	 * Quickly rejects ordinary browsers before translated crawler definitions are built.
	 *
	 * Extensions that filter crawler definitions always receive the full matching path,
	 * because their custom patterns may not contain any bundled crawler marker.
	 *
	 * @since 1.1.0
	 *
	 * @param string $ua Bounded user-agent string.
	 * @return bool Whether bundled or filtered definitions could match the user agent.
	 */
	private function may_match_crawler( string $ua ): bool {
		if ( false !== has_filter( 'dzcr_agent_groups' ) ) {
			return true;
		}
		return 1 === preg_match( '/(?:Googlebot|Google-Agent|bingbot|OAI-SearchBot|ChatGPT-User|GPTBot|ClaudeBot|Claude-User|Claude-SearchBot|Claude-Agent|PerplexityBot|Perplexity-User|meta-externalagent|meta-externalfetcher|meta-webindexer|Applebot|Amazonbot|Amzn-SearchBot|Amzn-User|DuckDuckBot|DuckAssistBot|CCBot)/i', $ua ) || dzcr_companion_marker_matches( $ua );
	}


    /**
     * Core routine that records bot visit timestamps when the current request matches a known crawler.
     *
     * The method is executed after WordPress resolves the front-end query (`wp`).
     * 1. It exits immediately for admin screens, REST requests, feeds, or
     *    when the `User‑Agent` header is missing or too long.
     * 2. The UA string is matched against the compiled regex list.
     * 3. The matched request is staged and committed on shutdown, when its final
     *    PHP-visible HTTP response code is available; server-error responses are excluded.
     *
     * @since 1.0.0
     */
    public function maybe_record_last_seen() {
        if ( is_preview() || is_feed() ) return;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) return;
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) return;

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized on the next line and accepted only when exactly GET or HEAD.
        $raw_method = isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? wp_unslash( $_SERVER['REQUEST_METHOD'] ) : 'GET';
        $method = strtoupper( sanitize_text_field( $raw_method ) );
        if ( 'GET' !== $method && 'HEAD' !== $method ) return;

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Bounded and sanitized on the next line before matching or persistence.
        $raw_ua = isset( $_SERVER['HTTP_USER_AGENT'] ) && is_string( $_SERVER['HTTP_USER_AGENT'] ) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
        $ua = sanitize_text_field( substr( $raw_ua, 0, 513 ) );
        if ( '' === $ua ) return;
        if ( strlen( $ua ) > 512 ) $ua = substr( $ua, 0, 512 );

		if ( ! $this->may_match_crawler( $ua ) ) return;

			// Deliberately retain every matching definition; custom filters may overlap.
			try {
				$matched_keys = $this->get_registry()->matching_keys( $ua );
		} catch ( Throwable $error ) {
			// Tracking is nonessential; malformed extension callbacks must not affect delivery.
			return;
		}

	        if ( empty( $matched_keys ) ) {
	            return;
	        }

	        $now           = microtime( true );
	        $post_id       = 0;
	        $post_url      = $this->current_url_for_post( $post_id );
			$query_omitted = false;
			$current_url   = $this->current_requested_url( $query_omitted );
	        if ( '' === $current_url ) {
	            $current_url = $post_url ? $post_url : $this->current_url();
	        }
	        if ( '' === $current_url ) return;

		$this->dzcr_pending_visit = [
            'keys'        => $matched_keys,
            'ua'          => $ua,
			'ts'          => $now,
			'post_id'     => $post_id,
			'current_url' => $current_url,
			'query_omitted' => $query_omitted,
            'is_404'      => is_404(),
        ];

        add_action( 'shutdown', [ $this, 'commit_pending_visit' ], 0 );
    }

    /**
     * Commits a staged crawler visit with the final response status observable by PHP.
     *
     * The response status can be changed by themes, plugins, or WordPress redirect logic
     * after the `wp` action. Observed or filtered 5xx responses are excluded entirely.
     * Other visits retain the existing per-post throttle and sitewide duplicate
     * and burst controls before updating metadata, history, and activity.
     *
     * @since 1.0.0
     */
    public function commit_pending_visit() {
        if ( empty( $this->dzcr_pending_visit ) || ! is_array( $this->dzcr_pending_visit ) ) {
            return;
        }

        $visit                    = $this->dzcr_pending_visit;
        $this->dzcr_pending_visit = null;

        try {
            $this->persist_pending_visit( $visit );
        } catch ( Throwable $error ) {
            // Tracking is nonessential and must never interrupt response shutdown.
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                @error_log( 'Crawler Record shutdown tracking failed: ' . get_class( $error ) );
            }
        }
    }

	/**
	 * Returns the final redirect metadata observable by PHP for one response.
	 *
	 * A Location header visible at shutdown takes precedence over a destination
	 * previously observed through wp_redirect(). Only safe numeric WordPress content
	 * identifiers are retained from the resolved destination's query string.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $status     Final response status.
	 * @param string $source_url Validated absolute request URL.
	 * @return array<string,mixed> Optional redirect fields for a stored visit.
	 */
	private function captured_redirect_data( int $status, string $source_url ): array {
		if ( $status < 300 || $status >= 400 || 304 === $status ) {
			return [];
		}

		$location = $this->dzcr_redirect_location;
		if ( function_exists( 'headers_list' ) ) {
			foreach ( headers_list() as $header ) {
				if ( is_string( $header ) && preg_match( '/^Location\s*:\s*(.+)$/i', $header, $matches ) ) {
					$location = trim( $matches[1] );
				}
			}
		}
		if ( '' === $location || preg_match( '/[\x00-\x1F\x7F]/', $location ) ) {
			return [];
		}

		$absolute = WP_Http::make_absolute_url( $location, $source_url );
		$parts    = wp_parse_url( $absolute );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return [];
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return [];
		}
		$authority = $this->format_validated_authority(
			(string) $parts['host'],
			isset( $parts['port'] ) ? (int) $parts['port'] : 0
		);
		if ( '' === $authority ) {
			return [];
		}

		$path        = isset( $parts['path'] ) && '' !== $parts['path'] ? (string) $parts['path'] : '/';
		$destination = $scheme . '://' . $authority . $path;
		if ( isset( $parts['query'] ) && is_string( $parts['query'] ) ) {
			$destination .= '?' . $parts['query'];
		}
		$redirect_query_omitted = false;
		$destination = $this->filter_url_query_for_storage( $destination, $redirect_query_omitted );
		if ( $this->is_url_length_rejected( $destination ) ) {
			return [ 'redirect_omitted' => true ];
		}

		$excessive = $this->is_url_length_excessive( $destination );
		$stored     = $this->sanitize_url_for_storage( $destination );
		if ( '' === $stored ) {
			return [];
		}

		$redirect_data = [
			'redirect_url'       => $stored,
			'redirect_excessive' => $excessive,
		];
		if ( $redirect_query_omitted ) {
			$redirect_data['redirect_query_omitted'] = true;
		}
		return $redirect_data;
	}

    /**
     * Persists a staged visit. Called only inside the shutdown exception boundary.
     *
     * Observed 5xx responses exit before extension filters run. Filtered 5xx responses
     * also exit before any visit-related option or metadata reads and writes, leaving
     * historical data and first-activity timestamps untouched.
     *
     * @since 1.0.0
     *
     * @param array<string,mixed> $visit Staged crawler visit context.
     */
	private function persist_pending_visit( array $visit ) {

        $status = http_response_code();
        if ( ! is_int( $status ) || $status < 100 || $status > 599 ) {
            $status = ! empty( $visit['is_404'] ) ? 404 : 200;
        }

		if ( $status >= 500 && $status <= 599 ) {
			return;
		}

		/**
		 * Filters the final response status stored for a crawler visit.
		 *
		 * Values outside the HTTP range are ignored in favor of the response observed
		 * by PHP. Exceptions likewise preserve the observed response status. Observed
		 * 5xx responses never reach this filter; returning 5xx excludes the entire visit.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $status Final PHP-visible HTTP response status.
		 * @param array $visit  Staged visit context.
		 */
		$unfiltered_status = $status;
        try {
			$filtered_status = apply_filters( 'dzcr_captured_response_status', $status, $visit );
			$status = is_scalar( $filtered_status ) && is_numeric( $filtered_status ) ? (int) $filtered_status : $unfiltered_status;
		} catch ( Throwable $error ) {
			// Preserve the original PHP-visible status if an extension fails.
			$status = $unfiltered_status;
		}
		if ( $status < 100 || $status > 599 ) {
			$status = $unfiltered_status;
		}

		if ( $status >= 500 && $status <= 599 ) {
			return;
		}

		$now         = (float) $visit['ts'];
		add_option( 'dzcr_first_activity_at', (string) $now, '', true );
        $ua          = (string) $visit['ua'];
        $post_id     = (int) $visit['post_id'];
		$current_url = (string) $visit['current_url'];
		$query_omitted = ! empty( $visit['query_omitted'] );
		$current_url_excessive = $this->is_url_length_excessive( $current_url );
		$stored_current_url = $this->sanitize_url_for_storage( $current_url );
		$redirect_data = [];
		try {
			$redirect_data = $this->captured_redirect_data( $status, $current_url );
		} catch ( Throwable $error ) {
			// Redirect diagnostics are optional; never discard the underlying visit.
			$redirect_data = [];
		}
		try {
			/**
			 * Filters the minimum interval between per-post metadata updates.
			 *
			 * Sitewide retained activity uses separate duplicate and burst controls.
			 *
			 * @since 1.0.0
			 *
			 * @param int $seconds Minimum number of seconds between updates.
			 */
			$filtered_throttle = apply_filters( 'dzcr_throttle_window', 10 * MINUTE_IN_SECONDS );
			$throttle = is_scalar( $filtered_throttle ) && is_numeric( $filtered_throttle ) ? max( 0, (int) $filtered_throttle ) : 10 * MINUTE_IN_SECONDS;
		} catch ( Throwable $error ) {
			$throttle = 10 * MINUTE_IN_SECONDS;
		}

		foreach ( (array) $visit['keys'] as $key ) {
			if ( ! isset( $this->get_agents_flat()[ $key ] ) ) {
				continue;
			}

			$state = $this->dzcr_storage->get_state( $key );
			if ( ! $this->should_persist_visit( $state, $stored_current_url, $status, $now, $query_omitted ) ) {
				continue;
			}

			// Keep page-level metadata, but use its timestamp instead of option-backed transients.
			if ( $post_id ) {
				$meta_key = $this->dzcr_meta_prefix . $key;
				$previous_post_seen = (float) get_post_meta( $post_id, $meta_key, true );
				if ( ! $throttle || $now - $previous_post_seen >= $throttle ) {
					update_post_meta( $post_id, $meta_key, (string) $now );
					update_post_meta( $post_id, '_dzcr_lastua_' . $key, $ua );
					$state['last_post_id'] = $post_id;
				}
			}

			if ( $stored_current_url ) {
				$history_row = [
					'ts'     => (string) $now,
					'url'    => $stored_current_url,
					'status' => $status,
					'excessive' => $current_url_excessive,
				];
				if ( $query_omitted ) {
					$history_row['query_omitted'] = true;
				}
				$history_row = array_merge( $history_row, $redirect_data );
				array_unshift( $state['history'], $history_row );
				$state['history'] = array_slice( $state['history'], 0, $this->get_recent_pages_limit() );
				$latest_row = [
					'ts'        => (string) $now,
					'url'       => $stored_current_url,
					'ua'        => $ua,
					'status'    => $status,
					'excessive' => $current_url_excessive,
					'post_id'   => $post_id,
				];
				if ( $query_omitted ) {
					$latest_row['query_omitted'] = true;
				}
				$state['latest'] = array_merge( $latest_row, $redirect_data );
			}

			$state['last_seen'] = (string) $now;
			$state['last_ua']   = $ua;
			$date = wp_date( 'Y-m-d', (int) floor( $now ), wp_timezone() );
			if ( ! isset( $state['daily'][ $date ] ) || ! is_array( $state['daily'][ $date ] ) ) {
				$state['daily'][ $date ] = [ 'total' => 0, 'statuses' => [] ];
			}
			$status_key = $status >= 100 && $status <= 599 ? (string) $status : '0';
			$state['daily'][ $date ]['total']++;
			$state['daily'][ $date ]['statuses'][ $status_key ] = isset( $state['daily'][ $date ]['statuses'][ $status_key ] )
				? (int) $state['daily'][ $date ]['statuses'][ $status_key ] + 1
				: 1;
			$this->dzcr_storage->save_state( $key, $state );
		}
    }

	/**
	 * Determines whether a matched visit should consume a database write.
	 *
	 * Rapid duplicates are suppressed only when crawler, normalized URL, query-omission
	 * state, and status are identical. A generous per-crawler ceiling bounds pathological
	 * streams while leaving distinct ordinary crawl activity intact.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $state  Current normalized crawler state.
	 * @param string              $url    Normalized stored URL, or empty when rejected.
	 * @param int                 $status Final HTTP response code.
	 * @param float               $now    Visit timestamp, including optional microseconds.
	 * @param bool                $query_omitted Whether the source contained omitted query parameters.
	 * @return bool Whether downstream state and metadata writes should proceed.
	 */
	private function should_persist_visit( array $state, string $url, int $status, float $now, bool $query_omitted = false ): bool {
		try {
			/**
			 * Filters the interval used to suppress identical retained visits.
			 *
			 * @since 1.0.0
			 *
			 * @param int $seconds Duplicate-suppression interval in seconds.
			 */
			$filtered_duplicate_window = apply_filters( 'dzcr_duplicate_visit_window', 30 );
			$duplicate_window = is_scalar( $filtered_duplicate_window ) && is_numeric( $filtered_duplicate_window )
				? max( 0, min( 300, (int) $filtered_duplicate_window ) )
				: 30;
		} catch ( Throwable $error ) {
			$duplicate_window = 30;
		}
		if ( '' === $url && $duplicate_window > 0 && isset( $state['last_seen'] ) && is_scalar( $state['last_seen'] ) && is_numeric( $state['last_seen'] ) ) {
			$age = $now - (float) $state['last_seen'];
			if ( $age >= 0 && $age < $duplicate_window ) {
				return false;
			}
		}

		try {
			/**
			 * Filters the rolling interval used by the emergency visit ceiling.
			 *
			 * @since 1.0.0
			 *
			 * @param int $seconds Burst-measurement interval in seconds.
			 */
			$filtered_burst_window = apply_filters( 'dzcr_visit_burst_window', MINUTE_IN_SECONDS );
			$burst_window = is_scalar( $filtered_burst_window ) && is_numeric( $filtered_burst_window )
				? max( 1, min( 10 * MINUTE_IN_SECONDS, (int) $filtered_burst_window ) )
				: MINUTE_IN_SECONDS;
			/**
			 * Filters the maximum retained visits allowed inside the burst interval.
			 *
			 * @since 1.0.0
			 *
			 * @param int $visits Maximum visits retained during the interval.
			 */
			$filtered_burst_limit = apply_filters( 'dzcr_visit_burst_limit', 50 );
			$burst_limit = is_scalar( $filtered_burst_limit ) && is_numeric( $filtered_burst_limit )
				? max( 1, min( 500, (int) $filtered_burst_limit ) )
				: 50;
		} catch ( Throwable $error ) {
			$burst_window = MINUTE_IN_SECONDS;
			$burst_limit  = 50;
		}

		$recent_in_burst = 0;
		foreach ( isset( $state['history'] ) && is_array( $state['history'] ) ? $state['history'] : array() as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['ts'] ) || ! is_scalar( $row['ts'] ) || ! is_numeric( $row['ts'] ) ) {
				continue;
			}
			$age = $now - (float) $row['ts'];
			if ( $age < 0 ) {
				continue;
			}
			if ( $age < $burst_window ) {
				$recent_in_burst++;
			}
			if ( $duplicate_window > 0 && $age < $duplicate_window && isset( $row['url'], $row['status'] ) && (string) $row['url'] === $url && (int) $row['status'] === $status && ! empty( $row['query_omitted'] ) === $query_omitted ) {
				return false;
			}
		}

		return $recent_in_burst < $burst_limit;
	}

    /**
     * Registers the “Crawler Record” meta‑box on the post editing screen.
     *
     * The meta‑box is added to the *Advanced* context so that it does not clutter the editor
     * for non‑technical users.  It is only visible to capable editors (users with
     * `edit_post` capability).
     *
     *
     * @since 1.0.0
     */
    public function register_meta_box() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
        add_meta_box(
            'dzcr_last_seen_box',
            __( 'Crawler Record', 'crawler-record' ),
            [ $this, 'render_meta_box' ],
            null,
            'advanced',
            'default'
        );
    }

    /**
     * Renders the contents of the “Crawler Record” meta‑box.
     *
     * Reports the effective AI-training preference for the content path, then generates
     * a table listing every tracked agent, its last-seen timestamp, and robots.txt
     * allow/blocked status. Collapsible details expose the matched policy or crawler
     * rule and the exact User-Agent string used for the most recent hit.
     *
     * @since 1.0.0
     *
     * @param WP_Post $post The post object currently being edited.
     */
    public function render_meta_box( $post ) {
        if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_post', $post->ID ) ) {
            echo '<p>' . esc_html__( 'You do not have permission to view this data.', 'crawler-record' ) . '</p>';
            return;
        }

		$this->render_discouraged_notice( true );

		$permalink = get_permalink( $post );
		$path      = $this->robots_path_from_url( is_string( $permalink ) ? $permalink : '' );

        $rows = [];
        foreach ( $this->get_agents_flat() as $key => $_ ) {
            $ts      = (float) get_post_meta( $post->ID, $this->dzcr_meta_prefix . $key, true );
            $last_ua = (string) get_post_meta( $post->ID, '_dzcr_lastua_' . $key, true );

            $diag   = [ 'group' => '-', 'rule' => '-' ];
			$status = $this->robots_status_for_agent_path( $key, $path, $diag );

			$rows[] = [
				'key'    => $key,
				'label'  => $this->get_label_for_key( $key ),
				'categories' => $this->get_categories_for_key( $key ),
                'ts'     => $ts,
                'status' => $status,
                'diag'   => $diag,
                'ua'     => $last_ua,
                'na' => $this->is_robots_only_agent( $key ),
            ];
        }

        usort(
            $rows,
			/**
			 * Sorts crawler rows from most recently seen to least recently seen.
			 *
			 * @since 1.0.0
			 *
			 * @param array $a First crawler row.
			 * @param array $b Second crawler row.
			 * @return int Sort comparison result.
			 */
            function( $a, $b ) {
                if ( $a['ts'] === $b['ts'] ) return 0;
                return ( $a['ts'] > $b['ts'] ) ? -1 : 1;
            }
        );

		echo '<div class="dzcr-last-seen">';
		echo '<p style="margin-top:0;color:#555;">' . esc_html__( 'Latest recorded request to this content matching each tracked crawler user-agent. robots.txt status evaluates this URL path without making an external request.', 'crawler-record' ) . '</p>';
		$can_view_reports = current_user_can( 'manage_options' );
		if ( $can_view_reports ) {
			echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG ) ) . '">' . esc_html__( 'View Crawler Record dashboard', 'crawler-record' ) . '</a></p>';
		}
		$this->render_recency_key();
        echo '<table class="widefat striped dzcr-meta-table" style="margin-top:8px;">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Crawler visits and robots.txt status for this content', 'crawler-record' ) . '</caption>';
        echo '<thead><tr>';
        echo '<th scope="col">' . esc_html__( 'Agent', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Last Seen', 'crawler-record' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'robots.txt status', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $rows as $row ) {
            $na = ! empty( $row['na'] );

			// Robots-only controls have no observed user-agent string to disclose.
			$agent_label = esc_html( $row['label'] );
			if ( $can_view_reports ) {
				$agent_label = '<a href="' . esc_url( $this->agent_detail_url( $row['key'] ) ) . '">' . $agent_label . '</a>';
			}
			$ua_label   = '<strong>' . $agent_label . '</strong>' . $this->format_agent_categories( $row['categories'] );
            $ua_details = $na ? '' : (
                '<details style="margin-top:6px;"><summary>' . esc_html__( 'Last UA string', 'crawler-record' ) . '</summary>'
                . ( $row['ua'] ? '<code style="display:block;white-space:normal;word-break:break-all;margin-top:4px;">' . esc_html( $row['ua'] ) . '</code>' : '<em>-</em>' )
                . '</details>'
            );

            echo '<tr>';
            echo '<td data-label="' . esc_attr__( 'Agent', 'crawler-record' ) . '">' . wp_kses_post( $ua_label . $ua_details ) . '</td>';
            echo $na ? '<td data-label="' . esc_attr__( 'Last Seen', 'crawler-record' ) . '"><em>N/A</em></td>' : '<td data-label="' . esc_attr__( 'Last Seen', 'crawler-record' ) . '"><span class="dzcr-recency-dot" style="font-size:17px;line-height:1;vertical-align:-1px;color:#646970;" aria-hidden="true">' . esc_html( $this->recency_icon( $row['ts'] ) ) . '</span>' . wp_kses_post( $this->format_last_seen_cell( $row['ts'] ) ) . '</td>';
			$comparison_link = 'google_extended' === $row['key'] ? $this->ai_training_comparison_link( 'dzcr-ai-training-preference' ) : '';
            echo '<td data-label="' . esc_attr__( 'robots.txt status', 'crawler-record' ) . '">' . wp_kses_post( $this->render_status_badge_expandable( $row['status'], $row['diag'] ) . $comparison_link ) . '</td>';
            echo '</tr>';
        }

		echo '</tbody></table>';
		$this->render_ai_training_preference_for_path( $path );
		echo '</div>';
    }

    /**
     * Adds a “Crawler Record” node to the front‑end admin bar with context‑aware children.
     *
     * The node is only shown to logged‑in users viewing the front‑end (not the admin).  Depending
     * on whether the current page is singular or generic, the children list will display
     * per‑post or site‑wide last‑seen data for each crawler.
     *
     * @since 1.0.0
     *
     * @param WP_Admin_Bar $wp_admin_bar The admin bar instance.
     */
    public function admin_bar_node( $wp_admin_bar ) {
        // Limit the operational shortcut to administrators viewing public pages.
        if ( ! current_user_can( 'manage_options' ) || is_admin() ) {
            return;
        }

        $admin_page_url = admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG );

        // The parent node provides a stable route to the complete dashboard.
        $wp_admin_bar->add_node( [
            'id'    => 'dzcr_crawler_record',
            'title' => 'Crawler Record',
            'href'  => $admin_page_url,
        ] );

		// Families retain registry order; recency indicators appear only on individual crawlers.
		/**
		 * Adds provider and crawler nodes for one reporting context.
		 *
		 * The callback shares the controller's normalized registry and presenter while
		 * varying only the post, URL, or site-wide lookup used for each child node.
		 *
		 * @since 1.0.0
		 *
		 * @param string $parent_id Parent admin-bar node identifier.
		 * @param array  $context   Lookup mode and optional post or URL value.
		 */
			$add_children = function( $parent_id, $context ) use ( $wp_admin_bar ) {
				if ( ! isset( $context['type'] ) || 'post' !== $context['type'] ) {
					$state_keys = [];
					foreach ( $this->get_agent_groups() as $wrap ) {
						foreach ( array_keys( $wrap['items'] ) as $key ) {
							if ( ! $this->is_robots_only_agent( $key ) ) {
								$state_keys[] = $key;
							}
						}
					}
					$prime_url = isset( $context['type'], $context['url'] ) && 'url' === $context['type'] ? (string) $context['url'] : '';
					$this->dzcr_storage->prime_states( $state_keys, $prime_url );
				}
				foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
				$group_node_id = 'dzcr_crawler_group_' . sanitize_key( $group_label ) . '_' . $parent_id;
				$agent_rows    = [];

				foreach ( $wrap['items'] as $key => $_def ) {
					if ( $this->is_robots_only_agent( $key ) ) {
                        continue;
                    }

                    $label = $this->get_label_for_key( $key );

                    if ( isset( $context['type'] ) && 'post' === $context['type'] ) {
                        $ts = get_post_meta( $context['post_id'], $this->dzcr_meta_prefix . $key, true );
					} elseif ( isset( $context['type'] ) && 'url' === $context['type'] ) {
                        $hash = md5( $context['url'] );
                        $legacy_ts = (float) get_option( $this->dzcr_url_prefix . $key . '_' . $hash, 0 );
                        $history_ts = $this->recent_timestamp_for_agent_url( $key, $context['url'] );
                        $ts = max( $legacy_ts, $history_ts );
					} else {
						$state = $this->dzcr_storage->get_state( $key );
						$ts = (float) $state['last_seen'];
                    }

					$agent_icon = '<span style="display:inline-block;min-width:1.1em;font-size:16px;line-height:1;vertical-align:-1px;color:#b4b9be;" aria-hidden="true">' . esc_html( $this->recency_icon( $ts ) ) . '</span>';
					$agent_rows[] = [
						'id'     => 'dzcr_crawler_record_' . ( $context['type'] ?? 'site' ) . '_' . $key . '_' . $parent_id,
						'title'  => $agent_icon . ' ' . $this->format_admin_bar_line( $label, $ts, '' ),
						'href'   => $this->agent_detail_url( $key ),
						'parent' => $group_node_id,
					];
				}

				$wp_admin_bar->add_node( [
					'id'     => $group_node_id,
					'title'  => esc_html( $group_label ),
					'parent' => $parent_id,
				] );

				foreach ( $agent_rows as $agent_row ) {
					$wp_admin_bar->add_node( $agent_row );
				}
			}
		};

        if ( is_singular() ) {
            $add_children( 'dzcr_crawler_record', [ 'type' => 'post', 'post_id' => (int) get_queried_object_id() ] );
        } else {
            $url = $this->current_requested_url();
            if ( '' === $url ) {
                $url = $this->current_url();
            }
            if ( $url ) {
                $add_children( 'dzcr_crawler_record', [ 'type' => 'url', 'url' => $url ] );
            } else {
                $add_children( 'dzcr_crawler_record', [ 'type' => 'site' ] );
            }
        }
    }

    /**
     * Registers the top-level Crawler Record admin page.
     *
     * The page owns the top-level menu that also contains the response-status reports.
     *
     * @since 1.0.0
     */
    public function register_admin_page() {
        $this->dzcr_admin_hook = add_menu_page(
            __( 'Crawler Record', 'crawler-record' ),
            __( 'Crawler Record', 'crawler-record' ),
            'manage_options',
            DZCR_ADMIN_SLUG,
            [ $this, 'render_admin_page' ],
            'dashicons-search',
            null
        );
    }

	/**
	 * Registers retained 2xx, redirect, and 4xx status reports beneath Crawler Record.
	 *
	 * @since 1.0.0
	 */
	public function register_status_report_pages() {
		add_submenu_page(
			DZCR_ADMIN_SLUG,
			__( 'Crawler Record', 'crawler-record' ),
			__( 'Dashboard', 'crawler-record' ),
			'manage_options',
			DZCR_ADMIN_SLUG,
			[ $this, 'render_admin_page' ]
		);
		$this->dzcr_successes_hook = add_submenu_page(
			DZCR_ADMIN_SLUG,
			__( 'Successful crawler visits (2xx)', 'crawler-record' ),
			__( 'Successful visits (2xx)', 'crawler-record' ),
			'manage_options',
			DZCR_SUCCESSES_SLUG,
			[ $this, 'render_successes_report_page' ]
		);
		$this->dzcr_redirects_hook = add_submenu_page(
			DZCR_ADMIN_SLUG,
			__( 'Redirected crawler visits (3xx)', 'crawler-record' ),
			__( 'Redirected visits (3xx)', 'crawler-record' ),
			'manage_options',
			DZCR_REDIRECTS_SLUG,
			[ $this, 'render_redirects_report_page' ]
		);
		$this->dzcr_statuses_hook = add_submenu_page(
			DZCR_ADMIN_SLUG,
			__( 'Crawler request errors (4xx)', 'crawler-record' ),
			__( 'Request errors (4xx)', 'crawler-record' ),
			'manage_options',
			DZCR_STATUSES_SLUG,
			[ $this, 'render_statuses_report_page' ]
		);
	}

    /**
     * Registers the hidden crawler detail page used to show recent page visits.
     *
     * The page does not appear in the WordPress admin navigation, but it can be opened
     * directly by administrators through links rendered in the plugin interface.
     *
     * @since 1.0.0
     */
    public function register_agent_detail_page() {
        $this->dzcr_detail_hook = add_submenu_page(
            null,
            __( 'Crawler Recent Pages', 'crawler-record' ),
            __( 'Crawler Recent Pages', 'crawler-record' ),
            'manage_options',
            DZCR_AGENT_DETAIL_SLUG,
            [ $this, 'render_agent_detail_page' ]
        );
    }

    /**
     * Renders the public dashboard for all tracked agents.
     *
     * The page lists each bot's last-seen timestamp, last URL, and robots.txt result for
     * the site's home path. A separate summary beneath the table reports configured
     * cross-vendor AI-training preference rules without enumerating site content.
     *
     * @since 1.0.0
     */
    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ) );
        }
		echo '<div class="wrap"><h1>' . esc_html__( 'Crawler Record', 'crawler-record' ) . '</h1>';
		$this->render_discouraged_notice();

		try {
			/**
			 * Filters the site-relative path used for dashboard robots.txt status.
			 *
			 * The value must begin with a slash; invalid values fall back to the home path.
			 *
			 * @since 1.0.0
			 *
			 * @param string $path Site-relative path evaluated on the dashboard.
			 */
			$filtered_home_path = apply_filters( 'dzcr_admin_home_path', '/' );
			$home_path = is_string( $filtered_home_path ) && '/' === substr( $filtered_home_path, 0, 1 ) ? $filtered_home_path : '/';
		} catch ( Throwable $error ) {
			$home_path = '/';
		}

		echo '<p style="margin-top:10px;">' . esc_html__( 'See when known search-engine and AI crawlers visit your site, which pages they request, and how your site responds. Use this dashboard to understand recent crawler activity and spot redirects or missing pages that may need attention.', 'crawler-record' ) . '</p>';
		echo '<p style="margin-top:10px;">' . esc_html__( 'The activity summaries and charts use a rolling 28-day window. Use the controls above the crawler table to narrow its rows by last-seen status and purpose.', 'crawler-record' ) . '</p>';
        echo '<p style="margin-top:10px;">' . sprintf(
        /* translators: %s: link to the plugin usage guide on the developer website. */
        esc_html__( 'Learn %s.', 'crawler-record' ),
        '<a href="' . esc_url( 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/' ) . '" target="_blank" rel="noopener noreferrer"><strong>' . esc_html__( 'how to use this plugin', 'crawler-record' ) . '</strong></a>'
    ) . '</p>';

        $agent_groups    = $this->get_agent_groups();
		$latest_by_agent = [];
		foreach ( $agent_groups as $wrap ) {
			foreach ( array_keys( $wrap['items'] ) as $key ) {
				if ( ! $this->is_robots_only_agent( $key ) ) {
					$latest_by_agent[ $key ] = $this->compute_agent_latest( $key );
				}
			}
		}

		$this->render_recency_overview( $agent_groups, $latest_by_agent );
		$this->render_recent_activity_dashboard( '', 'main', null, $latest_by_agent );
		echo '<section class="dzcr-agents-container" aria-labelledby="dzcr-agents-title">';
		echo '<div class="dzcr-agents-heading">';
		echo '<h2 id="dzcr-agents-title" class="dzcr-agents-title">' . esc_html__( 'Recent Visits by Crawler', 'crawler-record' ) . '</h2>';
		echo '<p>' . esc_html__( 'Below is the latest visit from each crawler tracked by this plugin.', 'crawler-record' ) . '</p>';
		echo '<p id="dzcr-recency-filter-description" hidden></p>';
		echo '<p id="dzcr-purpose-filter-description" hidden></p>';
		echo '</div>';
		$this->render_agent_table_filters();

        echo '<div class="dzcr-agents-table-wrap"><table class="widefat striped dzcr-agents-table">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Crawler visits, latest response, and robots.txt status by crawler', 'crawler-record' ) . '</caption>';
        echo '<colgroup><col class="dzcr-col-agent"><col class="dzcr-col-seen"><col class="dzcr-col-page"><col class="dzcr-col-http"><col class="dzcr-col-robots"><col class="dzcr-col-recent"></colgroup>';
        echo '<thead><tr>';
        echo '<th scope="col">' . esc_html__( 'Crawler', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Last Seen', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Last Page', 'crawler-record' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'HTTP Status', 'crawler-record' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'robots.txt status', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Recent Pages', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $agent_groups as $group_label => $wrap ) {
            $doc    = isset( $wrap['doc'] ) ? $wrap['doc'] : null;
            $header = $doc
                ? '<a href="' . esc_url( $doc ) . '" target="_blank" rel="noopener noreferrer" style="color:#fff;text-decoration: underline;">' . esc_html( $group_label ) . '</a>'
                : esc_html( $group_label );

            echo '<tr class="dzcr-agent-group" data-dzcr-family="' . esc_attr( $group_label ) . '"><td colspan="6" style="background:#23282d;color:#fff;font-weight:600;">' . wp_kses_post( $header ) . '</td></tr>';

            foreach ( $wrap['items'] as $key => $def ) {
				$latest = isset( $latest_by_agent[ $key ] ) ? $latest_by_agent[ $key ] : [ 'ts' => 0, 'type' => 'none', 'post_id' => 0, 'url' => '', 'ua' => '', 'url_excessive' => false, 'query_omitted' => false, 'status' => 0 ];
                $label  = isset( $def['label'] ) ? $def['label'] : $key;

                $diag   = [ 'group' => '-', 'rule' => '-' ];
				$status = $this->robots_status_for_agent_path( $key, $home_path, $diag );

                $show_last_fields_as_na = $this->is_robots_only_agent( $key );

				// Robots-only controls have no observed user-agent string to disclose.
				$ua_label   = '<strong class="dzcr-agent-name">' . esc_html( $label ) . '</strong>' . $this->format_agent_categories( isset( $def['categories'] ) ? $def['categories'] : array() );
                $ua_details = $show_last_fields_as_na ? '' : (
                    '<details style="margin-top:6px;"><summary>' . esc_html__( 'Last UA string', 'crawler-record' ) . '</summary>'
                    . ( ! empty( $latest['ua'] ) ? '<code style="display:block;white-space:normal;word-break:break-all;margin-top:4px;">' . esc_html( $latest['ua'] ) . '</code>' : '<em>-</em>' )
                    . '</details>'
                );

				$category_ids = $this->category_ids_for_labels( isset( $def['categories'] ) ? $def['categories'] : array() );
				echo '<tr data-dzcr-family="' . esc_attr( $group_label ) . '" data-dzcr-categories="' . esc_attr( implode( ' ', $category_ids ) ) . '"' . ( $show_last_fields_as_na ? '' : ' data-dzcr-recency="' . esc_attr( $this->recency_status( $latest['ts'] ) ) . '"' ) . '>';
                echo '<td data-label="' . esc_attr__( 'Crawler', 'crawler-record' ) . '">' . wp_kses_post( $ua_label . $ua_details ) . '</td>';

                if ( $show_last_fields_as_na ) {
                    echo '<td data-label="' . esc_attr__( 'Last Seen', 'crawler-record' ) . '"><em>N/A</em></td>';
                    echo '<td data-label="' . esc_attr__( 'Last Page', 'crawler-record' ) . '"><em>N/A</em></td>';
                } else {
                    echo '<td data-label="' . esc_attr__( 'Last Seen', 'crawler-record' ) . '"><span class="dzcr-recency-dot" style="font-size:17px;line-height:1;vertical-align:-1px;color:#646970;" aria-hidden="true">' . esc_html( $this->recency_icon( $latest['ts'] ) ) . '</span>' . wp_kses_post( $this->format_last_seen_cell( $latest['ts'] ) ) . '</td>';
                    echo '<td data-label="' . esc_attr__( 'Last Page', 'crawler-record' ) . '">' . wp_kses_post( $this->format_context_cell_url_only( $latest ) ) . '</td>';
                }

                if ( $show_last_fields_as_na ) {
                    echo '<td data-label="' . esc_attr__( 'HTTP Status', 'crawler-record' ) . '"><em>N/A</em></td>';
                } else {
                    echo '<td data-label="' . esc_attr__( 'HTTP Status', 'crawler-record' ) . '">' . wp_kses_post( $this->format_http_status_badge( isset( $latest['status'] ) ? (int) $latest['status'] : 0 ) ) . '</td>';
                }
				$comparison_link = 'google_extended' === $key ? $this->ai_training_comparison_link( 'dzcr-ai-training-policy-title' ) : '';
				echo '<td data-label="' . esc_attr__( 'robots.txt status', 'crawler-record' ) . '">' . wp_kses_post( $this->render_status_badge_expandable( $status, $diag ) . $comparison_link ) . '</td>';
                if ( $show_last_fields_as_na ) {
                    echo '<td data-label="' . esc_attr__( 'Recent Pages', 'crawler-record' ) . '"><em>N/A</em></td>';
                } else {
                    echo '<td data-label="' . esc_attr__( 'Recent Pages', 'crawler-record' ) . '"><a href="' . esc_url( $this->agent_detail_url( $key ) ) . '">' . esc_html__( 'View Recent Pages', 'crawler-record' ) . '</a></td>';
                }
                echo '</tr>';
            }
        }

		echo '</tbody></table></div></section>';
		$this->render_ai_training_policy_summary();
		echo '<section class="dzcr-data-notes" aria-labelledby="dzcr-data-notes-title">';
		echo '<h2 id="dzcr-data-notes-title">' . esc_html__( 'About this data', 'crawler-record' ) . '</h2>';
		echo '<p>' . esc_html__( 'Crawler Record begins collecting information when the plugin is activated, so earlier visits are not included. Some crawlers visit infrequently and may take days or weeks to appear. Crawler names are based on the identification supplied with each request and are not independently verified. Requests handled before WordPress loads may not be recorded.', 'crawler-record' ) . '</p>';
		echo '</section>';
        echo '<p style="margin-top:12px; opacity:.7;">' . esc_html__( 'Plugin version', 'crawler-record' ) . ': <code>' . esc_html( DZCR_CRAWLER_RECORD_VERSION ) . '</code></p>';
        echo '</div>';
    }

    /**
     * Collects the retained recent visits across all crawler groups for dashboard reporting.
     *
     * @since 1.0.0
     *
     * @param string $agent_key        Optional. Crawler key used to limit records. Default empty.
     * @param bool   $include_redirect Optional. Include redirect metadata. Default false.
     * @return array<int,array<string,mixed>> Retained activity rows for reporting.
     */
    private function get_recent_activity_records( string $agent_key = '', bool $include_redirect = false ): array {
		$records       = [];
		$history_limit = $this->get_recent_pages_limit();

        foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
            foreach ( $wrap['items'] as $key => $definition ) {
                if ( $this->is_robots_only_agent( $key ) || ( '' !== $agent_key && $agent_key !== $key ) ) {
                    continue;
                }

				$history              = $this->get_recent_page_history( $key );
				$history_limit_reached = count( $history ) >= $history_limit;
				foreach ( $history as $visit ) {
                    $visit_ts = (float) $visit['ts'];
					$record = [
                        'ts'     => $visit_ts,
                        'url'    => (string) $visit['url'],
                        'status' => (int) $visit['status'],
                        'excessive' => ! empty( $visit['excessive'] ),
						'linkable' => $this->is_local_crawl_url( (string) $visit['url'] ),
                        'group'  => (string) $group_label,
                        'agent'  => (string) $key,
                        'label'  => isset( $definition['label'] ) ? (string) $definition['label'] : (string) $key,
						'history_limit_reached' => $history_limit_reached,
					];
					if ( ! empty( $visit['query_omitted'] ) ) {
						$record['query_omitted'] = true;
					}
					if ( $include_redirect && ! empty( $visit['redirect_omitted'] ) ) {
						$record['redirect_omitted'] = true;
					} elseif ( $include_redirect && ! empty( $visit['redirect_url'] ) ) {
						$record['redirect_url']       = (string) $visit['redirect_url'];
						$record['redirect_excessive'] = ! empty( $visit['redirect_excessive'] );
						if ( ! empty( $visit['redirect_query_omitted'] ) ) {
							$record['redirect_query_omitted'] = true;
						}
					}
					$records[] = $record;
                }
            }
        }

        usort(
            $records,
			/**
			 * Sorts retained activity rows in reverse chronological order.
			 *
			 * @since 1.0.0
			 *
			 * @param array $a First retained activity row.
			 * @param array $b Second retained activity row.
			 * @return int Sort comparison result.
			 */
            static function( $a, $b ) {
                return $b['ts'] <=> $a['ts'];
            }
        );

        return $records;
    }

	/**
	 * Summarizes bounded URL-level history without reading or retaining more data.
	 *
	 * Dates describe only the supplied retained rows. The limit flag warns that older
	 * matching visits may have rolled out of detailed history even though daily totals
	 * remain available separately.
	 *
	 * @since 1.3.0
	 *
	 * @param array<int,array<string,mixed>> $records       Retained visit rows.
	 * @param bool                           $limit_reached Whether the known crawler history reached its bound.
	 * @return array{visits:int,unique_urls:int,oldest:float,newest:float,limit_reached:bool}
	 */
	private function retained_history_summary( array $records, bool $limit_reached = false ): array {
		$unique_urls = array();
		$oldest      = 0.0;
		$newest      = 0.0;
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}
			if ( ! empty( $record['history_limit_reached'] ) ) {
				$limit_reached = true;
			}
			if ( isset( $record['url'] ) && is_scalar( $record['url'] ) ) {
				$url_key = wp_json_encode( array( (string) $record['url'], ! empty( $record['query_omitted'] ) ) );
				if ( is_string( $url_key ) ) {
					$unique_urls[ $url_key ] = true;
				}
			}
			if ( isset( $record['ts'] ) && is_scalar( $record['ts'] ) && is_numeric( $record['ts'] ) ) {
				$timestamp = (float) $record['ts'];
				if ( $timestamp > 0 ) {
					$oldest = $oldest > 0 ? min( $oldest, $timestamp ) : $timestamp;
					$newest = max( $newest, $timestamp );
				}
			}
		}
		return array(
			'visits'        => count( $records ),
			'unique_urls'   => count( $unique_urls ),
			'oldest'        => $oldest,
			'newest'        => $newest,
			'limit_reached' => $limit_reached,
		);
	}

	/**
	 * Renders a concise scope note for retained crawler detail.
	 *
	 * @since 1.3.0
	 *
	 * @param array<int,array<string,mixed>> $records        Retained visit rows.
	 * @param bool                           $single_crawler Whether the rows belong to one crawler.
	 * @param bool                           $limit_reached  Whether that crawler is known to be at its history bound.
	 */
	private function render_retained_history_summary( array $records, bool $single_crawler = false, bool $limit_reached = false ) {
		$summary = $this->retained_history_summary( $records, $limit_reached );
		if ( 0 === $summary['visits'] || $summary['oldest'] <= 0 || $summary['newest'] <= 0 ) {
			return;
		}
		$date_format  = get_option( 'date_format' );
		$date_format  = is_string( $date_format ) && '' !== $date_format ? $date_format : 'F j, Y';
		$oldest       = wp_date( $date_format, (int) floor( $summary['oldest'] ), wp_timezone() );
		$newest       = wp_date( $date_format, (int) floor( $summary['newest'] ), wp_timezone() );
		/* translators: %s: number of retained visits. */
		$visits       = sprintf( _n( '%s visit', '%s visits', $summary['visits'], 'crawler-record' ), number_format_i18n( $summary['visits'] ) );
		/* translators: %s: number of unique retained URLs. */
		$unique_urls  = sprintf( _n( '%s unique URL', '%s unique URLs', $summary['unique_urls'], 'crawler-record' ), number_format_i18n( $summary['unique_urls'] ) );

		echo '<div class="notice notice-info inline dzcr-retained-history-summary"><p>';
		/* translators: 1: retained visit count, 2: unique URL count, 3: oldest retained date, 4: newest retained date. */
		echo esc_html( sprintf( __( 'Retained detail: %1$s across %2$s, from %3$s through %4$s.', 'crawler-record' ), $visits, $unique_urls, $oldest, $newest ) );
		if ( $summary['limit_reached'] ) {
			$limit = number_format_i18n( $this->get_recent_pages_limit() );
			if ( $single_crawler ) {
				/* translators: %s: maximum retained visits for one crawler. */
				echo ' ' . esc_html( sprintf( __( 'This crawler has reached the %s-visit history limit, so older visits may no longer be available.', 'crawler-record' ), $limit ) );
			} else {
				/* translators: %s: maximum retained visits for one crawler. */
				echo ' ' . esc_html( sprintf( __( 'At least one crawler has reached the %s-visit history limit, so older matching visits may no longer be available.', 'crawler-record' ), $limit ) );
			}
		}
		echo '</p></div>';
	}

	/**
	 * Returns bounded daily aggregates decorated with crawler presentation metadata.
	 * Each row carries stable purpose identifiers for overlapping-category charts;
	 * this reporting metadata is derived at read time and is never persisted.
	 *
	 * @since 1.0.0
	 * @since 1.3.0 Added an explicit reporting window so monthly reports can read
	 *              retained days without expanding the dashboard's 28-day scope.
	 *
	 * @param string $agent_key Optional. Crawler key used to restrict results. Default empty.
	 * @param int    $days      Optional. Number of site-local dates to return. Default 28.
	 * @return array<int,array<string,mixed>> Rows consumed by the dashboard script.
	 */
	private function get_daily_activity_aggregates( string $agent_key = '', int $days = 28 ): array {
		$aggregates = [];
		$days       = max( 1, min( 32, $days ) );
		$today      = new DateTimeImmutable( 'today', wp_timezone() );
		$oldest     = $today->modify( '-' . ( $days - 1 ) . ' days' )->format( 'Y-m-d' );
		$newest     = $today->format( 'Y-m-d' );
		foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
			foreach ( $wrap['items'] as $key => $definition ) {
				if ( $this->is_robots_only_agent( $key ) || ( '' !== $agent_key && $agent_key !== $key ) ) {
					continue;
				}
				$state = $this->dzcr_storage->get_state( $key );
				foreach ( isset( $state['daily'] ) && is_array( $state['daily'] ) ? $state['daily'] : [] as $day => $bucket ) {
					if ( ! is_string( $day ) || $day < $oldest || $day > $newest ) {
						continue;
					}
					$aggregates[] = [
						'day'      => (string) $day,
						'total'    => isset( $bucket['total'] ) ? (int) $bucket['total'] : 0,
						'statuses' => isset( $bucket['statuses'] ) && is_array( $bucket['statuses'] ) ? $bucket['statuses'] : [],
						'group'    => (string) $group_label,
						'agent'    => (string) $key,
						'categories' => $this->category_ids_for_labels( isset( $definition['categories'] ) ? $definition['categories'] : array() ),
					];
				}
			}
		}
		return $aggregates;
	}

	/**
	 * Returns the earliest known crawler activity timestamp for explanatory UI text.
	 *
	 * The stored option preserves the earliest date even after history expires. Reads
	 * still scan current and legacy activity so older imported data can move it earlier.
	 *
	 * @since 1.0.0
	 *
	 * @return float Unix timestamp, or zero when the site has no recorded activity.
	 */
	private function first_activity_timestamp(): float {
		$stored = get_option( 'dzcr_first_activity_at', 0 );
		$earliest = is_scalar( $stored ) && is_numeric( $stored ) && (float) $stored > 0 ? (float) $stored : 0.0;
		/**
		 * Updates the running minimum when a candidate is a positive timestamp.
		 *
		 * @since 1.0.0
		 *
		 * @param mixed $value Candidate timestamp from current or legacy storage.
		 */
		$consider = static function( $value ) use ( &$earliest ) {
			if ( is_scalar( $value ) && is_numeric( $value ) && (float) $value > 0 ) {
				$timestamp = (float) $value;
				$earliest = $earliest > 0 ? min( $earliest, $timestamp ) : $timestamp;
			}
		};

		foreach ( $this->get_agent_groups() as $wrap ) {
			foreach ( array_keys( $wrap['items'] ) as $key ) {
				if ( $this->is_robots_only_agent( $key ) ) continue;
				$state = $this->dzcr_storage->get_state( $key );
				$consider( isset( $state['last_seen'] ) ? $state['last_seen'] : 0 );
				$consider( isset( $state['latest']['ts'] ) ? $state['latest']['ts'] : 0 );
				foreach ( isset( $state['history'] ) && is_array( $state['history'] ) ? $state['history'] : [] as $visit ) {
					$consider( isset( $visit['ts'] ) ? $visit['ts'] : 0 );
				}
				foreach ( isset( $state['daily'] ) && is_array( $state['daily'] ) ? array_keys( $state['daily'] ) : [] as $day ) {
					$date = DateTimeImmutable::createFromFormat( '!Y-m-d', (string) $day, wp_timezone() );
					if ( $date ) $consider( $date->getTimestamp() );
				}
			}
		}
		if ( $earliest > 0 && (float) $stored !== $earliest ) {
			update_option( 'dzcr_first_activity_at', (string) $earliest, true );
		}
		return $earliest;
	}

	/**
	 * Renders the combined retained 3xx report.
	 *
	 * @since 1.0.0
	 */
	public function render_redirects_report_page() {
		$this->render_status_report_page( 'redirects' );
	}

	/**
	 * Renders the combined retained 2xx success report.
	 *
	 * @since 1.0.0
	 */
	public function render_successes_report_page() {
		$this->render_status_report_page( 'successes' );
	}

	/**
	 * Renders the combined retained 4xx status report.
	 *
	 * @since 1.0.0
	 */
	public function render_statuses_report_page() {
		$this->render_status_report_page( 'statuses' );
	}

	/**
	 * Determines whether a status belongs to one of the dedicated reports.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $status HTTP response status.
	 * @param string $report Successes, redirects, or statuses.
	 * @return bool Whether the status belongs in the report.
	 */
	private function status_matches_report( int $status, string $report ): bool {
		if ( 'successes' === $report ) {
			return $status >= 200 && $status < 300;
		}
		if ( 'redirects' === $report ) {
			return $status >= 300 && $status < 400;
		}
		return 'statuses' === $report && $status >= 400 && $status < 500;
	}

	/**
	 * Selects all retained visits for a response family before display pagination.
	 *
	 * Uses the same normalized, current-site history for tables and downloads;
	 * daily chart totals cannot reconstruct individual requests.
	 *
	 * @since 1.0.0
	 * @param string $report Successes, redirects, or statuses.
	 * @return array Retained visits, newest first.
	 */
	private function get_status_report_records( string $report ): array {
		return array_values(
			array_filter(
				$this->get_recent_activity_records( '', true ),
				/**
				 * Keeps only rows belonging to the selected status-report family.
				 *
				 * @since 1.0.0
				 *
				 * @param array $record Retained visit row.
				 * @return bool Whether the row belongs to the selected report.
				 */
				function ( $record ) use ( $report ) {
					$status = isset( $record['status'] ) ? (int) $record['status'] : 0;
					return $this->status_matches_report( $status, $report );
				}
			)
		);
	}

	/**
	 * Validates export authorization before reading any retained site data.
	 *
	 * @since 1.0.0
	 * @return string Allowed report identifier.
	 */
	private function requested_csv_report(): string {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'dzcr_download_csv' );
		$report = isset( $_POST['report'] ) && is_string( $_POST['report'] ) ? sanitize_key( wp_unslash( $_POST['report'] ) ) : '';
		if ( ! in_array( $report, [ 'successes', 'redirects', 'statuses' ], true ) ) {
			wp_die( esc_html__( 'Invalid CSV report.', 'crawler-record' ), '', [ 'response' => 400 ] );
		}
		return $report;
	}

	/**
	 * Streams an administrator-requested snapshot without creating a server file.
	 *
	 * Runs before admin page output. Authorization and an explicit report allowlist
	 * precede history reads, which retain the storage service's legacy-read behavior.
	 * No public or unauthenticated download action is registered.
	 *
	 * @since 1.0.0
	 */
	public function download_status_report_csv() {
		$report   = $this->requested_csv_report();
		$records  = $this->get_status_report_records( $report );
		$families = [ 'successes' => '2xx', 'redirects' => '3xx', 'statuses' => '4xx' ];
		$filename = 'crawler-record-' . $families[ $report ] . '-visits-' . gmdate( 'Ymd\THis\Z' ) . '.csv';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- This opens the HTTP response stream, not a server file; WP_Filesystem cannot provide streamed downloads.
		$output = fopen( 'php://output', 'w' );
		if ( false === $output ) {
			wp_die( esc_html__( 'Unable to open the CSV download.', 'crawler-record' ) );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		$this->write_status_report_csv( $output, $records, $report );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This closes the HTTP response stream opened above, not a server file.
		fclose( $output );
		exit;
	}

	/**
	 * Writes flat UTF-8 CSV rows to a caller-owned stream, using memory only.
	 *
	 * English headers are fixed for each report family, including empty exports.
	 * Notes identify the requested URL or destination and describe retained
	 * omissions rather than attempting to recover discarded data. A leading quote
	 * neutralizes spreadsheet formulas, including those preceded by whitespace.
	 * The reusable in-memory row buffer supplies RFC-style CRLF on PHP 7.4 too.
	 *
	 * @since 1.0.0
	 * @param resource $output  Writable destination stream; remains open.
	 * @param array    $records Normalized retained visits in export order.
	 * @param string   $report  Authorized response family; determines columns.
	 */
	private function write_status_report_csv( $output, array $records, string $report ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The reusable PHP memory stream avoids server-file access and keeps export memory bounded to one row.
		$buffer = fopen( 'php://memory', 'w+' );
		if ( false === $buffer ) {
			wp_die( esc_html__( 'Unable to generate the CSV download.', 'crawler-record' ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes the UTF-8 marker to the caller-owned response or memory stream, never a server file.
		fwrite( $output, "\xEF\xBB\xBF" );
		$is_redirects = 'redirects' === $report;
		$headers = [ 'Crawler', 'Visit time', 'Requested URL', 'HTTP status' ];
		if ( $is_redirects ) {
			$headers[] = 'Redirect destination';
		}
		$headers[] = 'Notes';
		$this->write_csv_row( $output, $buffer, $headers );
		foreach ( $records as $record ) {
			$notes = [];
			foreach ( $this->csv_url_notes( $record ) as $note ) {
				$notes[] = 'Requested URL: ' . lcfirst( $note );
			}
			$row = [
				(string) $record['label'],
				wp_date( 'Y-m-d\TH:i:sP', (int) floor( $record['ts'] ), wp_timezone() ),
				(string) $record['url'],
				(string) $record['status'],
			];
			if ( $is_redirects ) {
				$destination = $this->csv_destination( $record );
				$row[] = $destination['url'];
				foreach ( $destination['notes'] as $note ) {
					$notes[] = 'Destination: ' . lcfirst( preg_replace( '/^Destination /', '', $note ) );
				}
			}
			$row[] = implode( '; ', $notes );
			$this->write_csv_row( $output, $buffer, $row );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This closes the temporary PHP memory stream opened above.
		fclose( $buffer );
	}

	/**
	 * Writes one formula-safe CSV row with CRLF using a reusable memory buffer.
	 *
	 * Explicit empty escaping preserves quotes and backslashes without PHP's
	 * proprietary CSV escape behavior. Both streams remain caller-owned.
	 *
	 * @since 1.0.0
	 * @param resource $output Writable destination stream.
	 * @param resource $buffer Reusable read/write memory stream.
	 * @param array    $row    Plain string cells in column order.
	 */
	private function write_csv_row( $output, $buffer, array $row ) {
		foreach ( $row as &$cell ) {
			if ( preg_match( '/^(?:[\x00-\x20]*[=+@-]|[\t\r\n])/', $cell ) ) {
				$cell = "'" . $cell;
			}
		}
		unset( $cell );
		rewind( $buffer );
		ftruncate( $buffer, 0 );
		fputcsv( $buffer, $row, ',', '"', '' );
		rewind( $buffer );
		$line = stream_get_contents( $buffer );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Writes one CSV row to a caller-owned response or memory stream, never a server file.
		fwrite( $output, substr( $line, 0, -1 ) . "\r\n" );
	}

	/**
	 * Describes existing privacy and URL-length indicators in machine-readable exports.
	 *
	 * @since 1.0.0
	 * @param array  $record Normalized visit.
	 * @param string $prefix Optional. Redirect field prefix. Default empty.
	 * @return array<string> Ordered notes without HTML; joined only for the final CSV field.
	 */
	private function csv_url_notes( array $record, string $prefix = '' ): array {
		$notes = [];
		if ( ! empty( $record[ $prefix . 'excessive' ] ) ) {
			$notes[] = 'Address shortened';
		}
		if ( ! empty( $record[ $prefix . 'query_omitted' ] ) ) {
			$notes[] = 'Parameters omitted';
		}
		return $notes;
	}

	/**
	 * Separates a retained redirect destination from its availability notes.
	 *
	 * A 304 is not a redirect. Legacy metadata must not imply a destination for it.
	 *
	 * @since 1.0.0
	 * @param array $record Normalized visit.
	 * @return array{url:string,notes:array<string>} Plain destination and ordered notes.
	 */
	private function csv_destination( array $record ): array {
		$status = (int) $record['status'];
		if ( $status < 300 || $status >= 400 || 304 === $status ) {
			return [ 'url' => '', 'notes' => [] ];
		}
		if ( ! empty( $record['redirect_omitted'] ) ) {
			return [ 'url' => '', 'notes' => [ 'Destination omitted: address too long' ] ];
		}
		if ( empty( $record['redirect_url'] ) ) {
			return [ 'url' => '', 'notes' => [ 'Destination not recorded' ] ];
		}
		return [ 'url' => (string) $record['redirect_url'], 'notes' => $this->csv_url_notes( $record, 'redirect_' ) ];
	}

	/**
	 * Formats a standalone destination cell for the flattened 3xx report.
	 *
	 * @since 1.0.0
	 * @param array $record Normalized retained visit.
	 * @return string Safe HTML preserving destination availability and URL safety.
	 */
	private function format_report_destination( array $record ): string {
		if ( 304 === (int) $record['status'] ) {
			return '<em>' . esc_html__( 'Not applicable', 'crawler-record' ) . '</em>';
		}
		if ( ! empty( $record['redirect_omitted'] ) ) {
			return '<em>' . esc_html__( 'Address is too long- destination not shown.', 'crawler-record' ) . '</em>';
		}
		if ( empty( $record['redirect_url'] ) ) {
			return '<em>' . esc_html__( 'Destination not recorded', 'crawler-record' ) . '</em>';
		}
		return $this->format_crawl_url( (string) $record['redirect_url'], ! empty( $record['redirect_excessive'] ), true, ! empty( $record['redirect_query_omitted'] ) );
	}

	/**
	 * Renders an explicit full-report download form beside the retained-visit table.
	 *
	 * Uses no HTML IDs so upper and lower controls can coexist. Both forms submit
	 * the same authorized report action and identify its response family in the label;
	 * display pagination never limits exports.
	 *
	 * @since 1.0.0
	 * @param string $report Current report identifier.
	 */
	private function render_csv_download_form( string $report ) {
		$labels = [
			'successes' => __( 'Download 2xx CSV', 'crawler-record' ),
			'redirects' => __( 'Download 3xx CSV', 'crawler-record' ),
			'statuses'  => __( 'Download 4xx CSV', 'crawler-record' ),
		];
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="dzcr_download_csv"><input type="hidden" name="report" value="' . esc_attr( $report ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'dzcr_download_csv' ) ) . '">';
		echo '<p><button type="submit" class="button button-secondary">' . esc_html( $labels[ $report ] ) . '</button></p>';
		echo '</form>';
	}

	/**
	 * Renders paginated visits with full-report download controls beside the table.
	 *
	 * Empty reports offer no download controls. Only page one has an upper download
	 * control; the final control shares a footer
	 * with pagination and is aligned to the right even on reports with one page.
	 * Later pages display their page number. The dashboard is restricted to page one
	 * because its charts and URL summary
	 * describe the complete report rather than the current slice of retained visits.
	 *
	 * @since 1.0.0
	 *
	 * @param string $report Successes, redirects, or statuses.
	 */
	private function render_status_report_page( string $report ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ) );
		}

		$report_data  = [
			'successes' => [ __( 'Successful crawler visits (2xx)', 'crawler-record' ), DZCR_SUCCESSES_SLUG ],
			'redirects' => [ __( 'Redirected crawler visits (3xx)', 'crawler-record' ), DZCR_REDIRECTS_SLUG ],
			'statuses'  => [ __( 'Crawler request errors (4xx)', 'crawler-record' ), DZCR_STATUSES_SLUG ],
		];
		if ( ! isset( $report_data[ $report ] ) ) {
			$report = 'statuses';
		}
		$is_redirects = 'redirects' === $report;
		$is_successes = 'successes' === $report;
		$is_statuses  = 'statuses' === $report;
		$report_start = $this->first_activity_timestamp();
		$report_oldest = ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-27 days' )->getTimestamp();
		$report_initial = $report_start >= $report_oldest && $report_start < time() + DAY_IN_SECONDS;
		$report_since = $report_initial ? wp_date( get_option( 'date_format' ), (int) $report_start, wp_timezone() ) : '';
		[ $title, $slug ] = $report_data[ $report ];
		$records = $this->get_status_report_records( $report );

		$per_page    = 50;
		$total       = count( $records );
		$total_pages = max( 1, (int) ceil( $total / $per_page ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report pagination.
		$paged       = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 1;
		$paged       = max( 1, min( $paged, $total_pages ) );
		$rows        = array_slice( $records, ( $paged - 1 ) * $per_page, $per_page );

		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';

		$intro_class = $is_redirects ? ' dzcr-report-intro-redirects' : ( $is_statuses ? ' dzcr-report-intro-errors' : '' );
		$intro_label = $is_redirects
			? __( 'About redirected crawler visits', 'crawler-record' )
			: ( $is_statuses ? __( 'About crawler request errors', 'crawler-record' ) : __( 'About successful crawler visits', 'crawler-record' ) );
		echo '<section class="dzcr-report-intro' . esc_attr( $intro_class ) . '" aria-label="' . esc_attr( $intro_label ) . '">';
		if ( $is_successes ) {
			echo '<p>' . esc_html__( 'These are requests that your site completed successfully. A 2xx response usually means the crawler was able to reach the requested page, post, or file as intended.', 'crawler-record' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Why it matters:', 'crawler-record' ) . '</strong> ' . esc_html__( 'Successful visits show that crawlers can access and read these pages on your site. This is normally a positive result and usually does not require any action.', 'crawler-record' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'What to do:', 'crawler-record' ) . '</strong> ' . esc_html__( 'Review this report to confirm that crawlers are reaching the content you expect. If an important page is missing, check whether the crawler has visited recently and whether your robots.txt rules allow access.', 'crawler-record' ) . '</p>';
		} elseif ( $is_redirects ) {
			echo '<p>' . esc_html__( 'These requests returned a 3xx response. Most indicate that the crawler should use another address; 304 Not Modified means its cached copy is still valid and has no redirect destination.', 'crawler-record' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Why it matters:', 'crawler-record' ) . '</strong> ' . esc_html__( 'Redirects are often intentional, especially after a page moves or a URL changes. Outdated links, incorrect destinations, or chains of several redirects can make it harder for crawlers to reach the final page efficiently.', 'crawler-record' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'What to do:', 'crawler-record' ) . '</strong> ' . esc_html__( 'Review the most frequently redirected URLs and, when available, their destinations. Confirm that each crawler is being sent to the page you expect. If a redirect is intentional and reaches the correct page, no action is needed. If it looks unexpected, use the requested URL and destination as a starting point for further investigation.', 'crawler-record' ) . '</p>';
		} elseif ( $is_statuses ) {
			echo '<p>' . esc_html__( 'These requests did not return the page or file the crawler requested. A 4xx response commonly means the URL was not found, access was denied, or the request could not be accepted.', 'crawler-record' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Why it matters:', 'crawler-record' ) . '</strong> ' . esc_html__( 'Crawlers cannot read content at a URL that returns a 4xx response. Some of these responses are expected—for example, when a crawler requests an invalid URL or content that was intentionally removed. They deserve attention when the requested page should be available or the same unsuccessful URL appears repeatedly.', 'crawler-record' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'What to do:', 'crawler-record' ) . '</strong> ' . esc_html__( 'Review the most frequently requested URLs and the response shown for each one. If a page should still be available, open the URL to confirm the problem and then correct the URL or restore the page. If the page has permanently moved or been replaced, add a 301 redirect to the most relevant working page. If the page was intentionally removed or access was intentionally blocked, no action may be needed.', 'crawler-record' ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Each row is a historical observation of one retained request. The same URL can appear in more than one report if the site returned different responses at different times.', 'crawler-record' ) . '</p>';
		echo '</section>';
			if ( 1 === $paged && ! empty( $records ) ) {
				$this->render_retained_history_summary( $records );
			}
		if ( 1 === $paged ) {
			$this->render_recent_activity_dashboard( '', $report, $records, null, $report_start );
		}
		if ( $paged > 1 ) {
			/* translators: %d: current page of retained visits. */
			echo '<h2>' . esc_html( sprintf( __( 'Page %d', 'crawler-record' ), $paged ) ) . '</h2>';
		}
		if ( 1 === $paged && ! empty( $rows ) ) {
			echo '<div class="dzcr-report-download-top">';
			$this->render_csv_download_form( $report );
			echo '</div>';
		}
		if ( empty( $rows ) ) {
			$empty_message = $is_successes
				? __( 'No successful crawler visits have been recorded in the available data yet.', 'crawler-record' )
				: ( $is_redirects
					? __( 'No redirected crawler visits have been recorded in the available data yet.', 'crawler-record' )
					: __( 'No unsuccessful crawler visits with a 4xx response have been recorded in the available data yet.', 'crawler-record' ) );
			if ( $report_initial ) {
				if ( $is_successes ) {
					/* translators: %s: date of the first recorded crawler visit. */
					$empty_message = sprintf( __( 'No successful crawler visits have been recorded since %s.', 'crawler-record' ), $report_since );
				} elseif ( $is_redirects ) {
					/* translators: %s: date of the first recorded crawler visit. */
					$empty_message = sprintf( __( 'No redirected crawler visits have been recorded since %s.', 'crawler-record' ), $report_since );
				} else {
					/* translators: %s: date of the first recorded crawler visit. */
					$empty_message = sprintf( __( 'No crawler visits with a 4xx response have been recorded since %s.', 'crawler-record' ), $report_since );
				}
			}
			echo '<div class="notice notice-info"><p>' . esc_html( $empty_message ) . '</p></div>';
		} else {
			echo '<div class="dzcr-report-table-wrap"><table class="widefat striped dzcr-report-table' . ( $is_redirects ? ' dzcr-report-table-redirects' : '' ) . '">';
			echo '<caption class="screen-reader-text">' . esc_html( $title ) . '</caption>';
			$crawler_heading  = __( 'Crawler', 'crawler-record' );
			$time_heading     = __( 'Visit time', 'crawler-record' );
			$url_heading      = $is_redirects || $is_statuses ? __( 'Requested URL', 'crawler-record' ) : __( 'URL', 'crawler-record' );
			$destination_heading = __( 'Redirect destination', 'crawler-record' );
			$status_heading   = __( 'Response', 'crawler-record' );
			echo '<thead><tr><th scope="col">' . esc_html( $crawler_heading ) . '</th>';
			echo '<th scope="col">' . esc_html( $time_heading ) . '</th>';
			echo '<th scope="col">' . esc_html( $url_heading ) . '</th>';
			if ( $is_redirects ) {
				echo '<th scope="col">' . esc_html( $destination_heading ) . '</th>';
			}
			echo '<th scope="col">' . esc_html( $status_heading ) . '</th></tr></thead><tbody>';

			foreach ( $rows as $record ) {
				$url_html = $this->format_crawl_url( (string) $record['url'], ! empty( $record['excessive'] ), false, ! empty( $record['query_omitted'] ) );
				echo '<tr>';
				echo '<td data-label="' . esc_attr( $crawler_heading ) . '"><strong><a href="' . esc_url( $this->agent_detail_url( (string) $record['agent'] ) ) . '">' . esc_html( $record['label'] ) . '</a></strong>' . wp_kses_post( $this->format_agent_categories( $this->get_categories_for_key( (string) $record['agent'] ) ) ) . '</td>';
				echo '<td data-label="' . esc_attr( $time_heading ) . '">' . wp_kses_post( $this->format_last_seen_cell( (float) $record['ts'] ) ) . '</td>';
				echo '<td data-label="' . esc_attr( $url_heading ) . '">' . wp_kses_post( $url_html ) . '</td>';
				if ( $is_redirects ) {
					echo '<td data-label="' . esc_attr( $destination_heading ) . '">' . wp_kses_post( $this->format_report_destination( $record ) ) . '</td>';
				}
				echo '<td data-label="' . esc_attr( $status_heading ) . '">' . wp_kses_post( $this->format_http_status_badge( (int) $record['status'] ) ) . '</td>';
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
		if ( ! empty( $records ) ) {
			echo '<div class="dzcr-report-footer">';
			if ( $total_pages > 1 ) {
				$base = add_query_arg(
					[ 'page' => $slug, 'paged' => 999999999 ],
					admin_url( 'admin.php' )
				);
				$links = paginate_links(
					[
						'base'      => str_replace( '999999999', '%#%', $base ),
						'format'    => '',
						'current'   => $paged,
						'total'     => $total_pages,
						'prev_text' => __( '&laquo; Previous', 'crawler-record' ),
						'next_text' => __( 'Next &raquo;', 'crawler-record' ),
						'type'      => 'list',
					]
				);
				if ( is_string( $links ) ) {
					echo '<nav class="dzcr-pagination" aria-label="' . esc_attr__( 'Report pagination', 'crawler-record' ) . '">' . wp_kses_post( $links ) . '</nav>';
				}
			}
			$this->render_csv_download_form( $report );
			echo '</div>';
		}
		if ( $is_successes ) {
			echo '<section class="dzcr-data-notes" aria-labelledby="dzcr-success-data-notes-title">';
			echo '<h2 id="dzcr-success-data-notes-title">' . esc_html__( 'About this data', 'crawler-record' ) . '</h2>';
			echo '<p>' . esc_html__( 'Charts include successful visits recorded during the last 28 days. The URL summary and request table use up to 50 of the latest recorded visits for each crawler, so they may include older visits and may not represent every successful request.', 'crawler-record' ) . '</p>';
			echo '</section>';
		} elseif ( $is_redirects ) {
			echo '<section class="dzcr-data-notes" aria-labelledby="dzcr-redirect-data-notes-title">';
			echo '<h2 id="dzcr-redirect-data-notes-title">' . esc_html__( 'About this data', 'crawler-record' ) . '</h2>';
			echo '<p>' . esc_html__( 'Charts include redirected visits recorded during the last 28 days. The URL summary and request table use up to 50 of the latest recorded visits for each crawler, so they may include older visits and may not represent every redirect. A redirect destination is shown only when WordPress makes it available to the plugin.', 'crawler-record' ) . '</p>';
			echo '</section>';
		} elseif ( $is_statuses ) {
			echo '<section class="dzcr-data-notes" aria-labelledby="dzcr-error-data-notes-title">';
			echo '<h2 id="dzcr-error-data-notes-title">' . esc_html__( 'About this data', 'crawler-record' ) . '</h2>';
			echo '<p>' . esc_html__( 'Charts include 4xx responses recorded during the last 28 days. The URL summary and request table use up to 50 of the latest recorded visits for each crawler, so they may include older visits and may not represent every unsuccessful request. This report shows which URLs returned a 4xx response, but it cannot determine where a crawler discovered each URL.', 'crawler-record' ) . '</p>';
			echo '</section>';
		}
		echo '</div>';
	}

    /**
     * Renders a retained-activity dashboard and supplies its external script data.
     * Cards and aggregate charts use their complete rolling-window data, while
     * unique URLs use retained history. Cards remain usable without JavaScript. Main-table
	 * filters consume only localized description metadata and never alter the
	 * dashboard records, aggregates, headings, URL summaries, or totals.
     *
     * @since 1.0.0
     *
     * @param string     $agent_key        Optional. Crawler key for one dashboard. Default empty.
     * @param string     $mode             Optional. Report mode. Default 'main'.
     * @param array|null $records_override Optional. Pre-filtered report records. Default null.
     * @param array|null $latest_by_agent  Optional. Latest crawler states. Default null.
     * @param float|null $first_activity_override Optional. Already scanned current-site timestamp,
     *                                           including zero for no known activity. Default null.
     */
    private function render_recent_activity_dashboard( string $agent_key = '', string $mode = 'main', $records_override = null, $latest_by_agent = null, ?float $first_activity_override = null ) {
        if ( '' !== $agent_key && 'main' === $mode ) {
            $mode = 'agent';
        }
        if ( ! in_array( $mode, [ 'main', 'agent', 'successes', 'redirects', 'statuses' ], true ) ) {
            $mode = 'main';
        }

        $fixed_agent = 'agent' === $mode;
        $records     = is_array( $records_override ) ? $records_override : $this->get_recent_activity_records( $agent_key );
		$aggregates  = $this->get_daily_activity_aggregates( $agent_key );
        $groups      = [];

        foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
            foreach ( array_keys( $wrap['items'] ) as $key ) {
                if ( ! $this->is_robots_only_agent( $key ) ) {
                    $groups[ $group_label ] = true;
                }
            }
        }

        $mix_counts = array_fill_keys( array_keys( $groups ), 0 );

		$agent_states = [];
		if ( 'main' === $mode && is_array( $latest_by_agent ) ) {
			foreach ( $latest_by_agent as $key => $latest ) {
				$timestamp = isset( $latest['ts'] ) ? (float) $latest['ts'] : 0.0;
					$agent_states[ $key ] = [
						'status' => $this->recency_status( $timestamp ),
						'ts'     => $timestamp,
						'bucket' => $this->staleness_bucket( $timestamp ),
						'httpStatus' => isset( $latest['status'] ) ? (int) $latest['status'] : 0,
					];
			}
		}

        $timeline = [];
        $timezone = wp_timezone();
        $today    = new DateTimeImmutable( 'today', $timezone );
		$first_activity = 'agent' === $mode ? 0.0 : ( null !== $first_activity_override ? $first_activity_override : $this->first_activity_timestamp() );
		$window_start   = $today->modify( '-27 days' );
		$initial_window = $first_activity >= $window_start->getTimestamp() && $first_activity < $today->modify( '+1 day' )->getTimestamp();
		$first_date     = $initial_window ? new DateTimeImmutable( wp_date( 'Y-m-d', (int) $first_activity, $timezone ), $timezone ) : $window_start;
		$days_back      = $initial_window ? min( 27, (int) $first_date->diff( $today )->format( '%a' ) ) : 27;
		for ( $offset = $days_back; $offset >= 0; $offset-- ) {
            $date      = $today->modify( '-' . $offset . ' days' );
            $timestamp = $date->getTimestamp();
            $timeline[] = [
                'key'       => $date->format( 'Y-m-d' ),
                'label'     => wp_date( 'M j', $timestamp, $timezone ),
                'fullLabel' => wp_date( get_option( 'date_format' ), $timestamp, $timezone ),
            ];
        }

		$activity_title = $fixed_agent ? __( 'Crawler Activity — last 28 days', 'crawler-record' ) : __( 'Crawler Activity Overview', 'crawler-record' );
		$timeline_title = __( 'Crawl Activity — last 28 days', 'crawler-record' );
		$response_title = __( 'Response codes — last 28 days', 'crawler-record' );
		$purpose_title  = __( 'Crawler visits by purpose — last 28 days', 'crawler-record' );
		$top_urls_title = __( 'Most frequent URLs in latest recorded visits', 'crawler-record' );
		if ( $initial_window ) $timeline_title = __( 'Crawl activity since first recorded visit', 'crawler-record' );
        if ( 'successes' === $mode ) {
			$activity_title = __( 'Successful crawler visits', 'crawler-record' );
			$timeline_title = __( 'Successful visits — last 28 days', 'crawler-record' );
			$response_title = __( 'Successful response details', 'crawler-record' );
			$purpose_title  = __( 'Successful visits by purpose — last 28 days', 'crawler-record' );
			$top_urls_title = __( 'Most frequently reached URLs', 'crawler-record' );
			if ( $initial_window ) $timeline_title = __( 'Successful visits since first recorded visit', 'crawler-record' );
        } elseif ( 'redirects' === $mode ) {
			$activity_title = __( 'Redirected crawler visits', 'crawler-record' );
			$timeline_title = __( 'Redirected visits — last 28 days', 'crawler-record' );
			$response_title = __( 'Redirect response details', 'crawler-record' );
			$purpose_title  = __( 'Redirected visits by purpose — last 28 days', 'crawler-record' );
			$top_urls_title = __( 'Most frequently redirected URLs', 'crawler-record' );
			if ( $initial_window ) $timeline_title = __( 'Redirected visits since first recorded visit', 'crawler-record' );
		} elseif ( 'statuses' === $mode ) {
			$activity_title = __( 'Unsuccessful crawler visits', 'crawler-record' );
			$timeline_title = __( 'Unsuccessful visits — last 28 days', 'crawler-record' );
			$response_title = __( 'Response details', 'crawler-record' );
			$purpose_title  = __( 'Unsuccessful visits by purpose — last 28 days', 'crawler-record' );
			$top_urls_title = __( 'Most frequently unavailable URLs', 'crawler-record' );
			if ( $initial_window ) $timeline_title = __( 'Unsuccessful visits since first recorded visit', 'crawler-record' );
		}

		if ( 'main' === $mode ) {
			$dashboard_explanation = '';
		} elseif ( $fixed_agent ) {
			$dashboard_explanation = __( 'Visit and response totals cover the last 28 days. URL statistics and the Recent Pages table use up to 50 latest recorded visits and may include older records. Responses served before WordPress runs are not recorded.', 'crawler-record' );
		} elseif ( in_array( $mode, [ 'successes', 'redirects', 'statuses' ], true ) ) {
			$dashboard_explanation = '';
		} else {
			$dashboard_explanation = __( 'Charts summarize matching responses from the last 28 days. The most-frequent URL list and request table are based on up to 50 latest recorded visits per crawler. Responses served before WordPress runs are not recorded.', 'crawler-record' );
		}
		$purpose_chart_labels = $this->agent_category_taxonomy();

        $dashboard_config = [
            'mode'     => $mode,
            'records'  => $records,
			'aggregates' => $aggregates,
			'mix'      => $mix_counts,
			'purposeLabels' => $purpose_chart_labels,
			'timeline' => $timeline,
			'agentStates' => $agent_states,
			'activityStart' => $first_activity,
            'text'     => [
				'none'          => __( 'No crawler visits are available for this view.', 'crawler-record' ),
				'noActivityYet' => __( 'No crawler activity has been recorded yet. This chart will begin with the first recorded visit.', 'crawler-record' ),
                'notRecorded'   => __( 'Not recorded', 'crawler-record' ),
					'excessive'     => __( 'Long address — shortened and not linked', 'crawler-record' ),
					'unrecognizedHost' => __( 'Different site address — not linked', 'crawler-record' ),
					'queryOmitted'  => __( 'Parameters omitted', 'crawler-record' ),
                'activityTitle' => $activity_title,
                'timelineTitle' => $timeline_title,
					'donutAria'     => __( 'Response-code distribution for crawler visits during the last 28 days', 'crawler-record' ),
				'timelineAria'  => __( 'Crawler visits per day during the last 28 days', 'crawler-record' ),
				'responses'     => __( 'responses', 'crawler-record' ),
				'visit'         => __( 'crawler visit', 'crawler-record' ),
				'visits'        => __( 'crawler visits', 'crawler-record' ),
				/* translators: 1: number of visible crawler rows; 2: total crawler rows. */
				'tableFilterStatus' => __( 'Showing %1$d of %2$d crawlers.', 'crawler-record' ),
				'agentFilterDescriptions' => [
					'recency' => [
						'green' => [
							'label'       => __( 'Recently active', 'crawler-record' ),
							'description' => __( ': These crawlers requested a page within the last 28 days, showing which services have checked your pages recently.', 'crawler-record' ),
						],
						'yellow' => [
							'label'       => __( 'Not seen recently', 'crawler-record' ),
							'description' => __( ': These crawlers have recorded visits, but their latest request was more than 28 days ago, highlighting services that have not checked your pages lately.', 'crawler-record' ),
						],
						'red' => [
							'label'       => __( 'No visits recorded', 'crawler-record' ),
							'description' => __( ': No page requests from these crawlers have been recorded since tracking began, identifying services that have not yet appeared in your visit history.', 'crawler-record' ),
						],
					],
					'purpose' => [
						'traditional_search' => [
							'label'       => $purpose_chart_labels['traditional_search'],
							'description' => __( ' crawlers: Request pages to build or refresh indexes for ranked search results. A recorded visit does not confirm indexing.', 'crawler-record' ),
						],
						'ai_search' => [
							'label'       => $purpose_chart_labels['ai_search'],
							'description' => __( ' crawlers: Request pages to build or refresh information for AI-generated answers. A recorded visit does not confirm use in an answer.', 'crawler-record' ),
						],
						'training_datasets' => [
							'label'       => $purpose_chart_labels['training_datasets'],
							'description' => __( ' crawlers: Request page content that may be used to train models or build datasets. A recorded visit does not confirm later use.', 'crawler-record' ),
						],
						'user_triggered' => [
							'label'       => $purpose_chart_labels['user_triggered'],
							'description' => __( ' crawlers: Request a page because a particular person’s action prompted the service.', 'crawler-record' ),
						],
						'product_improvement' => [
							'label'       => $purpose_chart_labels['product_improvement'],
							'description' => __( ' crawlers: Request page content to evaluate or improve the crawler provider’s own products and features.', 'crawler-record' ),
						],
					],
				],
					'scopeAll'      => __( 'Showing crawler visits and response codes from the last 28 days, plus the current age distribution of crawlers whose latest recorded visit is older than 28 days.', 'crawler-record' ),
					'responseTitle' => $response_title,
					'noStaleCrawlers' => __( 'All crawlers with recorded visits have been seen within the last 28 days.', 'crawler-record' ),
				'staleBuckets'  => [
					'29_60'    => __( '29–60 days', 'crawler-record' ),
					'61_90'    => __( '61–90 days', 'crawler-record' ),
					'91_180'   => __( '91–180 days', 'crawler-record' ),
					'181_365'  => __( '181–365 days', 'crawler-record' ),
					'365_plus' => __( 'More than one year', 'crawler-record' ),
				],
            ],
        ];
        $dashboard_json = wp_json_encode(
            $dashboard_config,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        if ( false === $dashboard_json ) {
			$dashboard_json = '{"mode":"main","records":[],"aggregates":[],"mix":{},"purposeLabels":{},"timeline":[],"agentStates":{},"text":{"none":"No data available.","notRecorded":"Not recorded","excessive":"Long address — shortened and not linked","activityTitle":"Crawler Activity Overview","timelineTitle":"Crawl Activity — last 28 days","donutAria":"Response-code distribution for crawler visits during the last 28 days","timelineAria":"Crawler visits per day during the last 28 days","responses":"responses","visit":"crawler visit","visits":"crawler visits","tableFilterStatus":"Showing %1$d of %2$d crawlers.","scopeAll":"Showing crawler visits and response codes from the last 28 days, plus the current age distribution of crawlers whose latest recorded visit is older than 28 days.","responseTitle":"Response codes — last 28 days","noStaleCrawlers":"All crawlers with recorded visits have been seen within the last 28 days.","staleBuckets":{}}}';
        }
        wp_add_inline_script(
            'dzcr-admin',
            'window.dzcrDashboardConfig = ' . $dashboard_json . ';',
            'before'
        );

        echo '<section id="dzcr-activity" class="dzcr-activity">';
		if ( ! in_array( $mode, [ 'successes', 'redirects', 'statuses' ], true ) ) {
			echo '<div class="dzcr-activity-heading"><div><h2 id="dzcr-activity-title">' . esc_html( $activity_title ) . '</h2>';
			if ( '' !== $dashboard_explanation ) {
				echo '<p>' . esc_html( $dashboard_explanation ) . '</p>';
			}
			echo '</div></div>';
		}
		if ( 'main' === $mode ) {
			echo '<p id="dzcr-status-scope" class="dzcr-status-scope">' . esc_html__( 'Showing crawler visits and response codes from the last 28 days, plus the current age distribution of crawlers whose latest recorded visit is older than 28 days.', 'crawler-record' ) . '</p>';
		}
		if ( $initial_window ) {
			$activity_start = sprintf(
				/* translators: %s: date of the first recorded crawler visit. */
				__( 'Showing activity since the first recorded crawler visit on %s.', 'crawler-record' ),
				wp_date( get_option( 'date_format' ), (int) $first_activity, $timezone )
			);
			echo '<p class="dzcr-activity-start-note">' . esc_html( $activity_start ) . '</p>';
		}

		if ( in_array( $mode, [ 'main', 'agent' ], true ) ) {
			$card_counts = [ 'visits' => 0, 'urls' => 0, 'successes' => 0, 'redirects' => 0, 'statuses' => 0 ];
			foreach ( $aggregates as $aggregate ) {
				$card_counts['visits'] += max( 0, (int) $aggregate['total'] );
				foreach ( $aggregate['statuses'] as $status => $count ) {
					$status = (int) $status;
					$key    = $status >= 200 && $status < 300 ? 'successes' : ( $status >= 300 && $status < 400 ? 'redirects' : ( $status >= 400 && $status < 500 ? 'statuses' : '' ) );
					if ( '' !== $key ) {
						$card_counts[ $key ] += max( 0, (int) $count );
					}
				}
			}
			$unique_urls = [];
			foreach ( $records as $record ) {
				$key = wp_json_encode( [ $record['url'], ! empty( $record['query_omitted'] ) ] );
				if ( is_string( $key ) ) {
					$unique_urls[ $key ] = true;
				}
			}
			$card_counts['urls'] = count( $unique_urls );
			if ( $initial_window ) {
				/* translators: %s: date of the first recorded crawler visit. */
				$activity_period = sprintf( __( 'Since %s', 'crawler-record' ), wp_date( get_option( 'date_format' ), (int) $first_activity, $timezone ) );
			} else {
				$activity_period = __( 'In the last 28 days', 'crawler-record' );
			}
	            $cards = [
				'visits'    => [ __( 'Crawler visits', 'crawler-record' ), $activity_period ],
				'urls'      => [ __( 'Unique URLs', 'crawler-record' ), __( 'In the latest recorded visits', 'crawler-record' ) ],
				'successes' => [ __( 'Success (2xx)', 'crawler-record' ), $activity_period ],
				'redirects' => [ __( 'Redirects (3xx)', 'crawler-record' ), $activity_period ],
				'statuses'  => [ __( 'Request errors (4xx)', 'crawler-record' ), $activity_period ],
            ];
            echo '<div class="dzcr-cards">';
            foreach ( $cards as $card_key => $card_text ) {
				$card_label   = $card_text[0];
				$card_context = $card_text[1];
                $card_url = '';
                if ( 'main' === $mode && 'successes' === $card_key ) {
					$card_url = admin_url( 'admin.php?page=' . DZCR_SUCCESSES_SLUG );
                } elseif ( 'main' === $mode && 'redirects' === $card_key ) {
                    $card_url = admin_url( 'admin.php?page=' . DZCR_REDIRECTS_SLUG );
				} elseif ( 'main' === $mode && 'statuses' === $card_key ) {
					$card_url = admin_url( 'admin.php?page=' . DZCR_STATUSES_SLUG );
				}
				$card_class = ' dzcr-card-' . $card_key;
				if ( $card_url ) {
					echo '<a class="dzcr-card dzcr-card-link' . esc_attr( $card_class ) . '" href="' . esc_url( $card_url ) . '"><span class="dzcr-card-label">' . esc_html( $card_label ) . '</span><strong data-dzcr-card="' . esc_attr( $card_key ) . '">' . esc_html( (string) $card_counts[ $card_key ] ) . '</strong><small class="dzcr-card-context">' . esc_html( $card_context ) . '</small></a>';
				} else {
					echo '<div class="dzcr-card' . esc_attr( $card_class ) . '"><span class="dzcr-card-label">' . esc_html( $card_label ) . '</span><strong data-dzcr-card="' . esc_attr( $card_key ) . '">' . esc_html( (string) $card_counts[ $card_key ] ) . '</strong><small class="dzcr-card-context">' . esc_html( $card_context ) . '</small></div>';
                }
            }
            echo '</div>';
        }

        echo '<div class="dzcr-dashboard-grid' . ( $fixed_agent ? ' dzcr-dashboard-grid-two' : '' ) . '">';
	        if ( ! $fixed_agent ) {
			echo '<div id="dzcr-crawler-panel" class="dzcr-panel"><h3>' . esc_html__( 'Crawler mix — last 28 days', 'crawler-record' ) . '</h3><div id="dzcr-crawler-chart" class="dzcr-bars"></div></div>';
			echo '<div id="dzcr-purpose-panel" class="dzcr-panel"><h3>' . esc_html( $purpose_title ) . '</h3><div id="dzcr-purpose-chart" class="dzcr-bars"></div><p class="dzcr-chart-note">' . esc_html__( 'Agents with multiple purposes are counted in each applicable row, so these values are not parts of a single total.', 'crawler-record' ) . '</p></div>';
	        }
		echo '<div id="dzcr-timeline-panel" class="dzcr-panel"><h3 id="dzcr-timeline-title">' . esc_html( $timeline_title ) . '</h3><div id="dzcr-timeline-chart" class="dzcr-line-chart"></div></div>';
		if ( 'main' === $mode ) {
			echo '<div id="dzcr-staleness-panel" class="dzcr-panel"><h3>' . esc_html__( 'Crawlers not seen recently — time since latest visit', 'crawler-record' ) . '</h3><div id="dzcr-staleness-chart" class="dzcr-bars"></div></div>';
		}
		echo '<div id="dzcr-response-panel" class="dzcr-panel"><h3 id="dzcr-response-title">' . esc_html( $response_title ) . '</h3><div id="dzcr-status-chart" class="dzcr-donut-chart"></div></div>';
		echo '</div>';

        echo '<div class="dzcr-dashboard-single">';
        echo '<div class="dzcr-panel"><h3>' . esc_html( $top_urls_title ) . '</h3><div class="dzcr-table-scroll"><table class="widefat striped dzcr-top-urls-table"><caption class="screen-reader-text">' . esc_html( $top_urls_title ) . '</caption><thead><tr><th scope="col">' . esc_html__( 'URL', 'crawler-record' ) . '</th><th scope="col">' . esc_html__( 'Visits', 'crawler-record' ) . '</th></tr></thead><tbody id="dzcr-top-urls"></tbody></table></div></div>';
        echo '</div></section>';
    }

    /**
     * Finds the newest retained visit by one crawler to an exact non-singular URL.
     *
     * The front-end admin bar uses this bounded lookup for WordPress-rendered 404s,
     * archives, XML routes, and other requests that have no associated post ID.
     * Excessive-length URLs are not matched because their stored value is only a
     * prefix and therefore cannot establish an exact URL identity.
     *
     * @since 1.0.0
     *
     * @param string $key Crawler key.
     * @param string $url Current normalized request URL.
     * @return float Newest retained timestamp, or zero when no exact match exists.
     */
    private function recent_timestamp_for_agent_url( string $key, string $url ): float {
        if ( $this->is_url_length_excessive( $url ) || $this->is_url_length_rejected( $url ) ) {
            return 0.0;
        }

        $url = $this->sanitize_url_for_storage( $url );
        if ( '' === $url ) {
            return 0.0;
        }

        $newest = 0.0;
        foreach ( $this->get_recent_page_history( $key ) as $visit ) {
            if ( ! empty( $visit['excessive'] ) || $url !== (string) $visit['url'] ) {
                continue;
            }
            $newest = max( $newest, (float) $visit['ts'] );
        }

        return $newest;
    }

    /**
     * Validates and bounds a URL before it is persisted by the plugin.
     *
     * Over-length URLs are truncated for bounded storage and separately marked by callers
     * so the admin UI never presents a partial URL as a valid destination.
     *
     * @since 1.0.0
     *
     * @param string $url Candidate absolute URL.
     * @return string Sanitized, length-bounded URL, or an empty string when invalid.
     */
	private function sanitize_url_for_storage( string $url ): string {
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return '';
		}
		$url = $this->filter_url_query_for_storage( $url );
		if ( '' === $url ) {
			return '';
		}

        if ( $this->is_url_length_rejected( $url ) ) {
            return '';
        }

        if ( $this->is_url_length_excessive( $url ) ) {
            return function_exists( 'mb_substr' )
                ? (string) mb_substr( $url, 0, $this->dzcr_stored_url_prefix_length, 'UTF-8' )
                : substr( $url, 0, $this->dzcr_stored_url_prefix_length );
        }

        return $url;
    }

    /**
     * Determines whether a URL exceeds the storage/display threshold.
     *
     * @since 1.0.0
     *
     * @param string $url URL to measure.
     * @return bool True when the URL is longer than the configured maximum.
     */
    private function is_url_length_excessive( string $url ): bool {
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $url, 'UTF-8' ) : strlen( $url );
        return false === $length || $length >= $this->dzcr_excessive_url_min_length;
    }

    /**
     * Determines whether a URL is too long to retain in URL-level reports.
     *
     * @since 1.0.0
     *
     * @param string $url URL to measure.
     * @return bool True when the URL must be rejected from URL-level storage.
     */
    private function is_url_length_rejected( string $url ): bool {
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $url, 'UTF-8' ) : strlen( $url );
        return false === $length || $length >= $this->dzcr_rejected_url_min_length;
    }

    /**
     * Returns the sanitized rolling recent-page history for a crawler.
     *
     * Invalid or malformed history rows are ignored automatically so the detail page only
     * receives timestamp, URL, and optional response status values that are safe to render.
     *
     * @since 1.0.0
     *
     * @param string $key The internal crawler identifier.
     * @return array<int,array<string,mixed>> The crawler's recent visit records.
     */
	private function get_recent_page_history( string $key ): array {
		if ( ! isset( $this->get_agents_flat()[ $key ] ) ) {
			return [];
		}

		$state = $this->dzcr_storage->get_state( $key );
		return isset( $state['history'] ) ? $state['history'] : [];
	}

	/**
	 * Normalizes current or legacy history without performing storage reads.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $history Candidate history.
	 * @return array<int,array<string,mixed>> Normalized, reverse-chronological history.
	 */
	private function normalize_history_for_storage( $history ): array {
		if ( ! is_array( $history ) ) {
			return [];
		}

        $clean = [];
        foreach ( $history as $row ) {
            if ( ! is_array( $row ) || ! isset( $row['ts'], $row['url'] ) ) {
                continue;
            }

			$ts      = is_scalar( $row['ts'] ) && is_numeric( $row['ts'] ) ? (string) $row['ts'] : '';
            $raw_url = is_scalar( $row['url'] ) ? (string) $row['url'] : '';
            $excessive = ! empty( $row['excessive'] ) || $this->is_url_length_excessive( $raw_url );
            $url     = $this->sanitize_url_for_storage( $raw_url );
            if ( '' === $ts || '' === $url ) {
                continue;
            }

            $status = isset( $row['status'] ) && is_scalar( $row['status'] ) ? (int) $row['status'] : 0;
            if ( $status < 100 || $status > 599 ) {
                $status = 0;
            }

			$clean_row = [
                'ts'     => $ts,
                'url'    => $url,
                'status' => $status,
				'excessive' => $excessive,
			];
			if ( ! empty( $row['query_omitted'] ) ) {
				$clean_row['query_omitted'] = true;
			}

			if ( $status >= 300 && $status < 400 && 304 !== $status ) {
				$raw_redirect = isset( $row['redirect_url'] ) && is_scalar( $row['redirect_url'] ) ? (string) $row['redirect_url'] : '';
				if ( ! empty( $row['redirect_omitted'] ) || ( '' !== $raw_redirect && $this->is_url_length_rejected( $raw_redirect ) ) ) {
					$clean_row['redirect_omitted'] = true;
				} elseif ( '' !== $raw_redirect ) {
					$redirect_url = $this->sanitize_url_for_storage( $raw_redirect );
					if ( '' !== $redirect_url ) {
						$clean_row['redirect_url']       = $redirect_url;
						$clean_row['redirect_excessive'] = ! empty( $row['redirect_excessive'] ) || $this->is_url_length_excessive( $raw_redirect );
						if ( ! empty( $row['redirect_query_omitted'] ) ) {
							$clean_row['redirect_query_omitted'] = true;
						}
					}
				}
			}

			$clean[] = $clean_row;
        }

		return array_slice( $clean, 0, $this->get_recent_pages_limit() );
	}

    /**
     * Returns the bounded recent-history limit, filterable for developer customization.
     *
     * @since 1.0.0
     *
     * @return int Number of visits retained per crawler.
     */
    private function get_recent_pages_limit(): int {
		try {
			/**
			 * Filters the maximum detailed history rows retained for each crawler.
			 *
			 * The normalized value is constrained to the inclusive range 1 through 500.
			 *
			 * @since 1.0.0
			 *
			 * @param int $limit Default maximum number of retained rows.
			 */
			$value = apply_filters( 'dzcr_recent_pages_limit', $this->dzcr_recent_pages_limit );
		} catch ( Throwable $error ) {
			$value = $this->dzcr_recent_pages_limit;
		}
		$value = is_scalar( $value ) && is_numeric( $value ) ? (int) $value : $this->dzcr_recent_pages_limit;
        return max( 1, min( 500, $value ) );
    }

    /**
     * Builds the admin URL for the hidden detail page of a specific crawler.
     *
     * The link is used from the main crawler table so administrators can drill into
     * recent-page history without exposing a separate menu item.
     *
     * @since 1.0.0
     *
     * @param string $key The internal crawler identifier.
     * @return string The admin URL for the crawler detail page.
     */
    private function agent_detail_url( string $key ): string {
        return wp_nonce_url(
            add_query_arg(
                [
                    'page'  => DZCR_AGENT_DETAIL_SLUG,
                    'agent' => rawurlencode( $key ),
                ],
                admin_url( 'admin.php' )
            ),
            'dzcr_view_recent_pages_' . $key
        );
    }

    /**
     * Renders the hidden admin page that lists recent pages visited by one crawler.
     *
     * The page validates the requested crawler key, shows a reverse-chronological list of
     * recent page visits, and falls back to an empty state with robots diagnostics when no
     * visits have been recorded yet.
     *
     * @since 1.0.0
     */
    public function render_agent_detail_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ) );
        }

		$requested_key = isset( $_GET['agent'] ) && is_string( $_GET['agent'] ) ? sanitize_key( wp_unslash( $_GET['agent'] ) ) : '';
		$key           = $this->canonical_agent_key( $requested_key );
		$agents        = $this->get_agents_flat();

        echo '<div class="wrap">';
        echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG ) ) . '">&larr; ' . esc_html__( 'Back to Crawler Record', 'crawler-record' ) . '</a></p>';

        if ( '' === $key || ! isset( $agents[ $key ] ) ) {
            echo '<h1>' . esc_html__( 'Crawler Recent Pages', 'crawler-record' ) . '</h1>';
            echo '<div class="notice notice-error"><p>' . esc_html__( 'The requested crawler could not be found.', 'crawler-record' ) . '</p></div>';
            echo '</div>';
            return;
        }

        $nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'dzcr_view_recent_pages_' . $requested_key ) ) {
            echo '<h1>' . esc_html__( 'Crawler Recent Pages', 'crawler-record' ) . '</h1>';
            echo '<div class="notice notice-error"><p>' . esc_html__( 'The recent-pages link is invalid or has expired. Please return to the main Crawler Record page and try again.', 'crawler-record' ) . '</p></div>';
            echo '</div>';
            return;
        }

		$label      = $this->get_label_for_key( $key );
		$history    = $this->get_recent_page_history( $key );
		$definition = $this->get_registry()->flat()[ $key ];

		echo '<h1>' . esc_html( $label ) . '</h1>';
		echo wp_kses_post( $this->format_agent_categories( isset( $definition['categories'] ) ? $definition['categories'] : array() ) );
		if ( ! empty( $definition['description'] ) ) {
			echo '<div class="dzcr-agent-description">';
			echo '<p>' . esc_html( $definition['description'] ) . '</p>';
			if ( ! empty( $definition['doc'] ) ) {
				echo '<p><a href="' . esc_url( $definition['doc'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Read the official crawler documentation', 'crawler-record' ) . '</a></p>';
			}
			echo '</div>';
		}
		$this->render_discouraged_notice();
		$latest = $this->compute_agent_latest( $key );
		if ( 'yellow' === $this->recency_status( isset( $latest['ts'] ) ? $latest['ts'] : 0 ) ) {
			echo '<div class="notice notice-info" style="margin:16px 0 12px 0;"><p>' . esc_html__( 'This crawler has no recorded activity in the last 28 days. Its older recorded visits remain available in the Recent Pages table below.', 'crawler-record' ) . '</p></div>';
		}
		$this->render_recent_activity_dashboard( $key );

        if ( empty( $history ) ) {
            $diag   = [ 'group' => '-', 'rule' => '-' ];
			try {
				/**
				 * Filters the site-relative path used for crawler-detail robots.txt status.
				 *
				 * The value must begin with a slash; invalid values fall back to the home path.
				 *
				 * @since 1.0.0
				 *
				 * @param string $path Site-relative path evaluated when history is empty.
				 */
				$filtered_home_path = apply_filters( 'dzcr_admin_home_path', '/' );
				$home_path = is_string( $filtered_home_path ) && '/' === substr( $filtered_home_path, 0, 1 ) ? $filtered_home_path : '/';
			} catch ( Throwable $error ) {
				$home_path = '/';
			}
            $status = $this->robots_status_for_agent_path( $key, $home_path, $diag );

            echo '<div class="notice notice-info" style="margin:16px 0 12px 0;"><p>' . esc_html__( 'No visits have been recorded yet for this crawler.', 'crawler-record' ) . '</p></div>';
            echo '<h2 style="margin-top:0;">' . esc_html__( 'robots.txt status', 'crawler-record' ) . '</h2>';
            echo '<p>' . wp_kses_post( $this->render_status_badge_expandable( $status, $diag ) ) . '</p>';
            echo '</div>';
            return;
        }

			$this->render_retained_history_summary( $history, true, count( $history ) >= $this->get_recent_pages_limit() );
		echo '<table class="widefat striped dzcr-history-table" style="margin-top:16px;">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Latest recorded visits from this crawler, newest first', 'crawler-record' ) . '</caption>';
        echo '<thead><tr>';
        echo '<th scope="col" style="width:360px;">' . esc_html__( 'Visited', 'crawler-record' ) . '</th>';
        echo '<th scope="col" style="width:100px;">' . esc_html__( 'Status', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Page', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $history as $visit ) {
            echo '<tr>';
            echo '<td data-label="' . esc_attr__( 'Visited', 'crawler-record' ) . '">' . wp_kses_post( $this->format_last_seen_cell( (float) $visit['ts'] ) ) . '</td>';
            echo '<td data-label="' . esc_attr__( 'Status', 'crawler-record' ) . '">' . wp_kses_post( $this->format_http_status_badge( (int) $visit['status'] ) ) . '</td>';
            echo '<td data-label="' . esc_attr__( 'Page', 'crawler-record' ) . '">' . wp_kses_post( $this->format_visit_page( $visit ) ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</div>';
    }

    /**
     * Determines whether WordPress is currently discouraging search engines.
     *
     * The helper only controls the informational warning; crawler recording and
     * robots.txt evaluation continue independently.
     *
     * @since 1.0.0
     *
     * @return bool True when site‑wide crawling is disabled.
     */
    private function is_site_discouraged() {
        return '0' === (string) get_option( 'blog_public' );
    }

    /**
     * Renders the shared warning shown when WordPress discourages search engines.
     *
     * @since 1.0.0
     *
     * @param bool $compact Optional. Whether to use the compact presentation. Default false.
     */
    private function render_discouraged_notice( bool $compact = false ) {
        if ( ! $this->is_site_discouraged() ) {
            return;
        }

        $settings_url = admin_url( 'options-reading.php' );
        $style        = $compact ? 'margin:0 0 10px 0;' : 'margin-top:10px;';
		echo '<div class="notice notice-warning" style="' . esc_attr( $style ) . '">'
		   . '<p style="font-weight:700;font-size:14px;">' . esc_html__( 'WordPress is discouraging search engines from indexing this site.', 'crawler-record' ) . '</p>';
        $message = sprintf(
            /* translators: %s: URL to the WordPress Reading settings page. */
			__( 'This preference asks compliant search engines not to index the site; it is not access control and does not guarantee that crawlers are blocked. The robots.txt status below is evaluated separately. Change the preference in <a href="%s">Settings > Reading</a>.', 'crawler-record' ),
            esc_url( $settings_url )
        );
        echo '<p>' . wp_kses( $message, [ 'strong' => [], 'a' => [ 'href' => [] ] ] ) . '</p></div>';
    }

    /**
     * Maps an internal bot key to the canonical User‑Agent string(s) that can appear
     * in the site’s robots.txt.
     *
     * The mapping is used for robots‑txt group selection.  When a key maps to
     * multiple tokens it is returned as an array of strings; otherwise a single‑element array.
     *
     * @since 1.0.0
     *
     * @param string $key The internal identifier for a bot.
     * @return array<string> The list of UA strings to check in robots.txt.
     */
	private function robots_tokens_for_key(string $key): array {
		$definitions = $this->get_registry()->flat();
		return isset( $definitions[ $key ]['robots_tokens'] ) && is_array( $definitions[ $key ]['robots_tokens'] ) ? $definitions[ $key ]['robots_tokens'] : array();
    }

    /**
     * Returns true for bots that only check robots.txt and never fetch pages.
     *
     * For these bots the per‑post “last‑seen” columns are marked “N/A” because it is
     * impossible to record an actual page visit.
     *
     * @since 1.0.0
     *
     * @param string $key The internal bot identifier.
     * @return bool True when the bot is robots‑only.
     */
	private function is_robots_only_agent( string $key ): bool {
		$definitions = $this->get_registry()->flat();
		return isset( $definitions[ $key ]['type'] ) && 'robots-only' === $definitions[ $key ]['type'];
    }

    /**
     * Retrieves the active robots.txt for the current site.
     *
     * A readable physical file is authoritative. Otherwise, the method builds
     * WordPress's virtual robots.txt defaults and lets the standard `robots_txt`
     * filter apply any site- or plugin-specific changes. It deliberately avoids
     * calling `do_robots()`, which also sends an HTTP Content-Type header.
     *
     * @since 1.0.0
     *
     * @param string|null $source Optional. Receives the source label by reference. Default null.
     * @return string|null The robots.txt contents, or null if none could be generated.
     */
    private function get_local_robots_txt( &$source = null ) {
		if ( is_array( $this->dzcr_robots_source_cache ) ) {
			$source = $this->dzcr_robots_source_cache['source'];
			return $this->dzcr_robots_source_cache['body'];
		}
        $source = null;

        // A physical robots.txt file takes precedence, including an empty file.
        $file = ABSPATH . 'robots.txt';
        if ( @is_readable( $file ) ) {
            $body = @file_get_contents( $file );
            if ( is_string( $body ) ) {
                $source = __( 'Physical /robots.txt', 'crawler-record' );
				$this->dzcr_robots_source_cache = array( 'source' => $source, 'body' => $body );
                return $body;
            }
        }

		$output = "User-agent: *\n";
		$output .= 'Disallow: ' . wp_parse_url( admin_url(), PHP_URL_PATH ) . "\n";
		$output .= 'Allow: ' . wp_parse_url( admin_url( 'admin-ajax.php' ), PHP_URL_PATH ) . "\n";
		$unfiltered_output = $output;

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- robots_txt is the WordPress core filter for virtual robots.txt output.
			$output = apply_filters( 'robots_txt', $output, (bool) get_option( 'blog_public' ) );
		} catch ( Throwable $error ) {
			$output = $unfiltered_output;
		}
        if ( is_string( $output ) ) {
            $source = __( 'WordPress virtual robots.txt', 'crawler-record' );
			$this->dzcr_robots_source_cache = array( 'source' => $source, 'body' => $output );
            return $output;
        }

		$this->dzcr_robots_source_cache = array( 'source' => null, 'body' => null );
        return null;
    }

	/**
	 * Renders the configured cross-vendor AI-training policy beneath the crawler table.
	 *
	 * This is a rule summary rather than a content inventory. Administrators can see
	 * the declared patterns and then use the existing editor panel to evaluate the
	 * effective preference for a particular post or page.
	 *
	 * @since 1.2.0
	 */
	private function render_ai_training_policy_summary() {
		$source = null;
		$robots = $this->get_local_robots_txt( $source );
		$summary = null;
		if ( null !== $robots ) {
			try {
				$summary = $this->get_robots_evaluator()->policy_summary( $robots, self::DZCR_AI_TRAINING_POLICY_TOKEN );
			} catch ( Throwable $error ) {
				$summary = null;
			}
		}

		echo '<section class="dzcr-ai-training-policy" aria-labelledby="dzcr-ai-training-policy-title">';
		echo '<h2 id="dzcr-ai-training-policy-title">' . esc_html__( 'AI Training Preference', 'crawler-record' ) . '</h2>';
		/* translators: %s: Linked __usage_ai-training policy token. */
		echo '<p>' . wp_kses( sprintf( __( 'Crawler Record checks your robots.txt for the shared %s signal, which states whether matching content may be used to train generative AI.', 'crawler-record' ), '<a href="' . esc_url( self::DZCR_AI_TRAINING_POLICY_DOC ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( self::DZCR_AI_TRAINING_POLICY_TOKEN ) . '</code></a>' ), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ), 'code' => array() ) ) . '</p>';
		if ( ! is_array( $summary ) ) {
			echo '<p><strong>' . esc_html__( 'Could not check preference', 'crawler-record' ) . '</strong></p>';
		} elseif ( empty( $summary['present'] ) ) {
			echo '<p><strong>' . esc_html__( 'No AI training preference stated', 'crawler-record' ) . '</strong></p>';
		} else {
			echo '<p><strong>' . esc_html__( 'Default for unmatched paths:', 'crawler-record' ) . '</strong> ' . esc_html__( 'May be used for AI training', 'crawler-record' ) . '</p>';
			echo '<div class="dzcr-ai-training-rules">';
			$this->render_ai_training_rule_group( __( 'Do not use for AI training', 'crawler-record' ), isset( $summary['disallow'] ) && is_array( $summary['disallow'] ) ? $summary['disallow'] : array() );
			$this->render_ai_training_rule_group( __( 'May be used for AI training', 'crawler-record' ), isset( $summary['allow'] ) && is_array( $summary['allow'] ) ? $summary['allow'] : array() );
			echo '</div>';
			echo '<p>' . esc_html__( 'Patterns also cover addresses beginning the same way. The most specific matching pattern wins.', 'crawler-record' ) . '</p>';
		}

		echo '<details><summary>' . esc_html__( 'Technical details', 'crawler-record' ) . '</summary><div class="dzcr-ai-training-details">';
		echo '<div><strong>' . esc_html__( 'Source:', 'crawler-record' ) . '</strong> <a href="' . esc_url( home_url( '/robots.txt' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $source ?: __( 'robots.txt', 'crawler-record' ) ) . '</a></div>';
		echo '<div><strong>' . esc_html__( 'Signal:', 'crawler-record' ) . '</strong> <a href="' . esc_url( self::DZCR_AI_TRAINING_POLICY_DOC ) . '" target="_blank" rel="noopener noreferrer"><code>' . esc_html( self::DZCR_AI_TRAINING_POLICY_TOKEN ) . '</code></a></div>';
		echo '<p>' . esc_html__( 'Provider-specific controls may differ.', 'crawler-record' ) . ' <a href="' . esc_url( self::DZCR_GOOGLE_AI_TRAINING_CONTROL_DOC ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'How Google plans to use this signal with Google-Extended', 'crawler-record' ) . '</a></p>';
		echo '</div></details>';
		echo '<p>' . esc_html__( 'This states your preference; it does not block access or guarantee compliance.', 'crawler-record' ) . '</p>';
		echo '<p>' . esc_html__( 'To see how this preference applies to a particular post or page, open that content in WordPress and view its Crawler Record panel.', 'crawler-record' ) . '</p>';
		echo '</section>';
	}

	/**
	 * Renders one neutral list of configured policy paths.
	 *
	 * @since 1.2.0
	 *
	 * @param string   $heading Translated preference heading.
	 * @param string[] $rules   Configured robots path patterns.
	 */
	private function render_ai_training_rule_group( $heading, array $rules ) {
		echo '<div class="dzcr-ai-training-rule-group"><h3>' . esc_html( $heading ) . '</h3>';
		if ( empty( $rules ) ) {
			echo '<p><em>' . esc_html__( 'No configured patterns', 'crawler-record' ) . '</em></p></div>';
			return;
		}
		echo '<ul>';
		foreach ( $rules as $rule ) {
			echo '<li><code>' . esc_html( $rule ) . '</code></li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Renders the effective AI-training preference for one editor permalink path.
	 *
	 * The result is derived on demand from the same local robots.txt source used for
	 * crawler diagnostics. It is not stored and does not imply that unpublished
	 * content is publicly reachable.
	 *
	 * @since 1.2.0
	 *
	 * @param string $path Site-relative permalink path.
	 */
	private function render_ai_training_preference_for_path( $path ) {
		$source = null;
		$robots = $this->get_local_robots_txt( $source );
		$result = null;
		$dashboard_policy_url = admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG ) . '#dzcr-ai-training-policy-title';
		if ( null !== $robots ) {
			try {
				$result = $this->get_robots_evaluator()->evaluate_policy( $robots, self::DZCR_AI_TRAINING_POLICY_TOKEN, is_string( $path ) ? $path : '/' );
			} catch ( Throwable $error ) {
				$result = null;
			}
		}

		$label = __( 'this content’s AI training preference could not be checked.', 'crawler-record' );
		$rule  = __( 'Crawler Record could not check your AI training preference.', 'crawler-record' );
		if ( is_array( $result ) && empty( $result['present'] ) ) {
			$label = __( 'this content has no stated AI training preference.', 'crawler-record' );
			$rule  = __( 'Your robots.txt does not state an AI training preference.', 'crawler-record' );
		} elseif ( is_array( $result ) ) {
			$label = ! empty( $result['allowed'] ) ? __( 'this content may be used for AI training.', 'crawler-record' ) : __( 'this content should not be used for AI training.', 'crawler-record' );
			$rule  = ! empty( $result['rule'] ) ? $result['rule'] : __( 'No matching rule; may be used for AI training by default', 'crawler-record' );
		}

		echo '<div id="dzcr-ai-training-preference" class="dzcr-ai-training-path" style="margin:12px 0;padding:10px 12px;border:1px solid #c3c4c7;border-left:4px solid #646970;background:#f6f7f7;">';
		/* translators: 1: Linked __usage_ai-training policy token. 2: Bold content-specific preference. */
		echo '<p style="margin-top:0;">' . wp_kses( sprintf( __( 'Your robots.txt %1$s preference says %2$s', 'crawler-record' ), '<a href="' . esc_url( $dashboard_policy_url ) . '"><code>' . esc_html( self::DZCR_AI_TRAINING_POLICY_TOKEN ) . '</code></a>', '<strong>' . esc_html( $label ) . '</strong>' ), array( 'a' => array( 'href' => array() ), 'code' => array(), 'strong' => array() ) ) . '</p>';
		echo '<details style="margin-top:6px;"><summary>' . esc_html__( 'Details', 'crawler-record' ) . '</summary><div style="padding:6px 0;">';
		echo '<div><strong>' . esc_html__( 'Address:', 'crawler-record' ) . '</strong> <code>' . esc_html( is_string( $path ) ? $path : '/' ) . '</code></div>';
		echo '<div><strong>' . esc_html__( 'Source:', 'crawler-record' ) . '</strong> <a href="' . esc_url( home_url( '/robots.txt' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $source ?: __( 'robots.txt', 'crawler-record' ) ) . '</a></div>';
		echo '<div><strong>' . esc_html__( 'Matched rule:', 'crawler-record' ) . '</strong> ' . esc_html( $rule ) . '</div>';
		echo '</div></details>';
		echo '<p>' . esc_html__( 'This states your preference; it does not block access or guarantee compliance.', 'crawler-record' ) . '</p></div>';
	}

	/**
	 * Links a Google-Extended status to the related shared-signal explanation.
	 *
	 * Google documents that its provider-specific control continues alongside the
	 * shared signal, so the two independently evaluated results remain separate.
	 *
	 * @since 1.2.0
	 *
	 * @param string $target_id AI training section heading or container ID.
	 * @return string Escaped same-page comparison link.
	 */
	private function ai_training_comparison_link( $target_id ) {
		return '<div style="margin-top:6px;"><a href="#' . esc_attr( $target_id ) . '">' . esc_html__( 'Compare with the shared AI training preference ↓', 'crawler-record' ) . '</a></div>';
	}

    /**
     * Public API that reports the allow/blocked status for a bot and a specific path.
     *
	 * The WordPress indexing preference is reported separately because it is not
	 * access control. This method evaluates only the active robots.txt source.
     *
     * @since 1.0.0
     *
     * @param string $agent_key The bot’s internal key (e.g. 'googlebot_desktop').
     * @param string $path Path fragment (starting with “/”) to test.
     * @param array|null $diag Optional. Receives matching diagnostics by reference. Default null.
     * @return array{state:string,reason:string} Result state and human-readable reason.
     */
    public function robots_status_for_agent_path( $agent_key, $path, &$diag = null ) {
		$agent_key = $this->canonical_agent_key( $agent_key );
		if ( 'claude_agent' === $agent_key ) {
			$reason = __( 'Anthropic identifies Claude-Agent as a user-directed hosted browser; its documentation does not specify robots.txt behavior.', 'crawler-record' );
			if ( is_array( $diag ) ) {
				$diag['group'] = 'Claude-Agent';
				$diag['rule']  = $reason;
			}
			return [ 'state' => 'info', 'reason' => $reason ];
		}
        if ( 'perplexity_user' === $agent_key ) {
            $reason = __( 'Perplexity documents that Perplexity-User is user-triggered and generally ignores robots.txt.', 'crawler-record' );
            if ( is_array( $diag ) ) {
                $diag['group'] = 'Perplexity-User';
                $diag['rule']  = $reason;
            }
            return [
                'state'  => 'info',
                'reason' => $reason,
            ];
        }
        if ( 'openai_chatgpt_user' === $agent_key ) {
            $reason = __( 'OpenAI documents that ChatGPT-User is user-triggered and robots.txt rules may not apply.', 'crawler-record' );
            if ( is_array( $diag ) ) {
                $diag['group'] = 'ChatGPT-User';
                $diag['rule']  = $reason;
            }
            return [
                'state'  => 'info',
                'reason' => $reason,
            ];
        }
        if ( in_array( $agent_key, [ 'google_agent_mobile', 'google_agent_desktop' ], true ) ) {
            if ( is_array( $diag ) ) {
                $diag['group'] = 'Google-Agent';
                $diag['rule']  = __( 'Google documents that this user-triggered agent generally ignores robots.txt.', 'crawler-record' );
            }
            return [
                'state'  => 'info',
                'reason' => __( 'Google documents that this user-triggered agent generally ignores robots.txt.', 'crawler-record' ),
            ];
        }
        if ( 'meta_externalfetcher' === $agent_key ) {
            if ( is_array( $diag ) ) {
                $diag['group'] = 'Meta-ExternalFetcher';
                $diag['rule']  = __( 'Meta documents that this user-requested crawler may bypass robots.txt.', 'crawler-record' );
            }
            return [
                'state'  => 'info',
                'reason' => __( 'Meta documents that this user-requested crawler may bypass robots.txt.', 'crawler-record' ),
            ];
        }
		if ( 'amazon_user' === $agent_key ) {
			$reason = __( 'Amazon documents that Amzn-User is user-triggered and may not follow all robots.txt directives.', 'crawler-record' );
			if ( is_array( $diag ) ) {
				$diag['group'] = 'Amzn-User';
				$diag['rule']  = $reason;
			}
			return [
				'state'  => 'info',
				'reason' => $reason,
			];
		}
		$robots_source = null;
        $robots = $this->get_local_robots_txt( $robots_source );
        if ( null === $robots ) {
            return [ 'state' => 'unknown', 'reason' => __( 'Could not generate robots.txt locally', 'crawler-record' ) ];
        }
		$definitions = $this->get_registry()->flat();
		$fallback_tokens = isset( $definitions[ $agent_key ]['fallback'] ) ? $definitions[ $agent_key ]['fallback'] : [];
		try {
			$result = $this->get_robots_evaluator()->evaluate( $robots, $this->robots_tokens_for_key( $agent_key ), is_string( $path ) ? $path : '/', $fallback_tokens );
		} catch ( Throwable $error ) {
			if ( is_array( $diag ) ) {
				$diag['source'] = $robots_source ?: '-';
				$diag['group'] = '-';
				$diag['rule'] = __( 'Robots evaluation could not be completed.', 'crawler-record' );
			}
			return array( 'state' => 'unknown', 'reason' => __( 'Unknown', 'crawler-record' ) );
		}
		if ( is_array( $diag ) ) {
			$diag['source'] = $robots_source ?: '-';
			$diag['group'] = ! empty( $result['agents'] ) ? implode( ', ', $result['agents'] ) : '(none)';
			$diag['rule']  = '' !== $result['rule'] ? $result['rule'] : __( 'No matching rule; allowed by default', 'crawler-record' );
		}
		if ( 'amazon_searchbot' === $agent_key && ! in_array( 'amzn-searchbot', array_map( 'strtolower', $result['agents'] ), true ) ) {
			$reason = __( 'Amazon says Amzn-SearchBot may follow other search bots’ rules when its own rules are absent. The applicable fallback is not specified.', 'crawler-record' );
			if ( is_array( $diag ) ) {
				$diag['rule'] = $reason;
			}
			return [ 'state' => 'info', 'reason' => $reason ];
		}
		return $result['allowed']
            ? [ 'state' => 'allowed', 'reason' => 'robots.txt allows' ]
            : [ 'state' => 'blocked', 'reason' => 'robots.txt disallows' ];
    }

    /**
     * Renders a colour‑coded badge indicating the robots.txt status and a collapsible
     * details section that shows which rule was matched.
     *
     * The badge colors are:
     *   * Green with a checkmark for “allowed”
     *   * Red with a cross for “blocked”
     *   * Grey for “unknown”
     *
     * @since 1.0.0
     *
     * @param array{state:string,reason:string} $status Returned from {@see robots_status_for_agent_path()}.
     * @param array{source?:string,group:string,rule:string} $diag Diagnostics array for detail output.
     * @return string Safe HTML for the badge + details element.
     */
    private function render_status_badge_expandable( $status, $diag ) {
        $state  = isset( $status['state'] ) ? $status['state'] : 'unknown';
        $reason = isset( $status['reason'] ) ? $status['reason'] : '';
        $badge  = '';
        if ( 'allowed' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#e6ffed;color:#04642d;"><span aria-hidden="true">✓</span> ' . esc_html__( 'Allowed', 'crawler-record' ) . '</span>';
        } elseif ( 'blocked' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#ffecec;"><a href="' . esc_url( home_url( '/robots.txt' ) ) . '" style="text-decoration:underline;color:#8a1f11" target="_blank" rel="noopener noreferrer"><span aria-hidden="true">✗</span> ' . esc_html__( 'Blocked', 'crawler-record' ) . '</a></span>';
        } elseif ( 'info' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#f1f1f1;color:#555;">' . esc_html__( 'N/A', 'crawler-record' ) . '</span>';

            $phrase = __( 'this user-triggered agent', 'crawler-record' );
            $linked_phrase = '<a href="' . esc_url( 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-user-triggered-fetchers#google-agent' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $phrase ) . '</a>';
            $linked_reason = str_replace( $phrase, $linked_phrase, esc_html( $reason ) );

            return $badge . ' <span style="margin-left:6px;">' . wp_kses( $linked_reason, [ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ], 'span' => [ 'style' => [] ] ] ) . '</span>';
        } else {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#f1f1f1;color:#555;">' . esc_html__( 'Unknown', 'crawler-record' ) . '</span>';
        }
        $source_l = esc_html__( 'Source', 'crawler-record' );
        $group_l  = esc_html__( 'Matched group', 'crawler-record' );
        $rule_l   = esc_html__( 'Rule', 'crawler-record' );
        $details = '<details style="margin-top:6px;"><summary>' . ( $reason ? esc_html( $reason ) : esc_html__( 'Details', 'crawler-record' ) ) . '</summary>'
            . '<div style="padding:6px 0;">'
            . '<div><strong>' . esc_html( $source_l ) . ':</strong> ' . esc_html( isset( $diag['source'] ) ? $diag['source'] : '-' ) . '</div>'
            . '<div><strong>' . esc_html( $group_l ) . ':</strong> ' . esc_html( isset( $diag['group'] ) ? $diag['group'] : '-' ) . '</div>'
            . '<div><strong>' . esc_html( $rule_l ) . ':</strong> '  . esc_html( isset( $diag['rule'] )  ? $diag['rule']  : '-' ) . '</div>'
            . '</div></details>';

        return $badge . ' ' . $details;
    }

    /**
     * Formats a captured HTTP response status for recent-page reporting.
     *
     * @since 1.0.0
     *
     * @param int $status HTTP response status, or zero when unavailable.
     * @return string Safe HTML status badge.
     */
    private function format_http_status_badge( $status ) {
		return $this->get_admin_presenter()->http_status_badge( $status );
    }

    /**
     * Formats a stored crawl URL, preventing truncated URLs from becoming broken links.
     *
     * @since 1.0.0
     *
	 * @param string $url Stored URL or URL prefix.
	 * @param bool   $excessive      Optional. Whether the URL was shortened. Default false.
	 * @param bool   $allow_external Optional. Whether external redirects may link. Default false.
	 * @param bool   $query_omitted  Optional. Whether query parameters were omitted. Default false.
	 * @return string Safe HTML for the URL report cell.
	 */
	private function format_crawl_url( string $url, bool $excessive = false, bool $allow_external = false, bool $query_omitted = false ): string {
		$omitted_badge = $query_omitted
			? ' <span class="dzcr-query-omitted-badge">' . esc_html__( 'Parameters omitted', 'crawler-record' ) . '</span>'
			: '';
		if ( $excessive ) {
			return '<code style="white-space:normal;word-break:break-all;">' . esc_html( $url ) . '&hellip;</code>' . $omitted_badge
				. '<br><em>' . esc_html__( 'Long address — shortened and not linked', 'crawler-record' ) . '</em>';
		}

		$is_local = $this->is_local_crawl_url( $url );
		if ( ! $allow_external && ! $is_local ) {
			return '<code style="white-space:normal;word-break:break-all;">' . esc_html( $url ) . '</code>' . $omitted_badge . '<br><em>' . esc_html__( 'Different site address — not linked', 'crawler-record' ) . '</em>';
		}
		if ( $allow_external && ! $is_local ) {
			return '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $url ) . '</a>' . $omitted_badge
				. '<br><em>' . esc_html__( 'Leads to another site — opens in a new tab', 'crawler-record' ) . '</em>';
		}

		return '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>' . $omitted_badge;
    }

	/**
	 * Checks whether a recorded source URL belongs to the configured home or site host.
	 *
	 * A configured hostname and its leading-www counterpart are equivalent only for
	 * report-link presentation. This does not change the retained request URL or its
	 * response classification. Filter-approved aliases remain outside this boundary.
	 * Other source URLs are displayed as text rather than administrator-clickable links.
	 *
	 * @since 1.0.0
	 *
	 * @param string $url Normalized absolute crawl URL.
	 * @return bool Whether the host is one of WordPress's configured site hosts.
	 */
	private function is_local_crawl_url( string $url ): bool {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return false;
		}

		$allowed = array();
		foreach ( array( home_url( '/' ), site_url( '/' ) ) as $configured_url ) {
			$configured_host = wp_parse_url( $configured_url, PHP_URL_HOST );
			if ( ! is_string( $configured_host ) || '' === $configured_host ) {
				continue;
			}

			$allowed[]   = strtolower( $configured_host );
			$counterpart = $this->www_counterpart_authority( $configured_host );
			if ( '' !== $counterpart ) {
				$counterpart_host = wp_parse_url( 'http://' . $counterpart, PHP_URL_HOST );
				if ( is_string( $counterpart_host ) && '' !== $counterpart_host ) {
					$allowed[] = strtolower( $counterpart_host );
				}
			}
		}

		return in_array( strtolower( $host ), array_unique( $allowed ), true );
	}

	/**
	 * Formats a requested URL and its optional redirect destination.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $visit Normalized recent-history row.
	 * @return string Safe HTML for the Recent Pages report.
	 */
	private function format_visit_page( array $visit ): string {
		$output = $this->format_crawl_url(
			isset( $visit['url'] ) ? (string) $visit['url'] : '',
			! empty( $visit['excessive'] ),
			false,
			! empty( $visit['query_omitted'] )
		);
		$status = isset( $visit['status'] ) ? (int) $visit['status'] : 0;
		if ( $status < 300 || $status >= 400 || 304 === $status ) {
			return $output;
		}

		if ( ! empty( $visit['redirect_omitted'] ) ) {
			$destination = '<em>' . esc_html__( 'Address is too long- destination not shown.', 'crawler-record' ) . '</em>';
		} elseif ( ! empty( $visit['redirect_url'] ) ) {
			if ( isset( $visit['url'] ) && (string) $visit['url'] === (string) $visit['redirect_url'] ) {
				return $output
					. '<div class="dzcr-redirect-destination"><strong>'
					. esc_html__( 'Redirect Destination.', 'crawler-record' )
					. '</strong>'
					. ( ! empty( $visit['redirect_query_omitted'] ) ? ' <span class="dzcr-query-omitted-badge">' . esc_html__( 'Parameters omitted', 'crawler-record' ) . '</span>' : '' )
					. '</div>';
			}
			$destination = $this->format_crawl_url(
				(string) $visit['redirect_url'],
				! empty( $visit['redirect_excessive'] ),
				true,
				! empty( $visit['redirect_query_omitted'] )
			);
		} else {
			return $output;
		}

		return $output
			. '<div class="dzcr-redirect-destination"><span aria-hidden="true">&rarr;</span> '
			. '<strong>' . esc_html__( 'Redirects to:', 'crawler-record' ) . '</strong> '
			. $destination . '</div>';
	}

    /**
	 * Formats a stored high-precision timestamp without exposing noisy microseconds.
     *
     * The output is safe for HTML rendering and is not localized beyond what
     * WordPress’ `human_time_diff()` and `wp_date()` provide.
     *
     * @since 1.0.0
     *
     * @param float $ts Timestamp value returned by microtime().
     * @return string The formatted cell content; if $ts is falsy, “Not Yet” is returned.
     */
    private function format_last_seen_cell( $ts ) {
		return $this->get_admin_presenter()->last_seen( $ts );
    }

    /**
     * Builds the display string used in admin‑bar nodes.
     *
     * It shows the label, the relative “time‑ago” string, and the absolute timestamp
	 * in the site's configured timezone. If no timestamp is available, “Not Yet” is used.
     *
     * @since 1.0.0
     *
     * @param string $label Human‑readable name of the agent.
     * @param float $ts Timestamp value or 0 for “Not Yet”.
     * @param string $suffix Optional. Context appended after the label. Default empty.
     * @return string The formatted admin‑bar line.
     */
    private function format_admin_bar_line( $label, $ts, $suffix = '' ) {
		return $this->get_admin_presenter()->admin_bar_line( $label, $ts, $suffix );
    }

	/**
	 * Returns the visit-recency indicator used for individual crawler rows.
	 *
	 * @since 1.0.0
	 *
	 * @param float|string $ts Stored visit timestamp, or an empty value when unseen.
	 * @return string Neutral symbol for unseen, older, or recent activity.
	 */
	private function recency_icon( $ts ) {
		$status = $this->recency_status( $ts );
		return [ 'red' => '○', 'yellow' => '◷', 'green' => '✓' ][ $status ];
	}

	/**
	 * Classifies a crawler's latest timestamp using the shared 28-day boundary.
	 *
	 * @since 1.0.0
	 *
	 * @param float|string $ts Stored visit timestamp, or an empty value when unseen.
	 * @param int|null      $now Optional. Comparison time for tests. Default null.
	 * @return string One of red, yellow, or green.
	 */
	private function recency_status( $ts, $now = null ) {
		$timestamp = (float) $ts;
		if ( $timestamp <= 0 ) {
			return 'red';
		}
		$comparison_time = is_int( $now ) ? $now : time();
		if ( $comparison_time - (int) floor( $timestamp ) > 28 * DAY_IN_SECONDS ) {
			return 'yellow';
		}
		return 'green';
	}

	/**
	 * Assigns a stale crawler to a latest-visit age bucket for dashboard reporting.
	 *
	 * @since 1.0.0
	 *
	 * @param float|string $ts Stored latest-visit timestamp.
	 * @param int|null      $now Optional. Comparison time for tests. Default null.
	 * @return string Bucket key, or an empty string when the crawler is not stale.
	 */
	private function staleness_bucket( $ts, $now = null ) {
		$timestamp       = (float) $ts;
		$comparison_time = is_int( $now ) ? $now : time();
		$age             = $comparison_time - (int) floor( $timestamp );
		if ( $timestamp <= 0 || $age <= 28 * DAY_IN_SECONDS ) {
			return '';
		}
		if ( $age <= 60 * DAY_IN_SECONDS ) {
			return '29_60';
		}
		if ( $age <= 90 * DAY_IN_SECONDS ) {
			return '61_90';
		}
		if ( $age <= 180 * DAY_IN_SECONDS ) {
			return '91_180';
		}
		if ( $age <= 365 * DAY_IN_SECONDS ) {
			return '181_365';
		}
		return '365_plus';
	}

	/**
	 * Renders progressively enhanced filters for the main crawler table.
	 *
	 * The toolbar is hidden until the dashboard script initializes, leaving the full
	 * server-rendered table available when JavaScript is disabled or unavailable.
	 * Recency and purpose selections are independent and combine as an intersection.
	 *
	 * @since 1.2.0
	 */
	private function render_agent_table_filters() {
		$recency_options = array(
			''       => __( 'All', 'crawler-record' ),
			'green'  => __( 'Recently active', 'crawler-record' ),
			'yellow' => __( 'Not seen recently', 'crawler-record' ),
			'red'    => __( 'No visits recorded', 'crawler-record' ),
		);

		echo '<section id="dzcr-agent-filters" class="dzcr-agent-filters" aria-labelledby="dzcr-agent-filters-title" hidden>';
		echo '<p id="dzcr-agent-filters-title" class="dzcr-agent-filter-title"><strong>' . esc_html__( 'Filter Crawlers', 'crawler-record' ) . '</strong></p>';
		echo '<div class="dzcr-agent-filter-fields">';
		echo '<label for="dzcr-recency-filter"><span>' . esc_html__( 'Last seen', 'crawler-record' ) . '</span><select id="dzcr-recency-filter">';
		foreach ( $recency_options as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<label for="dzcr-purpose-filter"><span>' . esc_html__( 'Purpose', 'crawler-record' ) . '</span><select id="dzcr-purpose-filter">';
		echo '<option value="">' . esc_html__( 'All', 'crawler-record' ) . '</option>';
		foreach ( $this->agent_category_taxonomy() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		echo '<button type="button" id="dzcr-clear-agent-filters" class="button" hidden>' . esc_html__( 'Clear filters', 'crawler-record' ) . '</button>';
		echo '</div>';
		echo '<div class="dzcr-agent-filter-help">';
		echo '<p>' . esc_html__( 'Combine last-seen status and purpose to narrow the crawler table.', 'crawler-record' ) . '</p>';
		echo '<p id="dzcr-table-filter-status" class="dzcr-table-filter-status" aria-live="polite"></p>';
		echo '</div>';
		echo '</section>';
	}

	/**
	 * Renders the main dashboard's timestamp-derived crawler status summary.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,array<string,mixed>> $agent_groups Registry groups in display order.
	 * @param array<string,array<string,mixed>> $latest_by_agent Latest state keyed by crawler.
	 */
	private function render_recency_overview( array $agent_groups, array $latest_by_agent ) {
		$sections = [
			'green'  => [ 'icon' => '✓', 'label' => __( 'Recently active', 'crawler-record' ), 'explanation' => __( 'Recorded within the last 28 days', 'crawler-record' ), 'count' => 0 ],
			'yellow' => [ 'icon' => '◷', 'label' => __( 'Not seen recently', 'crawler-record' ), 'explanation' => __( 'Last recorded more than 28 days ago', 'crawler-record' ), 'count' => 0 ],
			'red'    => [ 'icon' => '○', 'label' => __( 'No visits recorded yet', 'crawler-record' ), 'explanation' => __( 'Not recorded since tracking began', 'crawler-record' ), 'count' => 0 ],
		];

		foreach ( $agent_groups as $wrap ) {
			foreach ( array_keys( $wrap['items'] ) as $key ) {
				if ( $this->is_robots_only_agent( $key ) ) {
					continue;
				}
				$latest = isset( $latest_by_agent[ $key ] ) ? $latest_by_agent[ $key ] : [ 'ts' => 0 ];
				$status = $this->recency_status( $latest['ts'] );
				$sections[ $status ]['count']++;
			}
		}

		echo '<section class="dzcr-recency-overview" aria-labelledby="dzcr-recency-overview-title">';
		echo '<h2 id="dzcr-recency-overview-title">' . esc_html__( 'When crawlers last visited', 'crawler-record' ) . '</h2>';
		echo '<p>' . esc_html__( 'This overview groups visit-tracked crawlers by when they were last recorded on your site.', 'crawler-record' ) . '</p>';
		echo '<div class="dzcr-recency-overview-grid">';
		foreach ( $sections as $section ) {
			echo '<div class="dzcr-recency-summary">';
			echo '<span class="dzcr-recency-icon" aria-hidden="true">' . esc_html( $section['icon'] ) . '</span>';
			echo '<span class="dzcr-recency-text"><span class="dzcr-recency-label">' . esc_html( $section['label'] ) . '</span><small>' . esc_html( $section['explanation'] ) . '</small></span>';
			echo '<strong class="dzcr-recency-count">' . esc_html( (string) $section['count'] ) . '</strong>';
			echo '</div>';
		}
		echo '</div></section>';
	}

	/**
	 * Renders the shared accessible legend for crawler visit recency indicators.
	 *
	 * The editor meta box uses this key to explain its neutral recency symbols;
	 * the main dashboard uses the interactive status overview instead.
	 *
	 * @since 1.0.0
	 */
	private function render_recency_key() {
		echo '<div class="dzcr-recency-key" aria-label="' . esc_attr__( 'Last seen status key', 'crawler-record' ) . '">';
		echo '<strong>' . esc_html__( 'Last seen:', 'crawler-record' ) . '</strong>';
		echo '<span><span style="display:inline-block;min-width:1.1em;font-size:17px;line-height:1;vertical-align:-1px;color:#646970;" aria-hidden="true">○</span> ' . esc_html__( 'No visits recorded yet', 'crawler-record' ) . '</span>';
		echo '<span><span style="display:inline-block;min-width:1.1em;font-size:17px;line-height:1;vertical-align:-1px;color:#646970;" aria-hidden="true">◷</span> ' . esc_html__( 'Last visit over 28 days ago', 'crawler-record' ) . '</span>';
		echo '<span><span style="display:inline-block;min-width:1.1em;font-size:17px;line-height:1;vertical-align:-1px;color:#646970;" aria-hidden="true">✓</span> ' . esc_html__( 'Visited within the last 28 days', 'crawler-record' ) . '</span>';
		echo '</div>';
	}

    /**
     * Formats the “last page” cell of the admin dashboard table.
     *
     * Accepts either a post ID or a raw URL string. Recognized local URLs are linked
     * in the current tab; unrecognized hosts remain diagnostic text. Empty values become a dash.
     *
     * @since 1.0.0
     *
	 * @param array{ts:float,type:string,post_id:int,url:string,ua:string,url_excessive:bool,query_omitted:bool} $latest
     *        Latest crawler context from compute_agent_latest().
     * @return string The safe HTML for the link or a dash.
     */
    private function format_context_cell_url_only( $latest ) {
        if ( empty( $latest['ts'] ) ) {
            return '<em>-</em>';
        }
        if ( 'post' === $latest['type'] && $latest['post_id'] ) {
            $url = get_permalink( $latest['post_id'] );
            if ( $this->is_url_length_rejected( (string) $url ) ) {
				return '<em>' . esc_html__( 'Address not shown because it is unusually long', 'crawler-record' ) . '</em>';
            }
            $excessive = $this->is_url_length_excessive( (string) $url );
			return $this->format_crawl_url( $this->sanitize_url_for_storage( (string) $url ), $excessive, false, ! empty( $latest['query_omitted'] ) );
        }
        if ( 'url' === $latest['type'] && ! empty( $latest['url'] ) ) {
			return $this->format_crawl_url( (string) $latest['url'], ! empty( $latest['url_excessive'] ), false, ! empty( $latest['query_omitted'] ) );
        }
        return '<em>-</em>';
    }

    /**
     * Computes the most recent event for a given bot across the entire site.
     *
     * Reads the validated consolidated state, which lazily imports legacy post and
     * option records when no versioned state exists yet.
     *
     * @since 1.0.0
     *
     * @param string $key Internal bot identifier.
	 * @return array{ts:float,type:string,post_id:int,url:string,ua:string,url_excessive:bool,query_omitted:bool,status:int}
     *        Most recent normalized crawler context.
     */
	private function compute_agent_latest( $key ) {
		$state  = $this->dzcr_storage->get_state( $key );
		$latest = isset( $state['latest'] ) && is_array( $state['latest'] ) ? $state['latest'] : [];
		if ( empty( $latest['ts'] ) || empty( $latest['url'] ) ) {
			return [ 'ts' => (float) $state['last_seen'], 'type' => 'none', 'post_id' => 0, 'url' => '', 'ua' => (string) $state['last_ua'], 'url_excessive' => false, 'query_omitted' => false, 'status' => 0 ];
		}
		if ( (float) $state['last_seen'] > (float) $latest['ts'] ) {
			return [ 'ts' => (float) $state['last_seen'], 'type' => 'none', 'post_id' => 0, 'url' => '', 'ua' => (string) $state['last_ua'], 'url_excessive' => false, 'query_omitted' => false, 'status' => 0 ];
		}
		$post_id = isset( $latest['post_id'] ) ? (int) $latest['post_id'] : 0;
		return [
			'ts'             => (float) $latest['ts'],
			'type'           => $post_id ? 'post' : 'url',
			'post_id'        => $post_id,
			'url'            => (string) $latest['url'],
			'ua'             => isset( $latest['ua'] ) ? (string) $latest['ua'] : (string) $state['last_ua'],
			'url_excessive'  => ! empty( $latest['excessive'] ),
			'query_omitted'  => ! empty( $latest['query_omitted'] ),
			'status'         => isset( $latest['status'] ) ? (int) $latest['status'] : 0,
		];
	}

    /**
     * Adds “Dashboard” and “Documentation” links to the plugin’s row in the plugins screen.
     *
     * The Dashboard link uses normal navigation; Documentation retains its external target.
     *
     * @since 1.0.0
     *
     * @param array<string,string> $links Array of existing action links.
     * @return array<string,string> The extended links array.
     */
    public function plugin_action_links( $links ) {
        $settings_url = admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG );
        $docs_url     = 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/';

        $links[] = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Dashboard', 'crawler-record' ) . '</a>';
        $links[] = '<a href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'crawler-record' ) . '</a>';

        return $links;
    }
}
}
