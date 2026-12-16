<?php

// Publishes the store's catalog profile at /.well-known/ucp so AI shopping agents can find its products.

if (!defined('ABSPATH')) {
    exit;
}

class GeoGuru_UcpService {
    const OPTION_ENABLED = 'geoguru_ucp_catalog_enabled';
    const OPTION_ENTITLED = 'geoguru_ucp_catalog_entitled';
    const REST_NAMESPACE = 'ucp-store/v1';
    const PROFILE_PATH = '/.well-known/ucp';
    const STORE_API_BLOCKED = 'geoguru_ucp_store_api_blocked';

    // Plugin directory slugs of other plugins that publish a profile at the same address.
    const KNOWN_PROVIDER_PLUGINS = [
        'wt-ucp-enabler-for-woocommerce',
        'ucp-acp-agent-for-woocommerce',
        'ucp-adapter-for-woocommerce',
        'ucphub-for-woocommerce',
        'agentic-commerce-for-woocommerce',
        'universal-commerce-protocol-ucp-for-woocommerce',
        'feedship-ai-catalog-feeds',
        'shopping-agent-with-ucp',
        'vixns-commerce-profile-ucp',
    ];

    private static $instance = null;
    private $purged = false;

    private function __construct() {
    }

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function is_switched_on() {
        return (int) get_option(self::OPTION_ENABLED, 1) === 1;
    }

    public function is_entitled() {
        return (int) get_option(self::OPTION_ENTITLED, 0) === 1;
    }

    // Options only, so it is cheap enough to ask on every request.
    public function is_available() {
        return (bool) get_option('geoguru_plugin_active', 1)
            && $this->is_entitled()
            && $this->is_switched_on()
            && class_exists('WooCommerce');
    }

    // Null when the profile is served, else the first check that fails.
    public function reason() {
        // A Store API that refused our own call counts as missing for a while.
        if (!class_exists('Automattic\WooCommerce\StoreApi\StoreApi') || get_transient(self::STORE_API_BLOCKED)) {
            return 'no_store_api';
        }
        if (!is_ssl()) {
            return 'not_https';
        }
        $path = wp_parse_url(home_url(), PHP_URL_PATH);
        if ($path !== null && $path !== false && $path !== '' && $path !== '/') {
            return 'not_root_install';
        }
        if (!get_option('permalink_structure', '')) {
            return 'plain_permalinks';
        }
        $counts = wp_count_posts('product');
        if (!$counts || (int) $counts->publish === 0) {
            return 'no_products';
        }
        if ($this->other_provider()) {
            return 'other_provider';
        }
        return null;
    }

    // WooCommerce 11.4 has its own UCP, off by default. Its switch is read directly because its rewrite
    // rule is stored only after WordPress next rebuilds the rules, and until then ours would answer first.
    private function woocommerce_publishes_profile() {
        return class_exists('Automattic\WooCommerce\Internal\Ucp\UcpDiscovery')
            && class_exists('Automattic\WooCommerce\Utilities\FeaturesUtil')
            && \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled('ucp');
    }

    private function other_provider() {
        if (file_exists(ABSPATH . '.well-known/ucp')) {
            return true;
        }
        if ($this->woocommerce_publishes_profile()) {
            return true;
        }
        $rules = get_option('rewrite_rules', []);
        if (is_array($rules)) {
            foreach (array_keys($rules) as $pattern) {
                if (strpos((string) $pattern, 'well-known/ucp') !== false) {
                    return true;
                }
            }
        }
        $active = (array) get_option('active_plugins', []);
        $sitewide = get_option('active_sitewide_plugins', []);
        if (is_array($sitewide)) {
            $active = array_merge($active, array_keys($sitewide));
        }
        foreach ($active as $plugin) {
            if (in_array(dirname((string) $plugin), self::KNOWN_PROVIDER_PLUGINS, true)) {
                return true;
            }
        }
        return false;
    }

    public function status() {
        $entitled = $this->is_entitled();
        $reason = null;
        if (!$entitled) {
            $state = 'not_entitled';
        } elseif (!$this->is_available()) {
            $state = 'off';
        } else {
            $reason = $this->reason();
            $state = $reason === null ? 'serving' : 'not_serving';
        }
        return [
            'enabled' => $this->is_switched_on(),
            'entitled' => $entitled,
            'status' => $state,
            'reason' => $reason,
        ];
    }

    // The query is ignored; the path is matched exactly.
    public static function match_profile_path($request_uri) {
        $path = (string) $request_uri;
        $query = strpos($path, '?');
        if ($query !== false) {
            $path = substr($path, 0, $query);
        }
        return $path === self::PROFILE_PATH || $path === self::PROFILE_PATH . '/';
    }

    public function profile_response($method, $if_none_match) {
        $endpoint = untrailingslashit(rest_url(self::REST_NAMESPACE));
        $body = wp_json_encode(geoguru_ucp_profile($endpoint));
        $etag = '"' . md5($body) . '"';
        $headers = [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'public, max-age=300',
            'Access-Control-Allow-Origin' => '*',
            'ETag' => $etag,
        ];
        if (trim((string) $if_none_match) === $etag) {
            return ['status' => 304, 'headers' => $headers, 'body' => ''];
        }
        return ['status' => 200, 'headers' => $headers, 'body' => $method === 'HEAD' ? '' : $body];
    }

    private function send($response) {
        status_header($response['status']);
        foreach ($response['headers'] as $name => $value) {
            header("$name: $value");
        }
        echo $response['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON document, not HTML
        exit;
    }

    // Runs on `init`, on every request.
    public function init() {
        add_action('rest_api_init', [$this, 'register_status_route']);
        // add_option_ too: the first write of an option that was never seeded skips update_option_.
        foreach ([self::OPTION_ENABLED, self::OPTION_ENTITLED] as $option) {
            add_action('add_option_' . $option, [$this, 'purge_profile'], 10, 0);
            add_action('update_option_' . $option, [$this, 'purge_profile'], 10, 0);
        }
        $uri = esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        $available = $this->is_available();
        if (self::match_profile_path($uri)) {
            $this->answer_profile_request($available);
        }
        if ($available) {
            add_action('rest_api_init', [$this, 'register_endpoints']);
        }
    }

    // Whether the profile is published depends on settings a page cache cannot see, so on a store no
    // page cache keeps this address, 200 or 404. Another plugin's profile is left to its own caching.
    private function answer_profile_request($available) {
        if (!class_exists('WooCommerce') || $this->other_provider()) {
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page-cache plugins agree on; it is theirs to name.
            define('DONOTCACHEPAGE', true);
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own action.
        do_action('litespeed_control_set_nocache', 'UCP profile');
        if ($available && $this->reason() === null) {
            $method = strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? 'GET')));
            $match = sanitize_text_field(wp_unslash($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
            $this->send($this->profile_response($method, $match));
        }
        nocache_headers();
    }

    // Drops both forms of the address from page caches, once a request, when publishing may have
    // changed: a switch or plan change, activation and deactivation.
    public function purge_profile() {
        if ($this->purged) {
            return;
        }
        $this->purged = true;
        foreach ([self::PROFILE_PATH, self::PROFILE_PATH . '/'] as $path) {
            geoguru_purge_page_cache_url(home_url($path));
        }
    }

    public function register_status_route() {
        register_rest_route('geoguru-api', '/ucp', [
            'methods' => 'GET',
            'callback' => [$this, 'handle_status'],
            'permission_callback' => '__return_true', // checked in handle_status()
        ]);
    }

    // Null without WooCommerce, as in the settings response.
    public function handle_status($request) {
        $bearer = GeoGuru_Utils::read_bearer_token($request);
        $stored = (string) get_option('geoguru_secret_token', '');
        if ($stored === '' || $bearer === '' || !hash_equals($stored, $bearer)) {
            return new WP_Error('unauthorized', 'Unauthorized', ['status' => 401]);
        }
        return class_exists('WooCommerce') ? $this->status() : null;
    }

    // The profile may only point agents at an https endpoint.
    public function register_endpoints() {
        if (is_ssl() && class_exists('GeoGuru_UcpEndpoints')) {
            GeoGuru_UcpEndpoints::get_instance()->register_routes();
        }
    }
}
