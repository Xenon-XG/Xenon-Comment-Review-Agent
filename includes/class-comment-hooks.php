<?php
/**
 * Comment Hooks
 *
 * Integrates with WordPress comment system to intercept new comments
 * and add them to the moderation queue.
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

class CommentHooks
{
    private static $instance = null;

    public static function get_instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        // Hook into new comment submission
        add_action('comment_post', [$this, 'on_comment_post'], 10, 3);
        add_action('rest_insert_comment', [$this, 'on_rest_insert_comment'], 10, 3);

        // Add AI moderation status column to comments list
        add_filter('manage_edit-comments_columns', [$this, 'add_columns']);
        add_action('manage_comments_custom_column', [$this, 'render_column'], 10, 2);

        // Add row action for re-moderation
        add_filter('comment_row_actions', [$this, 'add_row_actions'], 10, 2);

        // Handle re-moderation action
        add_action('admin_init', [$this, 'handle_remoderate_action']);
    }

    /**
     * Called when a new comment is posted
     *
     * @param int        $comment_id       The comment ID
     * @param int|string $comment_approved 1 if approved, 0 if pending, 'spam' if spam
     * @param array      $commentdata     Comment data array
     */
    public function on_comment_post(int $comment_id, $comment_approved, array $commentdata): void
    {
        $settings = get_option('xcra_settings', []);
        $enabled = $settings['enabled'] ?? false;

        if (!$enabled) {
            return;
        }

        // Skip spam comments
        if ($comment_approved === 'spam') {
            return;
        }

        // Skip if user is admin and skip_admins is enabled
        $skip_admins = $settings['skip_admins'] ?? true;
        if ($skip_admins && isset($commentdata['user_id']) && $commentdata['user_id'] > 0) {
            $user = get_userdata($commentdata['user_id']);
            if ($user && $user->has_cap('manage_options')) {
                return;
            }
        }

        // Skip if already approved (e.g., whitelisted users)
        // Only queue comments that are pending moderation
        if ($comment_approved == 1) {
            // If auto_queue_approved is enabled, also queue approved comments
            $auto_queue_approved = $settings['auto_queue_approved'] ?? false;
            if (!$auto_queue_approved) {
                return;
            }
        }

        // Add to moderation queue
        $queue = ModerationQueue::get_instance();
        $queue->enqueue($comment_id);
    }

    /**
     * Queue new public comments after the REST controller has applied their status.
     */
    public function on_rest_insert_comment(\WP_Comment $comment, \WP_REST_Request $request, bool $creating): void
    {
        // Core stores editor Notes and reactions as separate comment types.
        if (!$creating || !in_array($comment->comment_type, ['', 'comment'], true)) {
            return;
        }

        if (!in_array($comment->comment_approved, [0, '0', 1, '1'], true)) {
            return;
        }

        $this->on_comment_post((int) $comment->comment_ID, $comment->comment_approved, [
            'user_id' => (int) $comment->user_id,
        ]);
    }

    /**
     * Add AI moderation column to comments list
     */
    public function add_columns(array $columns): array
    {
        $new_columns = [];
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ($key === 'comment') {
                $new_columns['ai_moderation'] = __('AI Review', 'xenon-comment-review-agent');
            }
        }
        return $new_columns;
    }

    /**
     * Render the AI moderation column content
     */
    public function render_column(string $column, int $comment_id): void
    {
        if ($column !== 'ai_moderation') {
            return;
        }

        $result = get_comment_meta($comment_id, '_xcra_result', true);
        $reason = get_comment_meta($comment_id, '_xcra_reason', true);

        if ($result === 'queued') {
            echo wp_kses_post('<span style="color:#996800">⏳ ' . esc_html__('Queued', 'xenon-comment-review-agent') . '</span>');
            return;
        }

        if (empty($result)) {
            echo '—';
            return;
        }

        // The reason is model-authored text influenced by the commenter, so it is
        // labelled as such rather than presented as the plugin's own verdict.
        $hint = esc_attr(__('AI-written reason (influenced by the comment itself, treat as advisory): ', 'xenon-comment-review-agent') . $reason);

        $labels = [
            'approved' => '<span style="color:#46b450" title="' . $hint . '">✅ ' . esc_html__('Approved', 'xenon-comment-review-agent') . '</span>',
            'rejected' => '<span style="color:#dc3232" title="' . $hint . '">🚫 ' . esc_html__('Rejected', 'xenon-comment-review-agent') . '</span>',
            'flagged' => '<span style="color:#996800" title="' . $hint . '">⚠️ ' . esc_html__('Needs review', 'xenon-comment-review-agent') . '</span>',
        ];

        $output = $labels[$result] ?? '—';

        // Surface an attempted prompt injection even when the site has blocking off.
        $injection = get_comment_meta($comment_id, '_xcra_injection', true);
        if (!empty($injection)) {
            $output .= '<br><span style="color:#d63638" title="' . esc_attr(
                /* translators: %s: matched detection signal names */
                sprintf(__('Matched signals: %s', 'xenon-comment-review-agent'), $injection)
            ) . '">🛡️ ' . esc_html__('Possible prompt injection', 'xenon-comment-review-agent') . '</span>';
        }

        echo wp_kses_post($output);
    }

    /**
     * Add "Re-moderate" row action
     */
    public function add_row_actions(array $actions, \WP_Comment $comment): array
    {
        $settings = get_option('xcra_settings', []);
        if (empty($settings['enabled'])) {
            return $actions;
        }

        $url = wp_nonce_url(
            admin_url('comment.php?action=xcra_remoderate&c=' . $comment->comment_ID),
            'xcra_remoderate_' . $comment->comment_ID
        );

        $actions['xcra_remoderate'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url($url),
            esc_html__('Re-run AI review', 'xenon-comment-review-agent')
        );

        return $actions;
    }

    /**
     * Handle re-moderation action
     */
    public function handle_remoderate_action(): void
    {
        if (!isset($_GET['action']) || $_GET['action'] !== 'xcra_remoderate') {
            return;
        }

        $comment_id = isset($_GET['c']) ? absint($_GET['c']) : 0;
        if (!$comment_id) {
            return;
        }

        check_admin_referer('xcra_remoderate_' . $comment_id);

        if (!current_user_can('moderate_comments')) {
            wp_die(esc_html__('You do not have permission to do this.', 'xenon-comment-review-agent'));
        }

        // Set comment back to pending
        wp_set_comment_status($comment_id, 'hold');

        // Clear old meta
        delete_comment_meta($comment_id, '_xcra_result');
        delete_comment_meta($comment_id, '_xcra_reason');
        delete_comment_meta($comment_id, '_xcra_injection');

        // Re-queue
        ModerationQueue::get_instance()->enqueue($comment_id);

        wp_safe_redirect(admin_url('edit-comments.php?xcra_remoderated=1'));
        exit;
    }
}
