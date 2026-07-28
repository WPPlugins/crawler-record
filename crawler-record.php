<?php
/**
 * Plugin Name: Crawler Record
 * Plugin URI:  https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/
 * Description: Are the most common search and chat (AI/LLM) bots able to access the pages on your website? Crawler Record can tell you the last time each of the most common search/chat bots visited -and which pages at which they looked. 
 * Version:     0.9.4
 * Requires at least: 6.0
 * Tested up to: 7.0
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

define( 'DZCR_CRAWLER_RECORD_VERSION', '0.9.4' );
define( 'DZCR_ADMIN_SLUG', 'dzcr-crawler-record' );
define( 'DZCR_AGENT_DETAIL_SLUG', 'dzcr-crawler-record-agent-history' );

class dzcr_Crawler_Record {

    // https://www.searchenginejournal.com/ai-crawler-user-agents-list/558130/
    private $dzcr_default_agent_groups = [
        'Google' => [
            'doc'   => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-common-crawlers#googlebot',
            'items' => [

                // Googlebot Smartphone: Android + Mobile Chromium shape + explicit Googlebot token.
                'googlebot_smartphone' => [
                    'label'   => 'Googlebot Smartphone',
                    'pattern' => '#^(?=.*\bAndroid\b)(?=.*\bMobile\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Googlebot/\d+(?:\.\d+)?;)(?!.*\bGoogle-Agent\b)[\s\S]*$#i',
                ],

                // Googlebot Desktop: desktop Chromium shape + explicit Googlebot token, excluding mobile markers.
                'googlebot_desktop' => [
                    'label'   => 'Googlebot Desktop',
                    'pattern' => '#^(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Googlebot/\d+(?:\.\d+)?;)(?!.*\bAndroid\b)(?!.*\bMobile\b)(?!.*\bGoogle-Agent\b)[\s\S]*$#i',
                ],

                // Legacy short Googlebot string only; no Mozilla wrapper and no Chromium markers.
                'googlebot_legacy' => [
                    'label'   => 'Googlebot Legacy',
                    'pattern' => '#^Googlebot/\d+(?:\.\d+)?\s*\(\+https?://www\.google\.com/bot\.html\)\s*$#i',
                ],

                // Legacy Mozilla wrapper only; distinct from modern Chromium-based Googlebot strings.
                'googlebot_legacy_mozilla' => [
                    'label'   => 'Googlebot Legacy (Mozilla)',
                    'pattern' => '#^Mozilla/\d+\.\d+\s*\(compatible;\s*Googlebot/\d+(?:\.\d+)?;\s*\+https?://www\.google\.com/bot\.html\)\s*$#i',
                ],

                // Google-Agent mobile: Android + Mobile Chromium shape + explicit Google-Agent token and doc URL.
                'google_agent_mobile' => [
                    'label'   => 'Google-Agent Mobile',
                    'pattern' => '#^(?=.*\bAndroid\b)(?=.*\bMobile\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Google-Agent;\s*\+https?://developers\.google\.com/crawling/docs/crawlers-fetchers/google-agent\))(?!.*\bGooglebot(?:/\d+(?:\.\d+)?)?\b)[\s\S]*$#i',
                ],

                // Google-Agent desktop: desktop Chromium shape + explicit Google-Agent token and doc URL.
                'google_agent_desktop' => [
                    'label'   => 'Google-Agent Desktop',
                    'pattern' => '#^(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Google-Agent;\s*\+https?://developers\.google\.com/crawling/docs/crawlers-fetchers/google-agent\))(?!.*\bAndroid\b)(?!.*\bMobile\b)(?!.*\bGooglebot(?:/\d+(?:\.\d+)?)?\b)[\s\S]*$#i',
                ],

                // Google-Extended is NOT an HTTP UA; keep only for robots checks (never matches).
                'google_extended' => [
                    'label'   => 'Google-Extended (AI)',
                    'pattern' => '#(?!.)#',
                ],
            ],
        ],

        'Bing' => [
            'doc'   => 'https://www.bing.com/webmasters/help/which-crawlers-does-bing-use-8c184ec0',
            'items' => [
                // Mobile: documented Chromium/Android form with Bing's canonical crawler URL.
                'bingbot_mobile' => [
                    'label'   => 'Bingbot Mobile',
                    'pattern' => '#^(?=.*\bbingbot/\d+(?:\.\d+)?\b)(?=.*\bAndroid\b)(?=.*\bMobile\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\+https?://www\.bing\.com/bingbot\.htm)[\s\S]*$#i',
                ],

                // Desktop: support both Chromium-based and documented non-Chromium forms; forbid Mobile/Android.
                'bingbot_desktop' => [
                    'label'   => 'Bingbot Desktop',
                    'pattern' => '#^(?=.*\bbingbot/\d+(?:\.\d+)?\b)(?=.*\+https?://www\.bing\.com/bingbot\.htm)(?!.*\b(?:Mobile|Android)\b)[\s\S]*$#i',
                ],

            ],
        ],

        'ChatGPT (OpenAI)' => [
            'doc'   => 'https://platform.openai.com/docs/bots/',
            'items' => [
                'openai_oai_searchbot' => [
                    'label'   => 'OAI-SearchBot',
                    'pattern' => '#^(?=.*(?:^|[;\s])OAI-SearchBot/\d+(?:\.\d+)?(?:;|\s|$))(?=.*\+https://openai\.com/searchbot(?:\s|$))[\s\S]*$#i',
                ],
                'openai_chatgpt_user' => [
                    'label'   => 'ChatGPT-User',
                    'pattern' => '#^(?=.*(?:^|[;\s])ChatGPT-User/\d+(?:\.\d+)?(?:;|\s|$))(?=.*\+https://openai\.com/bot(?:\s|$))[\s\S]*$#i',
                ],
                'openai_gptbot' => [
                    'label'   => 'GPTBot',
                    'pattern' => '#^(?=.*(?:^|[;\s])GPTBot/\d+(?:\.\d+)?(?:;|\s|$))(?=.*\+https://openai\.com/gptbot(?:\s|$))[\s\S]*$#i',
                ],
            ],
        ],

        'Claude (Anthropic)' => [
            'doc'   => 'https://support.anthropic.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler',
            'items' => [
                'claude_bot' => [
                    'label'   => 'ClaudeBot',
                    'pattern' => '#(?<![A-Za-z0-9_-])ClaudeBot(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_.-])#i',
                ],
                'claude_user' => [
                    'label'   => 'Claude-User',
                    'pattern' => '#(?<![A-Za-z0-9_-])Claude-User(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_.-])#i',
                ],
                'claude_searchbot' => [
                    'label'   => 'Claude-SearchBot',
                    'pattern' => '#(?<![A-Za-z0-9_-])Claude-SearchBot(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_.-])#i',
                ],
            ],
        ],

        'Perplexity' => [
            'doc'   => 'https://docs.perplexity.ai/guides/bots',
            'items' => [
                'perplexity_bot' => [
                    'label'   => 'PerplexityBot',
                    'pattern' => '#^(?=.*(?:^|[;\s])PerplexityBot/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://perplexity\.ai/perplexitybot(?:\s|$))[\s\S]*$#i',
                ],
                'perplexity_user' => [
                    'label'   => 'Perplexity-User',
                    'pattern' => '#^(?=.*(?:^|[;\s])Perplexity-User/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://perplexity\.ai/perplexity-user(?:\s|$))[\s\S]*$#i',
                ],
            ],
        ],

        'Meta' => [
            'doc'   => 'https://developers.facebook.com/docs/sharing/webmasters/web-crawlers/',
            'items' => [
                'meta_externalagent' => [
                    'label'   => 'Meta-ExternalAgent',
                    'pattern' => '#(?<![A-Za-z0-9_-])meta-externalagent/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
                ],
                'meta_externalfetcher' => [
                    'label'   => 'Meta-ExternalFetcher',
                    'pattern' => '#(?<![A-Za-z0-9_-])meta-externalfetcher/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
                ],
                'meta_webindexer' => [
                    'label'   => 'Meta-WebIndexer',
                    'pattern' => '#(?<![A-Za-z0-9_-])meta-webindexer/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
                ],
            ],
        ],

        'Apple' => [
            'doc'   => 'https://support.apple.com/en-us/119829',
            'items' => [
                'applebot' => [
                    'label'   => 'Applebot',
                    'pattern' => '#^(?=.*(?:^|[;\s(])Applebot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://www\.apple\.com/go/applebot(?:\s|\)|$))[\s\S]*$#i',
                ],

                // Robots-only (does not crawl pages)
                'applebot_extended' => [
                    'label'   => 'Applebot-Extended (AI)',
                    'pattern' => '#(?!.)#',
                ],
            ],
        ],

        'DuckDuckGo' => [
            'doc'   => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckduckbot',
            'items' => [
                'duckduckgo_search' => [
                    'label'   => 'DuckDuckGo Search',
                    'pattern' => '#^(?=.*(?:^|[;\s(])DuckDuckBot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://duckduckgo\.com/duckduckbot\.html(?:\s|\)|$))[\s\S]*$#i',
                ],
                'duckduckgo_ai' => [
                    'label'   => 'DuckAssistBot',
                    'pattern' => '#^(?=.*(?:^|[;\s(])DuckAssistBot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://duckduckgo\.com/duckassistbot\.html(?:\s|\)|$))[\s\S]*$#i',
                ],
            ],
        ],

        'Common Crawl' => [
            'doc'   => 'https://commoncrawl.org/ccbot',
            'items' => [
                'commoncrawl_ccbot' => [
                    'label'   => 'CCBot',
                    'pattern' => '#^CCBot/\d+(?:\.\d+)*\s+\(https?://commoncrawl\.org/faq/?\)\s*$#i',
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

    private $dzcr_agents_effective_cache = null;

    private $dzcr_agents_flat_cache      = null;

    private $dzcr_meta_prefix     = '_dzcr_last_seen_';

    private $dzcr_site_prefix     = '_dzcr_site_last_';

    private $dzcr_url_prefix      = '_dzcr_url_last_';

    private $dzcr_lastpost_prefix = '_dzcr_last_post_';

    private $dzcr_recent_pages_prefix = '_dzcr_recent_pages_';

    private $dzcr_recent_pages_limit = 50;

    /**
     * Wires the plugin into WordPress by registering its front-end tracking and admin hooks.
     *
     * The constructor attaches the methods that record crawler visits, expose reporting UI,
     * and add convenience links within the plugins screen and front-end admin bar.
     *
     * @return void
     */
    public function __construct() {
        add_action( 'template_redirect', [ $this, 'maybe_record_last_seen' ] );
        add_action( 'add_meta_boxes', [ $this, 'register_meta_box' ] );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar_node' ], 100 );
        add_action( 'admin_menu', [ $this, 'register_admin_page' ] );
        add_action( 'admin_menu', [ $this, 'register_agent_detail_page' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ $this, 'plugin_action_links' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_admin_assets' ] );
    }

    /**
     * Loads admin-side assets required by the plugin dashboard.
     *
     * At present this method only enqueues Vimeo's player script, and only on the plugin's
     * top-level admin page where the embedded tutorial video is rendered.
     *
     * @return void
     */
    public function enqueue_admin_assets() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if ( ! $screen || $screen->id !== 'toplevel_page_' . DZCR_ADMIN_SLUG ) {
            return; // only on the plugin admin page
        }
        wp_register_script(
            'dzcr-vimeo',
            'https://player.vimeo.com/api/player.js',
            [],
            DZCR_CRAWLER_RECORD_VERSION,
            true
        );
        wp_enqueue_script( 'dzcr-vimeo' );
    }

    /**
     * Lazily resolves the complete agent‑group tree, applying the `dzcr_agent_groups`
     * and `dzcr_agents_order` filters, and caches the result for the lifetime of the request.
     *
     * The returned array maps group names to an array containing a `doc` URL and a list of
     * individual bot definitions (`label` and `pattern`).  The data is filtered so that
     * malformed entries (missing patterns or labels) are removed automatically.
     *
     * @return array<string,array<string,mixed>> The fully‑validated and ordered agent groups.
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
     * Returns a flattened map of every bot key to its compiled regular‑expression pattern.
     *
     * The function iterates over the effective agent groups obtained via {@see get_agent_groups()}
     * and builds a key‑=>pattern list.  The result is cached for the current request.
     *
     * @return array<string,string> Bot key → regex pattern.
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
     * Looks up a human‑readable label for a bot key in the current agent‑group configuration.
     *
     * If the key cannot be found, its raw value is returned as a fallback.  This helper is
     * used to keep UI code terse while still presenting friendly names to site editors.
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
     * Generates the canonical, normalized permalink for the queried singular post.
     *
     * The function guarantees the returned URL does **not** contain a query string,
     * a fragment identifier, or an empty path.  The result is suitable for storage
     * in post meta and for robots‑txt matching.
     *
     * @param int $post_id By reference, receives the resolved post ID or 0 if no singular.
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

        // Normalize: strip query string and fragment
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
     * @return string The sanitized absolute URL for the current request, or an empty string when unavailable.
     */
    private function current_url() {
        // Admin screens should not resolve frontend URLs
        if ( is_admin() ) {
            return '';
        }

        // Singular content: defer to existing logic
        if ( is_singular() ) {
            $post_id = 0;
            return $this->current_url_for_post( $post_id );
        }

        // Archives, home, search, taxonomy, etc.
        global $wp;
        if ( empty( $wp ) ) {
            return '';
        }

        $url = home_url( add_query_arg( [], $wp->request ) );

        // Normalize
        $parts = wp_parse_url( $url );
        if ( empty( $parts['host'] ) || empty( $parts['path'] ) ) {
            return '';
        }

        $scheme = $parts['scheme'] ?? 'https';
        return $scheme . '://' . $parts['host'] . $parts['path'];
    }


    /**
     * Core routine that records bot visit timestamps when the current request matches a known crawler.
     *
     * The method is executed early in the front‑end rendering cycle (`template_redirect`).
     * 1. It exits immediately for admin screens, REST requests, feeds, `HEAD` requests, or
     *    when the `User‑Agent` header is missing or too long.
     * 2. The UA string is matched against the compiled regex list.  Only the first matching
     *    rule is considered.
     * 3. A per‑post meta key and a global option are updated if the throttle window
     *    (10 minutes by default) allows it.  The method also records the exact UA string
     *    that triggered the update so editors can inspect it later.
     *
     * @param int $post_id Optional post ID when the query resolves to a single post.  Passed by value.
     * @return void
     * @throws RuntimeException If the PHP `set_transient` failures occur (unlikely, but reported).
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

        $now         = microtime( true );

        $post_id     = 0;
        $post_url    = $this->current_url_for_post( $post_id );
        $current_url = $post_url ? $post_url : $this->current_url();

        if ( '' === $current_url ) return;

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

            if ( $current_url ) {
                $this->append_recent_page_visit( $key, [
                    'ts'  => (string) $now,
                    'url' => $current_url,
                ] );
            }

            // Site-wide latest real post/page
            if ( $post_id && $post_url ) {
                $latest_key = 'dzcr_latest_url_' . $key;
                $prev       = get_option( $latest_key, [] );
                $prev_ts    = isset( $prev['ts'] ) ? (float) $prev['ts'] : 0.0;

                if ( $now > $prev_ts ) {
                    update_option(
                        $latest_key,
                        [
                            'ts'  => (string) $now,
                            'url' => $post_url,
                            'ua'  => $ua,
                        ],
                        false
                    );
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
     * Safely tests whether a given User‑Agent string matches a pattern.
     *
     * Handles both plain strings (exact comparison) and regular‑expressions by inspecting
     * the first character.  The function avoids the costly `preg_match` errors through
     * the `@` error‑control operator and checks the regex error code.
     *
     * @param string $ua The User‑Agent string to test.
     * @param string $pattern_or_exact Either a regex (enclosed in `#...#i`) or a literal string.
     * @return bool True if the UA satisfies the pattern; otherwise false.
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
     * Registers the “Crawler Record” meta‑box on the post editing screen.
     *
     * The meta‑box is added to the *Advanced* context so that it does not clutter the editor
     * for non‑technical users.  It is only visible to capable editors (users with
     * `edit_post` capability).
     *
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
     * Renders the contents of the “Crawler Record” meta‑box.
     *
     * Generates a table that lists every tracked agent, its last‑seen timestamp, and a
     * robots‑txt allow/blocked status.  The UI includes a collapsible `details` element
     * that shows the exact User‑Agent string used for the most recent hit.
     *
     * @param WP_Post $post The post object currently being edited.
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
                'na' => $this->is_robots_only_agent( $key ),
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
     * Adds a “Crawler Record” node to the front‑end admin bar with context‑aware children.
     *
     * The node is only shown to logged‑in users viewing the front‑end (not the admin).  Depending
     * on whether the current page is singular or generic, the children list will display
     * per‑post or site‑wide last‑seen data for each crawler.
     *
     * @param WP_Admin_Bar $wp_admin_bar The admin bar instance.
     * @return void
     */
    public function admin_bar_node( $wp_admin_bar ) {
        // Only for logged-in users on the front-end.
        if ( ! is_user_logged_in() || is_admin() ) {
            return;
        }

        $admin_page_url = admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG );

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
                    if ( $this->is_robots_only_agent( $key ) ) {
                        continue;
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
     * Registers the top‑level “Crawler Record” admin submenu page.
     *
     * The submenu is created under the **Settings** root so that it is consistently
     * reachable regardless of the user role or the presence of other plugins.
     *
     * @return void
     */
    public function register_admin_page() {
        add_menu_page(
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
     * Registers the hidden crawler detail page used to show recent page visits.
     *
     * The page does not appear in the WordPress admin navigation, but it can be opened
     * directly by administrators through links rendered on the main plugin dashboard.
     *
     * @return void
     */
    public function register_agent_detail_page() {
        add_submenu_page(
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
     * The page lists each bot’s last‑seen timestamp, the last URL it visited, and the
     * result of a robots‑txt evaluation for the site’s home path.  A small embedded video
     * tutorial is shown in the right‑hand column.
     *
     * @return void
     */
    public function render_admin_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ) );
        }
        if ( ! is_admin() ) {
            return;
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
        echo '<th scope="col" style="width:160px;">' . esc_html__( 'Recent Pages', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $this->get_agent_groups() as $group_label => $wrap ) {
            $doc    = isset( $wrap['doc'] ) ? $wrap['doc'] : null;
            $header = $doc
                ? '<a href="' . esc_url( $doc ) . '" target="_blank" rel="noopener noreferrer" style="color:#fff;text-decoration: underline;">' . esc_html( $group_label ) . '</a>'
                : esc_html( $group_label );

            echo '<tr><td colspan="5" style="background:#23282d;color:#fff;font-weight:600;">' . wp_kses_post( $header ) . '</td></tr>';

            foreach ( $wrap['items'] as $key => $def ) {
                $latest = $this->compute_agent_latest( $key ); // ['ts','type','post_id','url','ua']
                $label  = isset( $def['label'] ) ? $def['label'] : $key;

                $diag   = [ 'group' => '-', 'rule' => '-' ];
                $status = $discouraged
                    ? $this->forced_block_status()
                    : $this->robots_status_for_agent_path( $key, $home_path, $diag );

                $show_last_fields_as_na = $this->is_robots_only_agent( $key );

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
                if ( $show_last_fields_as_na ) {
                    echo '<td><em>N/A</em></td>';
                } else {
                    echo '<td><a href="' . esc_url( $this->agent_detail_url( $key ) ) . '">' . esc_html__( 'View Recent Pages', 'crawler-record' ) . '</a></td>';
                }
                echo '</tr>';
            }
        }

        echo '</tbody></table>';
        echo '<p style="margin-top:12px; opacity:.7;">' . esc_html__( 'Plugin version', 'crawler-record' ) . ': <code>' . esc_html( DZCR_CRAWLER_RECORD_VERSION ) . '</code></p>';
        echo '</div>';
    }

    /**
     * Builds the option name used to store a crawler's rolling recent-page history.
     *
     * Each crawler gets its own option so the detail page can load a bounded, independent
     * list of recent visits without scanning unrelated crawler data.
     *
     * @param string $key The internal crawler identifier.
     * @return string The option key that stores the crawler history.
     */
    private function recent_pages_option_key( string $key ): string {
        return $this->dzcr_recent_pages_prefix . $key;
    }

    /**
     * Returns the sanitized rolling recent-page history for a crawler.
     *
     * Invalid or malformed history rows are ignored automatically so the detail page only
     * receives timestamp and URL pairs that are safe to render.
     *
     * @param string $key The internal crawler identifier.
     * @return array<int,array{ts:string,url:string}> The crawler's recent visit records.
     */
    private function get_recent_page_history( string $key ): array {
        if ( ! isset( $this->get_agents_flat()[ $key ] ) ) {
            return [];
        }

        $history = get_option( $this->recent_pages_option_key( $key ), [] );
        if ( ! is_array( $history ) ) {
            return [];
        }

        $clean = [];
        foreach ( $history as $row ) {
            if ( ! is_array( $row ) || ! isset( $row['ts'], $row['url'] ) ) {
                continue;
            }

            $ts  = is_scalar( $row['ts'] ) ? (string) $row['ts'] : '';
            $url = is_scalar( $row['url'] ) ? esc_url_raw( (string) $row['url'] ) : '';
            if ( '' === $ts || '' === $url ) {
                continue;
            }

            $clean[] = [
                'ts'  => $ts,
                'url' => $url,
            ];
        }

        return array_slice( $clean, 0, (int) $this->dzcr_recent_pages_limit );
    }

    /**
     * Persists a crawler's bounded recent-page history back to WordPress options.
     *
     * The method trims the history to the configured limit so storage remains predictable
     * even on busier sites where the same crawler is seen frequently.
     *
     * @param string $key The internal crawler identifier.
     * @param array<int,array{ts:string,url:string}> $history The history to store.
     * @return void
     */
    private function write_recent_page_history( string $key, array $history ) {
        if ( ! isset( $this->get_agents_flat()[ $key ] ) ) {
            return;
        }

        update_option(
            $this->recent_pages_option_key( $key ),
            array_slice( $history, 0, (int) $this->dzcr_recent_pages_limit ),
            false
        );
    }

    /**
     * Adds a newly observed page visit to the beginning of a crawler's rolling history.
     *
     * Newest visits are stored first so the detail page can render the data directly
     * without sorting or additional processing.
     *
     * @param string $key The internal crawler identifier.
     * @param array{ts:string,url:string} $visit The observed page visit.
     * @return void
     */
    private function append_recent_page_visit( string $key, array $visit ) {
        if ( ! isset( $this->get_agents_flat()[ $key ] ) ) {
            return;
        }

        if ( empty( $visit['ts'] ) || empty( $visit['url'] ) ) {
            return;
        }

        $history = $this->get_recent_page_history( $key );
        array_unshift(
            $history,
            [
                'ts'  => (string) $visit['ts'],
                'url' => esc_url_raw( (string) $visit['url'] ),
            ]
        );

        $this->write_recent_page_history( $key, $history );
    }

    /**
     * Builds the admin URL for the hidden detail page of a specific crawler.
     *
     * The link is used from the main crawler table so administrators can drill into
     * recent-page history without exposing a separate menu item.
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
     * @return void
     */
    public function render_agent_detail_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'crawler-record' ) );
        }

        $key    = isset( $_GET['agent'] ) ? sanitize_key( wp_unslash( $_GET['agent'] ) ) : '';
        $agents = $this->get_agents_flat();

        echo '<div class="wrap">';
        echo '<p><a href="' . esc_url( admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG ) ) . '">&larr; ' . esc_html__( 'Back to Crawler Record', 'crawler-record' ) . '</a></p>';

        if ( '' === $key || ! isset( $agents[ $key ] ) ) {
            echo '<h1>' . esc_html__( 'Crawler Recent Pages', 'crawler-record' ) . '</h1>';
            echo '<div class="notice notice-error"><p>' . esc_html__( 'The requested crawler could not be found.', 'crawler-record' ) . '</p></div>';
            echo '</div>';
            return;
        }

        $nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
        if ( ! wp_verify_nonce( $nonce, 'dzcr_view_recent_pages_' . $key ) ) {
            echo '<h1>' . esc_html__( 'Crawler Recent Pages', 'crawler-record' ) . '</h1>';
            echo '<div class="notice notice-error"><p>' . esc_html__( 'The recent-pages link is invalid or has expired. Please return to the main Crawler Record page and try again.', 'crawler-record' ) . '</p></div>';
            echo '</div>';
            return;
        }

        $label   = $this->get_label_for_key( $key );
        $history = $this->get_recent_page_history( $key );

        echo '<h1>' . esc_html( $label ) . '</h1>';
        echo '<p style="margin-top:10px;">' . esc_html__( 'Most recent frontend pages visited by this crawler, shown from newest to oldest.', 'crawler-record' ) . '</p>';

        if ( empty( $history ) ) {
            $diag   = [ 'group' => '-', 'rule' => '-' ];
            $status = $this->robots_status_for_agent_path( $key, apply_filters( 'dzcr_admin_home_path', '/' ), $diag );

            echo '<div class="notice notice-info" style="margin:16px 0 12px 0;"><p>' . esc_html__( 'No visits have been recorded yet for this crawler.', 'crawler-record' ) . '</p></div>';
            echo '<h2 style="margin-top:0;">' . esc_html__( 'Robots Status', 'crawler-record' ) . '</h2>';
            echo '<p>' . wp_kses_post( $this->render_status_badge_expandable( $status, $diag ) ) . '</p>';
            echo '</div>';
            return;
        }

        echo '<table class="widefat striped" style="margin-top:16px;">';
        echo '<thead><tr>';
        echo '<th scope="col" style="width:360px;">' . esc_html__( 'Visited', 'crawler-record' ) . '</th>';
        echo '<th scope="col">' . esc_html__( 'Page', 'crawler-record' ) . '</th>';
        echo '</tr></thead><tbody>';

        foreach ( $history as $visit ) {
            echo '<tr>';
            echo '<td>' . wp_kses_post( $this->format_last_seen_cell( (float) $visit['ts'] ) ) . '</td>';
            echo '<td><a href="' . esc_url( $visit['url'] ) . '">' . esc_html( $visit['url'] ) . '</a></td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '</div>';
    }

    /**
     * Determines if WordPress is currently discouraging search engines (`blog_public` = 0).
     *
     * The helper is used to short‑circuit logic that would otherwise record activity,
     * and to display a warning banner on admin screens.
     *
     * @return bool True when site‑wide crawling is disabled.
     */
    private function is_site_discouraged() {
        return '0' === (string) get_option( 'blog_public' );
    }

    /**
     * Builds a standard “blocked by WordPress setting” status array.
     *
     * Returned from {@see robots_status_for_agent_path()} when the site is
     * configured to discourage search engines.
     *
     * @return array{state:string,reason:string} Blocking information.
     */
    private function forced_block_status() {
        return [
            'state'  => 'blocked',
            'reason' => __( 'Blocked by WordPress "Discourage search engines" setting', 'crawler-record' ),
        ];
    }

    /**
     * Maps an internal bot key to the canonical User‑Agent string(s) that can appear
     * in the site’s robots.txt.
     *
     * The mapping is used for robots‑txt group selection.  When a key maps to
     * multiple tokens it is returned as an array of strings; otherwise a single‑element array.
     *
     * @param string $key The internal identifier for a bot.
     * @return array<string> The list of UA strings to check in robots.txt.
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
            case 'google_agent_mobile':
            case 'google_agent_desktop':
                return ['Google-Agent'];

            // Bing
            case 'bingbot_desktop':
            case 'bingbot_mobile':
                return ['bingbot'];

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

            // Meta
            case 'meta_externalagent':
                return ['meta-externalagent'];
            case 'meta_externalfetcher':
                return ['meta-externalfetcher'];
            case 'meta_webindexer':
                return ['Meta-WebIndexer'];

            // Apple
            case 'applebot':
                return ['Applebot'];
            case 'applebot_extended':
                return ['Applebot-Extended'];


            // DuckDuckGo
            case 'duckduckgo_search':    return ['DuckDuckBot'];
            case 'duckduckgo_ai':        return ['DuckAssistBot'];

            // Common Crawl
            case 'commoncrawl_ccbot':     return ['CCBot'];

            // Your crawler
            case 'dizzysoft':            return ['dizzysoft'];
        }
        return [];
    }

    /**
     * Returns true for bots that only check robots.txt and never fetch pages.
     *
     * For these bots the per‑post “last‑seen” columns are marked “N/A” because it is
     * impossible to record an actual page visit.
     *
     * @param string $key The internal bot identifier.
     * @return bool True when the bot is robots‑only.
     */
    private function is_robots_only_agent( string $key ): bool {
        return in_array(
            $key,
            [
                'google_extended',
                'applebot_extended',
            ],
            true
        );
    }

    /**
     * Chooses the most specific robots.txt group that matches the requested bot tokens.
     *
     * The grouping algorithm follows the order of rules in the file: a group that
     * lists a specific User‑Agent token and the longest matching rule wins.
     * If no group matches, the first wildcard `*` group is returned (if present).
     *
     * @param string $robots_txt Raw robots.txt contents.
     * @param array<string> $tokens List of canonical UA strings for the bot.
     * @return array{agents:list<string>,rules:list<mixed>} The selected group’s agents and rules.
     */
    private function select_robots_group(string $robots_txt, array $tokens) {
        $groups = $this->parse_robots_groups($robots_txt); // [['agents'=>[], 'rules'=>[]], ...]
        $best   = $this->select_robots_group_exact_from_groups( $groups, $tokens );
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
     * Selects an exact user-agent group without applying the wildcard fallback.
     *
     * @param array<int,array{agents:array<string>,rules:array<mixed>}> $groups Parsed robots.txt groups.
     * @param array<string> $tokens Canonical user-agent tokens to match.
     * @return array{agents:array<string>,rules:array<mixed>}|null Exact matching group, or null.
     */
    private function select_robots_group_exact_from_groups( array $groups, array $tokens ) {
        $tokens  = array_map( [ $this, 'normalize_hyphens' ], $tokens );
        $best    = null;
        $bestLen = -1;

        foreach ( $groups as $group ) {
            foreach ( $group['agents'] as $ua ) {
                $ua = $this->normalize_hyphens( trim( $ua ) );
                foreach ( $tokens as $token ) {
                    if ( 0 === strcasecmp( $ua, $token ) && strlen( $ua ) > $bestLen ) {
                        $best    = $group;
                        $bestLen = strlen( $ua );
                    }
                }
            }
        }

        return $best;
    }

    /**
     * Selects the robots.txt group for an agent, including documented agent-specific fallbacks.
     *
     * Applebot follows Googlebot directives when no Applebot group exists, before falling back
     * to the wildcard group. Other agents retain the standard exact-token then wildcard behavior.
     *
     * @param string $robots_txt Raw robots.txt contents.
     * @param string $agent_key Internal crawler identifier.
     * @return array{agents:array<string>,rules:array<mixed>} Selected group.
     */
    private function select_robots_group_for_agent( string $robots_txt, string $agent_key ): array {
        if ( 'applebot' === strtolower( $agent_key ) ) {
            $groups = $this->parse_robots_groups( $robots_txt );

            $group = $this->select_robots_group_exact_from_groups( $groups, [ 'Applebot' ] );
            if ( null !== $group ) {
                return $group;
            }

            $group = $this->select_robots_group_exact_from_groups( $groups, [ 'Googlebot' ] );
            if ( null !== $group ) {
                return $group;
            }
        }

        return $this->select_robots_group( $robots_txt, $this->robots_tokens_for_key( $agent_key ) );
    }

    /**
     * Tests whether the supplied robots rule path is a strict prefix of $path.
     *
     * The helper is used by {@see robots_txt_allows()} when applying the longest‑prefix
     * rule logic.
     *
     * @param string $path The request path.
     * @param string $rule The rule path defined in robots.txt.
     * @return bool True when $rule is a prefix of $path.
     */
    private function path_prefix_match(string $path, string $rule): bool {
        return ($rule !== '') && strncmp($path, $rule, strlen($rule)) === 0;
    }

    /**
     * Normalises a URL path so that an empty string becomes “/”.
     *
     * An empty path can cause subtle bugs in robots‑txt evaluation and is treated
     * as the root path by WordPress.
     *
     * @param string $p The original path.
     * @return string Normalised path.
     */
    private function normalize_path(string $p): string {
        return ($p === '') ? '/' : $p;
    }

    /**
     * Replaces every form of Unicode hyphen (–, ‑, －, …) with a simple ASCII hyphen.
     *
     * The rule set is chosen to avoid false mismatches when a site’s robots.txt
     * contains variant hyphens in its UA tokens.
     *
     * @param string $s Input string.
     * @return string Normalised string.
     */
    private function normalize_hyphens(string $s): string {
        return preg_replace('/[\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u','-',$s);
    }

    /**
     * Parses the raw robots.txt into an array of agent‑group objects.
     *
     * The parser emits structures of the form:
     *   [{'agents'=>[...], 'rules'=>[['allow'|'disallow', '/path'], ...]}, ...]
     *  * Non‑essential lines (`Sitemap:`, `Crawl‑delay:`, comments) are ignored.
     *  * Blank lines reset state, but a group is only flushed when a director is encountered.
     *
     * @param string $txt Raw robots.txt string.
     * @return array<List<string>,list<mixed>> List of groups, each with `agents` and `rules`.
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
     * Retrieves the active robots.txt for the current site.
     *
     * The method respects the order imposed by the WordPress core:
     *   1. Physical `robots.txt` file
     *   2. `wp_robots()` (WP 5.7+)
     *   3. `do_robots` action
     *   4. `robots_txt` filter
     *
     * @return string|null The robots.txt contents, or `null` if none could be generated.
     */
    private function get_local_robots_txt() {
        // 1. Physical robots.txt file takes precedence
        $file = ABSPATH . 'robots.txt';
        if ( @is_readable( $file ) ) {
            $body = @file_get_contents( $file );
            if ( is_string( $body ) && '' !== trim( $body ) ) {
                return $body;
            }
        }

        // 2. Prefer wp_robots() when available (WP 5.7+)
        if ( function_exists( 'wp_robots' ) ) {
            ob_start();
            wp_robots();
            $out = ob_get_clean();
            if ( is_string( $out ) && '' !== trim( $out ) ) {
                return $out;
            }
        }

        // 3. Fallback to core do_robots action
        // do_robots is a WordPress core action used to generate robots.txt output.
        ob_start();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        do_action( 'do_robots' );
        $out = ob_get_clean();
        if ( is_string( $out ) && '' !== trim( $out ) ) {
            return $out;
        }

        // 4. Final fallback via robots_txt filter
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        $output = apply_filters( 'robots_txt', '', get_option( 'blog_public' ) );
        if ( is_string( $output ) && '' !== trim( $output ) ) {
            return $output;
        }

        return null;
    }

    /**
     * Determines whether the given bot is allowed to fetch $path based on the active robots.txt.
     *
     * Implements the standard longest‑prefix‑wins rule for a single bot’s group.  The method
     * returns `true` for ``allow`` or for paths that match no rule (default allow).
     *
     * @param string $robots_txt The retrieved robots.txt contents.
     * @param string $agent_key The internal identifier for the bot.
     * @param string $path The requested URL path (starting with “/”).
     * @return bool True when crawling is permitted, false when disallowed.
     */
    private function robots_txt_allows(string $robots_txt, string $agent_key, string $path): bool {
        $group = $this->select_robots_group_for_agent( $robots_txt, $agent_key );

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
     * Public API that reports the allow/blocked status for a bot and a specific path.
     *
     * The method first checks whether the site globally discourages crawlers (`blog_public=0`).
     * If not, it loads the robots.txt, selects the appropriate group, and evaluates
     * the path.  A detailed diagnostic array (group name, rule used) is returned
     * alongside the status.  When a global block applies, the status is `blocked`
     * with a specific reason.
     *
     * @param string $agent_key The bot’s internal key (e.g. 'googlebot_desktop').
     * @param string $path Path fragment (starting with “/”) to test.
     * @param array|null $diag Optional reference parameter that receives diagnostics about
     *                         the matching group and rule; can be omitted if not needed.
     * @return array{state:string,reason:string}<p>Possible `state` values: `allowed`, `blocked`, `unknown`.</p>
     */
    public function robots_status_for_agent_path( $agent_key, $path, &$diag = null ) {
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
            $g = $this->select_robots_group_for_agent( $robots, $agent_key );
            $diag['group'] = $g['agents'][0] ?? '(none)';
            $diag['rule']  = '(longest path)';
        }
        return $allowed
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
     * @param array{state:string,reason:string} $status Returned from {@see robots_status_for_agent_path()}.
     * @param array{group:string,rule:string} $diag Diagnostics array for detail output.
     * @return string Safe HTML for the badge + details element.
     */
    private function render_status_badge_expandable( $status, $diag ) {
        $state  = isset( $status['state'] ) ? $status['state'] : 'unknown';
        $reason = isset( $status['reason'] ) ? $status['reason'] : '';
        $badge  = '';
        if ( 'allowed' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#e6ffed;color:#04642d;">' . esc_html__( '&#10003; Allowed', 'crawler-record' ) . '</span>';
        } elseif ( 'blocked' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#ffecec;"><a href="' . esc_url(home_url('/robots.txt')) . '" style="text-decoration:underline;color:#8a1f11" target="_blank">' . esc_html__( '&#10007; Blocked', 'crawler-record' ) . '</a></span>';
        } elseif ( 'info' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#f1f1f1;color:#555;">' . esc_html__( 'N/A', 'crawler-record' ) . '</span>';

            $phrase = __( 'this user-triggered agent', 'crawler-record' );
            $linked_phrase = '<a href="' . esc_url( 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-user-triggered-fetchers#google-agent' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $phrase ) . '</a>';
            $linked_reason = str_replace( $phrase, $linked_phrase, esc_html( $reason ) );

            return $badge . ' <span style="margin-left:6px;">' . wp_kses( $linked_reason, [ 'a' => [ 'href' => [], 'target' => [], 'rel' => [] ], 'span' => [ 'style' => [] ] ] ) . '</span>';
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
     * Formats a UNIX timestamp (with microseconds) into a human‑readable “time‑ago” string
     * plus the exact date/time in the site’s configured timezone.
     *
     * The output is safe for HTML rendering and is not localized beyond what
     * WordPress’ `human_time_diff()` and `wp_date()` provide.
     *
     * @param float $ts Timestamp value returned by `microtime(true)`.
     * @return string The formatted cell content; if $ts is falsy, “Not Yet” is returned.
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
     * Builds the display string used in admin‑bar nodes.
     *
     * It shows the label, the relative “time‑ago” string, and the absolute timestamp
     * (with microseconds).  If no timestamp is available, “Not Yet” is used.
     *
     * @param string $label Human‑readable name of the agent.
     * @param float $ts Timestamp value or 0 for “Not Yet”.
     * @param string $suffix Optional suffix string to append after the label.
     * @return string The formatted admin‑bar line.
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
     * Formats the “last page” cell of the admin dashboard table.
     *
     * Accepts either a post ID or a raw URL string.  The output is a clickable link
     * that opens the page in a new tab.  Empty or missing values become a dash.
     *
     * @param array{ts:float,type:string,post_id:int,url:string,ua:string} $latest Data from {@see compute_agent_latest()}.
     * @return string The safe HTML for the link or a dash.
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
     * Returns the current site time in the configured timezone, formatted with the given mask.
     *
     * Wrapper around `wp_date()` (WordPress 5.5+) and falls back to
     * `date_i18n()` on older cores.  The function takes a UNIX timestamp
     * (seconds since the epoch) and a PHP date format string.
     *
     * @param int $sec Unix timestamp in seconds.
     * @param string $format PHP date format mask.
     * @return string Formatted date/time string.
     */
    private function format_site_tz( $sec, $format ) {
        if ( function_exists( 'wp_date' ) ) {
            return wp_date( $format, $sec );
        }
        return date_i18n( $format, $sec, true );
    }

    /**
     * Computes the most recent event for a given bot across the entire site.
     *
     * The algorithm inspects:
     *   1. The post‑meta value of the last seen timestamp and associated UA for the last post that bot hit.
     *   2. The `dzcr_latest_url_{$key}` option that records the most recently accessed URL.
     *   3. Falls back to a default empty result if nothing is found.
     *
     * The function returns the candidate that has the greatest timestamp, together with
     * the type (“post” or “url”) and details of the location.
     *
     * @param string $key Internal bot identifier.
     * @return array{ts:float,type:string,post_id:int,url:string,ua:string} The best match.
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
     * Adds “Settings” and “Documentation” links to the plugin’s row in the admin‑plugins page.
     *
     * The links open in the same window and in a new tab, respectively.
     *
     * @param array<string,string> $links Array of existing action links.
     * @return array<string,string> The extended links array.
     */
    public function plugin_action_links( $links ) {
        $settings_url = admin_url( 'admin.php?page=' . DZCR_ADMIN_SLUG );
        $docs_url     = 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/';

        $links[] = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'crawler-record' ) . '</a>';
        $links[] = '<a href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'crawler-record' ) . '</a>';

        return $links;
    }
}

new dzcr_Crawler_Record();
