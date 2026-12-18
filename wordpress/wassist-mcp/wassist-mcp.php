<?php
/**
 * Plugin Name: Wassist MCP
 * Description: Review, apply and undo WordPress post and page edits through an authenticated REST API.
 * Version: 0.1.0
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: Deen Dabbagh
 * License: MIT
 */
defined('ABSPATH') || exit;

require_once __DIR__ . '/content.php';

register_activation_hook(__FILE__, ['Wassist_MCP_Content', 'install']);
register_deactivation_hook(__FILE__, ['Wassist_MCP_Content', 'deactivate']);
add_action('wassist_mcp_cleanup', ['Wassist_MCP_Content', 'cleanup']);
add_action('rest_api_init', ['Wassist_MCP_Content', 'register_routes']);
add_filter('rest_post_dispatch', static function ($response, $server, $request) {
    if (str_starts_with($request->get_route(), '/wassist-mcp/v1/')) {
        $response->header('Cache-Control', 'private, no-store');
    }
    return $response;
}, 10, 3);
