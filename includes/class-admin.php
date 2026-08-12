<?php
/**
 * Admin Page
 *
 * Registers admin menu, renders the React SPA mount point,
 * and handles admin notices.
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

class Admin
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
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_action('admin_notices', [$this, 'show_notices']);
    }

    /**
     * Add admin menu under Comments
     */
    public function add_menu(): void
    {
        add_comments_page(
            __('AI Comment Review', 'xenon-comment-review-agent'),
            __('AI Review', 'xenon-comment-review-agent'),
            'manage_options',
            'xenon-comment-review-agent',
            [$this, 'render_page']
        );
    }

    /**
     * Render the React SPA mount point
     */
    public function render_page(): void
    {
        echo '<div id="xcra-root"></div>';
    }

    /**
     * Enqueue React scripts and styles on our admin page
     */
    public function enqueue_scripts(string $hook): void
    {
        // Only load on our page
        if ($hook !== 'comments_page_xenon-comment-review-agent') {
            return;
        }

        $asset_file = XCRA_DIR . 'build/settings.asset.php';
        $asset = file_exists($asset_file) ? require $asset_file : [
            'dependencies' => ['wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n'],
            'version' => XCRA_VERSION,
        ];

        wp_enqueue_script(
            'xcra-settings',
            XCRA_URL . 'build/settings.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );

        wp_enqueue_style(
            'xcra-settings',
            XCRA_URL . 'build/settings.css',
            ['wp-components'],
            $asset['version']
        );

        // Pass data to React
        $settings = get_option('xcra_settings', []);
        $provider_manager = AIProviderManager::get_instance();

        wp_localize_script('xcra-settings', 'xcraData', [
            'restUrl' => rest_url(XCRA_REST_NAMESPACE),
            'nonce' => wp_create_nonce('wp_rest'),
            'settings' => $this->get_settings_for_frontend($settings),
            'providers' => $provider_manager->get_providers_info(),
            'defaultSystemPrompt' => ModerationAgent::get_instance()->get_default_system_prompt(),
            'wpModerationEnabled' => get_option('comment_moderation') === '1',
            'discussionSettingsUrl' => admin_url('options-discussion.php'),
            'version' => XCRA_VERSION,
        ]);
    }

    /**
     * Prepare settings for frontend (hide sensitive data like full API key)
     */
    private function get_settings_for_frontend(array $settings): array
    {
        $defaults = [
            'enabled' => false,
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-4o-mini',
            'api_key' => '',
            'api_base_url' => '',
            'system_prompt' => '',
            'skip_admins' => true,
            'auto_queue_approved' => false,
            'cleanup_days' => 30,
            'cron_interval' => 5,
            'injection_block' => true,
            'injection_patterns' => '',
            'ui_language' => 'en',
            'ui_language_name' => 'English',
        ];

        $merged = wp_parse_args($settings, $defaults);

        // Mask API key for display
        if (!empty($merged['api_key'])) {
            $key = $merged['api_key'];
            $merged['api_key_masked'] = substr($key, 0, 8) . '...' . substr($key, -4);
            $merged['api_key_set'] = true;
        } else {
            $merged['api_key_masked'] = '';
            $merged['api_key_set'] = false;
        }
        unset($merged['api_key']); // Don't send full key to frontend

        return $merged;
    }

    /**
     * Screens where this plugin's notices are worth showing.
     *
     * admin_notices fires on every screen in wp-admin, and the moderation warning has
     * no expiry — so it used to appear on the media library, the theme editor and every
     * other page, forever, with a dismiss button that only hides it until the next page
     * load. Limiting it to the screens where the reader can actually act keeps the
     * warning useful without turning it into wallpaper.
     */
    private function is_relevant_screen(): bool
    {
        if (!function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();
        if (!$screen) {
            return false;
        }

        return in_array($screen->id, [
            'comments_page_' . XCRA_SLUG, // this plugin's own page
            'edit-comments',              // the comments list
            'options-discussion',         // where the setting being asked for lives
            'plugins',                    // where the plugin was just activated
        ], true);
    }

    public function show_notices(): void
    {
        if (!$this->is_relevant_screen()) {
            return;
        }

        // Notice: WordPress comment moderation not enabled
        if (get_transient('xcra_needs_moderation')) {
            $settings = get_option('xcra_settings', []);
            $enabled = $settings['enabled'] ?? false;

            if ($enabled && get_option('comment_moderation') !== '1') {
                ?>
                <div class="notice notice-warning is-dismissible">
                    <p>
                        <strong><?php esc_html_e('Xenon Comment Review Agent:', 'xenon-comment-review-agent'); ?></strong>
                        <?php
                        printf(
                            /* translators: %s: URL to discussion settings */
                            esc_html__('For AI review to work, go to %s and enable "Comment must be manually approved".', 'xenon-comment-review-agent'),
                            '<a href="' . esc_url(admin_url('options-discussion.php')) . '">' . esc_html__('Discussion Settings', 'xenon-comment-review-agent') . '</a>'
                        );
                        ?>
                    </p>
                </div>
                <?php
            }
        }

        // Notice: Plugin just activated
        if (get_transient('xcra_activated')) {
            delete_transient('xcra_activated');
            ?>
            <div class="notice notice-success is-dismissible">
                <p>
                    <strong><?php esc_html_e('Xenon Comment Review Agent', 'xenon-comment-review-agent'); ?></strong> —
                    <?php
                    printf(
                        /* translators: %s: URL to settings page */
                        esc_html__('Plugin activated. Go to %s to configure your AI provider.', 'xenon-comment-review-agent'),
                        '<a href="' . esc_url(admin_url('edit-comments.php?page=xenon-comment-review-agent')) . '">' . esc_html__('the settings page', 'xenon-comment-review-agent') . '</a>'
                    );
                    ?>
                </p>
            </div>
            <?php
        }

        // Notice: outcome of a re-moderation request. It used to always claim success,
        // which was wrong for a comment that had since been deleted or is sitting in the
        // spam folder — both cases leave the queue untouched.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['xcra_remoderated'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $outcome = sanitize_key(wp_unslash($_GET['xcra_remoderated']));
            $messages = [
                'queued' => [
                    'success',
                    __('The comment has been queued for AI review again.', 'xenon-comment-review-agent'),
                ],
                'gone' => [
                    'error',
                    __('That comment no longer exists.', 'xenon-comment-review-agent'),
                ],
                'spam' => [
                    'error',
                    __('This comment is marked as spam. Unmark it in WordPress first.', 'xenon-comment-review-agent'),
                ],
            ];
            // '1' is what older links carried, before the outcome was reported back.
            $notice = $messages[$outcome] ?? $messages['queued'];
            ?>
            <div class="notice notice-<?php echo esc_attr($notice[0]); ?> is-dismissible">
                <p><?php echo esc_html($notice[1]); ?></p>
            </div>
            <?php
        }
    }
}
