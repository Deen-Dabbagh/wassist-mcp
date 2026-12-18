<?php
/** Versioned post and page editing, extracted from Wassist's content workflow. */
defined('ABSPATH') || exit;

class Wassist_MCP_Content {
    private const TYPE = ['post', 'page'];
    private const STATUS = ['draft', 'pending', 'publish', 'private'];

    private static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'wassist_mcp_changes';
    }

    public static function install(): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $collation = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            change_id varchar(36) NOT NULL,
            post_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            before_json longtext NOT NULL,
            after_json longtext NOT NULL,
            state varchar(16) NOT NULL,
            expires_at bigint(20) unsigned NOT NULL,
            PRIMARY KEY  (change_id),
            KEY expires_at (expires_at)
        ) ENGINE=InnoDB $collation;");
        if (!wp_next_scheduled('wassist_mcp_cleanup')) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', 'wassist_mcp_cleanup');
        }
    }

    public static function deactivate(): void {
        wp_clear_scheduled_hook('wassist_mcp_cleanup');
        global $wpdb;
        // A deactivated connector has no outstanding approvals to honour.
        $wpdb->query('DELETE FROM ' . self::table());
    }

    public static function cleanup(): void {
        global $wpdb;
        $table = self::table();
        $wpdb->query($wpdb->prepare("DELETE FROM $table WHERE expires_at <= %d", time()));
    }

    public static function register_routes(): void {
        $routes = [
            '/content' => ['GET', 'listing'],
            '/content/(?P<id>\d+)' => ['GET', 'read'],
            '/content/(?P<id>\d+)/preview' => ['POST', 'preview'],
            '/changes/(?P<change>[a-f0-9-]{36})/(?P<action>apply|undo|discard)' => ['POST', 'action'],
        ];
        foreach ($routes as $path => [$method, $callback]) {
            register_rest_route('wassist-mcp/v1', $path, [
                'methods' => $method,
                'callback' => [self::class, $callback],
                'permission_callback' => [self::class, 'authorize'],
            ]);
        }
    }

    private static function error(string $code, string $message, int $status = 400): WP_Error {
        return new WP_Error('wassist_mcp_' . $code, $message, ['status' => $status]);
    }

    public static function authorize($request) {
        if (!get_current_user_id()) {
            return self::error('authentication', 'WordPress authentication is required.', 401);
        }
        if (!current_user_can('edit_posts') && !current_user_can('edit_pages')) {
            return self::error('forbidden', 'Content editing permission is required.', 403);
        }
        return true;
    }

    private static function editable_post(int $id) {
        $post = get_post($id);
        if (!$post || !in_array($post->post_type, self::TYPE, true) || !in_array($post->post_status, self::STATUS, true)) {
            return self::error('missing', 'Editable post or page not found.', 404);
        }
        if (!current_user_can('edit_post', $post->ID)) {
            return self::error('forbidden', 'You cannot edit this content.', 403);
        }
        return $post;
    }

    private static function snapshot($post): array {
        return ['title' => $post->post_title, 'content' => $post->post_content, 'status' => $post->post_status];
    }

    private static function version(array $snapshot): string {
        return hash('sha256', serialize($snapshot));
    }

    private static function can_publish($post, string $status): bool {
        return !in_array($status, ['publish', 'private'], true) || current_user_can(get_post_type_object($post->post_type)->cap->publish_posts);
    }

    public static function listing($request) {
        $type = $request->get_param('type') ?? 'post';
        if (!in_array($type, self::TYPE, true)) return self::error('type', 'Select post or page.');
        $search = $request->get_param('search') ?? '';
        if (!is_string($search)) return self::error('search', 'Search must be text.');
        $query = new WP_Query([
            'post_type' => $type,
            'post_status' => self::STATUS,
            's' => sanitize_text_field($search),
            'posts_per_page' => min(50, max(1, (int) ($request->get_param('limit') ?? 20))),
            'offset' => min(10000, max(0, (int) $request->get_param('offset'))),
            'orderby' => 'modified',
            'order' => 'DESC',
            'perm' => 'editable',
        ]);
        $items = [];
        foreach ($query->posts as $post) {
            if (!current_user_can('edit_post', $post->ID)) continue;
            $items[] = ['id' => $post->ID, 'type' => $post->post_type, 'title' => $post->post_title, 'status' => $post->post_status];
        }
        return rest_ensure_response(['items' => $items, 'returned' => count($items)]);
    }

    public static function read($request) {
        $post = self::editable_post((int) $request->get_url_params()['id']);
        if (is_wp_error($post)) return $post;
        $snapshot = self::snapshot($post);
        return rest_ensure_response(array_merge([
            'id' => $post->ID, 'type' => $post->post_type, 'version' => self::version($snapshot),
        ], $snapshot));
    }

    public static function preview($request) {
        global $wpdb;
        $post = self::editable_post((int) $request->get_url_params()['id']);
        if (is_wp_error($post)) return $post;
        $before = self::snapshot($post);
        $version = $request->get_param('version');
        if (!is_string($version) || !hash_equals(self::version($before), $version)) {
            return self::error('conflict', 'Content changed. Read it again before editing.', 409);
        }
        $changes = $request->get_param('changes');
        if (!is_array($changes) || !$changes || array_diff(array_keys($changes), array_keys($before))) {
            return self::error('fields', 'Only title, content and status may change.');
        }
        $after = $before;
        foreach ($changes as $key => $value) {
            if (!is_string($value) || strlen($value) > ($key === 'content' ? 400000 : 2000)) {
                return self::error('fields', 'Invalid field type or length.');
            }
            $after[$key] = $key === 'content' ? wp_kses_post($value) : sanitize_text_field($value);
        }
        if (!in_array($after['status'], self::STATUS, true)) return self::error('status', 'Invalid content status.');
        if (!self::can_publish($post, $after['status'])) return self::error('forbidden', 'Publishing permission is required.', 403);
        if ($before === $after) return self::error('unchanged', 'No fields changed.');
        $change_id = wp_generate_uuid4();
        $before_json = wp_json_encode($before);
        $after_json = wp_json_encode($after);
        if ($before_json === false || $after_json === false) return self::error('storage', 'Preview could not be encoded.', 500);
        self::cleanup();
        if (false === $wpdb->insert(self::table(), [
            'change_id' => $change_id, 'post_id' => $post->ID, 'user_id' => get_current_user_id(),
            'before_json' => $before_json, 'after_json' => $after_json,
            'state' => 'preview', 'expires_at' => time() + DAY_IN_SECONDS,
        ])) return self::error('storage', 'Preview could not be saved.', 500);
        return rest_ensure_response(['change_id' => $change_id, 'before' => $before, 'after' => $after, 'expires_in_seconds' => DAY_IN_SECONDS]);
    }

    private static function transactional(string $table): bool {
        global $wpdb;
        return 'INNODB' === strtoupper((string) $wpdb->get_var($wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table
        )));
    }

    public static function action($request) {
        global $wpdb;
        $table = self::table();
        if (!self::transactional($table) || !self::transactional($wpdb->posts)) {
            return self::error('storage', 'Transactional InnoDB storage is required.', 503);
        }
        if (false === $wpdb->query('START TRANSACTION')) return self::error('storage', 'Could not start a transaction.', 503);
        $committed = false;
        $post_id = null;
        try {
            $record = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE change_id=%s FOR UPDATE", $request->get_url_params()['change']));
            if (!$record || (int) $record->expires_at <= time()) return self::error('expired', 'This change expired. Request a new preview.', 410);
            if ((int) $record->user_id !== get_current_user_id()) return self::error('owner', 'This change belongs to another WordPress account.', 403);
            $post_id = (int) $record->post_id;
            // Lock the same post row used by WordPress admin edits before comparing the snapshot.
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d FOR UPDATE", $post_id));
            clean_post_cache($post_id);
            $post = self::editable_post($post_id);
            if (is_wp_error($post)) return $post;
            if (!$row) return self::error('missing', 'The original post no longer exists.', 404);
            $action = $request->get_url_params()['action'];
            $before = json_decode($record->before_json, true);
            $after = json_decode($record->after_json, true);
            if (!is_array($before) || !is_array($after)) return self::error('storage', 'Invalid stored preview.', 500);
            if ($action === 'discard') {
                if (!in_array($record->state, ['preview', 'discarded'], true)) return self::error('state', 'Only an unapplied preview can be discarded.', 409);
                $target = 'discarded';
            } else {
                if (!in_array($action, ['apply', 'undo'], true)) return self::error('action', 'Invalid action.');
                $undo = $action === 'undo';
                $target = $undo ? 'undone' : 'applied';
                $expected = $undo ? $after : $before;
                $next = $undo ? $before : $after;
                if (!self::can_publish($post, $next['status'])) return self::error('forbidden', 'Publishing permission is required.', 403);
                if ($record->state === $target) {
                    if (self::snapshot($row) !== $next) return self::error('conflict', 'The post was edited after this action.', 409);
                } else {
                    if ($record->state !== ($undo ? 'applied' : 'preview')) return self::error('state', 'This action is no longer available.', 409);
                    if (self::snapshot($row) !== $expected) return self::error('conflict', 'Content changed since the preview.', 409);
                    $updated = wp_update_post(wp_slash([
                        'ID' => $post_id, 'post_title' => $next['title'], 'post_content' => $next['content'], 'post_status' => $next['status'],
                    ]), true);
                    if (!$updated || is_wp_error($updated)) return self::error('storage', 'WordPress could not save the change.', 500);
                    $saved = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID=%d", $post_id));
                    if (!$saved || self::snapshot($saved) !== $next) return self::error('changed', 'A WordPress filter modified the proposed content.', 409);
                }
            }
            if (false === $wpdb->update($table, ['state' => $target], ['change_id' => $record->change_id])) return self::error('storage', 'Could not save the change state.', 500);
            if (false === $wpdb->query('COMMIT')) return self::error('storage', 'Could not confirm the committed change. Read the post before retrying.', 500);
            $committed = true;
            return rest_ensure_response(['state' => $target, 'id' => $post_id]);
        } finally {
            if (!$committed) $wpdb->query('ROLLBACK');
            if ($post_id !== null) clean_post_cache($post_id);
        }
    }
}
