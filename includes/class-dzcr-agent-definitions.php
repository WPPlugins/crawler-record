<?php
/**
 * Built-in crawler definitions.
 *
 * @package CrawlerRecord
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'DZCR_Agent_Definitions', false ) ) {
	/**
	 * Provides the plugin's built-in crawler catalog as declarative data.
	 *
	 * Definitions contain display metadata, robots.txt tokens, crawler purpose, and
	 * bounded user-agent matchers. DZCR_Agent_Registry validates and filters this tree
	 * before tracking or presentation uses it.
	 *
	 * @since 1.0.0
	 */
	final class DZCR_Agent_Definitions {
		/**
		 * Returns crawler definitions grouped by service provider for display ordering.
		 *
		 * @since 1.0.0
		 *
		 * @return array<string,array<string,mixed>> Bundled crawler family tree.
		 */
		public static function groups() {
			return [
		'Google' => [
            'doc'   => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-common-crawlers#googlebot',
            'items' => [

                // The smartphone definition requires Android and Mobile Chromium markers
                // together with Google's explicit crawler identity.
				'googlebot_smartphone' => [
					'label'   => 'Googlebot Smartphone',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Google uses this smartphone crawler for Search and related features. Crawled content may also support generative AI search and model training, subject to publisher controls.', 'crawler-record' ),
					'robots_tokens' => [ 'Googlebot' ],
                    'pattern' => '#^(?=.*\bAndroid\b)(?=.*\bMobile\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Googlebot/\d+(?:\.\d+)*;)(?!.*\bGoogle-Agent\b)[\s\S]*$#i',
                ],

                // The desktop definition requires Chromium markers and excludes mobile shapes.
				'googlebot_desktop' => [
					'label'   => 'Googlebot Desktop',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Google uses this desktop crawler for Search and related features. Crawled content may also support generative AI search and model training, subject to publisher controls.', 'crawler-record' ),
					'robots_tokens' => [ 'Googlebot' ],
                    'pattern' => '#^(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Googlebot/\d+(?:\.\d+)*;)(?!.*\bAndroid\b)(?!.*\bMobile\b)(?!.*\bGoogle-Agent\b)[\s\S]*$#i',
                ],

				// Google documents these two non-Chromium strings together as rare Googlebot forms.
				'googlebot_rare' => [
					'label'   => 'Googlebot Rare',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Google documents two rarely used Googlebot forms without the current Chromium browser wrapper. Their crawled content may also support generative AI search and model training, subject to publisher controls.', 'crawler-record' ),
					'robots_tokens' => [ 'Googlebot' ],
					'pattern' => '#^(?:Googlebot/\d+(?:\.\d+)*\s*\(\+https?://www\.google\.com/bot\.html\)|Mozilla/\d+(?:\.\d+)*\s*\(compatible;\s*Googlebot/\d+(?:\.\d+)*;\s*\+https?://www\.google\.com/bot\.html\))\s*$#i',
				],

                // The mobile Google-Agent form requires its documented identity and browser shape.
				'google_agent_mobile' => [
					'label'   => 'Google-Agent Mobile',
					'categories' => [ __( 'User-triggered', 'crawler-record' ) ],
					'description' => __( 'Google-hosted agents use this mobile user-agent to navigate the web and perform actions requested by a user. It is user-triggered rather than an automatic Google Search indexing crawler.', 'crawler-record' ),
					'doc'     => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-user-triggered-fetchers#google-agent',
					'robots_tokens' => [ 'Google-Agent' ],
					'type'    => 'user-triggered',
                    'pattern' => '#^(?=.*\bAndroid\b)(?=.*\bMobile\b)(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Google-Agent;\s*\+https?://developers\.google\.com/crawling/docs/crawlers-fetchers/google-agent\))(?!.*\bGooglebot(?:/\d+(?:\.\d+)?)?\b)[\s\S]*$#i',
                ],

                // The desktop Google-Agent form requires its documented identity and excludes mobile markers.
				'google_agent_desktop' => [
					'label'   => 'Google-Agent Desktop',
					'categories' => [ __( 'User-triggered', 'crawler-record' ) ],
					'description' => __( 'Google-hosted agents use this desktop user-agent to navigate the web and perform actions requested by a user. It is user-triggered rather than an automatic Google Search indexing crawler.', 'crawler-record' ),
					'doc'     => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-user-triggered-fetchers#google-agent',
					'robots_tokens' => [ 'Google-Agent' ],
					'type'    => 'user-triggered',
                    'pattern' => '#^(?=.*\bAppleWebKit/\d)(?=.*\bChrome/\d)(?=.*\bSafari/\d)(?=.*\bcompatible;\s*Google-Agent;\s*\+https?://developers\.google\.com/crawling/docs/crawlers-fetchers/google-agent\))(?!.*\bAndroid\b)(?!.*\bMobile\b)(?!.*\bGooglebot(?:/\d+(?:\.\d+)?)?\b)[\s\S]*$#i',
                ],

                // Google-Extended is a robots.txt control token, not an HTTP user agent.
				'google_extended' => [
					'label'   => 'Google-Extended (AI)',
					'categories' => [ __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ), __( 'Robots-only', 'crawler-record' ) ],
					'description' => __( 'Google-Extended is a robots.txt control token, not a page-fetching crawler. Publishers use it to manage whether Google-crawled content may support Gemini model training and grounding without affecting Google Search inclusion.', 'crawler-record' ),
					'doc'     => 'https://developers.google.com/crawling/docs/crawlers-fetchers/google-common-crawlers#google-extended',
					'robots_tokens' => [ 'Google-Extended' ],
					'type'    => 'robots-only',
                    'pattern' => '#(?!)#',
                ],
            ],
        ],

		'Bing' => [
            'doc'   => 'https://www.bing.com/webmasters/help/which-crawlers-does-bing-use-8c184ec0',
            'items' => [
				// Microsoft documents several browser-shaped strings for one Bingbot identity.
				'bingbot' => [
					'label'   => 'Bingbot',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Microsoft uses Bingbot to collect content for traditional search, AI grounding, and potential generative-AI training. Bing documents browser-shaped and shorter forms for this identity.', 'crawler-record' ),
					'robots_tokens' => [ 'bingbot' ],
					'pattern' => '#^(?=.*(?<![A-Za-z0-9_-])bingbot/\d+(?:\.\d+)*(?![A-Za-z0-9_.-]))(?=.*\+https?://www\.bing\.com/bingbot\.htm(?:[\s)]|$))[\s\S]*$#i',
                ],

            ],
        ],

		'ChatGPT (OpenAI)' => [
			'doc'   => 'https://developers.openai.com/api/docs/bots',
            'items' => [
				'openai_oai_searchbot' => [
					'label'   => 'OAI-SearchBot',
					'categories' => [ __( 'AI search', 'crawler-record' ) ],
					'description' => __( 'OpenAI uses OAI-SearchBot to discover and surface websites in ChatGPT search results. When both OAI-SearchBot and GPTBot are allowed, OpenAI may use the results of one crawl for both search and model training.', 'crawler-record' ),
					'doc'     => 'https://developers.openai.com/api/docs/bots#oai-searchbot',
					'robots_tokens' => [ 'OAI-SearchBot' ],
                    'pattern' => '#^(?=.*(?:^|[;\s])OAI-SearchBot/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://openai\.com/searchbot(?:\s|$))[\s\S]*$#i',
                ],
				'openai_chatgpt_user' => [
					'label'   => 'ChatGPT-User',
					'categories' => [ __( 'User-triggered', 'crawler-record' ) ],
					'description' => __( 'OpenAI uses ChatGPT-User when a person’s action in ChatGPT or a custom GPT causes a page to be fetched. It is not an automatic web crawler and does not control inclusion in ChatGPT search.', 'crawler-record' ),
					'doc'     => 'https://developers.openai.com/api/docs/bots#chatgpt-user',
					'robots_tokens' => [ 'ChatGPT-User' ],
					'type'    => 'user-triggered',
                    'pattern' => '#^(?=.*(?:^|[;\s])ChatGPT-User/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://openai\.com/bot(?:\s|$))[\s\S]*$#i',
                ],
				'openai_gptbot' => [
					'label'   => 'GPTBot',
					'categories' => [ __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'OpenAI uses GPTBot to crawl content that may help make its generative AI foundation models more useful and safe. When both GPTBot and OAI-SearchBot are allowed, OpenAI may use the results of one crawl for both training and search.', 'crawler-record' ),
					'doc'     => 'https://developers.openai.com/api/docs/bots#gptbot',
					'robots_tokens' => [ 'GPTBot' ],
                    'pattern' => '#^(?=.*(?:^|[;\s])GPTBot/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://openai\.com/gptbot(?:\s|$))[\s\S]*$#i',
                ],
            ],
        ],

		'Claude (Anthropic)' => [
			'doc'   => 'https://support.claude.com/en/articles/8896518-does-anthropic-crawl-data-from-the-web-and-how-can-site-owners-block-the-crawler',
            'items' => [
				'claude_bot' => [
					'label'   => 'ClaudeBot',
					'categories' => [ __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Anthropic uses ClaudeBot to collect web content that may contribute to improving the utility and safety of its generative AI models. It is distinct from Claude search indexing and user-requested page retrieval.', 'crawler-record' ),
					'robots_tokens' => [ 'ClaudeBot' ],
                    'pattern' => '#(?<![A-Za-z0-9_-])ClaudeBot(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_./-])#i',
                ],
				'claude_user' => [
					'label'   => 'Claude-User',
					'categories' => [ __( 'User-triggered', 'crawler-record' ) ],
					'description' => __( 'Anthropic uses Claude-User when an individual’s request causes Claude to access a website. It supports user-directed answers rather than model training or automatic search indexing.', 'crawler-record' ),
					'robots_tokens' => [ 'Claude-User' ],
					'type'    => 'user-triggered',
                    'pattern' => '#(?<![A-Za-z0-9_-])Claude-User(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_./-])#i',
                ],
				'claude_searchbot' => [
					'label'   => 'Claude-SearchBot',
					'categories' => [ __( 'AI search', 'crawler-record' ) ],
					'description' => __( 'Anthropic uses Claude-SearchBot to index and analyze web content so Claude’s search responses can be more relevant and accurate. It is separate from training-oriented ClaudeBot and user-triggered Claude-User.', 'crawler-record' ),
					'robots_tokens' => [ 'Claude-SearchBot' ],
                    'pattern' => '#(?<![A-Za-z0-9_-])Claude-SearchBot(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_./-])#i',
                ],
				'claude_agent' => [
					'label' => 'Claude-Agent',
					'categories' => [ __( 'User-triggered', 'crawler-record' ) ],
					'description' => __( 'Anthropic uses Claude-Agent for hosted browsers that navigate websites to carry out tasks requested by users. It is distinct from Claude-User and Anthropic’s automatic crawlers.', 'crawler-record' ),
					'doc' => 'https://support.claude.com/en/articles/18234133-how-do-anthropic-hosted-browsers-identify-themselves-when-they-browse-the-web-on-a-user-s-behalf',
					'robots_tokens' => [ 'Claude-Agent' ],
					'type' => 'user-triggered',
					'pattern' => '#(?<![A-Za-z0-9_-])Claude-Agent(?:/\d+(?:\.\d+)*)?(?![A-Za-z0-9_./-])#i',
				],
            ],
        ],

		'Perplexity' => [
			'doc'   => 'https://docs.perplexity.ai/docs/resources/perplexity-crawlers',
            'items' => [
				'perplexity_bot' => [
					'label'   => 'PerplexityBot',
					'categories' => [ __( 'AI search', 'crawler-record' ) ],
					'description' => __( 'Perplexity uses PerplexityBot to discover websites that can be surfaced and linked in its search results. It is not used to collect content for training AI foundation models.', 'crawler-record' ),
					'robots_tokens' => [ 'PerplexityBot' ],
                    'pattern' => '#^(?=.*(?:^|[;\s])PerplexityBot/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://perplexity\.ai/perplexitybot(?:\s|\)|$))[\s\S]*$#i',
                ],
				'perplexity_user' => [
					'label'   => 'Perplexity-User',
					'categories' => [ __( 'User-triggered', 'crawler-record' ) ],
					'description' => __( 'Perplexity uses this agent when a user’s question prompts a live page fetch for an accurate, linked answer. It is not an automatic search crawler or an AI model-training crawler.', 'crawler-record' ),
					'robots_tokens' => [ 'Perplexity-User' ],
					'type'    => 'user-triggered',
                    'pattern' => '#^(?=.*(?:^|[;\s])Perplexity-User/\d+(?:\.\d+)*(?:;|\s|$))(?=.*\+https://perplexity\.ai/perplexity-user(?:\s|\)|$))[\s\S]*$#i',
                ],
            ],
        ],

        'Meta' => [
            'doc'   => 'https://developers.facebook.com/documentation/sharing/webmasters/web-crawlers',
            'items' => [
				'meta_externalagent' => [
					'label'   => 'Meta-ExternalAgent',
					'categories' => [ __( 'Training & datasets', 'crawler-record' ), __( 'Product improvement', 'crawler-record' ) ],
					'description' => __( 'Meta uses this crawler to collect public web content for purposes that include training foundation AI models and improving products by indexing content directly. It is distinct from user-triggered fetching.', 'crawler-record' ),
					'robots_tokens' => [ 'meta-externalagent' ],
                    'pattern' => '#(?<![A-Za-z0-9_-])meta-externalagent/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
                ],
				'meta_externalfetcher' => [
					'label'   => 'Meta-ExternalFetcher',
					'categories' => [ __( 'User-triggered', 'crawler-record' ), __( 'Product improvement', 'crawler-record' ) ],
					'description' => __( 'Meta uses this agent to fetch an individual page at a user’s request and to support functions such as evaluating and improving agentic AI navigation. It is user-triggered rather than a continuous indexing or model-training crawler.', 'crawler-record' ),
					'robots_tokens' => [ 'meta-externalfetcher' ],
					'type'    => 'user-triggered',
                    'pattern' => '#(?<![A-Za-z0-9_-])meta-externalfetcher/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
                ],
				'meta_webindexer' => [
					'label'   => 'Meta-WebIndexer',
					'categories' => [ __( 'AI search', 'crawler-record' ) ],
					'description' => __( 'Meta uses this crawler to index public web content for search and discovery experiences in Meta products. Its search-indexing role is separate from AI training by Meta-ExternalAgent and user-requested fetching.', 'crawler-record' ),
					'robots_tokens' => [ 'Meta-WebIndexer' ],
                    'pattern' => '#(?<![A-Za-z0-9_-])meta-webindexer/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
                ],
            ],
        ],

        'Apple' => [
            'doc'   => 'https://support.apple.com/en-us/119829',
            'items' => [
				'applebot' => [
					'label'   => 'Applebot (combined)',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Earlier Applebot visits were recorded together before mobile and desktop activity was tracked separately. Applebot supports Apple search and may provide data for AI features and model development.', 'crawler-record' ),
					'robots_tokens' => [ 'Applebot' ],
					'fallback' => [ 'Googlebot' ],
					'pattern' => '#(?!)#',
                ],
				'applebot_mobile' => [
					'label' => 'Applebot Mobile',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Apple uses this mobile Applebot variant for search crawling. Crawled content may also support AI answers and Apple foundation model training.', 'crawler-record' ),
					'robots_tokens' => [ 'Applebot' ],
					'fallback' => [ 'Googlebot' ],
					'pattern' => '#^(?=.*(?:^|[;\s(])Applebot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://www\.apple\.com/go/applebot(?:\s|\)|$))(?=.*\bMobile/)[\s\S]*$#i',
				],
				'applebot_desktop' => [
					'label' => 'Applebot Desktop',
					'categories' => [ __( 'Traditional search', 'crawler-record' ), __( 'AI search', 'crawler-record' ), __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Apple uses this desktop Applebot variant for search crawling. Crawled content may also support AI answers and Apple foundation model training.', 'crawler-record' ),
					'robots_tokens' => [ 'Applebot' ],
					'fallback' => [ 'Googlebot' ],
					'pattern' => '#^(?=.*(?:^|[;\s(])Applebot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://www\.apple\.com/go/applebot(?:\s|\)|$))(?!.*\bMobile/)[\s\S]*$#i',
				],

                // Applebot-Extended is a robots.txt control token and does not request pages.
				'applebot_extended' => [
					'label'   => 'Applebot-Extended (AI)',
					'categories' => [ __( 'Training & datasets', 'crawler-record' ), __( 'Robots-only', 'crawler-record' ) ],
					'description' => __( 'Applebot-Extended is a robots.txt control token, not a page-fetching crawler. It lets publishers control whether Applebot-collected content may train Apple’s generative foundation models without removing that content from Apple search results.', 'crawler-record' ),
					'doc'     => 'https://support.apple.com/en-us/119829#applebot-extended',
					'robots_tokens' => [ 'Applebot-Extended' ],
					'type'    => 'robots-only',
                    'pattern' => '#(?!)#',
                ],
            ],
        ],

		'Amazon' => [
			'doc'   => 'https://developer.amazon.com/amazonbot',
			'items' => [
				'amazon_amazonbot' => [
					'label'          => 'Amazonbot',
					'categories'     => [ __( 'Training & datasets', 'crawler-record' ), __( 'Product improvement', 'crawler-record' ) ],
					'description'    => __( 'Amazon uses Amazonbot to improve its products and services, provide customers with more accurate information, and potentially train Amazon AI models. Its broad improvement role differs from Amazon’s search-only and user-triggered agents.', 'crawler-record' ),
					'robots_tokens' => [ 'Amazonbot' ],
					'pattern'        => '#(?<![A-Za-z0-9_-])Amazonbot/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
				],
				'amazon_searchbot' => [
					'label'          => 'Amzn-SearchBot',
					'categories'     => [ __( 'Traditional search', 'crawler-record' ) ],
					'description'    => __( 'Amazon uses Amzn-SearchBot to improve search experiences in products and services such as Alexa and make web content eligible to appear there. Amazon says it is not used for generative AI model training.', 'crawler-record' ),
					'robots_tokens' => [ 'Amzn-SearchBot' ],
					'pattern'        => '#(?<![A-Za-z0-9_-])Amzn-SearchBot/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
				],
				'amazon_user' => [
					'label'          => 'Amzn-User',
					'categories'     => [ __( 'User-triggered', 'crawler-record' ) ],
					'description'    => __( 'Amazon uses Amzn-User to fetch current web information for user-initiated actions, such as answering an Alexa question. It does not perform automatic crawling for generative AI model training.', 'crawler-record' ),
					'robots_tokens' => [ 'Amzn-User' ],
					'type'           => 'user-triggered',
					'pattern'        => '#(?<![A-Za-z0-9_-])Amzn-User/\d+(?:\.\d+)*(?![A-Za-z0-9_.-])#i',
				],
			],
		],

        'DuckDuckGo' => [
            'doc'   => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckduckbot',
            'items' => [
				'duckduckgo_search' => [
					'label'   => 'DuckDuckGo Search',
					'categories' => [ __( 'Traditional search', 'crawler-record' ) ],
					'description' => __( 'DuckDuckGo uses DuckDuckBot to build and maintain its own indexes in support of private search results. It is the general search crawler, distinct from the crawler dedicated to AI-assisted answers.', 'crawler-record' ),
					'doc'     => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckduckbot',
					'robots_tokens' => [ 'DuckDuckBot' ],
                    'pattern' => '#^(?=.*(?:^|[;\s(])DuckDuckBot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://duckduckgo\.com/duckduckbot\.html(?:\s|\)|$))[\s\S]*$#i',
                ],
				'duckduckgo_ai' => [
					'label'   => 'DuckAssistBot',
					'categories' => [ __( 'AI search', 'crawler-record' ) ],
					'description' => __( 'DuckDuckGo uses DuckAssistBot to gather source material for AI-assisted answers in Search Assist. This specialized role differs from DuckDuckBot’s broader work supporting DuckDuckGo’s search indexes.', 'crawler-record' ),
					'doc'     => 'https://duckduckgo.com/duckduckgo-help-pages/results/duckassistbot',
					'robots_tokens' => [ 'DuckAssistBot' ],
                    'pattern' => '#^(?=.*(?:^|[;\s(])DuckAssistBot/\d+(?:\.\d+)*(?:;|\s|\)|$))(?=.*\+https?://duckduckgo\.com/duckassistbot\.html(?:\s|\)|$))[\s\S]*$#i',
                ],
            ],
        ],

        'Common Crawl' => [
            'doc'   => 'https://commoncrawl.org/ccbot',
            'items' => [
				'commoncrawl_ccbot' => [
					'label'   => 'CCBot',
					'categories' => [ __( 'Training & datasets', 'crawler-record' ) ],
					'description' => __( 'Common Crawl uses CCBot to collect web pages for its open repository of crawl data. That public dataset is intended for broad access and analysis by researchers, organizations, and other users.', 'crawler-record' ),
					'robots_tokens' => [ 'CCBot' ],
					'pattern' => '#^CCBot/\d+(?:\.\d+)*\s+\((?:https?://commoncrawl\.org/faq/?|\+https?://commoncrawl\.org/bot\.html)\)\s*$#i',
                ],
            ],
        ],

    ];
		}
	}
}
