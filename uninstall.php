<?php
/**
 * Uninstall script — runs when the plugin is deleted from WordPress.
 * Removes all database tables, options, transients, and cron events.
 */

// Abort if not called by WordPress
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// 1. Drop database tables
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}xcra_queue");
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}xcra_audit_log");

// 2. Delete options
delete_option('xcra_settings');
delete_option('xcra_db_version');

// 3. Delete transients
delete_transient('xcra_activated');
delete_transient('xcra_needs_moderation');

// 4. Clear scheduled cron events
wp_clear_scheduled_hook('xcra_process_queue');
wp_clear_scheduled_hook('xcra_cleanup');
