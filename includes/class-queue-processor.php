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

        // Register cron event handlers. The recurring sweep and the one-off run scheduled
        // by ModerationQueue::request_immediate_run() share the same worker.
        add_action('xcra_process_queue', [$this, 'process']);
        add_action('xcra_process_queue_now', [$this, 'process']);

        $settings = get_option('xcra_settings', []);

        // Nothing is queued while moderation is off, so scheduling a recurring sweep for
        // it only costs the site work. WP-Cron is not system cron: every due event is run
        // by a loopback HTTP request that boots WordPress again, so a one-minute schedule
        // on a site that never enabled the plugin is up to ~1440 pointless boots a day.
        if (empty($settings['enabled'])) {
            if (wp_next_scheduled('xcra_process_queue')) {
                wp_clear_scheduled_hook('xcra_process_queue');
            }
        } else {
            // Schedule cron if not already scheduled or if interval changed
            $interval_minutes = max(1, (int) ($settings['cron_interval'] ?? 5));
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
        }

        // Cleanup runs regardless: rows from a period when the plugin was enabled still
        // age out, and twicedaily is negligible next to the queue sweep.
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
        $interval_minutes = max(1, (int) ($settings['cron_interval'] ?? 5));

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
        $seen = [];
        while ($processed < self::BATCH_SIZE) {
            $item = $queue->dequeue();
            if (!$item) {
                break; // No more pending items
            }

            // A transient failure puts the item back to 'pending', and dequeue() always
            // returns the oldest pending row — which is that same item. Without this
            // guard a provider returning 429 for a few seconds would burn all three
            // attempts back-to-back inside one cron tick and bury the comment as an
            // error, instead of retrying on later ticks as the retry design intends.
            if (isset($seen[$item->id])) {
                $queue->update($item->id, [
                    'status' => 'pending',
                    // Undo this speculative claim so the retry budget is not consumed.
                    'attempts' => max(0, ((int) $item->attempts) - 1),
                ]);
                break;
            }
            $seen[$item->id] = true;

            $this->process_item($item, $queue, $agent);
            $processed++;
        }
    }

    /**
     * Process a single queue item
     */
    private function process_item(object $item, ModerationQueue $queue, ModerationAgent $agent): void
    {
        $settings = get_option('xcra_settings', []);

        $comment = get_comment($item->comment_id);
        if (!$comment) {
            // Nothing left to moderate. Recorded as a skip rather than dropped silently,
            // so the item is accounted for somewhere after it leaves the queue.
            $this->finish($queue, $item, 'skip', __('Comment was deleted before review', 'xenon-comment-review-agent'));
            return;
        }

        // An approved comment is normally evidence that a human already decided, so the
        // AI stands down. But when the owner turned on "moderate approved comments" that
        // is exactly the case they asked us to review — WordPress auto-approves anyone
        // with one prior approved comment, which is the hole the setting exists to close.
        // Treating approval as a human decision here made the setting do nothing at all.
        $review_approved = !empty($settings['auto_queue_approved']);
        $externally_moderated = ($comment->comment_approved === '1' && !$review_approved)
            || $comment->comment_approved === 'trash'
            || $comment->comment_approved === 'spam';

        if ($externally_moderated) {
            // dequeue() has already counted this run, so attempts === 1 is the first pass.
            if ((int) $item->attempts <= 1) {
                $this->finish($queue, $item, 'skip', __('Comment was already manually moderated', 'xenon-comment-review-agent'));
                return;
            }
            // A spam verdict is not re-litigated: Akismet and the like are a separate
            // signal, and a model that can be talked into approving must not be able to
            // overturn them.
            if ($comment->comment_approved === 'spam') {
                $this->finish($queue, $item, 'skip', __('Comment was marked as spam outside the plugin', 'xenon-comment-review-agent'));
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
            // wp_strip_all_tags() also drops the contents of script and style blocks,
            // which would otherwise reach the model as if they were article text.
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

        // Run AI Agent moderation
        $result = $agent->moderate($context);

        // Record the scan before branching on success. moderate() populates `injection`
        // on its failure paths too, and dropping it there would contradict the promise
        // that detection is always recorded — a payload aimed at a site with a broken
        // API key would otherwise leave no badge and no audit row.
        $signals = $this->record_injection($comment, $result);

        if (!$result['success']) {
            // Check if max attempts reached. dequeue() already counted this run.
            $attempts = (int) $item->attempts;
            if ($attempts >= self::MAX_ATTEMPTS) {
                $queue->update($item->id, [
                    'status' => 'error',
                    // Provider error text is external input like any other; clamp it so a
                    // gateway that echoes the request body cannot dump the whole prompt
                    // into the queue table.
                    'reason' => PromptGuard::clamp_reason(
                        (string) ($result['error'] ?? __('Max attempts reached', 'xenon-comment-review-agent'))
                    ),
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
        $result = $this->enforce_injection_policy($result, $signals, $settings);

        // Apply moderation result
        $this->apply_result($comment, $result);

        // Hand the decision over to the audit log and drop the item from the queue.
        $this->finish($queue, $item, $result['action'], $result['reason'], [
            'ai_provider' => $settings['ai_provider'] ?? 'openai',
            'ai_model' => $settings['ai_model'] ?? '',
            'usage' => $result['usage'],
            'injection' => $signals,
        ]);
    }

    /**
     * Record an outcome in the audit log and remove the item from the queue.
     *
     * The queue is the list of work still to be done; once a comment has an outcome it
     * belongs in the log. Previously a decided item stayed in the queue as a 'completed'
     * row *and* got a log entry, so the same review existed twice and the "pending
     * review" screen filled up with things that had already been decided.
     *
     * The log write is unconditional now. It used to follow an "enable audit log"
     * setting that defaulted to off — survivable while the queue kept its own copy, but
     * not once this is the only surviving record of what the plugin did to someone's
     * comments. Retention stays under the owner's control through cleanup_days.
     *
     * @param string $action One of approve/reject/flag, or 'skip' when no review ran.
     */
    private function finish(ModerationQueue $queue, object $item, string $action, string $reason, array $meta = []): void
    {
        // A skip never reaches apply_result(), so the "queued" marker enqueue() wrote
        // would stay on the comment and the comments screen would keep showing
        // "⏳ Queued" for something that is no longer queued at all. Cleared only while
        // it still reads 'queued' — a real verdict from an earlier pass is left alone.
        if ($action === 'skip' && get_comment_meta((int) $item->comment_id, '_xcra_result', true) === 'queued') {
            delete_comment_meta((int) $item->comment_id, '_xcra_result');
            delete_comment_meta((int) $item->comment_id, '_xcra_reason');
        }

        $logged = AuditLog::get_instance()->log((int) $item->comment_id, $action, $reason, $meta);

        if ($logged === null) {
            // The insert failed — a missing column, a table that never got created. Do
            // not delete the last remaining trace of this review on the way out; leave
            // the old-style completed row behind instead, which cleanup() still ages out.
            $map = ['approve' => 'approved', 'reject' => 'rejected', 'flag' => 'flagged'];
            $queue->update((int) $item->id, [
                'status' => 'completed',
                'result' => $map[$action] ?? null,
                'reason' => $reason,
                'ai_provider' => $meta['ai_provider'] ?? null,
                'ai_model' => $meta['ai_model'] ?? null,
                'processed_at' => current_time('mysql'),
            ]);
            return;
        }

        $queue->delete((int) $item->id);
    }

    /**
     * Persist the scan result on the comment, whether or not the AI call succeeded.
     *
     * Separated from the blocking policy so it can run on the failure path too: the
     * detection is a record of what was attempted and does not depend on the model
     * having produced a verdict.
     *
     * @return string Comma-joined signal names, empty when nothing matched.
     */
    private function record_injection(\WP_Comment $comment, array $result): string
    {
        $scan = $result['injection'] ?? ['detected' => false, 'signals' => []];

        if (empty($scan['detected'])) {
            // Clear any stale badge from an earlier pass over this comment.
            delete_comment_meta($comment->comment_ID, '_xcra_injection');
            return '';
        }

        $signals = implode(', ', array_map('sanitize_key', (array) ($scan['signals'] ?? [])));
        update_comment_meta($comment->comment_ID, '_xcra_injection', $signals);

        return $signals;
    }

    /**
     * Apply the blocking policy for a detected injection attempt.
     *
     * Whether a hit changes the outcome is the site owner's call via the injection_block
     * setting — the patterns are deliberately narrow, but an article that genuinely
     * discusses AI moderation can still trip them, and on such a site the owner may
     * prefer detection without enforcement.
     *
     * Only an approve decision is downgraded. If the model already chose to reject,
     * overriding that to flag would make the outcome weaker rather than safer.
     *
     * @return array The result array, possibly with its action downgraded to flag.
     */
    private function enforce_injection_policy(array $result, string $signals, array $settings): array
    {
        if ($signals === '' || empty($settings['injection_block']) || $result['action'] !== 'approve') {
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
                // Put the comment on hold rather than assuming it already is. "Block
                // auto-approval" has to mean "ensure not approved", not merely "skip the
                // approve call" — otherwise any future change to the skip logic above
                // turns this backstop into a no-op without anything looking wrong here.
                if ($comment->comment_approved !== '0') {
                    wp_set_comment_status($comment->comment_ID, 'hold');
                }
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
