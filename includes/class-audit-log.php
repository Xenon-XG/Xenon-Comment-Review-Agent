<?php
/**
 * Audit Log
 *
 * Records AI moderation decisions for review and transparency.
 * Can be enabled/disabled via settings.
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

class AuditLog
{
    private static $instance = null;

    public static function get_instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {}

    /**
     * Get table name
     */
    public static function get_table_name(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'xcra_audit_log';
    }

    /**
     * Create the audit log table
     */
    public static function create_table(): void
    {
        global $wpdb;
        $table_name = self::get_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        // No "IF NOT EXISTS": dbDelta extracts the table name with /CREATE TABLE ([^ ]*)/,
        // so that clause makes it parse the name as "IF" and silently skip every schema
        // comparison — which is why the table could never gain a column on upgrade.
        // "PRIMARY KEY  (id)" needs its two spaces for the same parser.
        $sql = "CREATE TABLE `{$table_name}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            comment_id BIGINT UNSIGNED NOT NULL,
            action VARCHAR(20) NOT NULL,
            reason TEXT DEFAULT NULL,
            ai_provider VARCHAR(50) DEFAULT NULL,
            ai_model VARCHAR(100) DEFAULT NULL,
            token_usage TEXT DEFAULT NULL,
            injection VARCHAR(255) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_comment_id (comment_id),
            KEY idx_action (action),
            KEY idx_created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Whether the table actually has the columns this plugin version expects.
     *
     * dbDelta() returns nothing usable and swallows failures, so a migration that could
     * not run — an ALTER blocked by a lock-wait timeout, or a database user without ALTER
     * rights — would otherwise be recorded as done and never retried, leaving every
     * subsequent insert failing silently against a missing column.
     */
    public static function schema_is_current(): bool
    {
        global $wpdb;
        $table = esc_sql(self::get_table_name());

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
        $column = $wpdb->get_var("SHOW COLUMNS FROM `{$table}` LIKE 'injection'");
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        return !empty($column);
    }

    /**
     * Log a moderation action
     */
    public function log(int $comment_id, string $action, string $reason, array $meta = []): ?int
    {
        global $wpdb;

        // A custom table has no WordPress cache layer to write through. Written as a
        // disable/enable block rather than a single-line ignore: the one-line form was
        // reported anyway here, while the block form is honoured everywhere else in this
        // file, so the file is now consistent about which form it uses.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $inserted = $wpdb->insert(
            self::get_table_name(),
            [
                'comment_id' => $comment_id,
                'action' => $action,
                'reason' => $reason,
                'ai_provider' => $meta['ai_provider'] ?? null,
                'ai_model' => $meta['ai_model'] ?? null,
                'token_usage' => isset($meta['usage']) ? wp_json_encode($meta['usage']) : null,
                // Comma-joined detection signal names, empty when nothing matched.
                'injection' => !empty($meta['injection'])
                    ? substr((string) $meta['injection'], 0, 255)
                    : null,
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        return $inserted ? (int) $wpdb->insert_id : null;
    }

    /**
     * Get logs with pagination and filtering
     */
    public function get_logs(array $args = []): array
    {
        global $wpdb;

        $defaults = [
            'action' => '',
            'has_injection' => false,
            'per_page' => 20,
            'page' => 1,
            'order' => 'DESC',
        ];
        $args = wp_parse_args($args, $defaults);
        $table = esc_sql(self::get_table_name());
        $comments = esc_sql($wpdb->comments);
        $posts = esc_sql($wpdb->posts);

        // Clamp before any arithmetic — see the note in ModerationQueue::get_items().
        $per_page = max(1, min(100, absint($args['per_page'])));
        $page = max(1, absint($args['page']));
        $offset = ($page - 1) * $per_page;
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';

        // Carries no caller value, so it is a literal fragment. "WHERE 1=1" lets it be
        // appended without branching on whether another condition came first.
        $injection_sql = !empty($args['has_injection'])
            ? " AND l.injection IS NOT NULL AND l.injection <> ''"
            : '';

        $select = "SELECT l.*, c.comment_content, c.comment_author, p.post_title
             FROM `{$table}` l
             LEFT JOIN `{$comments}` c ON l.comment_id = c.comment_ID
             LEFT JOIN `{$posts}` p ON c.comment_post_ID = p.ID";

        // Table names come from esc_sql(), $order is whitelisted to ASC/DESC, and every
        // caller-supplied value goes through a placeholder. Identifiers and keywords
        // cannot be parameterised in SQL, so the interpolation warnings are unavoidable
        // here rather than a sign of an unchecked value.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

        // The action filter is written out as two branches rather than composed into a
        // dynamic argument list. A spread over array_merge() is correct at runtime but
        // leaves the placeholder/argument count unverifiable by static analysis, and
        // unverifiable is not good enough for SQL construction.
        if (!empty($args['action'])) {
            $query = $wpdb->prepare(
                "{$select}
                 WHERE 1=1 AND l.action = %s{$injection_sql}
                 ORDER BY l.created_at {$order}
                 LIMIT %d OFFSET %d",
                $args['action'],
                $per_page,
                $offset
            );
            $count_query = $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$table}` l WHERE 1=1 AND l.action = %s{$injection_sql}",
                $args['action']
            );
        } else {
            $query = $wpdb->prepare(
                "{$select}
                 WHERE 1=1{$injection_sql}
                 ORDER BY l.created_at {$order}
                 LIMIT %d OFFSET %d",
                $per_page,
                $offset
            );
            $count_query = "SELECT COUNT(*) FROM `{$table}` l WHERE 1=1{$injection_sql}";
        }

        $items = $wpdb->get_results($query);
        $total = (int) $wpdb->get_var($count_query);

        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared

        return [
            'items' => $items ?: [],
            'total' => $total,
            'pages' => ceil($total / $per_page),
        ];
    }

    /**
     * Look up the comment an entry refers to.
     *
     * Re-reviewing from the log screen works from the entry the admin clicked, and the
     * comment is resolved here rather than taken from the request, so the id that gets
     * re-queued is always one this plugin actually recorded a decision for.
     *
     * @return int|null Null when the entry does not exist.
     */
    public function get_comment_id(int $log_id): ?int
    {
        global $wpdb;
        $table = esc_sql(self::get_table_name());

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $id = $wpdb->get_var($wpdb->prepare("SELECT comment_id FROM `{$table}` WHERE id = %d", $log_id));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        return $id === null ? null : (int) $id;
    }

    /**
     * Count entries per action.
     *
     * The log is where a finished review lives, so the approved / rejected / flagged
     * figures on the statistics tab are counted from here rather than from the queue.
     *
     * @return array<string,int> Action name => number of entries.
     */
    public function get_action_counts(): array
    {
        global $wpdb;
        $table = esc_sql(self::get_table_name());

        // Only the esc_sql()'d table name is interpolated; an identifier cannot be a
        // placeholder. No caller value reaches this query at all.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results("SELECT action, COUNT(*) as count FROM `{$table}` GROUP BY action");
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        $counts = [];
        foreach ((array) $rows as $row) {
            $counts[(string) $row->action] = (int) $row->count;
        }

        return $counts;
    }

    /**
     * Delete logs by an array of IDs
     */
    public function delete_by_ids(array $ids): int
    {
        global $wpdb;
        if (empty($ids)) {
            return 0;
        }
        $ids = array_map('absint', $ids);
        $ids = array_filter($ids);
        if (empty($ids)) {
            return 0;
        }
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $table = esc_sql(self::get_table_name());
        // Every id is a placeholder and every value went through absint(); the sniffs
        // cannot see the %d list because it is built at runtime from the id count.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
        $result = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM `{$table}` WHERE id IN ({$placeholders})",
                ...$ids
            )
        );
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $result;
    }

    /**
     * Clear all logs
     */
    public function clear_all(): int
    {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->query("TRUNCATE TABLE `" . esc_sql(self::get_table_name()) . "`");
    }

    /**
     * Cleanup old logs
     */
    public function cleanup(int $days = 30): int
    {
        global $wpdb;

        $table = esc_sql(self::get_table_name());
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM `{$table}` WHERE created_at < %s",
                gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - ($days * DAY_IN_SECONDS))
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $result;
    }
}
