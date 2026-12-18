<?php
/** Isolated regression tests for the approval state machine. WordPress and SQL are test doubles. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('ABSPATH', __DIR__);
define('DAY_IN_SECONDS', 86400);
class WP_Error {
    public function __construct(public $code, public $message, public $data = []) {}
}
function is_wp_error($value) { return $value instanceof WP_Error; }
function get_current_user_id() { return $GLOBALS['user']; }
function current_user_can($capability, ...$args) {
    return !$GLOBALS['denied'] && ($capability !== 'publish_posts' || $GLOBALS['publish']);
}
function get_post($id) { return isset($GLOBALS['posts'][$id]) ? clone $GLOBALS['posts'][$id] : null; }
function get_post_type_object($type) { return (object) ['cap' => (object) ['publish_posts' => 'publish_posts']]; }
function sanitize_text_field($value) { return strip_tags($value); }
function wp_kses_post($value) { return preg_replace('#<script>.*?</script>#s', '', $value); }
function rest_ensure_response($value) { return $value; }
function wp_generate_uuid4() { return '12345678-1234-4234-8234-123456789abc'; }
function wp_json_encode($value) { return json_encode($value); }
function wp_slash($value) { return $value; }
function clean_post_cache($id) {}
function wp_update_post($values, $return_error) {
    if ($GLOBALS['write_fail']) return new WP_Error('failure', 'Write failed');
    $post = $GLOBALS['posts'][$values['ID']];
    foreach (['post_title', 'post_content', 'post_status'] as $field) $post->$field = $values[$field];
    if ($GLOBALS['filter_edit']) $post->post_title = 'Modified by filter';
    $GLOBALS['writes']++;
    return $post->ID;
}
class WP_Query {
    public $posts;
    public function __construct($args) { $this->posts = array_values($GLOBALS['posts']); }
}
class FakeDatabase {
    public $prefix = 'test_';
    public $posts = 'test_posts';
    private $backup;
    public function prepare($sql, ...$args) { return [$sql, $args]; }
    public function get_var($query) { return $GLOBALS['engine']; }
    public function insert($table, $record) {
        if ($GLOBALS['storage_fail']) return false;
        $GLOBALS['records'][$record['change_id']] = (object) $record;
        return 1;
    }
    public function update($table, $values, $where) {
        if ($GLOBALS['storage_fail']) return false;
        foreach ($values as $field => $value) $GLOBALS['records'][$where['change_id']]->$field = $value;
        return 1;
    }
    public function get_row($query) {
        [$sql, $args] = $query;
        if (str_contains($sql, 'wassist_mcp_changes')) return $GLOBALS['records'][$args[0]] ?? null;
        return get_post($args[0]);
    }
    public function query($sql) {
        if (is_array($sql)) return 0;
        if ($sql === 'START TRANSACTION') {
            $this->backup = serialize([$GLOBALS['posts'], $GLOBALS['records']]);
        } elseif ($sql === 'ROLLBACK' && $this->backup !== null) {
            [$GLOBALS['posts'], $GLOBALS['records']] = unserialize($this->backup);
            $this->backup = null;
        } elseif ($sql === 'COMMIT') $this->backup = null;
        return 1;
    }
}
$wpdb = new FakeDatabase();
class Request implements ArrayAccess {
    public function __construct(public array $params) {}
    public function get_param($key) { return $this->params[$key] ?? null; }
    public function get_url_params() { return $this->params; }
    public function offsetExists(mixed $offset): bool { return isset($this->params[$offset]); }
    public function offsetGet(mixed $offset): mixed { return $this->get_param($offset); }
    public function offsetSet(mixed $offset, mixed $value): void { $this->params[$offset] = $value; }
    public function offsetUnset(mixed $offset): void { unset($this->params[$offset]); }
}
require dirname(__DIR__) . '/wordpress/wassist-mcp/content.php';
function reset_case() {
    $GLOBALS['user'] = 7;
    $GLOBALS['posts'] = [1 => (object) ['ID' => 1, 'post_type' => 'post', 'post_title' => 'Before', 'post_content' => 'Body', 'post_status' => 'publish']];
    $GLOBALS['records'] = [];
    foreach (['denied', 'storage_fail', 'write_fail', 'filter_edit'] as $key) $GLOBALS[$key] = false;
    $GLOBALS['publish'] = true;
    $GLOBALS['engine'] = 'InnoDB';
    $GLOBALS['writes'] = 0;
}
function check($condition, $message = 'Assertion failed') { if (!$condition) throw new RuntimeException($message); }
function error_code($value, $code) { check(is_wp_error($value) && $value->code === 'wassist_mcp_' . $code, 'Expected ' . $code); }
function current_post() { return Wassist_MCP_Content::read(new Request(['id' => 1])); }
function preview($changes = ['title' => 'After'], $version = null) {
    return Wassist_MCP_Content::preview(new Request(['id' => 1, 'version' => $version ?? current_post()['version'], 'changes' => $changes]));
}
function action($action) { return Wassist_MCP_Content::action(new Request(['change' => wp_generate_uuid4(), 'action' => $action])); }
function record() { return $GLOBALS['records'][wp_generate_uuid4()]; }

$tests = [
    'preview, apply and undo preserve unrelated content and support retries' => function () {
        check(preview()['after']['title'] === 'After');
        check($GLOBALS['writes'] === 0);
        check(action('apply')['state'] === 'applied');
        check(current_post()['content'] === 'Body');
        check(action('apply')['state'] === 'applied' && $GLOBALS['writes'] === 1);
        check(action('undo')['state'] === 'undone');
        check(current_post()['title'] === 'Before');
        check(action('undo')['state'] === 'undone' && $GLOBALS['writes'] === 2);
    },
    'stale reads and intervening editor changes are rejected' => function () {
        error_code(preview(['title' => 'After'], str_repeat('0', 64)), 'conflict');
        preview();
        $GLOBALS['posts'][1]->post_content = 'Intervening change';
        error_code(action('apply'), 'conflict');
        check(current_post()['content'] === 'Intervening change');
        check(record()->state === 'preview');
    },
    'undo preserves later edits' => function () {
        preview(); action('apply');
        $GLOBALS['posts'][1]->post_content = 'Later edit';
        error_code(action('undo'), 'conflict');
        check(current_post()['content'] === 'Later edit');
        check(record()->state === 'applied');
    },
    'only editable posts and declared fields are supported' => function () {
        error_code(preview(['meta' => 'anything']), 'fields');
        error_code(preview(['title' => ['invalid']]), 'fields');
        error_code(preview(['status' => 'trash']), 'status');
        $GLOBALS['posts'][1]->post_type = 'attachment';
        error_code(current_post(), 'missing');
    },
    'preview returns sanitized content and apply stores exactly that snapshot' => function () {
        $plan = preview(['title' => '<b>Heading</b>', 'content' => '<script>bad()</script>Safe']);
        check($plan['after']['title'] === 'Heading' && $plan['after']['content'] === 'Safe');
        check(action('apply')['state'] === 'applied');
        check(current_post()['content'] === 'Safe');
    },
    'authorization, owner and publishing permissions are rechecked' => function () {
        $GLOBALS['user'] = 0;
        error_code(Wassist_MCP_Content::authorize(new Request([])), 'authentication');
        $GLOBALS['user'] = 7;
        $GLOBALS['denied'] = true;
        error_code(Wassist_MCP_Content::authorize(new Request([])), 'forbidden');
        $GLOBALS['denied'] = false;
        preview();
        $GLOBALS['user'] = 8;
        error_code(action('apply'), 'owner');
        $GLOBALS['user'] = 7;
        $GLOBALS['publish'] = false;
        error_code(action('apply'), 'forbidden');
    },
    'discard and expiry cannot update a post' => function () {
        preview();
        check(action('discard')['state'] === 'discarded');
        check(action('discard')['state'] === 'discarded');
        error_code(action('apply'), 'state');
        record()->expires_at = time() - 1;
        error_code(action('undo'), 'expired');
        check($GLOBALS['writes'] === 0);
    },
    'unsupported storage and failed writes fail without saving changes' => function () {
        preview();
        $GLOBALS['engine'] = 'MyISAM';
        error_code(action('apply'), 'storage');
        $GLOBALS['engine'] = 'InnoDB';
        $GLOBALS['write_fail'] = true;
        error_code(action('apply'), 'storage');
        $GLOBALS['write_fail'] = false;
        $GLOBALS['storage_fail'] = true;
        error_code(action('apply'), 'storage');
        check(current_post()['title'] === 'Before' && record()->state === 'preview');
    },
    'WordPress filters that change a snapshot trigger rollback' => function () {
        preview();
        $GLOBALS['filter_edit'] = true;
        error_code(action('apply'), 'changed');
        check(current_post()['title'] === 'Before' && record()->state === 'preview');
    },
];
foreach ($tests as $title => $run) {
    reset_case();
    $run();
    echo "PASS $title\n";
}
echo count($tests) . " PHP workflow scenarios passed.\n";
