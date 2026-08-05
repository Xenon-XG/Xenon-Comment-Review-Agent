<?php
/**
 * Uninstall script — runs when the plugin is deleted from WordPress.
 * Removes all database tables, options, transients, comment meta, and cron events.
 */

// Abort if not called by WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Remove everything this plugin created on the current site.
 *
 * Every call below is site-scoped — $wpdb->prefix, delete_option, delete_transient,
 * delete_metadata and wp_clear_scheduled_hook all act on whichever blog is active. That
 * is why this is a function rather than top-level code: on a network it has to be run
 * once per site, otherwise every subsite keeps its tables, its comment meta, and an
 * xcra_settings row still holding the API key in plain text.
 */
function xcra_uninstall_site() {
    global $wpdb;

    // 1. Drop database tables
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}xcra_queue");
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}xcra_audit_log");

    // 2. Delete options
    delete_option('xcra_settings');
    delete_option('xcra_db_version');

    // 3. Delete transients
    delete_transient('xcra_activated');
    delete_transient('xcra_needs_moderation');

    // 4. Clear scheduled cron events
    wp_clear_scheduled_hook('xcra_process_queue');
    wp_clear_scheduled_hook('xcra_process_queue_now');
    wp_clear_scheduled_hook('xcra_cleanup');

    // 5. Delete per-comment metadata.
    // delete_metadata() with $delete_all removes the key across every comment in one pass
    // and keeps the object cache consistent, which a direct DELETE on the meta table would
    // not. Without this the plugin's rows would outlive it in wp_commentmeta.
    delete_metadata('comment', 0, '_xcra_result', '', true);
    delete_metadata('comment', 0, '_xcra_reason', '', true);
    delete_metadata('comment', 0, '_xcra_injection', '', true);
}

/**
 * Run the cleanup once per site.
 *
 * Wrapped in a function rather than written at file scope: variables declared at the top
 * level of uninstall.php are globals, and leaking $site_id / $site_ids into the global
 * namespace is exactly what the prefix-all-globals rule exists to prevent.
 */
function xcra_uninstall_all_sites() {
    if (!is_multisite()) {
        xcra_uninstall_site();
        return;
    }

    // Bounded so deleting the plugin from a very large network cannot run past the
    // request timeout and leave the job half done with no way to resume it. A network
    // beyond this size should clean up with WP-CLI instead.
    $site_ids = get_sites([
        'fields' => 'ids',
        'number' => 1000,
    ]);

    foreach ($site_ids as $site_id) {
        switch_to_blog($site_id);
        xcra_uninstall_site();
        restore_current_blog();
    }
}

xcra_uninstall_all_sites();
