<?php
/**
 * Plugin Name: Crawler Record
 * Plugin URI:  https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/
 * Description: Are the most common search and chat (AI/LLM) bots able to access the pages on your website? Crawler Record can tell you the last time each of the most common search/chat bots visited -and which pages at which they looked. 
 * Version:     0.8.0
 * Requires at least: 6.0
 * Tested up to: 6.8
 * Requires PHP: 7.4
 * Author:      dizzysoft
 * Author URI:  https://www.dizzysoft.com/
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: crawler-record
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'CRAWLER_RECORD_VERSION', '0.8.0' );

class Crawler_Record {

    /**
     * Holds a list of all bot groups and their UA patterns.
     *
     * Why:  The agent list is small, stable, and rarely changes; storing
     *       it in code removes the need for a custom database table
     *       and keeps migration simple.  The `apply_filters()` wrapper
     *       lets developers add or replace bots without touching this file.
     *
     * @var array
     */
    private $dzcr_default_agent_groups = [
        'Google' => [
            'doc'   => 'https://developers.google.com/search/docs/crawling-indexing/google-common-crawlers#googlebot',
            'items' => [

                // Smartphone (Chromium): Android + Mobile + WebKit + Chrome + Safari + compatible; Googlebot/x.y
                'googlebot_smartphone' => [
                    'label'   => 'Googlebot Smartphone',
                    'pattern' => '#^(?=(?=.*\bAndroid\b)(?=.*\bMobile\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Googlebot/\d+(?:\.\d+)?;))[\s\S]*$#i',
                ],

                // Desktop (Chromium): WebKit + Chrome + Safari + compatible; Googlebot/x.y, and NOT Android/Mobile
                'googlebot_desktop' => [
                    'label'   => 'Googlebot Desktop',
                    'pattern' => '#^(?=(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Googlebot/\d+(?:\.\d+)?;))(?!.*\bAndroid\b)(?!.*\bMobile\b)[\s\S]*$#i',
                ],

                // Legacy (short): Googlebot/x.y (+http://www.google.com/bot.html)
                'googlebot_legacy' => [
                    'label'   => 'Googlebot Legacy',
                    'pattern' => '#^Googlebot/\d+(?:\.\d+)?\s*\(\+https?://www\.google\.com/bot\.html\)\s*$#i',
                ],

                // Legacy Mozilla: Mozilla/x.y (compatible; Googlebot/x.y; +http://www.google.com/bot.html)
                'googlebot_legacy_mozilla' => [
                    'label'   => 'Googlebot Legacy (Mozilla)',
                    'pattern' => '#^Mozilla/\d+\.\d+\s*\(compatible;\s*Googlebot/\d+(?:\.\d+)?;\s*\+https?://www\.google\.com/bot\.html\)\s*$#i',
                ],

                // Google-Extended is NOT an HTTP UA; keep only for robots checks (never matches)
                'google_extended' => [
                    'label'   => 'Google-Extended (AI)',
                    'pattern' => '#(?!.)#',
                ],
            ],
        ],

        'Bing' => [
            'doc'   => 'https://www.bing.com/webmasters/help/which-crawlers-does-bing-use-8c184ec0',
            'items' => [
                // Mobile: must contain bingbot + (Mobile|Android)
                'bingbot_mobile' => [
                    'label'   => 'Bingbot Mobile',
                    'pattern' => '#^(?=.*\bbingbot/\d+(?:\.\d+)?\b)(?=.*\b(?:Mobile|Android)\b)[\s\S]*$#i',
                ],

                // Desktop: Chromium-based; must contain bingbot + Chrome; forbid Mobile/Android
                'bingbot_desktop' => [
                    'label'   => 'Bingbot Desktop',
                    'pattern' => '#^(?=.*\bbingbot/\d+(?:\.\d+)?\b)(?=.*\bChrome/\d)(?!.*\b(?:Mobile|Android)\b)[\s\S]*$#i',
                ],

                // Search / Chat / Copilot: distinct UA (BingBot/1.x) and doc URL ".../bot.html"
                'bing_search_chat' => [
                    'label'   => 'Bing (Search, Chat, and Copilot)',
                    'pattern' => '#^(?=.*\bBingBot/\d+(?:\.\d+)?\b)(?=.*\+https?://www\.bing\.com/bot\.html)(?!.*\bbingbot/\d)[\s\S]*$#i',
                ],
            ],
        ],

        'ChatGPT (OpenAI)' => [
            'doc'   => 'https://platform.openai.com/docs/bots/',
            'items' => [
                'openai_oai_searchbot' => [
                    'label'   => 'OAI-SearchBot',
                    'pattern' => '#OAI-SearchBot/\d+(?:\.\d+)?#i',
                ],
                'openai_chatgpt_user' => [
                    'label'   => 'ChatGPT-User',
                    'pattern' => '#ChatGPT-User/\d+(?:\.\d+)?#i',
                ],
                'openai_gptbot' => [
                    'label'   => 'GPTBot',
                    'pattern' => '#GPTBot/\d+(?:\.\d+)?#i',
                ],
            ],
        ],

        'Claude (Anthropic)' => [
            'doc'   => 'https://support.anthropic.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler',
            'items' => [
                'claude_bot' => [
                    'label'   => 'ClaudeBot',
                    'pattern' => '#ClaudeBot/\d+(?:\.\d+)?#i',
                ],
                'claude_user' => [
                    'label'   => 'Claude-User',
                    'pattern' => '#Claude-User/\d+(?:\.\d+)?#i',
                ],
                'claude_searchbot' => [
                    'label'   => 'Claude-SearchBot',
                    'pattern' => '#Claude-SearchBot/\d+(?:\.\d+)?#i',
                ],
            ],
        ],

        'Perplexity' => [
            'doc'   => 'https://docs.perplexity.ai/guides/bots',
            'items' => [
                'perplexity_bot' => [
                    'label'   => 'PerplexityBot',
                    'pattern' => '#PerplexityBot/\d+(?:\.\d+)?#i',
                ],
                'perplexity_user' => [
                    'label'   => 'Perplexity-User',
                    'pattern' => '#Perplexity-User/\d+(?:\.\d+)?#i',
                ],
            ],
        ],

        'DuckDuckGo' => [
            'doc'   => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckduckbot',
            'items' => [
                'duckduckgo_search' => [
                    'label'   => 'DuckDuckGo Search',
                    'pattern' => '#DuckDuckBot/\d+(?:\.\d+)?#i',
                ],
                'duckduckgo_ai' => [
                    'label'   => 'DuckDuckGo AI',
                    'pattern' => '#(?=.*DuckAssistBot)(?:.*?/\d+(?:\.\d+)?)?.*#i',
                ],
            ],
        ],

        'Test' => [
            'doc'   => 'https://www.dizzysoft.com/dizzysoft-bot/',
            'items' => [
                'dizzysoft' => [
                    'label'   => 'dizzysoft',
                    'pattern' => '#dizzysoft/\d+(?:\.\d+)?#i',
                ],
            ],
        ],
    ];


    /**
     * Cache of the resolved, filtered agent list.
     *
     * Why:  Resolving the agent list once per request saves expensive work
     *       (filtering & validation).  Stored in memory for the duration of
     *       the request; no persistence needed.
     *
     * @var array|null
     */
    private $dzcr_agents_effective_cache = null;

    /**
     * Cache of the flat list of UA patterns keyed by the agent key.
     *
     * Why:  Many look-ups need a simple key > regex map; building it once avoids
     *       iterating through the nested agent group structure each time.
     *
     * @var array|null
     */
    private $dzcr_agents_flat_cache      = null;

    /**
     * Prefix used for per-post Meta keys that store the last timestamp a bot
     * visited the post.
     *
     * Why:  Namespacing the meta key prevents collisions with other plugins.
     *       The prefix is combined with the unique agent key.
     *
     * @var string
     */
    private $dzcr_meta_prefix     = '_dzcr_last_seen_';

    /**
     * Prefix used for site-wide last-seen Meta keys (stored as options).
     *
     * Why:  Allows quick access to the most recent time *any* page was seen by
     *       each bot without scanning the entire database.
     *
     * @var string
     */
    private $dzcr_site_prefix     = '_dzcr_site_last_';

    /**
     * Prefix used for per-URL last-seen keys (stored as options).
     *
     * Why:  URLs are not tied to a post, so options keep arbitrary
     *       key/value pairs without cluttering postmeta.
     *
     * @var string
     */
    private $dzcr_url_prefix      = '_dzcr_url_last_';

    /**
     * Prefix used for the last-post-ID per bot (stored as options).
     *
     * Why:  This is a fast index: if the last post ID is known we can fetch
     *       its meta immediately, avoiding a full table scan.
     *
     * @var string
     */
    private $dzcr_lastpost_prefix = '_dzcr_last_post_';


    /**
     * Class constructor.
     *
     * Why:  Hooks the core functionality into WordPress:
     *   - `template_redirect` records when a crawler requests a page.
     *   - `add_meta_boxes` adds the per-post "Crawler Record" box.
     *   - `admin_bar_menu` inserts a quick toolbar entry for logged-in users.
     *   - `admin_menu` registers the settings page in the admin sidebar.
     *   - `plugin_action_links_*` adds Settings/Documentation links on the
     *     Plugins screen.
     *
     * This is the entry point of the plugin â€“ everything else is called
     * indirectly via these actions.
     */
    public function __construct() {
        add_action( 'template_redirect', [ $this, 'maybe_record_last_seen' ] );
        add_action( 'add_meta_boxes', [ $this, 'register_meta_box' ] );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar_node' ], 100 );
        add_action( 'admin_menu', [ $this, 'register_admin_page' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ $this, 'plugin_action_links' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
    }

    public function enqueue_admin_assets() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== 'toplevel_page_crawler-record' ) {
            return; // only on the plugin admin page
        }
        wp_register_script(
            'dzcr-vimeo',
            'https://player.vimeo.com/api/player.js',
            [],
            $ver,
            true
        );
        wp_enqueue_script( 'dzcr-vimeo' );
    }


    /**
     * Retrieves the effective agent groups after filters, validation,
     * and custom ordering have been applied.
     *
     * Why:  The default list is processed once per request.  This method
     *       returns a validated array that can be cached for all other
     *       look‑ups (`get_agent_groups()`).  The validation step removes
     *       malformed entries and guarantees the presence of a `doc`
     *       URL and a `label` for each item.
     *
     * @return array The resolved, validated agent groups.
     */
    private function get_agent_groups() {
        if ( null !== $this->dzcr_agents_effective_cache ) {
            return $this->dzcr_agents_effective_cache;
        }
        $groups = apply_filters( 'dzcr_agent_groups', $this->dzcr_default_agent_groups );

        $order = apply_filters( 'dzcr_agents_order', array_keys( $groups ) );
        $ordered = [];
        foreach ( $order as $g ) {
            if ( isset( $groups[ $g ] ) ) {
                $ordered[ $g ] = $groups[ $g ];
            }
        }
        foreach ( $groups as $g => $wrap ) {
            if ( ! isset( $ordered[ $g ] ) ) {
                $ordered[ $g ] = $wrap;
            }
        }

        // validate
        foreach ( $ordered as $g => &$wrap ) {
            if ( ! isset( $wrap['items'] ) || ! is_array( $wrap['items'] ) ) {
                unset( $ordered[ $g ] );
                continue;
            }
            if ( isset( $wrap['doc'] ) && ! is_string( $wrap['doc'] ) ) {
                unset( $wrap['doc'] );
            }
            foreach ( $wrap['items'] as $key => $def ) {
                if ( empty( $def['pattern'] ) ) {
                    unset( $wrap['items'][ $key ] );
                    continue;
                }
                if ( empty( $def['label'] ) ) {
                    $wrap['items'][ $key ]['label'] = $key;
                }
            }
            if ( empty( $wrap['items'] ) ) {
                unset( $ordered[ $g ] );
            }
        }
        unset( $wrap );

        $this->dzcr_agents_effective_cache = $ordered;
        return $this->dzcr_agents_effective_cache;
    }

    /**
     * Returns a flattened map of bot keys to regex pattern strings.
     *
     * Why:  The recording logic (`maybe_record_last_seen`) needs a
     *       simple `foreach ($agent_key => $pattern)` loop.  Flattening
     *       removes the overhead of walking the nested group structure
     *       for every request.
     *
     * @return array Key → regex string.
     */
    private function get_agents_flat() {
        if ( null !== $this->dzcr_agents_flat_cache ) {
            return $this->dzcr_agents_flat_cache;
        }
        $flat = [];
        foreach ( $this->get_agent_groups() as $wrap ) {
            foreach ( $wrap['items'] as $key => $def ) {
                $flat[ $key ] = (string) $def['pattern'];
            }
        }
        $this->dzcr_agents_flat_cache = $flat;
        return $this->dzcr_agents_flat_cache;
    }

    /**
     * Looks up the human‑readable label for a bot key.
     *
     * Why:  The UI shows the label, not the internal key.  The helper
     *       centralises the lookup and provides a default in case the
     *       key is unknown.
     *
     * @param string $key Internal bot identifier.
     * @return string Human‑readable label.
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
     * Builds the canonical URL of the current front‑end request.
     *
     * Why:  Recorded timestamps are stored per‑URL, so we need an exact,
     *       normalised URL.  The function normalises the scheme
     *       (`http/https`), host, path, and applies the
     *       `dzcr_normalize_url` filter (useful for stripping tracking
     *       parameters or converting to a canonical form).
     *
     * @return string Full URL (or empty string in admin/invalid state).
     */
    private function current_url() {
        if ( is_admin() ) {
            return '';
        }
        if ( ! isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ) { 
            return '';
        }
        $scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http'; 
        $host   = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ); 
        $uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ); 

        if ( '' === $host ) {
            return '';
        }
        $url = $scheme . '://' . $host . $uri;
        $url = apply_filters( 'dzcr_normalize_url', $url );
        if ( strlen( $url ) > 2048 ) {
            $url = substr( $url, 0, 2048 );
        }
        return $url;
    }

    /**
     * Records the last “seen” timestamp when a crawler requests a page.
     *
     * Why:  This method is the heart of the plugin.  It is called on
     *       `template_redirect` and performs the following actions:
     *
     *   1. Skips previews, feeds, REST, admin, AJAX, and cron requests.
     *   2. Only processes GET/HEAD requests, which are the standard
     *      HTTP verbs used by crawlers.
     *   3. Trims and sanitises the UA string (max 512 chars) and
     *      normalises it to avoid runaway regexes.
     *   4. Throttles writes using a 10‑minute window (configurable via
     *      `dzcr_throttle_window`) to avoid spamming the DB when the same
     *      bot visits the page repeatedly.
     *   5. Stores three pieces of information:
     *        - Per‑post meta (`_dzcr_last_seen_[bot]`).
     *        - Per‑URL options (`_dzcr_url_last_[bot]_[hash]`) plus companion
     *          `_url_` and `_ua_` options.
     *        - Site‑wide option (`_dzcr_site_last_[bot]`).
     *
     * The method also updates the “last UA string” meta/option so the
     * UI can show exactly what the bot sent.
     *
     * @return void
     */
    public function maybe_record_last_seen() {
        if ( is_preview() || is_feed() ) return;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) return;
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) return;

        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET'; 
        if ( 'GET' !== $method && 'HEAD' !== $method ) return;

        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : ''; 
        if ( '' === $ua ) return;
        if ( strlen( $ua ) > 512 ) $ua = substr( $ua, 0, 512 );

        $now     = microtime( true );
        $post_id = is_singular() ? (int) get_queried_object_id() : 0;
        $url     = $this->current_url();
        $urlhash = $url ? md5( $url ) : '';

        $throttle = (int) apply_filters( 'dzcr_throttle_window', 10 * MINUTE_IN_SECONDS );

        foreach ( $this->get_agents_flat() as $key => $pattern ) {
            if ( ! $this->ua_matches_safe( $ua, $pattern ) ) {
                continue;
            }

            // Per post
            if ( $post_id ) {
                $meta_key  = $this->dzcr_meta_prefix . $key;
                $transient = 'dzcr_seen_' . $key . '_' . $post_id;
                if ( ! $throttle || ! get_transient( $transient ) ) {
                    update_post_meta( $post_id, $meta_key, (string) $now );
                    update_post_meta( $post_id, '_dzcr_lastua_' . $key, $ua ); // store last UA for this post+agent
                    update_option( $this->dzcr_lastpost_prefix . $key, (int) $post_id, false );
                    if ( $throttle ) {
                        set_transient( $transient, 1, $throttle );
                    }
                }
            }

            // Per URL
            if ( $urlhash ) {
                $opt_key     = $this->dzcr_url_prefix . $key . '_' . $urlhash;
                $opt_url_key = $this->dzcr_url_prefix . $key . '_url_' . $urlhash;
                $opt_ua_key  = $this->dzcr_url_prefix . $key . '_ua_'  . $urlhash; // store last UA for this URL+agent
                $t_url       = 'dzcr_seen_url_' . $key . '_' . $urlhash;

                if ( ! $throttle || ! get_transient( $t_url ) ) {
                    $prev = (float) get_option( $opt_key, 0 );
                    if ( $now > $prev ) {
                        update_option( $opt_key, (string) $now, false );
                        update_option( $opt_url_key, $url, false );
                        update_option( $opt_ua_key,  $ua,  false );
                    }
                    if ( $throttle ) {
                        set_transient( $t_url, 1, $throttle );
                    }
                }
            }

            // Sitewide (latest)
            $site_key = $this->dzcr_site_prefix . $key;
            $prev     = (float) get_option( $site_key, 0 );
            if ( $now > $prev ) {
                update_option( $site_key, (string) $now, false );
                update_option( '_dzcr_lastua_' . $key, $ua, false ); // store last UA sitewide for this agent
            }
        }
    }

    /**
     * Safely matches a UA string against a stored pattern or literal value.
     *
     * Why:  Direct use of `preg_match()` on untrusted user‑agent strings
     *       can trigger PHP warnings/errors (e.g. malformed regex).
     *       This wrapper:
     *   - Ensures the pattern begins with a `#` and ends with `#i`.
     *   - Suppresses `preg_match()` errors with the `@` operator.
     *   - Validates that the regex is syntactically correct.
     *   - Fallbacks to literal `hash_equals()` comparison when a plain string
     *     is supplied.
     *
     * @param string $ua             The UA string from the request.
     * @param string $pattern_or_exact  Either a regex string or a literal.
     * @return bool True if the UA matches the pattern or string.
     */
    private function ua_matches_safe( $ua, $pattern_or_exact ) {
        if ( '' === $pattern_or_exact ) return false;

        // Regex path
        if ( '#' === $pattern_or_exact[0] ) {
            $len = strlen( $pattern_or_exact );
            if ( $len < 3 ) return false;
            // require trailing '#i'
            if ( ! preg_match( '/#i$/', $pattern_or_exact ) ) return false;

            $ok = @preg_match( $pattern_or_exact, $ua );
            if ( false === $ok ) return false;
            if ( 1 === $ok ) return true;
            if ( function_exists( 'preg_last_error' ) && PREG_NO_ERROR !== preg_last_error() ) return false;
            return false;
        }

        // Exact literal
        if ( strlen( $pattern_or_exact ) > 0 && strlen( $pattern_or_exact ) < 512 && false === strpos( $pattern_or_exact, '*' ) ) {
            return hash_equals( $pattern_or_exact, $ua );
        }

        return false;
    }

    /**
     * Registers the “Crawler Record” meta‑box that appears on the post
     * editing screen.
     *
     * Why:  Post editors need instant insight into which crawlers have
     *       visited the post and their access status.  The meta‑box
     *       appears in the normal “normal” context with high priority,
     *       making it highly visible without adding extra menu items.
     */
    public function register_meta_box() {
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
     * Renders the per‑post “Crawler Record” meta‑box.
     *
     * Why:  The box shows a table of all bots, each with:
     *   - A human‑readable label.
     *   - The last time the bot accessed the post (`Last Seen`).
     *   - A status badge that tells you whether the URL is allowed by
     *     `robots.txt`.
     *   - A collapsible section that reveals the exact UA string
     *     the bot used when it visited.
     *
     * The function also prints a warning if the site is globally
     * blocking all crawlers (WordPress “Discourage search‑engine” setting).
     *
     * @param WP_Post $post Current post object.
     * @return void
     */
    public function render_meta_box( $post ) {
        if ( ! current_user_can( 'edit_post', $post->ID ) ) {
            echo '<p>' . esc_html__( 'You do not have permission to view this data.', 'crawler-record' ) . '</p>';
            return;
        }

        $discouraged = $this->is_site_discouraged();
        if ( $discouraged ) {
            $settings_url = admin_url( 'options-reading.php' );
            echo '<div class="notice notice-error" style="margin:0 0 10px 0;">'
               . '<p style="font-weight:700;">' . esc_html__( 'Warning: All user agents are currently blocked by WordPress settings.', 'crawler-record' ) . '</p>';
            $msg = sprintf(
                /* translators: %s: URL to the WordPress Reading settings page. */
                __( 'The site is set to <strong>Discourage search engines from indexing this site</strong>. You can change this in <a href="%s">Settings > Reading</a>.', 'crawler-record' ),
                esc_url( $settings_url )
            );
            echo '<p>' . wp_kses( $msg, [ 'strong' => [], 'a' => [ 'href' => [] ] ] ) . '</p></div>';
        }

        $permalink = get_permalink( $post );
        $parts     = wp_parse_url( $permalink );
        $path      = ( isset( $parts['path'] ) && '' !== $parts['path'] ) ? $parts['path'] : '/';

        $rows = [];
        foreach ( $this->get_agents_flat() as $key => $_ ) {
            $ts      = (float) get_post_meta( $post->ID, $this->dzcr_meta_prefix . $key, true );
            $last_ua = (string) get_post_meta( $post->ID, '_dzcr_lastua_' . $key, true );

            $diag   = [ 'group' => '-', 'rule' => '-' ];
            $status = $discouraged
                ? $this->forced_block_status()
                : $this->robots_status_for_agent_path( $key, $path, $diag );

            $rows[] = [
                'key'    => $key,
                'label'  => $this->get_label_for_key( $key ),
                'ts'     => $ts,
                'status' => $status,
                'diag'   => $diag,
                'ua'     => $last_ua,
                'na'     => ( 'google_extended' === $key ), // treat Google-Extended as non-crawler
            ];
        }

        usort(
            $rows,
            function( $a, $b ) {
                if ( $a['ts'] === $b['ts'] ) return 0;
                return ( $a['ts'] > $b['ts'] ) ? -1 : 1;
            }
        );

        echo '<div class="dzcr-last-seen">';
        echo '<p style="margin-top:0;color:#555;">' . esc_html__( 'Last time selected crawlers viewed this content. Robots status checks this specific URL path against robots.txt (no fetch).', 'crawler-record' ) . '</p>';
        echo '<table class="widefat striped" style="margin-top:8px;">';
        echo '<thead><tr>';
        echo '<th scope="col">' . esc_html__( 'Agent', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Last Seen', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Robots', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $rows as $row ) {
            $na = ! empty( $row['na'] );

            // Agent cell (expandable UA string unless NA)
            $ua_label   = '<strong>' . esc_html( $row['label'] ) . '</strong>';
            $ua_details = $na ? '' : (
                '<details style="margin-top:6px;"><summary>' . esc_html__( 'Last UA string', 'crawler-record' ) . '</summary>'
                . ( $row['ua'] ? '<code style="display:block;white-space:normal;word-break:break-all;margin-top:4px;">' . esc_html( $row['ua'] ) . '</code>' : '<em>-</em>' )
                . '</details>'
            );

            echo '<tr>';
            echo '<td style="white-space:nowrap;">' . wp_kses_post( $ua_label . $ua_details ) . '</td>';
            echo $na ? '<td><em>N/A</em></td>' : '<td>' . wp_kses_post( $this->format_last_seen_cell( $row['ts'] ) ) . '</td>';
            echo '<td>' . wp_kses_post( $this->render_status_badge_expandable( $row['status'], $row['diag'] ) ) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</div>';
    }

    /**
     * Adds a “Crawler Record” entry to the front‑end admin bar.
     *
     * Why:  Site admins often browse the front‑end while logged in.
     *       The toolbar provides a one‑click shortcut to the
     *       detailed bot‑status page and shows a quick list of
     *       timestamps for each bot, whether looking at a single page,
     *       a specific URL, or the entire site.
     *
     * @param WP_Admin_Bar $wp_admin_bar Admin‑bar object.
     * @return void
     */
    public function admin_bar_node( $wp_admin_bar ) {
        // Only for logged-in users on the front-end.
        if ( ! is_user_logged_in() || is_admin() ) {
            return;
        }

        $admin_page_url = admin_url( 'admin.php?page=cls-crawler-record' );

        // Parent link
        $wp_admin_bar->add_node( [
            'id'    => 'dzcr_crawler_record',
            'title' => 'Crawler Record',
            'href'  => $admin_page_url,
        ] );

        // Children (groups & agents) - unchanged from your current implementation.
        $add_children = function( $parent_id, $context ) use ( $wp_admin_bar ) {
            foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
                $group_node_id = 'dzcr_crawler_group_' . sanitize_key( $group_label ) . '_' . $parent_id;

                $wp_admin_bar->add_node( [
                    'id'     => $group_node_id,
                    'title'  => esc_html( $group_label ),
                    'parent' => $parent_id,
                ] );

                foreach ( $wrap['items'] as $key => $_def ) {
                    if ( 'google_extended' === $key ) {
                        continue; // do not show Google-Extended in admin bar
                    }
                    $label = $this->get_label_for_key( $key );

                    if ( isset( $context['type'] ) && 'post' === $context['type'] ) {
                        $ts = get_post_meta( $context['post_id'], $this->dzcr_meta_prefix . $key, true );
                    } elseif ( isset( $context['type'] ) && 'url' === $context['type'] ) {
                        $hash = md5( $context['url'] );
                        $ts   = (float) get_option( $this->dzcr_url_prefix . $key . '_' . $hash, 0 );
                    } else {
                        $ts = (float) get_option( $this->dzcr_site_prefix . $key, 0 );
                    }

                    $wp_admin_bar->add_node( [
                        'id'     => 'dzcr_crawler_record_' . ( $context['type'] ?? 'site' ) . '_' . $key . '_' . $parent_id,
                        'title'  => $this->format_admin_bar_line( $label, $ts, '' ),
                        'parent' => $group_node_id,
                    ] );
                }
            }
        };

        if ( is_singular() ) {
            $add_children( 'dzcr_crawler_record', [ 'type' => 'post', 'post_id' => (int) get_queried_object_id() ] );
        } else {
            $url = $this->current_url();
            if ( $url ) {
                $add_children( 'dzcr_crawler_record', [ 'type' => 'url', 'url' => $url ] );
            } else {
                $add_children( 'dzcr_crawler_record', [ 'type' => 'site' ] );
            }
        }
    }

    /**
     * Registers the plugin’s top‑level admin page.
     *
     * Why:  The settings page is a convenient place to:
     *   - See all bots and their global timestamps.
     *   - Inspect the last page each bot has seen.
     *   - View robots.txt diagnostics for each bot.
     *
     * @return void
     */
    public function register_admin_page() {
        add_menu_page(
            __( 'Crawler Record', 'crawler-record' ),
            __( 'Crawler Record', 'crawler-record' ),
            'manage_options',
            'cls-crawler-record',
            [ $this, 'render_admin_page' ],
            'dashicons-search',
            null
        );
    }

    /**
     * Renders the entire admin page.
     *
     * Why:  The page shows a per‑bot table containing:
     *   - The bot’s human label.
     *   - The most recent global timestamp.
     *   - The link to the most recent page the bot visited.
     *   - A status badge indicating robots.txt permissibility.
     *
     * The table also has a useful “Important” notice if
     * WordPress is blocking all crawlers.
     *
     * @return void
     */
    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ) );
        }

        $discouraged = $this->is_site_discouraged();

        echo '<div class="wrap"><h1>' . esc_html__( 'Crawler Record', 'crawler-record' ) . '</h1>';

        if ( $discouraged ) {
            $settings_url = admin_url( 'options-reading.php' );
            echo '<div class="notice notice-error" style="margin-top:10px;">'
               . '<p style="font-weight:700;font-size:14px;">' . esc_html__( 'Important: All user agents are currently blocked by WordPress settings.', 'crawler-record' ) . '</p>';
            $msg = sprintf(
                /* translators: %s: URL to the WordPress Reading settings page. */
                __( 'The site is set to <strong>Discourage search engines from indexing this site</strong>. You can change this in <a href="%s">Settings > Reading</a>.', 'crawler-record' ),
                esc_url( $settings_url )
            );
            echo '<p>' . wp_kses( $msg, [ 'strong' => [], 'a' => [ 'href' => [] ] ] ) . '</p></div>';
        }

        $home_path = apply_filters( 'dzcr_admin_home_path', '/' );

        echo '<style>
        .dzcr-head{display:flex;gap:20px;align-items:flex-start;margin:10px 0 16px}
        .dzcr-head-left{flex:1 1 auto;min-width:0}
        .dzcr-head-right{flex:0 0 420px;max-width:45%}
        @media (max-width:1100px){.dzcr-head{flex-direction:column}.dzcr-head-right{flex-basis:auto;max-width:100%}}
        </style>';

        echo '<div class="dzcr-head"><div class="dzcr-head-left">';

        echo '<p style="margin-top:10px;">' . esc_html__( 'Shows each tracked user agent, the most recent time it accessed the site, and the last page it accessed. Robots status evaluates the configured home path against robots.txt. Click "Last UA string" to view the exact user-agent of the latest hit for that agent.', 'crawler-record' ) . '</p>';
        echo '<p style="margin-top:10px;">' . esc_html__( 'PLEASE NOTE: this only shows information from the time you install the plugin going forward, but not historical data. Consequently it can take days or weeks to see data from each user agent in this report- depending upon the popularity of your website.', 'crawler-record' ) . '</p>';
        echo '<p style="margin-top:10px;">' . sprintf(
        /* translators: %s: link to the plugin usage guide on the developer website. */
        esc_html__( 'Learn %s.', 'crawler-record' ),
        '<a href="' . esc_url( 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/' ) . '" target="_blank"><strong>' . esc_html__( 'how to use this plugin', 'crawler-record' ) . '</strong></a>'
    ) . '</p>';

        echo '</div><div class="dzcr-head-right">
          <div style="padding:56.25% 0 0 0;position:relative;">
            <iframe src="https://player.vimeo.com/video/1122326175?badge=0&amp;autopause=0&amp;player_id=0&amp;app_id=58479"
              frameborder="0"
              allow="autoplay; fullscreen; picture-in-picture; clipboard-write; encrypted-media; web-share"
              referrerpolicy="strict-origin-when-cross-origin"
              style="position:absolute;top:0;left:0;width:100%;height:100%;"
              title="Crawler Record 0.7.0 Tutorial"></iframe>
          </div>
        </div></div>';

        echo '<table class="widefat striped">';
        echo '<thead><tr>';
        echo '<th scope="col" style="width:320px;text-align:right;">' . esc_html__( 'User Agent', 'crawler-record' ) . '</th>';
        echo '<th scope="col" style="width:360px;">' . esc_html__( 'Last Seen', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Last Page', 'crawler-record' ) . '</th>';
        echo '<th scope="col" style="width:260px;">' . esc_html__( 'Robots', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
            $doc    = isset( $wrap['doc'] ) ? $wrap['doc'] : null;
            $header = $doc
                ? '<a href="' . esc_url( $doc ) . '" target="_blank" rel="noopener noreferrer" style="color:#fff;text-decoration: underline;">' . esc_html( $group_label ) . '</a>'
                : esc_html( $group_label );

            echo '<tr><td colspan="4" style="background:#23282d;color:#fff;font-weight:600;">' . wp_kses_post( $header ) . '</td></tr>';

            foreach ( $wrap['items'] as $key => $def ) {
                $latest = $this->compute_agent_latest( $key ); // ['ts','type','post_id','url','ua']
                $label  = isset( $def['label'] ) ? $def['label'] : $key;

                $diag   = [ 'group' => '-', 'rule' => '-' ];
                $status = $discouraged
                    ? $this->forced_block_status()
                    : $this->robots_status_for_agent_path( $key, $home_path, $diag );

                $show_last_fields_as_na = ( 'google_extended' === $key );

                // Agent cell (expandable UA string unless NA)
                $ua_label   = '<strong>' . esc_html( $label ) . '</strong>';
                $ua_details = $show_last_fields_as_na ? '' : (
                    '<details style="margin-top:6px;"><summary>' . esc_html__( 'Last UA string', 'crawler-record' ) . '</summary>'
                    . ( ! empty( $latest['ua'] ) ? '<code style="display:block;white-space:normal;word-break:break-all;margin-top:4px;">' . esc_html( $latest['ua'] ) . '</code>' : '<em>-</em>' )
                    . '</details>'
                );

                echo '<tr>';
                echo '<td style="text-align:right;">' . wp_kses_post( $ua_label . $ua_details ) . '</td>';

                if ( $show_last_fields_as_na ) {
                    echo '<td><em>N/A</em></td>';
                    echo '<td><em>N/A</em></td>';
                } else {
                    echo '<td>' . wp_kses_post( $this->format_last_seen_cell( $latest['ts'] ) ) . '</td>';
                    echo '<td>' . wp_kses_post( $this->format_context_cell_url_only( $latest ) ) . '</td>';
                }

                echo '<td>' . wp_kses_post( $this->render_status_badge_expandable( $status, $diag ) ) . '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody></table>';
        echo '<p style="margin-top:12px; opacity:.7;">' . esc_html__( 'Plugin version', 'crawler-record' ) . ': <code>' . esc_html( CRAWLER_RECORD_VERSION ) . '</code></p>';
        echo '</div>';
    }

    /**
     * Checks if the site is configured to “Discourage search engines”.
     *
     * Why:  If WordPress’s global setting is enabled, all crawlers are
     *       blocked regardless of `robots.txt`.  The function lets us
     *       quickly short‑circuit further checks.
     *
     * @return bool True if the site is discouraging crawlers.
     */
    private function is_site_discouraged() {
        return '0' === (string) get_option( 'blog_public' );
    }

    /**
     * Returns a status array for the “blocked by WordPress” case.
     *
     * Why:  Used when `is_site_discouraged()` is true; the admin UI
     *       needs a consistent structure (`state` & `reason`) for
     *       rendering the status badge.
     *
     * @return array `state` (blocked) and a human‑readable reason.
     */
    private function forced_block_status() {
        return [
            'state'  => 'blocked',
            'reason' => __( 'Blocked by WordPress "Discourage search engines" setting', 'crawler-record' ),
        ];
    }

    /**
     * Maps an internal bot key to the list of UA strings that the bot
     * uses (used to choose the “most representative” UA for robots.txt
     * checks).
     *
     * Why:  Different bots have distinct patterns for desktop/mobile,
     *       legacy, and AI‑bot forms.  This helper returns the set of
     *       tokens that must be matched against the `robots.txt` filter
     *       logic.
     *
     * @param string $key Internal bot key.
     * @return array List of tokens.
     */
    private function robots_tokens_for_key(string $key): array {
        // single source of truth for robots.txt tokens
        switch (strtolower($key)) {
            // Google
            case 'googlebot_desktop':
            case 'googlebot_smartphone':
            case 'googlebot_legacy':
            case 'googlebot_legacy_mozilla':
                return ['Googlebot'];
            case 'google_extended':
                return ['Google-Extended'];

            // Bing
            case 'bingbot_desktop':
            case 'bingbot_mobile':
            case 'bing_search_chat':
            case 'microsoft_copilot':
                return ['bingbot'];                   // Chat + Copilot respect "bingbot"

            // OpenAI
            case 'openai_oai_searchbot': return ['OAI-SearchBot'];
            case 'openai_chatgpt_user':  return ['ChatGPT-User'];
            case 'openai_gptbot':        return ['GPTBot'];

            // Anthropic
            case 'claude_bot':           return ['ClaudeBot'];
            case 'claude_user':          return ['Claude-User'];
            case 'claude_searchbot':     return ['Claude-SearchBot'];

            // Perplexity
            case 'perplexity_bot':       return ['PerplexityBot'];
            case 'perplexity_user':      return ['Perplexity-User']; // normalize Unicode hyphens

            // DuckDuckGo
            case 'duckduckgo_search':    return ['DuckDuckBot'];
            case 'duckduckgo_ai':        return ['DuckAssistBot'];

            // Your crawler
            case 'dizzysoft':            return ['dizzysoft'];
        }
        return [];
    }

    /**
     * Chooses the appropriate `User‑Agent` group in robots.txt for
     * a given bot.
     *
     * Why:  A robot may have multiple `User‑Agent` lines (desktop/mobile).
     *       The longest exact match wins; if none match we fallback to
     *       the wildcard group (`*`).  This function returns the entire
     *       group structure (agents + rules) for that bot.
     *
     * @param string $robots_txt Raw text of robots.txt.
     * @param array  $tokens     List of tokens that identify the bot.
     * @return array Group with `agents` and `rules` keys.
     */
    private function select_robots_group(string $robots_txt, array $tokens) {
        $groups = $this->parse_robots_groups($robots_txt); // [['agents'=>[], 'rules'=>[]], ...]
        $tokens = array_map([$this,'normalize_hyphens'],$tokens);

        $best = null; $bestLen = -1;
        foreach ($groups as $g) {
            foreach ($g['agents'] as $ua) {
                $ua = $this->normalize_hyphens(trim($ua));
                foreach ($tokens as $t) {
                    if (strcasecmp($ua, $t) === 0 && strlen($ua) > $bestLen) {
                        $best = $g; $bestLen = strlen($ua);
                    }
                }
            }
        }
        if ($best) return $best;

        // wildcard fallback: a group with exactly '*'
        foreach ($groups as $g) {
            foreach ($g['agents'] as $ua) {
                if (trim($ua) === '*') return $g;
            }
        }
        return ['agents'=>[], 'rules'=>[]];
    }

    /**
     * Checks whether a path starts with the rule prefix.
     *
     * Why:  `robots.txt` rules are prefix based; e.g. `Disallow: /wp-admin`
     *       blocks everything under `/wp-admin`.  A simple `strncmp()`
     *       suffices because we already normalised the rule to start with
     *       a slash and have removed any trailing `$` terminator.
     *
     * @param string $path Path from the request.
     * @param string $rule Rule from robots.txt.
     * @return bool True if the path matches the rule.
     */
    private function path_prefix_match(string $path, string $rule): bool {
        return ($rule !== '') && strncmp($path, $rule, strlen($rule)) === 0;
    }

    /**
     * Normalises hyphen characters in a string; replaces various Unicode
     * hyphens with the ASCII hyphen.
     *
     * Why:  Some bots (e.g., Perplexity) use non‑standard hyphens in
     *       their UA strings.  Normalising them guarantees that
     *       string‑based matching (e.g. `strcasecmp()`) works
     *       regardless of the particular hyphen glyph.
     *
     * @param string $s Input string.
     * @return string Normalised string.
     */
    private function normalize_path(string $p): string {
        return ($p === '') ? '/' : $p;
    }

    /**
     * Normalises hyphen characters in a string; replaces various Unicode
     * hyphens with the ASCII hyphen.
     *
     * Why:  Some bots (e.g., Perplexity) use non‑standard hyphens in
     *       their UA strings.  Normalising them guarantees that
     *       string‑based matching (e.g. `strcasecmp()`) works
     *       regardless of the particular hyphen glyph.
     *
     * @param string $s Input string.
     * @return string Normalised string.
     */
    private function normalize_hyphens(string $s): string {
        return preg_replace('/[\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u','-',$s);
    }

    /**
     * Parses a raw `robots.txt` string into an array of groups.
     *
     * Why:  The plugin re‑implements the minimal parsing logic needed
     *       for our use‑case (User‑Agent, Allow, Disallow).  The function
     *       ignores other directives (Sitemap, Crawl‑delay) and keeps
     *       groups and rules in the order they appear, which is essential
     *       for the longest‑path‑wins logic.
     *
     * @param string $txt Raw content of robots.txt.
     * @return array Array of groups, each with `agents` and `rules`.
     */
    private function parse_robots_groups(string $txt): array {
        $lines = preg_split('/\R/u', $txt);
        $groups = []; $agents = []; $rules = []; $had_directive = false;

        $flush = function() use (&$groups,&$agents,&$rules,&$had_directive) {
            if ($agents || $rules) { $groups[] = ['agents'=>$agents, 'rules'=>$rules]; }
            $agents = []; $rules = []; $had_directive = false;
        };

        foreach ($lines as $raw) {
            $line = trim(preg_replace('/#.*/','', $raw));
            if ($line === '') continue;

            if (stripos($line,'user-agent:') === 0) {
                // start a new group only if we already saw any directive in the current group
                if ($agents && $had_directive) { $flush(); }
                $ua = trim(substr($line, strlen('user-agent:')));
                if ($ua !== '') $agents[] = $ua;
                continue;
            }

            if (stripos($line,'allow:') === 0) {
                $had_directive = true;
                $val = trim(substr($line, strlen('allow:')));
                if ($val !== '') { $rules[] = ['allow', $val]; }
                continue;
            }

            if (stripos($line,'disallow:') === 0) {
                $had_directive = true;
                $val = trim(substr($line, strlen('disallow:')));
                if ($val !== '') { $rules[] = ['disallow', $val]; }
                continue;
            }

            // ignore Sitemap:, Crawl-delay:, etc.
        }

        $flush();
        return $groups;
    }

    /**
     * Retrieves the raw `robots.txt` content for the current site.
     *
     * Why:  We avoid an HTTP request to the public `robots.txt`.
     *       WordPress can generate it via `do_robots()` or the file can
     *       be read directly.  The function falls back to the filter
     *       `robots_txt` if no file or `do_robots()` output is
     *       available.
     *
     * @return string|null Raw robots.txt body or null if unavailable.
     */
    private function get_local_robots_txt() {
        $file = ABSPATH . 'robots.txt';
        if ( @is_readable( $file ) ) {
            $body = @file_get_contents( $file );
            if ( is_string( $body ) && '' !== $body ) return $body;
        }
        ob_start();
        do_action( 'do_robots' );
        $out = ob_get_clean();
        if ( is_string( $out ) && '' !== trim( $out ) ) return $out;

        $output = apply_filters( 'robots_txt', '', get_option( 'blog_public' ) );
        if ( is_string( $output ) && '' !== trim( $output ) ) return $output;

        return null;
    }

    /**
     * Returns true if the robots.txt rules permit the bot to access the path.
     *
     * Why:  The function implements a simplified rule engine that:
     *   1. Chooses the best User‑Agent group for the bot (exact match
     *      or wildcard).
     *   2. Normalises the path and checks it against each rule in the
     *      selected group.
     *   3. Uses longest‑path‑wins; disallow wins only if it
     *      matches a longer path than any allow.  If no rule matches,
     *      the URL is allowed by default.
     *
     * @param string $robots_txt Raw robots.txt text.
     * @param string $agent_key  Internal bot key.
     * @param string $path       Requested path.
     * @return bool True if the path is allowed for the bot.
     */
    private function robots_txt_allows(string $robots_txt, string $agent_key, string $path): bool {
        $tokens = $this->robots_tokens_for_key($agent_key);          // e.g., ['Googlebot']
        $group  = $this->select_robots_group($robots_txt, $tokens);  // picks exact UA group or wildcard

        // normalize path
        $path = (string) $path;
        if ($path === '' || $path[0] !== '/') $path = '/' . ltrim($path, '/');

        // longest-path-wins within the selected group
        $winner = null; $winnerLen = -1;
        foreach ($group['rules'] as $rule) {
            [$type, $rulePath] = $rule;
            $rulePath = $this->normalize_path($rulePath ?? '');
            if ($this->path_prefix_match($path, $rulePath)) {
                $len = strlen($rulePath);
                if ($len > $winnerLen || ($len === $winnerLen && $type === 'allow' && $winner !== 'allow')) {
                    $winner = $type;
                    $winnerLen = $len;
                }
            }
        }
        // default allow if no matching rule
        return $winner !== 'disallow';
    }

    /**
     * Public wrapper that provides a “state” + “reason” array describing
     * whether the bot is allowed to crawl the path, and populates
     * diagnostics output for the UI.
     *
     * Why:  The admin pages display a status badge; this method produces
     *       the data the badge expects and also records diagnostic
     *       information (matched group & rule) that can be shown in
     *       an expandable details box.
     *
     * @param string $agent_key Bot key.
     * @param string $path      Requested path.
     * @param array  &$diag     Output diagnostics (group, rule).
     * @return array (`state` => 'allowed'|'blocked'|'unknown',  `reason` => string).
     */
    public function robots_status_for_agent_path( $agent_key, $path, &$diag = null ) {
        if ( $this->is_site_discouraged() ) {
            if ( is_array( $diag ) ) { $diag['group'] = 'blog_public=0'; $diag['rule'] = 'global block'; }
            return $this->forced_block_status();
        }
        $robots = $this->get_local_robots_txt();
        if ( null === $robots ) {
            return [ 'state' => 'unknown', 'reason' => __( 'Could not generate robots.txt locally', 'crawler-record' ) ];
        }
        $allowed = $this->robots_txt_allows( $robots, $agent_key, $path );
        if ( is_array( $diag ) ) {
            $g = $this->select_robots_group( $robots, $this->robots_tokens_for_key( $agent_key ) );
            $diag['group'] = $g['agents'][0] ?? '(none)';
            $diag['rule']  = '(longest path)';
        }
        return $allowed
            ? [ 'state' => 'allowed', 'reason' => 'robots.txt allows' ]
            : [ 'state' => 'blocked', 'reason' => 'robots.txt disallows' ];
    }

    /**
     * Renders a status badge and an expandable details section.
     *
     * Why:  The status badge (green check, red X, gray) gives a quick visual
     *       cue.  The details expand on hover/click and show the exact
     *       robots.txt group and rule that determined the decision.
     *
     * @param array $status Associative array returned by
     *                      `robots_status_for_agent_path`.
     * @param array $diag   Diagnostics array (group & rule).
     * @return string HTML safe snippet for the badge + details.
     */
    private function render_status_badge_expandable( $status, $diag ) {
        $state  = isset( $status['state'] ) ? $status['state'] : 'unknown';
        $reason = isset( $status['reason'] ) ? $status['reason'] : '';
        $badge  = '';
        if ( 'allowed' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#e6ffed;color:#04642d;">' . esc_html__( '&#10003; Allowed', 'crawler-record' ) . '</span>';
        } elseif ( 'blocked' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#ffecec;"><a href="' . esc_url(home_url('/robots.txt')) . '" style="text-decoration:underline;color:#8a1f11" target="_blank">' . esc_html__( '&#10007; Blocked', 'crawler-record' ) . '</a></span>';
        } else {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#f1f1f1;color:#555;">' . esc_html__( 'Unknown', 'crawler-record' ) . '</span>';
        }
        $group_l = esc_html__( 'Matched group', 'crawler-record' );
        $rule_l  = esc_html__( 'Rule', 'crawler-record' );
        $details = '<details style="margin-top:6px;"><summary>' . ( $reason ? esc_html( $reason ) : esc_html__( 'Details', 'crawler-record' ) ) . '</summary>'
            . '<div style="padding:6px 0;">'
            . '<div><strong>' . esc_html( $group_l ) . ':</strong> ' . esc_html( isset( $diag['group'] ) ? $diag['group'] : '-' ) . '</div>'
            . '<div><strong>' . esc_html( $rule_l ) . ':</strong> '  . esc_html( isset( $diag['rule'] )  ? $diag['rule']  : '-' ) . '</div>'
            . '</div></details>';

        return $badge . ' ' . $details;
    }

    /**
     * Formats a timestamp in “human‑readable” form and a precise
     * full‑timestamp (with micro‑seconds) for display.
     *
     * Why:  Users want to see “3 days ago (2025‑08‑12 15:04:23.123456)”.
     *       This helper keeps the code in the main rendering loop
     *       terse and centralises the formatting logic.
     *
     * @param float $ts Timestamp from the database.
     * @return string HTML safe representation.
     */
    private function format_last_seen_cell( $ts ) {
        if ( $ts ) {
            $f     = (float) $ts;
            $sec   = (int) floor( $f );
            $micro = sprintf( '%06d', (int) round( ( $f - $sec ) * 1000000 ) );
            $human  = human_time_diff( $sec, time() ) . ' ' . __( 'ago', 'crawler-record' );
            $format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
            $local  = $this->format_site_tz( $sec, $format );

            return '<strong>' . esc_html( $human ) . '</strong><br><span style="color:#666;">'
                . esc_html( $local ) . '.' . esc_html( $micro ) . '</span>';
        }
        return '<em>' . esc_html__( 'Not Yet', 'crawler-record' ) . '</em>';
    }

    /**
     * Formats the string shown in the admin bar for each bot.
     *
     * Why:  The toolbar entry should be compact (label + timestamp)
     *       but still show the exact time.  This helper keeps the
     *       formatting consistent between the toolbar and the
     *       meta‑box.
     *
     * @param string $label Label for the bot.
     * @param float  $ts    Timestamp (may be 0).
     * @param string $suffix Optional small label (e.g., “today”).
     * @return string Safe html string.
     */
    private function format_admin_bar_line( $label, $ts, $suffix = '' ) {
        $label_html = esc_html( $label ) . ( $suffix ? ' ' . esc_html( $suffix ) : '' );
        if ( $ts ) {
            $f     = (float) $ts;
            $sec   = (int) floor( $f );
            $micro = sprintf( '%06d', (int) round( ( $f - $sec ) * 1000000 ) );
            $human  = human_time_diff( $sec, time() ) . ' ' . __( 'ago', 'crawler-record' );
            $format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
            $local  = $this->format_site_tz( $sec, $format );
            return $label_html . ' - ' . esc_html( $human ) . ' (' . esc_html( $local ) . '.' . esc_html( $micro ) . ')';
        }
        return $label_html . ' - ' . esc_html__( 'Not Yet', 'crawler-record' );
    }

    /**
     * Formats the “last page” cell that appears in the admin page.
     *
     * Why:  In the list view we only want the URL, not the post title.
     *       The helper converts the stored data from `compute_agent_latest()`
     *       into a link or an “–” if the data is missing.
     *
     * @param array $latest Associative array from `compute_agent_latest`.
     * @return string HTML markup.
     */
    private function format_context_cell_url_only( $latest ) {
        if ( empty( $latest['ts'] ) ) {
            return '<em>-</em>';
        }
        if ( 'post' === $latest['type'] && $latest['post_id'] ) {
            $url = get_permalink( $latest['post_id'] );
            return '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>';
        }
        if ( 'url' === $latest['type'] && ! empty( $latest['url'] ) ) {
            $u = $latest['url'];
            return '<a href="' . esc_url( $u ) . '">' . esc_html( $u ) . '</a>';
        }
        return '<em>-</em>';
    }

    /**
     * Converts a UTC timestamp to the administrator’s timezone string.
     *
     * Why:  All timestamps are stored in UTC; showing them in the
     *       local timezone (configured in Settings → General)
     *       is far more user‑friendly.  The helper uses `wp_date()` if
     *       available, else falls back to `date_i18n()`.
     *
     * @param int    $sec    Unix timestamp.
     * @param string $format Optional format string (uses WordPress defaults if omitted).
     * @return string Localised timestamp.
     */
    private function format_site_tz( $sec, $format ) {
        if ( function_exists( 'wp_date' ) ) {
            return wp_date( $format, $sec );
        }
        return date_i18n( $format, $sec, true );
    }

    /**
     * Computes the most recent known access time for a given bot.
     *
     * Why:  The admin page needs to show the “last seen” across the
     *       entire site.  This method:
     *   1. Fetches the cached “latest post” option and reads the
     *      associated meta.  If that timestamp is newer, it is used.
     *   2. Reads the cached “latest URL” option (created during recording)
     *      which holds the exact URL and UA.  If that is newer than the
     *      post timestamp, it wins.
     *   3. Returns an associative array (`ts`, `type`, `post_id`, `url`, `ua`).
     *
     * @param string $key Bot key.
     * @return array Latest visit info.
     */
    private function compute_agent_latest( $key ) {
        $best = [ 'ts' => 0.0, 'type' => 'none', 'post_id' => 0, 'url' => '', 'ua' => '' ];

        // 1) Latest post-based event (via post meta)
        $last_pid = (int) get_option( $this->dzcr_lastpost_prefix . $key, 0 );
        if ( $last_pid ) {
            $ts = (float) get_post_meta( $last_pid, $this->dzcr_meta_prefix . $key, true );
            if ( $ts > 0 ) {
                $ua = (string) get_post_meta( $last_pid, '_dzcr_lastua_' . $key, true );
                $best = [
                    'ts'      => $ts,
                    'type'    => 'post',
                    'post_id' => $last_pid,
                    'url'     => get_permalink( $last_pid ),
                    'ua'      => $ua,
                ];
            }
        }

        // 2) Latest URL hit (single consolidated option; no DB scan)
        $latest = get_option( 'dzcr_latest_url_' . $key, [] );
        if ( is_array( $latest ) && ! empty( $latest['url'] ) && isset( $latest['ts'] ) ) {
            $lts = (float) $latest['ts'];
            if ( $lts > (float) $best['ts'] ) {
                $best = [
                    'ts'      => $lts,
                    'type'    => 'url',
                    'post_id' => 0,
                    'url'     => (string) $latest['url'],
                    'ua'      => (string) ( $latest['ua'] ?? '' ),
                ];
            }
        }

        return $best;
    }

    /**
     * Adds “Settings” and “Documentation” links to the plugin’s row
     * in the WordPress Plugins page.
     *
     * Why:  Site admins often look for quick access to the plugin’s
     *       configuration.  Adding these links saves a few clicks.
     *
     * @param array $links Existing action links.
     * @return array Updated array with new links.
     */
    public function plugin_action_links( $links ) {
        $settings_url = admin_url( 'admin.php?page=cls-crawler-record' );
        $docs_url     = 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/';

        $links[] = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'crawler-record' ) . '</a>';
        $links[] = '<a href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'crawler-record' ) . '</a>';

        return $links;
    }
}

new Crawler_Record();