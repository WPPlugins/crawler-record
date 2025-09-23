<?php
/**
 * Plugin Name: Crawler Record
 * Plugin URI:  https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/
 * Description: Are the most common search and chat (AI/LLM) bots able to access the pages on your website? Crawler Record can tell you the last time each of the most common search/chat bots visited —and which pages at which they looked. 
 * Version:     0.6.0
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

define( 'CRAWLER_RECORD_VERSION', '0.6.0' );

class Crawler_Record {

    /**
     * Relaxed default grouped user agents.
     * Notes:
     * - Regex patterns are hash-delimited with 'i' (case-insensitive).
     * - Mobile heuristics rely on presence of 'Mobile' or 'Android' tokens.
     */
    private $default_agent_groups = [
        'Google' => [
            'doc'   => 'https://developers.google.com/search/docs/crawling-indexing/google-common-crawlers#googlebot',
            'items' => [
                // Smartphone (Chromium): must include Googlebot + Chrome + Safari + Mobile + Android
                'googlebot_smartphone' => [
                    'label'   => 'Googlebot Smartphone',
                    'pattern' => '#^(?=.*\bGooglebot/\d+(?:\.\d+)?\b)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bMobile\b)(?=.*\bAndroid\b)[\s\S]*$#i',
                ],

                // Desktop (Chromium): must include Googlebot + AppleWebKit + Chrome + Safari, and NOT Mobile/Android
                'googlebot_desktop' => [
                    'label'   => 'Googlebot Desktop',
                    'pattern' => '#^(?=.*\bGooglebot/\d+(?:\.\d+)?\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?!.*\b(?:Mobile|Android)\b)[\s\S]*$#i',
                ],

                // Legacy (short): exact short form
                // e.g. "Googlebot/2.1 (+http://www.google.com/bot.html)"
                'googlebot_legacy' => [
                    'label'   => 'Googlebot Legacy',
                    'pattern' => '#^Googlebot/\d+(?:\.\d+)?\s*\(\+https?://www\.google\.com/bot\.html\)\s*$#i',
                ],

                // Legacy (Mozilla): exact Mozilla-compatible rare form (future-proof Mozilla/x.y)
                // e.g. "Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)"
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
                'DuckDuckGo Search' => [
                    'label'   => 'DuckDuckGo Search',
                    'pattern' => '#DuckDuckBot/\d+(?:\.\d+)?#i',
                ],
                'DuckDuckGo AI' => [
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


    /** caches */
    private $agents_effective_cache = null;
    private $agents_flat_cache      = null;

    /** option/meta prefixes */
    private $meta_prefix     = '_dzcr_last_seen_';
    private $site_prefix     = '_dzcr_site_last_';
    private $url_prefix      = '_dzcr_url_last_';
    private $lastpost_prefix = '_dzcr_last_post_';

    public function __construct() {
        add_action( 'template_redirect', [ $this, 'maybe_record_last_seen' ] );
        add_action( 'add_meta_boxes', [ $this, 'register_meta_box' ] );
        add_action( 'admin_bar_menu', [ $this, 'admin_bar_node' ], 100 );
        add_action( 'admin_menu', [ $this, 'register_admin_page' ] );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), [ $this, 'plugin_action_links' ] );
    }

    /* ---------- Agent groups ---------- */

    private function get_agent_groups() {
        if ( null !== $this->agents_effective_cache ) {
            return $this->agents_effective_cache;
        }
        $groups = apply_filters( 'dzcr_agent_groups', $this->default_agent_groups );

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

        $this->agents_effective_cache = $ordered;
        return $this->agents_effective_cache;
    }

    private function get_agents_flat() {
        if ( null !== $this->agents_flat_cache ) {
            return $this->agents_flat_cache;
        }
        $flat = [];
        foreach ( $this->get_agent_groups() as $wrap ) {
            foreach ( $wrap['items'] as $key => $def ) {
                $flat[ $key ] = (string) $def['pattern'];
            }
        }
        $this->agents_flat_cache = $flat;
        return $this->agents_flat_cache;
    }

    private function get_label_for_key( $key ) {
        foreach ( $this->get_agent_groups() as $wrap ) {
            if ( isset( $wrap['items'][ $key ]['label'] ) ) {
                return $wrap['items'][ $key ]['label'];
            }
        }
        return $key;
    }

    /* ---------- URL helper ---------- */

    private function current_url() {
        if ( is_admin() ) {
            return '';
        }
        if ( ! isset( $_SERVER['HTTP_HOST'], $_SERVER['REQUEST_URI'] ) ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
            return '';
        }
        $scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'] ) ? 'https' : 'http'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
        $host   = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $uri    = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash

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

    /* ---------- Recording ---------- */

    public function maybe_record_last_seen() {
        if ( is_preview() || is_feed() ) return;
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) return;
        if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) return;

        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        if ( 'GET' !== $method && 'HEAD' !== $method ) return;

        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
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
                $meta_key  = $this->meta_prefix . $key;
                $transient = 'dzcr_seen_' . $key . '_' . $post_id;
                if ( ! $throttle || ! get_transient( $transient ) ) {
                    update_post_meta( $post_id, $meta_key, (string) $now );
                    update_post_meta( $post_id, '_dzcr_lastua_' . $key, $ua ); // store last UA for this post+agent
                    update_option( $this->lastpost_prefix . $key, (int) $post_id, false );
                    if ( $throttle ) {
                        set_transient( $transient, 1, $throttle );
                    }
                }
            }

            // Per URL
            if ( $urlhash ) {
                $opt_key     = $this->url_prefix . $key . '_' . $urlhash;
                $opt_url_key = $this->url_prefix . $key . '_url_' . $urlhash;
                $opt_ua_key  = $this->url_prefix . $key . '_ua_'  . $urlhash; // store last UA for this URL+agent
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
            $site_key = $this->site_prefix . $key;
            $prev     = (float) get_option( $site_key, 0 );
            if ( $now > $prev ) {
                update_option( $site_key, (string) $now, false );
                update_option( '_dzcr_lastua_' . $key, $ua, false ); // store last UA sitewide for this agent
            }
        }
    }

    /** Strict safe UA matcher: only '#...#i' regex or literal exact; no bogus modifier checks. */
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

    /* ---------- Meta box (per post) ---------- */

    public function register_meta_box() {
        add_meta_box(
            'dzcr_last_seen_box',
            __( 'Crawler Record', 'crawler-record' ),
            [ $this, 'render_meta_box' ],
            null,
            'normal',
            'high'
        );
    }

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
                __( 'The site is set to <strong>Discourage search engines from indexing this site</strong>. You can change this in <a href="%s">Settings → Reading</a>.', 'crawler-record' ),
                esc_url( $settings_url )
            );
            echo '<p>' . wp_kses( $msg, [ 'strong' => [], 'a' => [ 'href' => [] ] ] ) . '</p></div>';
        }

        $permalink = get_permalink( $post );
        $parts     = wp_parse_url( $permalink );
        $path      = ( isset( $parts['path'] ) && '' !== $parts['path'] ) ? $parts['path'] : '/';

        $rows = [];
        foreach ( $this->get_agents_flat() as $key => $_ ) {
            $ts      = (float) get_post_meta( $post->ID, $this->meta_prefix . $key, true );
            $last_ua = (string) get_post_meta( $post->ID, '_dzcr_lastua_' . $key, true );

            $diag   = [ 'group' => '—', 'rule' => '—' ];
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
                . ( $row['ua'] ? '<code style="display:block;white-space:normal;word-break:break-all;margin-top:4px;">' . esc_html( $row['ua'] ) . '</code>' : '<em>—</em>' )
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


    /* ---------- Admin bar (front-end only) ---------- */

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

        // Children (groups & agents) — unchanged from your current implementation.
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
                        $ts = get_post_meta( $context['post_id'], $this->meta_prefix . $key, true );
                    } elseif ( isset( $context['type'] ) && 'url' === $context['type'] ) {
                        $hash = md5( $context['url'] );
                        $ts   = (float) get_option( $this->url_prefix . $key . '_' . $hash, 0 );
                    } else {
                        $ts = (float) get_option( $this->site_prefix . $key, 0 );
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

    /* ---------- Admin page ---------- */

    public function register_admin_page() {
        add_menu_page(
            __( 'Crawler Record', 'crawler-record' ),
            __( 'Crawler Record', 'crawler-record' ),
            'manage_options',
            'cls-crawler-record',
            [ $this, 'render_admin_page' ],
            'dashicons-search',
            80
        );
    }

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
                __( 'The site is set to <strong>Discourage search engines from indexing this site</strong>. You can change this in <a href="%s">Settings → Reading</a>.', 'crawler-record' ),
                esc_url( $settings_url )
            );
            echo '<p>' . wp_kses( $msg, [ 'strong' => [], 'a' => [ 'href' => [] ] ] ) . '</p></div>';
        }

        $home_path = apply_filters( 'dzcr_admin_home_path', '/' );

        echo '<p style="margin-top:10px;">' . esc_html__( 'Shows each tracked user agent, the most recent time it accessed the site, and the last page it accessed. Robots status evaluates the configured home path against robots.txt. Click “Last UA string” to view the exact user-agent of the latest hit for that agent.', 'crawler-record' ) . '</p>';
        echo '<p style="margin-top:10px;">' . esc_html__( 'PLEASE NOTE: this only shows information from the time you install the plugin going forward, but not historical data. Consequently it can take days or weeks to see data from each user agent in this report- depending upon the popularity of your website.', 'crawler-record' ) . '</p>';
        echo '<p style="margin-top:10px;">' . sprintf(
            /* translators: %s: URL to explanation of the plugun on the developer's website. */
            esc_html__( 'Learn %s.', 'crawler-record' ),
            '<a href="' . esc_url( 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/' ) . '" target="_blank"><strong>' . esc_html__( 'how to use this plugin', 'crawler-record' ) . '</strong></a>'
        ) . '</p>';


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

                $diag   = [ 'group' => '—', 'rule' => '—' ];
                $status = $discouraged
                    ? $this->forced_block_status()
                    : $this->robots_status_for_agent_path( $key, $home_path, $diag );

                $show_last_fields_as_na = ( 'google_extended' === $key );

                // Agent cell (expandable UA string unless NA)
                $ua_label   = '<strong>' . esc_html( $label ) . '</strong>';
                $ua_details = $show_last_fields_as_na ? '' : (
                    '<details style="margin-top:6px;"><summary>' . esc_html__( 'Last UA string', 'crawler-record' ) . '</summary>'
                    . ( ! empty( $latest['ua'] ) ? '<code style="display:block;white-space:normal;word-break:break-all;margin-top:4px;">' . esc_html( $latest['ua'] ) . '</code>' : '<em>—</em>' )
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

    /* ---------- Robots & diagnostics ---------- */

    private function is_site_discouraged() {
        return '0' === (string) get_option( 'blog_public' );
    }

    private function forced_block_status() {
        return [
            'state'  => 'blocked',
            'reason' => __( 'Blocked by WordPress “Discourage search engines” setting', 'crawler-record' ),
        ];
    }

    private function hint_ua_for_key( $key ) {
        // Only used for robots group matching (doesn't affect storage).
        switch ( $key ) {
            case 'googlebot_smartphone': return 'Mozilla/5.0 (Linux; Android 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
            case 'googlebot_desktop':    return 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Googlebot/2.1; +http://www.google.com/bot.html) Chrome/120.0.0.0 Safari/537.36';
            case 'bingbot_mobile':       return 'Mozilla/5.0 (Linux; Android 10) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120 Mobile Safari/537.36 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)';
            case 'bingbot_desktop':      return 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm) Chrome/120.0.0.0 Safari/537.36';
            case 'openai_oai_searchbot': return 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)';
            case 'openai_chatgpt_user':  return 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot';
            case 'openai_gptbot':        return 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.1; +https://openai.com/gptbot';
            case 'claude_bot':           return 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)';
            case 'claude_user':          return 'Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)';
            case 'claude_searchbot':     return 'Mozilla/5.0 (compatible; Claude-SearchBot/1.0; +searchbot@anthropic.com)';
            case 'perplexity_bot':       return 'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)';
            case 'perplexity_user':      return 'Mozilla/5.0 (compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)';
            case 'duckduckgo_search':    return 'DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)';
            case 'duckduckgo_ai':        return 'Mozilla/5.0 (compatible; DuckAssistBot/1.0; +http://www.duckduckgo.com/bot.html)';
            case 'googlebot_legacy':     return 'Googlebot/2.1 (+http://www.google.com/bot.html)';
            case 'googlebot_legacy_mozilla': return 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
            case 'bing_search_chat':     return 'Mozilla/5.0 (compatible; BingBot/1.0; +http://www.bing.com/bot.html)';
            case 'google_extended':      return 'Mozilla/5.0 (compatible; Google-Extended/1.0; +http://www.google.com/bot.html)';
            case 'dizzysoft':            return 'dizzysoft/1.0';
        }
        return 'Mozilla/5.0 (compatible; GenericBot/1.0; +http://example.com/bot.html)';
    }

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
     * Parse/evaluate robots.txt for a UA and path.
     * Returns ['allowed'=>bool,'explain'=>string,'group'=>string,'rule'=>string]
     * Limitation: wildcard '*' and '$' are not interpreted; prefix matching only.
     */
    private function robots_txt_allows( $robots_body, $ua_string, $path ) {
        $path = (string) $path;
        if ( '' === $path || '/' !== $path[0] ) $path = '/' . ltrim( $path, '/' );

        $lines  = preg_split( '/\r\n|\r|\n/', (string) $robots_body );
        $groups = [];
        $current = [ 'ua' => [], 'allow' => [], 'disallow' => [] ];
        foreach ( $lines as $raw ) {
            $line = trim( preg_replace( '~#.*$~', '', $raw ) );
            if ( '' === $line ) continue;
            $parts = explode( ':', $line, 2 );
            if ( 2 !== count( $parts ) ) continue;
            $field = strtolower( trim( $parts[0] ) );
            $value = trim( $parts[1] );
            if ( 'user-agent' === $field ) {
                if ( ! empty( $current['ua'] ) || ! empty( $current['allow'] ) || ! empty( $current['disallow'] ) ) {
                    $groups[] = $current;
                }
                $current = [ 'ua' => [ strtolower( $value ) ], 'allow' => [], 'disallow' => [] ];
            } elseif ( 'allow' === $field || 'disallow' === $field ) {
                if ( empty( $current['ua'] ) ) {
                    $current = [ 'ua' => [ '*' ], 'allow' => [], 'disallow' => [] ];
                }
                $current[ $field ][] = $value;
            }
        }
        if ( ! empty( $current['ua'] ) || ! empty( $current['allow'] ) || ! empty( $current['disallow'] ) ) {
            $groups[] = $current;
        }

        // best UA group (longest token contained)
        $ua_lc = strtolower( $ua_string );
        $best = null; $best_score = -1; $best_token = '*';
        foreach ( $groups as $g ) {
            foreach ( $g['ua'] as $token ) {
                $token = trim( $token );
                if ( '*' === $token ) {
                    if ( null === $best ) { $best = $g; $best_score = 0; $best_token = '*'; }
                } elseif ( '' !== $token && false !== strpos( $ua_lc, $token ) ) {
                    $score = strlen( $token );
                    if ( $score > $best_score ) { $best = $g; $best_score = $score; $best_token = $token; }
                }
            }
        }
        if ( null === $best ) {
            return [ 'allowed' => true, 'explain' => 'no matching group', 'group' => '(none)', 'rule' => '(none)' ];
        }

        $decisions = [];
        foreach ( [ 'disallow' => false, 'allow' => true ] as $key => $allow_val ) {
            foreach ( $best[ $key ] as $rule ) {
                $rule = trim( $rule );
                if ( '' === $rule ) continue;
                if ( '/' === $rule || 0 === strpos( $path, $rule ) ) {
                    $decisions[] = [
                        'len'   => strlen( $rule ),
                        'allow' => $allow_val,
                        'why'   => ucfirst( $key ) . ' ' . $rule,
                        'rule'  => $rule,
                    ];
                }
            }
        }
        if ( empty( $decisions ) ) {
            return [ 'allowed' => true, 'explain' => 'robots.txt allows by default', 'group' => $best_token, 'rule' => '(default allow)' ];
        }
        usort( $decisions, function( $a, $b ) {
            if ( $a['len'] === $b['len'] ) return ( $a['allow'] === $b['allow'] ) ? 0 : ( $a['allow'] ? -1 : 1 );
            return ( $a['len'] > $b['len'] ) ? -1 : 1;
        });
        $top = $decisions[0];
        return [
            'allowed' => (bool) $top['allow'],
            'explain' => 'robots.txt ' . $top['why'],
            'group'   => $best_token,
            'rule'    => $top['rule'],
        ];
    }

    private function robots_status_for_agent_path( $agent_key, $path, &$diag = null ) {
        if ( $this->is_site_discouraged() ) {
            if ( is_array( $diag ) ) { $diag['group'] = 'blog_public=0'; $diag['rule'] = 'global block'; }
            return $this->forced_block_status();
        }
        $ua         = $this->hint_ua_for_key( $agent_key );
        $robots_txt = $this->get_local_robots_txt();

        if ( null === $robots_txt ) {
            if ( is_array( $diag ) ) { $diag['group'] = '(none)'; $diag['rule'] = 'robots unavailable'; }
            return [ 'state' => 'unknown', 'reason' => __( 'Could not generate robots.txt locally', 'crawler-record' ) ];
        }

        $eval = $this->robots_txt_allows( $robots_txt, $ua, $path );
        if ( ! isset( $eval['allowed'] ) ) {
            if ( is_array( $diag ) ) { $diag['group'] = '(parse error)'; $diag['rule'] = 'n/a'; }
            return [ 'state' => 'unknown', 'reason' => __( 'Parse error', 'crawler-record' ) ];
        }
        if ( is_array( $diag ) ) { $diag['group'] = $eval['group']; $diag['rule'] = $eval['rule']; }

        if ( $eval['allowed'] ) return [ 'state' => 'allowed', 'reason' => $eval['explain'] ];
        return [ 'state' => 'blocked', 'reason' => $eval['explain'] ];
    }

    /* ---------- UI helpers ---------- */

    private function render_status_badge_expandable( $status, $diag ) {
        $state  = isset( $status['state'] ) ? $status['state'] : 'unknown';
        $reason = isset( $status['reason'] ) ? $status['reason'] : '';
        $badge  = '';
        if ( 'allowed' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#e6ffed;color:#04642d;">' . esc_html__( '✅ Allowed', 'crawler-record' ) . '</span>';
        } elseif ( 'blocked' === $state ) {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#ffecec;color:#8a1f11;">' . esc_html__( '⛔ Blocked', 'crawler-record' ) . '</span>';
        } else {
            $badge = '<span style="display:inline-block;padding:2px 6px;border-radius:4px;background:#f1f1f1;color:#555;">' . esc_html__( '❓ Unknown', 'crawler-record' ) . '</span>';
        }
        $group_l = esc_html__( 'Matched group', 'crawler-record' );
        $rule_l  = esc_html__( 'Rule', 'crawler-record' );
        $details = '<details style="margin-top:6px;"><summary>' . ( $reason ? esc_html( $reason ) : esc_html__( 'Details', 'crawler-record' ) ) . '</summary>'
            . '<div style="padding:6px 0;">'
            . '<div><strong>' . esc_html( $group_l ) . ':</strong> ' . esc_html( isset( $diag['group'] ) ? $diag['group'] : '—' ) . '</div>'
            . '<div><strong>' . esc_html( $rule_l ) . ':</strong> '  . esc_html( isset( $diag['rule'] )  ? $diag['rule']  : '—' ) . '</div>'
            . '</div></details>';

        return $badge . ' ' . $details;
    }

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

    private function format_admin_bar_line( $label, $ts, $suffix = '' ) {
        $label_html = esc_html( $label ) . ( $suffix ? ' ' . esc_html( $suffix ) : '' );
        if ( $ts ) {
            $f     = (float) $ts;
            $sec   = (int) floor( $f );
            $micro = sprintf( '%06d', (int) round( ( $f - $sec ) * 1000000 ) );
            $human  = human_time_diff( $sec, time() ) . ' ' . __( 'ago', 'crawler-record' );
            $format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
            $local  = $this->format_site_tz( $sec, $format );
            return $label_html . ' — ' . esc_html( $human ) . ' (' . esc_html( $local ) . '.' . esc_html( $micro ) . ')';
        }
        return $label_html . ' — ' . esc_html__( 'Not Yet', 'crawler-record' );
    }

    private function format_context_cell_url_only( $latest ) {
        if ( empty( $latest['ts'] ) ) {
            return '<em>—</em>';
        }
        if ( 'post' === $latest['type'] && $latest['post_id'] ) {
            $url = get_permalink( $latest['post_id'] );
            return '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>';
        }
        if ( 'url' === $latest['type'] && ! empty( $latest['url'] ) ) {
            $u = $latest['url'];
            return '<a href="' . esc_url( $u ) . '">' . esc_html( $u ) . '</a>';
        }
        return '<em>—</em>';
    }

    private function format_site_tz( $sec, $format ) {
        if ( function_exists( 'wp_date' ) ) {
            return wp_date( $format, $sec );
        }
        return date_i18n( $format, $sec, true );
    }

    /**
     * Compute latest access for an agent.
     * Returns ['ts','type','post_id','url','ua'].
     */
    private function compute_agent_latest( $key ) {
        global $wpdb;

        $best = [ 'ts' => 0.0, 'type' => 'none', 'post_id' => 0, 'url' => '', 'ua' => '' ];

        // 1) Fast path: last post id (complete data via post meta)
        $last_pid = (int) get_option( $this->lastpost_prefix . $key, 0 );
        if ( $last_pid ) {
            $ts = (float) get_post_meta( $last_pid, $this->meta_prefix . $key, true );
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

        // 2) Latest URL hit via options (must have matching _url_ and _ua_ values)
        $cache_key  = 'dzcr_latest_url_' . $key;
        $latest_url = wp_cache_get( $cache_key, 'dzcr' );

        if ( false === $latest_url ) {
            $prefix        = $this->url_prefix . $key . '_';
            $like_ts       = $wpdb->esc_like( $prefix ) . '%';
            $like_excl_url = $wpdb->esc_like( $prefix . 'url_' ) . '%';
            $like_excl_ua  = $wpdb->esc_like( $prefix . 'ua_' ) . '%';

            // Only pick timestamp rows (exclude *_url_* and *_ua_*)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT option_name, option_value
                       FROM {$wpdb->options}
                      WHERE option_name LIKE %s
                        AND option_name NOT LIKE %s
                        AND option_name NOT LIKE %s
                   ORDER BY (option_value+0) DESC
                      LIMIT 1",
                    $like_ts,
                    $like_excl_url,
                    $like_excl_ua
                )
            );

            $latest_url = [ 'ts' => 0.0, 'url' => '', 'ua' => '' ];
            if ( $row && isset( $row->option_name, $row->option_value ) ) {
                $ts   = (float) $row->option_value;
                $hash = substr( $row->option_name, strlen( $prefix ) );

                // Resolve companions
                $url_opt = $this->url_prefix . $key . '_url_' . $hash;
                $ua_opt  = $this->url_prefix . $key . '_ua_'  . $hash;
                $url     = (string) get_option( $url_opt, '' );
                $ua_val  = (string) get_option( $ua_opt, '' );

                // Accept only if URL exists; otherwise ignore this timestamp-only row
                if ( '' !== $url ) {
                    $latest_url = [ 'ts' => $ts, 'url' => $url, 'ua' => $ua_val ];
                }
            }

            wp_cache_set( $cache_key, $latest_url, 'dzcr', MINUTE_IN_SECONDS );
        }

        // Prefer the URL candidate only if it’s complete and newer
        if ( ! empty( $latest_url['url'] ) && $latest_url['ts'] > $best['ts'] ) {
            $best = [
                'ts'      => (float) $latest_url['ts'],
                'type'    => 'url',
                'post_id' => 0,
                'url'     => (string) $latest_url['url'],
                'ua'      => (string) $latest_url['ua'],
            ];
        }

        return $best;
    }

    /* ---------- Plugins list link ---------- */

    public function plugin_action_links( $links ) {
        $settings_url = admin_url( 'admin.php?page=cls-crawler-record' );
        $docs_url     = 'https://www.dizzysoft.com/crawler-record-plugin-for-wordpress/';

        $links[] = '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'crawler-record' ) . '</a>';
        $links[] = '<a href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'crawler-record' ) . '</a>';

        return $links;
    }
}

new Crawler_Record();
