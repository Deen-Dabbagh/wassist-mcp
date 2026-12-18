<?php
/** Run against a disposable, unconfigured WordPress installation and local CI-only database. */
if (PHP_SAPI !== 'cli' || empty($argv[1])) exit(2);
$root = realpath($argv[1]);
if (!$root || !is_file($root . '/wp-load.php') || is_file($root . '/wp-config.php')) {
    throw new RuntimeException('A fresh WordPress directory is required.');
}
// This harness owns the database service and generates its own user credentials.
$database_config = <<<'PHP'
<?php
 define('DB_NAME', getenv('WASSIST_TEST_DB_NAME') ?: 'wordpress_test');
 define('DB_USER', 'root');
 define('DB_PASSWORD', '');
 define('DB_HOST', getenv('WASSIST_TEST_DB_HOST') ?: '127.0.0.1:3306');
 define('DB_CHARSET', 'utf8mb4');
 define('DB_COLLATE', '');
 define('WP_ENVIRONMENT_TYPE', 'local');
 define('WP_DEBUG', true);
 define('WP_DEBUG_DISPLAY', false);
 define('WP_HOME', 'http://example.test');
 define('WP_SITEURL', 'http://example.test');
 $table_prefix = 'mcp_test_';
 if (!defined('ABSPATH')) define('ABSPATH', __DIR__ . '/');
 require_once ABSPATH . 'wp-settings.php';
PHP;
file_put_contents($root . '/wp-config.php', $database_config);
define('WP_INSTALLING', true);
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
$installation = wp_install('MCP Test', 'test_admin', 'admin@example.test', true, '', wp_generate_password(32));
$admin = (int) $installation['user_id'];
wp_set_current_user($admin);
$activated = activate_plugin('wassist-mcp/wassist-mcp.php');
if (is_wp_error($activated)) throw new RuntimeException('Plugin activation failed.');
// Initialize the REST server so the plugin registers its routes through rest_api_init.
rest_get_server();

function expect($condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function rest_call(string $method, string $path, array $body = []): WP_REST_Response {
    $request = new WP_REST_Request($method, '/wassist-mcp/v1' . $path);
    if ($body) { $request->set_header('Content-Type', 'application/json'); $request->set_body(wp_json_encode($body)); }
    return rest_do_request($request);
}
function data(WP_REST_Response $response, int $status = 200): array {
    expect($response->get_status() === $status, 'Unexpected REST status ' . $response->get_status() . ': ' . wp_json_encode($response->get_data()));
    return $response->get_data();
}
define('REST_REQUEST', true);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
[$application_password, $application_item] = WP_Application_Passwords::create_new_application_password($admin, ['name' => 'Disposable integration test']);
$authenticated = wp_authenticate_application_password(null, 'test_admin', $application_password);
expect($authenticated instanceof WP_User && $authenticated->ID === $admin, 'Application Password authentication failed.');
wp_set_current_user($authenticated->ID);
$post_id = wp_insert_post(['post_title' => 'Initial', 'post_content' => 'Paragraph', 'post_status' => 'publish', 'post_type' => 'page'], true);
expect(is_int($post_id) && $post_id > 0, 'Could not create the fixture page.');
$path = '/content/' . $post_id;
$initial = data(rest_call('GET', $path));
$preview = data(rest_call('POST', $path . '/preview', ['version' => $initial['version'], 'changes' => ['title' => 'Reviewed']]));
expect(get_post($post_id)->post_title === 'Initial', 'Preview changed the live page.');
$change = '/changes/' . $preview['change_id'];
expect(data(rest_call('POST', $change . '/apply'))['state'] === 'applied', 'Apply failed.');
expect(get_post($post_id)->post_title === 'Reviewed', 'Stored page did not match preview.');
expect(data(rest_call('POST', $change . '/apply'))['state'] === 'applied', 'Retry failed.');
expect(data(rest_call('POST', $change . '/undo'))['state'] === 'undone', 'Undo failed.');
expect(get_post($post_id)->post_title === 'Initial', 'Undo did not restore original title.');
$fresh = data(rest_call('GET', $path));
$second = data(rest_call('POST', $path . '/preview', ['version' => $fresh['version'], 'changes' => ['title' => 'Stale']]));
wp_update_post(['ID' => $post_id, 'post_title' => 'Manual change']);
data(rest_call('POST', '/changes/' . $second['change_id'] . '/apply'), 409);
expect(get_post($post_id)->post_title === 'Manual change', 'A stale preview overwrote a manual edit.');
// A separate editor cannot consume a preview created by the administrator.
$editor = wp_create_user('test_editor', wp_generate_password(32), 'editor@example.test');
(new WP_User($editor))->set_role('editor');
wp_set_current_user($editor);
data(rest_call('POST', '/changes/' . $second['change_id'] . '/apply'), 403);
wp_set_current_user($admin);
WP_Application_Passwords::delete_application_password($admin, $application_item['uuid']);
$revoked = wp_authenticate_application_password(null, 'test_admin', $application_password);
expect(is_wp_error($revoked), 'Revoked Application Password was accepted.');
wp_set_current_user(0);
data(rest_call('GET', $path), 401);
echo "Real WordPress REST and InnoDB workflow passed.\n";
