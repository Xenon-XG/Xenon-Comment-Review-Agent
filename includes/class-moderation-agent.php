<?php
/**
 * Moderation Agent
 *
 * The core AI Agent that analyzes comments and makes moderation decisions.
 * Uses function calling (tool use) to execute approve/reject/flag actions.
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

class ModerationAgent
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
     * Get the default system prompt
     */
    public function get_default_system_prompt(): string
    {
        return "You are an AI comment moderation agent for a website. Your job is to review user comments and decide whether to approve, reject, or flag them for human review.\n\n" .
        "## Moderation Rules:\n\n" .
        "**APPROVE** a comment if it:\n" .
        "- Is a genuine, relevant response to the article\n" .
        "- Contains constructive feedback, questions, or opinions\n" .
        "- Is polite and respectful, even if critical\n" .
        "- May contain minor grammar or spelling errors (that's fine)\n\n" .
        "**REJECT** a comment if it:\n" .
        "- Is obvious spam (ads, promotional links, unrelated products)\n" .
        "- Contains hate speech, slurs, or severe harassment\n" .
        "- Is clearly automated/bot-generated gibberish\n" .
        "- Contains malicious links or phishing attempts\n" .
        "- Is purely offensive with no constructive value\n\n" .
        "**FLAG FOR REVIEW** a comment if:\n" .
        "- You are unsure about the intent (could be sarcasm, cultural context)\n" .
        "- It contains mild profanity but might be acceptable in context\n" .
        "- It discusses sensitive topics that require human judgment\n" .
        "- It seems borderline between acceptable and unacceptable\n\n" .
        "## Important:\n" .
        "- Always provide a clear, concise reason for your decision\n" .
        "- Consider the context of the article when judging relevance\n" .
        "- Be fair and unbiased in your moderation\n" .
        "- When in doubt, flag for human review rather than rejecting\n" .
        "- Provide your reason in the same language as the comment";
    }

    /**
     * Get the tool definitions for function calling
     */
    public function get_tools(): array
    {
        return [
            [
                'name' => 'approve_comment',
                'description' => 'Approve the comment for publication. Use this when the comment is genuine, relevant, and follows community guidelines.',
                'parameters' => [
                    'type' => 'object',
                    'required' => ['reason'],
                    'properties' => [
                        'reason' => [
                            'type' => 'string',
                            'description' => 'Brief explanation of why the comment is approved. Use the same language as the comment.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'reject_comment',
                'description' => 'Reject the comment and move it to trash. Use this for spam, hate speech, or clearly harmful content.',
                'parameters' => [
                    'type' => 'object',
                    'required' => ['reason'],
                    'properties' => [
                        'reason' => [
                            'type' => 'string',
                            'description' => 'Brief explanation of why the comment is rejected. Use the same language as the comment.',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'flag_for_review',
                'description' => 'Flag the comment for human review. Use this when you are unsure or the comment requires human judgment.',
                'parameters' => [
                    'type' => 'object',
                    'required' => ['reason'],
                    'properties' => [
                        'reason' => [
                            'type' => 'string',
                            'description' => 'Brief explanation of why the comment needs human review. Use the same language as the comment.',
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Build the user message with comment context.
     *
     * Every visitor-controlled value goes inside a single fence whose delimiter carries
     * a per-request nonce, so nothing in the data can close the fence and be read as an
     * instruction. The previous format interleaved untrusted text with Markdown headings
     * identical to the ones the prompt itself used, which let a comment impersonate the
     * prompt's own structure.
     *
     * @param array  $context Raw comment context.
     * @param string $nonce   Per-request fence token.
     */
    private function build_user_message(array $context, string $nonce): string
    {
        $parts = [];

        $parts[] = 'Review the visitor comment contained in the block below.';
        $parts[] = '';
        $parts[] = PromptGuard::open_tag($nonce);

        $parts[] = '<author>' . PromptGuard::scrub_meta(
            (string) ($context['author_name'] ?? 'Anonymous'), PromptGuard::MAX_META, $nonce
        ) . '</author>';

        $parts[] = '<email>' . PromptGuard::scrub_meta(
            (string) ($context['author_email'] ?? 'N/A'), PromptGuard::MAX_META, $nonce
        ) . '</email>';

        $parts[] = '<ip>' . PromptGuard::scrub_meta(
            (string) ($context['author_ip'] ?? 'N/A'), PromptGuard::MAX_META, $nonce
        ) . '</ip>';

        $parts[] = '<comment>';
        $parts[] = PromptGuard::scrub_block(
            (string) ($context['comment_content'] ?? ''), PromptGuard::MAX_CONTENT, $nonce
        );
        $parts[] = '</comment>';

        // The article is site-owned, but on a multi-author or guest-post site it is not
        // fully trusted either, so it stays inside the fence as context rather than
        // sitting outside it as if it were part of the prompt.
        if (!empty($context['post_title'])) {
            $parts[] = '<article_title>' . PromptGuard::scrub_meta(
                (string) $context['post_title'], PromptGuard::MAX_META, $nonce
            ) . '</article_title>';

            if (!empty($context['post_excerpt'])) {
                $parts[] = '<article_excerpt>';
                $parts[] = PromptGuard::scrub_block(
                    (string) $context['post_excerpt'], PromptGuard::MAX_EXCERPT, $nonce
                );
                $parts[] = '</article_excerpt>';
            }
        }

        if (!empty($context['parent_comment'])) {
            $parts[] = '<parent_comment note="the comment being replied to">';
            $parts[] = PromptGuard::scrub_block(
                (string) $context['parent_comment'], PromptGuard::MAX_PARENT, $nonce
            );
            $parts[] = '</parent_comment>';
        }

        $parts[] = PromptGuard::close_tag($nonce);
        $parts[] = '';
        $parts[] = PromptGuard::decision_reminder();

        return implode("\n", $parts);
    }

    /**
     * Moderate a comment using the AI Agent
     *
     * @param array $context Comment context data
     * @return array {
     *   'success' => bool,
     *   'action'  => string (approve|reject|flag),
     *   'reason'  => string,
     *   'usage'   => array|null,
     *   'error'   => string|null
     * }
     */
    public function moderate(array $context): array
    {
        // Scan the raw context before anything is scrubbed or truncated. This runs
        // regardless of settings — the record is worth keeping even on sites that have
        // chosen not to let a detection change the outcome.
        $scan = PromptGuard::scan($context);

        $provider_manager = AIProviderManager::get_instance();
        $provider = $provider_manager->get_active_provider();

        if (!$provider) {
            return [
                'success' => false,
                'action' => 'flag',
                'reason' => __('No AI provider configured', 'xenon-comment-review-agent'),
                'usage' => null,
                'error' => __('No AI provider configured', 'xenon-comment-review-agent'),
                'injection' => $scan,
            ];
        }

        $settings = get_option('xcra_settings', []);
        $api_key = $settings['api_key'] ?? '';
        $model = $settings['ai_model'] ?? '';
        $base_url = $settings['api_base_url'] ?? '';

        if (empty($api_key)) {
            return [
                'success' => false,
                'action' => 'flag',
                'reason' => __('API key not configured', 'xenon-comment-review-agent'),
                'usage' => null,
                'error' => __('API key not configured', 'xenon-comment-review-agent'),
                'injection' => $scan,
            ];
        }

        // Build messages
        // An empty string means "use the built-in prompt" (the settings UI stores ''
        // when the user clicks "restore default"), so ?? is not enough here.
        $system_prompt = $settings['system_prompt'] ?? '';
        // Treat form feed as whitespace on PHP versions before 8.6 as well.
        if (trim($system_prompt, " \t\n\r\0\v\f") === '') {
            $system_prompt = $this->get_default_system_prompt();
        }

        // Input-handling rules are appended by code, never merged into the editable
        // default prompt: a site owner who rewrites their prompt must not be able to
        // delete the injection defences without realising it.
        $nonce = PromptGuard::make_nonce();
        $system_prompt .= "\n\n" . PromptGuard::system_appendix($nonce);

        // Append language instruction based on UI language setting
        $lang_name = $settings['ui_language_name'] ?? 'English';
        $system_prompt .= "\n\nIMPORTANT: You MUST respond (including the reason) in {$lang_name}.";
        $messages = [
            ['role' => 'system', 'content' => $system_prompt],
            ['role' => 'user', 'content' => $this->build_user_message($context, $nonce)],
        ];

        $options = [];
        if (!empty($base_url)) {
            $options['base_url'] = $base_url;
        }

        // Call AI with tools
        $response = $provider->chat($api_key, $model, $messages, $this->get_tools(), $options);

        if (!$response['success']) {
            return [
                'success' => false,
                'action' => 'flag',
                'reason' => __('AI request failed', 'xenon-comment-review-agent'),
                'usage' => $response['usage'],
                'error' => $response['error'],
                'injection' => $scan,
            ];
        }

        // Parse tool call result
        if (empty($response['tool_calls'])) {
            // AI didn't use tools - fall back to flag
            return [
                'success' => true,
                'action' => 'flag',
                'reason' => PromptGuard::clamp_reason(
                    (string) ($response['content'] ?? __('AI did not return a decision', 'xenon-comment-review-agent')),
                    $nonce
                ),
                'usage' => $response['usage'],
                'error' => null,
                'injection' => $scan,
            ];
        }

        $tool_call = $response['tool_calls'][0];
        $action_map = [
            'approve_comment' => 'approve',
            'reject_comment' => 'reject',
            'flag_for_review' => 'flag',
        ];

        $action = $action_map[$tool_call['name']] ?? 'flag';
        $reason = $tool_call['arguments']['reason'] ?? __('No reason provided', 'xenon-comment-review-agent');

        return [
            'success' => true,
            'action' => $action,
            // The reason is attacker-influenced text heading for an admin screen, so it
            // is length-capped and stripped of the fence token before being stored.
            'reason' => PromptGuard::clamp_reason((string) $reason, $nonce),
            'usage' => $response['usage'],
            'error' => null,
            'injection' => $scan,
        ];
    }
}
