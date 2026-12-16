<?php

if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_abilities_api_categories_init', 'geoguru_register_ability_category');
add_action('wp_abilities_api_init', 'geoguru_register_abilities');

function geoguru_register_ability_category() {
    if (!function_exists('wp_register_ability_category') || geoguru_is_white_label()) {
        return;
    }
    wp_register_ability_category('lovedbyai', [
        'label' => 'LovedByAI',
        'description' => 'Connect and inspect this site\'s AI search optimization account.',
    ]);
}

function geoguru_register_abilities() {
    if (!function_exists('wp_register_ability') || geoguru_is_white_label()) {
        return;
    }

    wp_register_ability('lovedbyai/connect', [
        'label' => 'Connect this site',
        'description' => 'Creates an account for this site and connects it, using a connection token.',
        'category' => 'lovedbyai',
        'input_schema' => [
            'type' => 'object',
            'properties' => [
                'email' => ['type' => 'string', 'format' => 'email'],
                'terms_agreed' => ['type' => 'boolean'],
                'marketing_consent' => ['type' => 'boolean'],
                'token' => ['type' => 'string', 'minLength' => 1],
            ],
            'required' => ['email', 'terms_agreed', 'token'],
        ],
        'output_schema' => [
            'type' => 'object',
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['connected', 'already_connected']],
            ],
        ],
        'execute_callback' => 'geoguru_ability_connect',
        'permission_callback' => 'geoguru_ability_permission',
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
    ]);

    wp_register_ability('lovedbyai/status', [
        'label' => 'Connection status',
        'description' => 'Reports whether this site is connected.',
        'category' => 'lovedbyai',
        'output_schema' => [
            'type' => 'object',
            'properties' => ['connected' => ['type' => 'boolean']],
        ],
        'execute_callback' => 'geoguru_ability_status',
        'permission_callback' => 'geoguru_ability_permission',
        'meta' => ['annotations' => ['readonly' => true]],
    ]);
}

function geoguru_ability_permission() {
    return current_user_can('manage_options');
}

function geoguru_ability_status() {
    return ['connected' => geoguru_ability_is_connected()];
}

function geoguru_ability_is_connected() {
    return (string) get_option('geoguru_site_id', '') !== '' && (string) get_option('geoguru_secret_token', '') !== '';
}

function geoguru_ability_connect($input) {
    if (geoguru_ability_is_connected()) {
        return ['status' => 'already_connected'];
    }
    if (!isset($input['terms_agreed']) || $input['terms_agreed'] !== true) {
        return new WP_Error('lovedbyai_terms_required', 'The terms must be accepted to connect this site.', ['status' => 400]);
    }

    $reply = GeoGuru_SupabaseService::get_instance()->integration_connect([
        'token' => $input['token'],
        'email' => $input['email'],
        'terms_agreed' => true,
        'marketing_consent' => isset($input['marketing_consent']) && $input['marketing_consent'] === true,
        'site_url' => home_url(),
    ]);

    if (is_wp_error($reply) || !is_array($reply) || !isset($reply['code'])) {
        return geoguru_ability_unavailable();
    }
    $code = (int) $reply['code'];
    $body = isset($reply['body']) && is_array($reply['body']) ? $reply['body'] : [];

    if ($code === 200) {
        $site_id = isset($body['website_id']) && is_string($body['website_id']) ? sanitize_text_field($body['website_id']) : '';
        $secret_token = isset($body['secret_token']) && is_string($body['secret_token']) ? sanitize_text_field($body['secret_token']) : '';
        if ($site_id === '' || $secret_token === '') {
            return geoguru_ability_unavailable();
        }
        geoguru_save_connection($site_id, $secret_token);
        return ['status' => 'connected'];
    }
    if ($code === 400 && isset($body['error']) && $body['error'] === 'invalid_request') {
        return new WP_Error('lovedbyai_invalid_email', 'This email address cannot be used. Check it and try again.', ['status' => 400]);
    }
    if ($code === 401) {
        return new WP_Error('lovedbyai_invalid_token', 'The connection token is not valid.', ['status' => 401]);
    }
    if ($code === 409) {
        return new WP_Error('lovedbyai_domain_in_use', 'This site is already connected to another account.', ['status' => 409]);
    }
    if ($code === 429) {
        return new WP_Error('lovedbyai_rate_limited', 'Too many attempts. Please try again later.', ['status' => 429]);
    }
    return geoguru_ability_unavailable();
}

function geoguru_ability_unavailable() {
    return new WP_Error('lovedbyai_unavailable', 'The connection service is unavailable. Please try again.', ['status' => 503]);
}
