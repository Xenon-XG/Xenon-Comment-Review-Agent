<?php
/**
 * Plugin Name:       Xenon Comment Review Agent
 * Description:       AI-powered comment moderation using Agent mode. The AI reviews each comment in context and approves, rejects, or flags it for human review. OpenAI built-in, extensible to other providers.
 * Version:           1.2.1
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Xenon
 * Text Domain:       xenon-comment-review-agent
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

namespace Xenon\CommentReviewAgent;

defined('ABSPATH') || exit;

// Plugin constants
define('XCRA_VERSION', '1.2.1');
define('XCRA_FILE', __FILE__);
define('XCRA_DIR', plugin_dir_path(__FILE__));
define('XCRA_URL', plugin_dir_url(__FILE__));
define('XCRA_BASENAME', plugin_basename(__FILE__));
define('XCRA_REST_NAMESPACE', 'xcra/v1');
// 1.1.0 adds audit_log.injection and fixes the CREATE TABLE statements so dbDelta can
// actually perform schema upgrades (see AuditLog::create_table).
define('XCRA_DB_VERSION', '1.1.0');
define('XCRA_SLUG', 'xenon-comment-review-agent');

// Autoload classes via classmap
spl_autoload_register(function ($class) {
    $prefix = 'Xenon\\CommentReviewAgent\\';
    $base_dir = XCRA_DIR . 'includes/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative_class = substr($class, $len);

    // Explicit classmap to avoid acronym conversion issues
    $classmap = [
        'AIProviderInterface' => 'class-ai-provider-interface.php',
        'OpenAIProvider'      => 'class-openai-provider.php',
        'AIProviderManager'   => 'class-ai-provider-manager.php',
        'ModerationAgent'     => 'class-moderation-agent.php',
        'PromptGuard'         => 'class-prompt-guard.php',
        'ModerationQueue'     => 'class-moderation-queue.php',
        'QueueProcessor'      => 'class-queue-processor.php',
        'CommentHooks'        => 'class-comment-hooks.php',
        'Admin'               => 'class-admin.php',
        'RestAPI'             => 'class-rest-api.php',
        'AuditLog'            => 'class-audit-log.php',
    ];

    if (isset($classmap[$relative_class])) {
        $file = $base_dir . $classmap[$relative_class];
        if (file_exists($file)) {
            require_once $file;
        }
    }
});

/**
 * Initialize default settings if not exists or add new fields
 */
function init_default_settings() {
    $settings = get_option('xcra_settings');

    if (!is_array($settings)) {
        $settings = [];
    }

    if (!isset($settings['ui_language'])) {
        $wp_locale = get_locale();
        $supported_languages = [
            'en' => 'English',
            'zh' => '简体中文',
        ];
        
        $default_lang = 'en';
        $default_lang_name = $supported_languages['en'];
        
        $locale_prefix = substr($wp_locale, 0, 2);
        if (isset($supported_languages[$locale_prefix])) {
            $default_lang = $locale_prefix;
            $default_lang_name = $supported_languages[$locale_prefix];
        }

        $settings['ui_language'] = $default_lang;
        $settings['ui_language_name'] = $default_lang_name;
    }

    $defaults = [
        'enabled' => false,
        'ai_provider' => 'openai',
        'ai_model' => 'gpt-4o-mini',
        'api_key' => '',
        'api_base_url' => '',
        'system_prompt' => '',
        'skip_admins' => true,
        'auto_queue_approved' => false,
        'audit_log_enabled' => false,
        'cleanup_days' => 30,
        'cron_interval' => 5,
        // Detection always runs; this only controls whether a hit blocks
        // auto-approval. Secure by default — a detected comment goes to a human
        // rather than straight to the site.
        'injection_block' => true,
        'injection_patterns' => '',
    ];

    // Merge unconditionally. This used to be gated on "the option is missing or has no
    // ui_language", which meant a key added in a later version was never written to an
    // existing installation: the admin screen showed the default (injection_block on)
    // while the stored option had no such key, and empty() at the enforcement site read
    // that absence as off. Any setting added from now on reaches existing sites too.
    $merged = wp_parse_args($settings, $defaults);

    if ($merged !== $settings) {
        update_option('xcra_settings', $merged);
    }
}

/**
 * Plugin activation
 */
register_activation_hook(__FILE__, function () {
    // The version is stamped only once the schema is verifiably in place, so a migration
    // that could not run is retried on the next load instead of being marked done.
    ModerationQueue::create_table();
    AuditLog::create_table();
    if (AuditLog::schema_is_current()) {
        update_option('xcra_db_version', XCRA_DB_VERSION);
    }

    // Set a flag to show welcome notice
    set_transient('xcra_activated', true, 30);

    // Check if WordPress comment moderation is enabled
    if (get_option('comment_moderation') !== '1') {
        set_transient('xcra_needs_moderation', true, 0);
    }
    
    init_default_settings();
});

/**
 * Plugin deactivation
 */
register_deactivation_hook(__FILE__, function () {
    // Every event, not just the queue sweep — the cleanup hook was left behind on
    // deactivation and kept firing against a plugin that was no longer loaded.
    wp_clear_scheduled_hook('xcra_process_queue');
    wp_clear_scheduled_hook('xcra_process_queue_now');
    wp_clear_scheduled_hook('xcra_cleanup');
});

/**
 * Initialize plugin
 */
add_action('plugins_loaded', function () {
    // Check for DB updates
    $installed_ver = get_option('xcra_db_version');
    if ($installed_ver !== XCRA_DB_VERSION) {
        \Xenon\CommentReviewAgent\ModerationQueue::create_table();
        \Xenon\CommentReviewAgent\AuditLog::create_table();
        if (\Xenon\CommentReviewAgent\AuditLog::schema_is_current()) {
            update_option('xcra_db_version', XCRA_DB_VERSION);
        }
    }
    
    init_default_settings();

    // Initialize core components
    AIProviderManager::get_instance();
    ModerationAgent::get_instance();
    ModerationQueue::get_instance();
    QueueProcessor::get_instance();
    CommentHooks::get_instance();
    Admin::get_instance();
    RestAPI::get_instance();
    AuditLog::get_instance();
});
