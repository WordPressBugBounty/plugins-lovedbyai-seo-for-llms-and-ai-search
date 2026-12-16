<?php

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

/**
 * GeoGuru Utility Functions
 * 
 * Shared utility functions used across the plugin
 */
class GeoGuru_Utils {
    
    // Falls back to $_SERVER: some hosts strip the Authorization header before WordPress sees it.
    public static function read_bearer_token($request) {
        $auth = is_object($request) && method_exists($request, 'get_header')
            ? $request->get_header('authorization')
            : '';
        if (empty($auth) && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $auth = sanitize_text_field(wp_unslash($_SERVER['HTTP_AUTHORIZATION']));
        }
        if (!is_string($auth) || $auth === '') {
            return '';
        }
        if (stripos($auth, 'Bearer ') === 0) {
            return trim(substr($auth, 7));
        }
        return '';
    }

    /**
     * The language a URL names through a `?lang=` parameter (WPML's "language as a parameter"
     * mode), lowercased, or '' when it has none.
     *
     * Mirrors extractLangParam in @geoguru/common: only the first `lang` counts, and only when its
     * value looks like a language code (`he`, `zh-hans`, `pt-br`). Parsed by hand because
     * parse_str() keeps the LAST value of a repeated parameter.
     */
    public static function extract_lang($url) {
        $query = wp_parse_url((string) $url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return '';
        }
        foreach (explode('&', $query) as $pair) {
            $parts = explode('=', $pair, 2);
            if (urldecode($parts[0]) !== 'lang') {
                continue;
            }
            $value = strtolower(urldecode(isset($parts[1]) ? $parts[1] : ''));
            // \z, not $: in PHP $ also matches before a trailing newline.
            return preg_match('/^[a-z]{2,3}(?:[-_][a-z0-9]{2,8}){0,2}\z/', $value) ? $value : '';
        }
        return '';
    }

    /**
     * The page key: lowercase host + lowercase path, plus `?lang=<code>` when the URL carries a valid
     * `lang` parameter. The optimizer names a page's CDN file sha256(key), so this must match
     * normalizeUrl in @geoguru/common byte for byte; tests/page-key-test.php runs both against the
     * same cases. Keeping `lang` stops a WPML translation at /about/?lang=he sharing a file with
     * /about/; every URL without one keeps the key it always had.
     */
    public static function page_key($url) {
        $parsed = wp_parse_url((string) $url);
        $host = isset($parsed['host']) ? strtolower($parsed['host']) : '';
        $path = isset($parsed['path']) && $parsed['path'] !== '' ? strtolower($parsed['path']) : '/';
        $lang = self::extract_lang($url);
        return $host . $path . ($lang !== '' ? '?lang=' . $lang : '');
    }

    /**
     * Get the current full URL including protocol, host, and request URI
     * @return string
     */
    public static function get_current_full_url() {
        // Start with the site URL to get protocol and host
        $site_url = get_site_url();
        
        // Get the request URI (path + query string)
        $request_uri = isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '/';
        
        // Parse the site URL to get components
        $parsed_site_url = wp_parse_url($site_url);
        
        // Construct the full URL
        $protocol = $parsed_site_url['scheme'] ?? 'http';
        $host = $parsed_site_url['host'] ?? (isset($_SERVER['HTTP_HOST']) ? esc_url_raw( wp_unslash($_SERVER['HTTP_HOST'])) : 'localhost');
        $port = '';
        
        // Add port if it's not standard (80 for HTTP, 443 for HTTPS)
        if (isset($parsed_site_url['port'])) {
            $port = ':' . $parsed_site_url['port'];
        }
        
        return $protocol . '://' . $host . $port . $request_uri;
    }

    public static function get_visited_url() {
        $url = self::get_current_full_url();
        // Weglot rewrites REQUEST_URI to the untranslated path; its own URL keeps the language.
        if (!function_exists('weglot_get_current_full_url')) {
            return $url;
        }
        try {
            $translated = weglot_get_current_full_url();
        } catch (\Throwable $e) {
            return $url;
        }
        $path = is_string($translated) ? wp_parse_url($translated, PHP_URL_PATH) : null;
        $own = wp_parse_url($url);
        if (!is_string($path) || $path === '' || !isset($own['scheme'], $own['host'])) {
            return $url;
        }
        $query = wp_parse_url($translated, PHP_URL_QUERY);
        $port = isset($own['port']) ? ':' . $own['port'] : '';
        return $own['scheme'] . '://' . $own['host'] . $port . $path . (is_string($query) && $query !== '' ? '?' . $query : '');
    }


    /**
     * User agents we recognise, grouped by category.
     *
     * This is the ONLY bot detection that runs on a live request: it gates both
     * the crawling-log write and the optimized-content swap in
     * requests-interceptor.php, so a token missing here means the bot is neither
     * reported to the customer nor served the optimized page. Keep it in sync
     * with packages/common/src/crawlers.ts (the documented list, and the
     * portal's Mentions allowlist) — packages/common/src/__tests__/unit/crawlers.test.ts
     * fails the build when the two drift.
     *
     * Matching is a case-insensitive substring test over the categories in the
     * order written below and, within a category, in array order. A token that
     * is a substring of another must therefore come AFTER it, or it shadows the
     * more specific one; tests/bot-detection-test.php enforces that invariant.
     */
    private static $bot_detection_map = array(
        // AI Training Crawlers (Success)
        // GoogleOther and Google-Extended stay here, unchanged, even though
        // crawlers.ts lists them under aiOnDemandFetchers. That split is the one
        // divergence KNOWN_DIVERGENCES in crawlers.test.ts tolerates: bot_type is
        // frozen at write time and the daily-stats rollup keys on it, so moving
        // them without a row backfill would contradict stored history and shift
        // Mentions retroactively. Reclassifying them is its own PR.
        'AI Training' => array(
            'GPTBot', 'ClaudeBot', 'anthropic-ai', 'Google-Extended',
            'GoogleOther', 'Google-CloudVertexBot', 'Amazonbot',
            'Bytespider', 'Applebot-Extended', 'cohere-ai',
            'FacebookBot', 'Meta-ExternalAgent', 'Meta-WebIndexer',
            'ImagesiftBot', 'Diffbot', 'CCBot',
            'DeepSeekBot', 'DeepSeek-Crawler'
        ),
        // AI Search Index Crawlers (Success) — build an AI search index queried
        // later by ChatGPT Search, Perplexity, You.com (not a live user fetch).
        // Checked before 'AI On Demand' so PerplexityBot matches here, not Perplexity-User.
        'AI Search' => array(
            'OAI-SearchBot', 'PerplexityBot', 'Claude-SearchBot', 'YouBot'
        ),
        // AI On-Demand Fetchers (Success) — a live fetch made while answering one
        // person's prompt. get_attribution_data counts only this category as a
        // Mention, so a miss here costs the customer a visible number.
        // Google-NotebookLM is the former Gemini Notebook agent (supported until
        // August 2026); Google-GeminiNotebook replaces it, and Google-Agent is what
        // a Google-hosted agent sends when it browses on a user's request — that
        // trio is the Gemini on-demand coverage. GoogleOther and Google-Extended
        // stay under 'AI Training' above, unchanged (see the note there).
        // Bare 'Perplexity' is a catch-all and must stay LAST of the Perplexity
        // tokens so Perplexity-User keeps its own name (PerplexityBot is already
        // safe: 'AI Search' is checked first).
        // xAI's tokens are documented but not observed in real traffic (Grok
        // fetches with a spoofed browser UA), so they are insurance only — Grok
        // visits reach us through the referral path, as the synthetic
        // 'Grok-User' written by the create-llm-source-event edge function.
        'AI On Demand' => array(
            'ChatGPT-User', 'Claude-User', 'Claude-Web',
            'DuckAssistBot', 'Meta-ExternalFetcher',
            'Google-NotebookLM', 'Google-GeminiNotebook', 'Google-Agent',
            'MistralAI-User', 'Perplexity-User', 'Perplexity',
            'DeepSeek-User',
            'Grok-User', 'GrokBot', 'Grok-bot', 'xAI-Bot'
        ),
        // Search Engine Bots (Ignored)
        'Search Engine' => array(
            'Googlebot', 'Bingbot', 'Slurp', 'DuckDuckBot', 
            'Baiduspider', 'YandexBot', 'Sogou', 'Exabot', 
            'Applebot', 'LinkedInBot', 'Twitterbot', 'Pinterestbot', 'Yeti'
        ),
        // Social Media Bots (Ignored)
        'Social Media' => array(
            'facebookexternalhit', 'LinkedInBot', 'Twitterbot', 'Pinterestbot'
        ),
        // SEO Tools Bots (Ignored)
        'SEO Tools' => array(
            'AhrefsBot', 'SemrushBot', 'Rogerbot', 'Majestic-12'
        )
    );

    /**
     * Marker carried by every request the crawlability checker makes.
     * Mirrors CRAWLABILITY_PROBE_UA_MARKER in @geoguru/common crawlabilityTypes.ts.
     * Brand-free on purpose: it shows up in this site's own access logs, and a
     * white-labelled install must not reveal the upstream vendor there.
     */
    const CRAWLABILITY_PROBE_UA_MARKER = 'crawlability-check';

    public static function detect_bot($user_agent) {
        $ua_lower = strtolower($user_agent);

        // Our own crawlability checker probes the site once per AI crawler,
        // presenting that crawler's product token so the site's WAF rules fire
        // as they would for the real bot. That also matches the substring
        // checks below, so without this guard every check would record ~25
        // fabricated AI-bot hits and serve them optimized content. Not a bot.
        if (strpos($ua_lower, self::CRAWLABILITY_PROBE_UA_MARKER) !== false) {
            return array(
                'bot_name' => null,
                'bot_type' => 'unknown',
                'is_bot' => false,
                'is_success' => false
            );
        }

        // Check each bot type in priority order (AI bots first)
        foreach (self::$bot_detection_map as $bot_type => $bots) {
            foreach ($bots as $bot_name) {
                if (strpos($ua_lower, strtolower($bot_name)) !== false) {
                    return array(
                        'bot_name' => $bot_name,
                        'bot_type' => $bot_type,
                        'is_bot' => true
                    );
                }
            }
        }
        
        return array(
            'bot_name' => null,
            'bot_type' => 'unknown',
            'is_bot' => false,
            'is_success' => false
        );
    }
    
    /**
     * Validate hex color format
     * 
     * @param string $color Hex color string (e.g., '#FFFFFF') or empty string
     * @return bool True if valid hex color or empty string, false otherwise
     */
    public static function validate_hex_color($color) {
        if (empty($color)) {
            return true; // Empty is valid (uses default)
        }
        return preg_match('/^#[a-fA-F0-9]{6}$/', $color) === 1;
    }

    /**
     * Load an inline script from includes/js/, preferring the minified build
     * (<name>.min.js) over the readable source (<name>.js).
     *
     * @param string $name Script basename without extension, e.g. 'llm-tracking'.
     * @return string JavaScript source, or empty string if neither file is readable.
     */
    public static function inline_js($name) {
        $dir = plugin_dir_path(__FILE__) . 'js/';
        $candidates = array($name . '.min.js', $name . '.js');
        foreach ($candidates as $file) {
            $path = $dir . $file;
            if (is_readable($path)) {
                $script = file_get_contents($path);
                if (is_string($script) && $script !== '') {
                    return $script;
                }
            }
        }
        GeoGuru_Logger::get_instance()->error('Inline script file missing or unreadable', array('script' => $name));
        return '';
    }

    /**
     * HTTP status of the response this request is producing, or null when none can be read.
     *
     * A theme that renders its "not found" template with a 200 still counts as 404: the page
     * does not exist either way. Any other code is kept as sent: a missing URL that WordPress or
     * a redirect plugin forwards elsewhere is a redirect, not a 404.
     *
     * @return int|null
     */
    public static function current_http_status(): ?int {
        $code = http_response_code();
        if (!is_int($code) || $code < 100 || $code > 599) {
            return null;
        }
        if ($code === 200 && function_exists('is_404') && is_404()) {
            return 404;
        }
        return $code;
    }

    /**
     * Whether an `upgrader_process_complete` payload names the given plugin.
     *
     * WordPress core reports which plugin(s) were just updated under one of two different keys,
     * depending on which internal code path ran the update -- and both are common in production:
     *
     * - Plugin_Upgrader::bulk_upgrade(), used by the multi-select "Update" button on the Plugins
     *   list, sets $options['plugins'] to an array of basenames.
     * - Plugin_Upgrader::upgrade(), used by the single "Update now" link, background automatic
     *   updates, and WP-CLI's `plugin update`, sets $options['plugin'] to one basename string.
     *
     * The second path is the one most updates actually take, so a check that only reads 'plugins'
     * misses almost every update. Do not collapse this back down to a single key.
     *
     * @param array  $options         The upgrader_process_complete $options payload.
     * @param string $plugin_basename The plugin basename to look for, e.g. plugin_basename(__FILE__).
     * @return bool
     */
    public static function upgrader_targets_plugin($options, $plugin_basename) {
        $updated_plugins = array();
        if (isset($options['plugins']) && is_array($options['plugins'])) {
            $updated_plugins = $options['plugins'];
        } elseif (isset($options['plugin']) && is_string($options['plugin'])) {
            $updated_plugins = array($options['plugin']);
        }
        return in_array($plugin_basename, $updated_plugins, true);
    }

    /**
     * This plugin's Plugins-list entry with our branding swapped for the partner's.
     *
     * The header's Author URI and Plugin URI point at lovedby.ai, and WordPress links the author
     * name to Author URI (and shows "Visit plugin site" for Plugin URI), so masking only the names
     * still sent a white-label client to us. Both now go to the partner's site, or are dropped when
     * the brand has none.
     *
     * @param array  $plugin_data One get_plugins() entry.
     * @param string $name        Brand plugin name.
     * @param string $author      Brand plugin author ('' hides "By ...").
     * @param string $url         Brand website ('' removes the links).
     * @return array
     */
    public static function mask_white_label_plugin_data($plugin_data, $name, $author, $url) {
        $plugin_data['Name'] = $name;
        $plugin_data['Title'] = $name;
        $plugin_data['Author'] = $author;
        $plugin_data['AuthorName'] = $author;
        $plugin_data['AuthorURI'] = $url;
        $plugin_data['PluginURI'] = $url;
        return $plugin_data;
    }
}
