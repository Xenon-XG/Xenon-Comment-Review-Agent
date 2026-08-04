<?php
/**
 * Queue Processor
 *
 * Processes the moderation queue via WP-Cron.
 * Dequeues pending comments, runs AI Agent moderation, and applies results.
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

class QueueProcessor
{
    private static $instance = null;

    /** Maximum items to process per cron run */
    const BATCH_SIZE = 5;

    /** Maximum retry attempts before marking as error */
    const MAX_ATTEMPTS = 3;

    public static function get_instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        // Register custom cron interval
        add_filter('cron_schedules', [$this, 'add_cron_interval']);

        // Register cron event handler
        add_action('xcra_process_queue', [$this, 'process']);

        // Schedule cron if not already scheduled or if interval changed
        $settings = get_option('xcra_settings', []);
        $interval_minutes = max(1, (int) ($settings['cron_interval'] ?? 1));
        $schedule_name = 'xcra_every_' . $interval_minutes . '_min';

        $next = wp_next_scheduled('xcra_process_queue');
        if ($next) {
            // Check if schedule changed
            $current_schedule = wp_get_schedule('xcra_process_queue');
            if ($current_schedule !== $schedule_name) {
                wp_clear_scheduled_hook('xcra_process_queue');
                wp_schedule_event(time(), $schedule_name, 'xcra_process_queue');
            }
        } else {
            wp_schedule_event(time(), $schedule_name, 'xcra_process_queue');
        }

        // Cleanup old records twice daily
        add_action('xcra_cleanup', [$this, 'cleanup']);
        if (!wp_next_scheduled('xcra_cleanup')) {
            wp_schedule_event(time(), 'twicedaily', 'xcra_cleanup');
        }
    }

    /**
     * Add custom cron interval based on settings
     */
    public function add_cron_interval(array $schedules): array
    {
        $settings = get_option('xcra_settings', []);
        $interval_minutes = max(1, (int) ($settings['cron_interval'] ?? 1));

        $schedules['xcra_every_' . $interval_minutes . '_min'] = [
            'interval' => $interval_minutes * 60,
            /* translators: %d: number of minutes */
            'display' => sprintf(__('Every %d Minute(s)', 'xenon-comment-review-agent'), $interval_minutes),
        ];
        return $schedules;
    }

    /**
     * Process queue items
     */
    public function process(): void
    {
        $settings = get_option('xcra_settings', []);
        $enabled = $settings['enabled'] ?? false;

        if (!$enabled) {
            return;
        }

        $queue = ModerationQueue::get_instance();
        $agent = ModerationAgent::get_instance();

        // Recover items whose worker died mid-flight before claiming new ones.
        $queue->requeue_stale(self::MAX_ATTEMPTS);

        $processed = 0;
        while ($processed < self::BATCH_SIZE) {
            $item = $queue->dequeue();
            if (!$item) {
                break; // No more pending items
            }

            $this->process_item($item, $queue, $agent);
            $processed++;
        }
    }

    /**
     * Process a single queue item
     */
    private function process_item(object $item, ModerationQueue $queue, ModerationAgent $agent): void
    {
        $comment = get_comment($item->comment_id);
        if (!$comment) {
            // Comment was deleted
            $queue->update($item->id, [
                'status' => 'completed',
                'result' => 'rejected',
                'reason' => __('Comment was deleted', 'xenon-comment-review-agent'),
                'processed_at' => current_time('mysql'),
            ]);
            return;
        }

        // Skip if comment was already manually moderated (only on first processing —
        // dequeue() has already counted this run, so attempts === 1 means first pass).
        // On a retry, reset the comment to hold so the AI can re-evaluate it.
        if ($comment->comment_approved === '1' || $comment->comment_approved === 'trash' || $comment->comment_approved === 'spam') {
            if ((int) $item->attempts <= 1) {
                // First processing — comment was moderated outside the plugin
                $queue->update($item->id, [
                    'status' => 'completed',
                    'result' => 'approved',
                    'reason' => __('Comment was already manually moderated', 'xenon-comment-review-agent'),
                    'processed_at' => current_time('mysql'),
                ]);
                return;
            }
            // Retry — reset comment to hold so AI re-evaluates
            wp_set_comment_status($comment->comment_ID, 'hold');
        }

        // Build context for the agent
        $post = get_post($comment->comment_post_ID);
        $context = [
            'comment_content' => $comment->comment_content,
            'author_name' => $comment->comment_author,
            'author_email' => $comment->comment_author_email,
            'author_ip' => $comment->comment_author_IP,
            'post_title' => $post ? $post->post_title : '',
            // wp_strip_all_tags() rather than strip_tags(): it also drops the contents of
            // script and style blocks, which would otherwise reach the model as text.
            'post_excerpt' => $post ? wp_trim_words(strip_shortcodes(wp_strip_all_tags($post->post_content)), 100, '...') : '',
        ];

        // If it's a reply, include the parent comment — but only if it is published.
        // An unapproved parent is visitor-controlled text that never passed review, so
        // feeding it to the model would hand an attacker a free injection channel:
        // post a payload as comment A, reply to it with comment B, and A reaches the
        // prompt while judging B even though A itself was never approved.
        if ($comment->comment_parent) {
            $parent = get_comment($comment->comment_parent);
            if ($parent && $parent->comment_approved === '1') {
                $context['parent_comment'] = $parent->comment_content;
            }
        }

        $settings = get_option('xcra_settings', []);

        // Run AI Agent moderation
        $result = $agent->moderate($context);

        if (!$result['success']) {
            // Check if max attempts reached. dequeue() already counted this run.
            $attempts = (int) $item->attempts;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $queue->update($item->id, [
                    'status' => 'error',
                    'reason' => $result['error'] ?? __('Max attempts reached', 'xenon-comment-review-agent'),
                    'processed_at' => current_time('mysql'),
                ]);
            } else {
                // Reset to pending for retry
                $queue->update($item->id, [
                    'status' => 'pending',
                ]);
            }
            return;
        }

        // Enforce the injection backstop before anything is applied.
        $result = $this->enforce_injection_policy($comment, $result, $settings);

        // Apply moderation result
        $this->apply_result($comment, $result);

        // Update queue item
        $queue->update($item->id, [
            'status' => 'completed',
            'result' => $result['action'] === 'approve' ? 'approved' : ($result['action'] === 'reject' ? 'rejected' : 'flagged'),
            'reason' => $result['reason'],
            'ai_provider' => $settings['ai_provider'] ?? 'openai',
            'ai_model' => $settings['ai_model'] ?? '',
            'processed_at' => current_time('mysql'),
        ]);

        // Log to the audit log. Routine decisions follow the audit_log_enabled setting,
        // but a detected injection attempt is always recorded: that setting defaults to
        // off, so honouring it here would mean attacks are silently discarded on a fresh
        // install — exactly the visibility the detection exists to provide.
        $signals = $result['injection_signals'] ?? '';
        if (!empty($settings['audit_log_enabled']) || $signals !== '') {
            AuditLog::get_instance()->log(
                $item->comment_id,
                $result['action'],
                $result['reason'],
                [
                    'ai_provider' => $settings['ai_provider'] ?? 'openai',
                    'ai_model' => $settings['ai_model'] ?? '',
                    'usage' => $result['usage'],
                    'injection' => $signals,
                ]
            );
        }
    }

    /**
     * Record prompt-injection signals and apply the blocking policy.
     *
     * Detection itself always runs and is always recorded, so the site owner can see
     * what is being attempted. Whether a hit changes the outcome is their call via the
     * injection_block setting — the patterns are deliberately narrow, but an article
     * that genuinely discusses AI moderation can still trip them, and on such a site
     * the owner may prefer detection without enforcement.
     *
     * Only an approve decision is downgraded. If the model already chose to reject,
     * overriding that to flag would make the outcome weaker rather than safer.
     *
     * @return array The result array, possibly with its action downgraded to flag.
     */
    private function enforce_injection_policy(\WP_Comment $comment, array $result, array $settings): array
    {
        $scan = $result['injection'] ?? ['detected' => false, 'signals' => []];

        if (empty($scan['detected'])) {
            // Clear any stale badge from an earlier pass over this comment.
            delete_comment_meta($comment->comment_ID, '_xcra_injection');
            return $result;
        }

        $signals = implode(', ', array_map('sanitize_key', (array) ($scan['signals'] ?? [])));
        update_comment_meta($comment->comment_ID, '_xcra_injection', $signals);
        $result['injection_signals'] = $signals;

        if (empty($settings['injection_block']) || $result['action'] !== 'approve') {
            return $result;
        }

        $result['action'] = 'flag';
        $result['reason'] = PromptGuard::clamp_reason(sprintf(
            /* translators: 1: matched detection signal names, 2: the AI's original reason */
            __('[Held — prompt-injection signals detected: %1$s] The AI wanted to approve this comment: %2$s', 'xenon-comment-review-agent'),
            $signals,
            $result['reason']
        ));

        return $result;
    }

    /**
     * Apply the moderation result to the comment
     */
    private function apply_result(\WP_Comment $comment, array $result): void
    {
        switch ($result['action']) {
            case 'approve':
                wp_set_comment_status($comment->comment_ID, 'approve');
                // Store AI moderation meta
                update_comment_meta($comment->comment_ID, '_xcra_result', 'approved');
                update_comment_meta($comment->comment_ID, '_xcra_reason', $result['reason']);
                break;

            case 'reject':
                wp_set_comment_status($comment->comment_ID, 'trash');
                update_comment_meta($comment->comment_ID, '_xcra_result', 'rejected');
                update_comment_meta($comment->comment_ID, '_xcra_reason', $result['reason']);
                break;

            case 'flag':
            default:
                // Keep as pending (hold) but mark as flagged
                update_comment_meta($comment->comment_ID, '_xcra_result', 'flagged');
                update_comment_meta($comment->comment_ID, '_xcra_reason', $result['reason']);
                break;
        }
    }

    /**
     * Cleanup old records
     */
    public function cleanup(): void
    {
        $settings = get_option('xcra_settings', []);
        $days = $settings['cleanup_days'] ?? 30;

        ModerationQueue::get_instance()->cleanup($days);
        AuditLog::get_instance()->cleanup($days);
    }
}
