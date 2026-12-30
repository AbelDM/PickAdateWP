<?php
/**
 * Uninstall routine for PickAdateWP.
 *
 * Removes custom database tables and options only if the administrator
 * explicitly opted in via Settings -> Delete data on uninstall.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

$settings = get_option('padwp_settings', array());
$delete   = is_array($settings) && !empty($settings['delete_on_uninstall']);

if ($delete) {
    global $wpdb;

    $tables = array(
        $wpdb->prefix . 'padwp_resources',
        $wpdb->prefix . 'padwp_bookings',
        $wpdb->prefix . 'padwp_date_overrides',
        $wpdb->prefix . 'padwp_ical_feeds',
        $wpdb->prefix . 'padwp_webhooks',
    );

    foreach ($tables as $table) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $wpdb->query("DROP TABLE IF EXISTS `{$table}`");
    }

    delete_option('padwp_settings');
    delete_option('padwp_db_version');
    delete_option('padwp_installed_at');
    delete_transient('padwp_github_update_info');
    delete_transient('padwp_github_update_checked_at');

    $admin_role = get_role('administrator');
    if ($admin_role) {
        $admin_role->remove_cap('padwp_manage_bookings');
    }
}
