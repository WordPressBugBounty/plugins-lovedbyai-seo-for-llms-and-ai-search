<?php

defined('ABSPATH') || exit;

if (!defined('GEOGURU_MIRROR_ACTION_SERVE')) {
    define('GEOGURU_MIRROR_ACTION_SERVE', 'serve');
}
if (!defined('GEOGURU_MIRROR_ACTION_RENDER')) {
    define('GEOGURU_MIRROR_ACTION_RENDER', 'render');
}
if (!defined('GEOGURU_MIRROR_ACTION_REDIRECT')) {
    define('GEOGURU_MIRROR_ACTION_REDIRECT', 'redirect');
}
if (!defined('GEOGURU_MIRROR_REDIRECT_STATUS')) {
    define('GEOGURU_MIRROR_REDIRECT_STATUS', 301);
}

function geoguru_mirror_request_action($facts) {
    if (!empty($facts['unservable'])) {
        return GEOGURU_MIRROR_ACTION_RENDER;
    }

    $mirror = $facts['mirror'] ?? null;
    $cdn = $facts['cdn'] ?? null;

    if (isset($facts['noindex']) && $facts['noindex'] === true) {
        $action = GEOGURU_MIRROR_ACTION_REDIRECT;
    } elseif ($mirror === 'off') {
        $action = GEOGURU_MIRROR_ACTION_REDIRECT;
    } elseif ($mirror === 'cdn_fetch') {
        // Only a definite "no copy" redirects; an error or timeout renders the page as before.
        if ($cdn === 'found') {
            $action = GEOGURU_MIRROR_ACTION_SERVE;
        } elseif ($cdn === 'missing') {
            $action = GEOGURU_MIRROR_ACTION_REDIRECT;
        } else {
            $action = GEOGURU_MIRROR_ACTION_RENDER;
        }
    } elseif ($mirror === 'page_replacement') {
        $action = !empty($facts['overlay_started']) ? GEOGURU_MIRROR_ACTION_RENDER : GEOGURU_MIRROR_ACTION_REDIRECT;
    } else {
        $action = GEOGURU_MIRROR_ACTION_RENDER;
    }

    // A service fetching the page for itself must get the page, not a redirect.
    if ($action === GEOGURU_MIRROR_ACTION_REDIRECT && !empty($facts['own_fetch'])) {
        return GEOGURU_MIRROR_ACTION_RENDER;
    }
    return $action;
}

function geoguru_mirror_safe_redirect_path($path) {
    if (!is_string($path) || $path === '' || $path[0] !== '/') {
        return null;
    }
    if (strlen($path) > 1 && ($path[1] === '/' || $path[1] === '\\')) {
        return null;
    }
    // Same test the request used to count as a mirror request, so the target can never loop back.
    $query_string = strstr($path, '?');
    $query = [];
    parse_str($query_string === false ? '' : substr($query_string, 1), $query);
    if (isset($query[GEOGURU_LLM_VIEW_QUERY_ARG]) && $query[GEOGURU_LLM_VIEW_QUERY_ARG] == '1') {
        return null;
    }
    return $path;
}

function geoguru_mirror_request_noindex() {
    $post = get_queried_object();
    if (!($post instanceof WP_Post) || !function_exists('geoguru_discovery_posts_noindex')) {
        return null;
    }
    $result = geoguru_discovery_posts_noindex([$post->ID => $post]);
    if (!is_array($result) || !array_key_exists($post->ID, $result) || !is_bool($result[$post->ID])) {
        return null;
    }
    return $result[$post->ID];
}

function geoguru_mirror_overlay_started() {
    return isset($GLOBALS['geoguru_overlay_target'])
        && $GLOBALS['geoguru_overlay_target'] === GEOGURU_OVERLAY_TARGET_MIRROR;
}
