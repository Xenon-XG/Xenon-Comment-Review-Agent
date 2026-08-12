<?php
/**
 * Moderation Queue
 *
 * Manages the custom database table for the comment moderation queue.
 * Comments enter the queue when submitted and are processed asynchronously.
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

class ModerationQueue
{
    private static $instance = null;

    /**
     * How long an item may stay in 'processing' before it is considered abandoned.
     * The AI request itself is capped at 120s, so anything past this window means
     * the worker died (PHP timeout, fatal error, killed cron).
     */
    const STALE_PROCESSING_MINUTES = 10;

    /** Number of candidates to try claiming before giving up in one dequeue() call. */
    const CLAIM_ATTEMPTS = 5;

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
        return $wpdb->prefix . 'xcra_queue';
    }

    /**
     * Create the queue table
     */
    public static function create_table(): void
    {
        global $wpdb;
        $table_name = self::get_table_name();
        $charset_collate = $wpdb->get_charset_collate();

        // See the note in AuditLog::create_table(): "IF NOT EXISTS" breaks dbDelta's
        // table-name parsing and disables schema upgrades entirely.
        $sql = "CREATE TABLE `{$table_name}` (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            comment_id BIGINT UNSIGNED NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            result VARCHAR(20) DEFAULT NULL,
            reason TEXT DEFAULT NULL,
            ai_provider VARCHAR(50) DEFAULT NULL,
            ai_model VARCHAR(100) DEFAULT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            processed_at DATETIME DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY idx_status (status),
            KEY idx_comment_id (comment_id),
            KEY idx_created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    /**
     * Add a comment to the moderation queue
     */
    public function enqueue(int $comment_id): ?int
    {
        global $wpdb;
        $table = esc_sql(self::get_table_name());

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $existing = $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT id FROM `{$table}` WHERE comment_id = %d AND status IN ('pending', 'processing')",
                $comment_id
            )
        );

        if ($existing) {
            self::request_immediate_run();
            return (int) $existing;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $inserted = $wpdb->insert(
            self::get_table_name(),
            [
                'comment_id' => $comment_id,
                'status' => 'pending',
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%s', '%s']
        );

        if ($inserted) {
            update_comment_meta($comment_id, '_xcra_result', 'queued');
            self::request_immediate_run();
            return (int) $wpdb->insert_id;
        }

        return null;
    }

    /**
     * Ask for the queue to be processed as soon as the site is next hit.
     *
     * WP-Cron has no scheduler of its own: a due event only runs when some page load
     * notices it and fires a loopback request. Without this, a comment waited for the
     * recurring sweep — up to the configured interval, and longer on a quiet site where
     * nothing triggers cron at all. Scheduling a one-off here means the redirect that
     * follows the visitor's own comment submission is usually the page load that runs it,
     * so moderation happens within seconds while the recurring sweep drops to a safety net.
     *
     * A distinct hook from the recurring one on purpose: wp_schedule_single_event()
     * refuses to schedule when the same hook already has an event within ten minutes, and
     * the recurring sweep would always be inside that window.
     */
    public static function request_immediate_run(): void
    {
        if (!wp_next_scheduled('xcra_process_queue_now')) {
            wp_schedule_single_event(time(), 'xcra_process_queue_now');
        }
    }

    /**
     * Claim the next pending item from the queue.
     *
     * The claim is done with an optimistic lock: we read a candidate, then update it
     * only if it is still 'pending'. If a concurrent worker (another cron run, or a
     * manual /process trigger) got there first the update affects 0 rows and we move
     * on to the next candidate. Without this, the same comment could be moderated
     * twice — double API cost and duplicate audit log entries.
     *
     * @return object|null The claimed item, with `attempts` already reflecting this run.
     */
    public function dequeue(): ?object
    {
        global $wpdb;
        $table = esc_sql(self::get_table_name());

        for ($i = 0; $i < self::CLAIM_ATTEMPTS; $i++) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $item = $wpdb->get_row(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    "SELECT * FROM `{$table}` WHERE status = %s ORDER BY created_at ASC LIMIT 1",
                    'pending'
                )
            );

            if (!$item) {
                return null;
            }

            $attempts = ((int) $item->attempts) + 1;

            // Claim it — only succeeds if nobody else changed the status meanwhile.
            // processed_at doubles as the claim timestamp so requeue_stale() can
            // detect workers that died mid-flight.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $claimed = $wpdb->update(
                self::get_table_name(),
                [
                    'status' => 'processing',
                    'attempts' => $attempts,
                    'processed_at' => current_time('mysql'),
                ],
                ['id' => $item->id, 'status' => 'pending'],
                ['%s', '%d', '%s'],
                ['%d', '%s']
            );

            if ($claimed) {
                $item->status = 'processing';
                $item->attempts = $attempts;
                return $item;
            }
            // Lost the race — try the next candidate.
        }

        return null;
    }

    /**
     * Return abandoned 'processing' items to the pending state.
     *
     * dequeue() only picks up 'pending' rows, so an item whose worker died would
     * otherwise stay in 'processing' forever and the comment would never leave
     * the hold queue. Items that already exhausted their retries are marked as
     * errors instead of looping indefinitely.
     *
     * @param int $max_attempts Attempts after which a stale item becomes an error.
     * @return int Number of rows reset or errored.
     */
    public function requeue_stale(int $max_attempts = 3): int
    {
        global $wpdb;

        $table = esc_sql(self::get_table_name());
        $cutoff = gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - (self::STALE_PROCESSING_MINUTES * MINUTE_IN_SECONDS));

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // Rows claimed before the plugin tracked claim times have a NULL processed_at;
        // fall back to created_at so pre-upgrade leftovers are recovered too.
        $errored = (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$table}`
                 SET status = 'error', reason = %s
                 WHERE status = 'processing'
                   AND attempts >= %d
                   AND COALESCE(processed_at, created_at) < %s",
                __('Processing timed out', 'xenon-comment-review-agent'),
                $max_attempts,
                $cutoff
            )
        );

        $requeued = (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE `{$table}`
                 SET status = 'pending'
                 WHERE status = 'processing'
                   AND attempts < %d
                   AND COALESCE(processed_at, created_at) < %s",
                $max_attempts,
                $cutoff
            )
        );

        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        return $errored + $requeued;
    }

    /**
     * Update a queue item
     */
    public function update(int $id, array $data): bool
    {
        global $wpdb;
        // A custom table has no WordPress cache layer to go through.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->update(self::get_table_name(), $data, ['id' => $id]);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $result !== false;
    }

    /**
     * Get queue items with pagination and filtering
     */
    public function get_items(array $args = []): array
    {
        global $wpdb;

        $defaults = [
            'status' => '',
            'per_page' => 20,
            'page' => 1,
            'orderby' => 'created_at',
            'order' => 'DESC',
        ];
        $args = wp_parse_args($args, $defaults);
        $table = esc_sql(self::get_table_name());
        $comments = esc_sql($wpdb->comments);
        $posts = esc_sql($wpdb->posts);

        // Clamp before any arithmetic. absint() of a fractional value such as 0.5 is 0,
        // which would make the pages division below a fatal DivisionByZeroError on PHP 8,
        // and a non-numeric string would fault on the subtraction itself.
        $per_page = max(1, min(100, absint($args['per_page'])));
        $page = max(1, absint($args['page']));
        $offset = ($page - 1) * $per_page;
        $allowed_orderby = ['created_at', 'processed_at', 'status'];
        $orderby = in_array($args['orderby'], $allowed_orderby, true) ? $args['orderby'] : 'created_at';
        $order = strtoupper($args['order']) === 'ASC' ? 'ASC' : 'DESC';

        $select_fields = "q.*, c.comment_content, c.comment_author, c.comment_author_email,
                          c.comment_date, p.post_title";
        $joins = "LEFT JOIN `{$comments}` c ON q.comment_id = c.comment_ID
                  LEFT JOIN `{$posts}` p ON c.comment_post_ID = p.ID";

        // All table names from esc_sql(), $orderby whitelisted, $order constrained to ASC/DESC.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter

        if (!empty($args['status'])) {
            $query = $wpdb->prepare(
                "SELECT {$select_fields}
                 FROM `{$table}` q {$joins}
                 WHERE q.status = %s
                 ORDER BY q.`{$orderby}` {$order}
                 LIMIT %d OFFSET %d",
                $args['status'],
                $per_page,
                $offset
            );
            $count_query = $wpdb->prepare(
                "SELECT COUNT(*) FROM `{$table}` q WHERE q.status = %s",
                $args['status']
            );
        } else {
            // Unfiltered means "everything still open", not "everything ever queued".
            // A decided item now lives in the audit log; the only 'completed' rows left
            // are leftovers from before that change, or from a failed log write. Filtered
            // out here rather than deleted on upgrade — cleanup() ages them out anyway,
            // and destroying somebody's history during an update is not worth the tidiness.
            $query = $wpdb->prepare(
                "SELECT {$select_fields}
                 FROM `{$table}` q {$joins}
                 WHERE q.status <> 'completed'
                 ORDER BY q.`{$orderby}` {$order}
                 LIMIT %d OFFSET %d",
                $per_page,
                $offset
            );
            $count_query = "SELECT COUNT(*) FROM `{$table}` q WHERE q.status <> 'completed'";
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
     * Get queue statistics.
     *
     * Two sources now, because the data lives in two places: work still outstanding is
     * counted here, and everything already decided is counted in the audit log. The
     * decided figures therefore follow the log's retention — clearing it, or letting
     * entries age past cleanup_days, lowers them.
     */
    public function get_stats(): array
    {
        global $wpdb;
        $table = esc_sql(self::get_table_name());

        // The only interpolated value is the esc_sql()'d table name; a table identifier
        // cannot be passed as a placeholder.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter
        $stats = $wpdb->get_results(
            "SELECT status, COUNT(*) as count FROM `{$table}` WHERE status <> 'completed' GROUP BY status"
        );
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        $result = [
            'total' => 0,
            'pending' => 0,
            'processing' => 0,
            'completed' => 0,
            'error' => 0,
            'approved' => 0,
            'rejected' => 0,
            'flagged' => 0,
            'skipped' => 0,
        ];

        foreach ((array) $stats as $row) {
            if (isset($result[$row->status])) {
                $result[$row->status] += (int) $row->count;
            }
        }

        $actions = AuditLog::get_instance()->get_action_counts();
        $result['approved'] = $actions['approve'] ?? 0;
        $result['rejected'] = $actions['reject'] ?? 0;
        $result['flagged'] = $actions['flag'] ?? 0;
        $result['skipped'] = $actions['skip'] ?? 0;

        // 'completed' is the denominator the approval-rate percentages divide by, so it
        // counts verdicts only. A skip means no review happened, and folding those in
        // would make the three rates add up to less than 100% for no stated reason.
        $result['completed'] = $result['approved'] + $result['rejected'] + $result['flagged'];
        $result['total'] = $result['pending'] + $result['processing'] + $result['error']
            + $result['completed'] + $result['skipped'];

        return $result;
    }

    /**
     * Retry a failed queue item.
     *
     * The attempt counter is reset along with the status. Without that, an item that
     * had already used its three attempts came back with the counter still at three,
     * so the first failure after the retry buried it again immediately — "retry" gave
     * one shot rather than a fresh budget. Only an administrator can reach this, so
     * there is no path for the reset to be triggered in a loop.
     */
    public function retry(int $id): bool
    {
        return $this->update($id, [
            'status' => 'pending',
            'result' => null,
            'reason' => null,
            'attempts' => 0,
            'processed_at' => null,
        ]);
    }

    /**
     * Delete a queue item
     */
    public function delete(int $id): bool
    {
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->delete(self::get_table_name(), ['id' => $id], ['%d']);
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $deleted !== false;
    }

    /**
     * Cleanup old completed items
     */
    public function cleanup(int $days = 30): int
    {
        global $wpdb;

        $table = esc_sql(self::get_table_name());
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $result = (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM `{$table}` WHERE status IN ('completed', 'error') AND created_at < %s",
                gmdate('Y-m-d H:i:s', strtotime(current_time('mysql')) - ($days * DAY_IN_SECONDS))
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return $result;
    }
}
