<?php
/**
 * Database Installer and Activation/Deactivation Handler.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP;

defined('ABSPATH') || exit;

/**
 * Class Installer
 */
final class Installer {

    /**
     * Custom capability for managing bookings and resources.
     */
    public const CAPABILITY = 'padwp_manage_bookings';

    /**
     * Runs on plugin activation.
     *
     * @return void
     */
    public static function activate(): void {
        self::install_tables();
        self::add_capabilities();
        self::ensure_default_options();
        self::schedule_cron_events();

        update_option('padwp_db_version', PADWP_DB_VERSION, false);
        update_option('padwp_installed_at', current_time('mysql', true), false);
    }

    /**
     * Runs on plugin deactivation.
     *
     * @return void
     */
    public static function deactivate(): void {
        wp_clear_scheduled_hook('padwp_cleanup_expired_holds');
        wp_clear_scheduled_hook('padwp_sync_ical_feeds');
    }

    /**
     * Creates or updates custom database tables via dbDelta().
     *
     * @return void
     */
    public static function install_tables(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset_collate = $wpdb->get_charset_collate();
        $prefix          = $wpdb->prefix . 'padwp_';

        $sql_resources = "CREATE TABLE {$prefix}resources (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(191) NOT NULL,
            slug varchar(191) NOT NULL,
            description text NULL,
            booking_type varchar(40) NOT NULL DEFAULT 'fixed_slots',
            css_selector varchar(191) NOT NULL DEFAULT '',
            capacity int(11) unsigned NOT NULL DEFAULT 1,
            slot_duration int(11) unsigned NOT NULL DEFAULT 60,
            min_notice_minutes int(11) unsigned NOT NULL DEFAULT 0,
            buffer_before int(11) unsigned NOT NULL DEFAULT 0,
            buffer_after int(11) unsigned NOT NULL DEFAULT 0,
            min_duration int(11) unsigned NOT NULL DEFAULT 1,
            max_duration int(11) unsigned NOT NULL DEFAULT 0,
            availability_window_type varchar(20) NOT NULL DEFAULT 'dynamic',
            availability_window_days int(11) unsigned NOT NULL DEFAULT 90,
            availability_start_date date NULL,
            availability_end_date date NULL,
            base_price decimal(12,2) NOT NULL DEFAULT 0.00,
            currency varchar(10) NOT NULL DEFAULT 'USD',
            timezone varchar(64) NOT NULL DEFAULT 'UTC',
            schedule_json longtext NULL,
            settings_json longtext NULL,
            ical_export_token varchar(64) NOT NULL DEFAULT '',
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY slug (slug),
            KEY is_active (is_active)
        ) {$charset_collate};";

        $sql_bookings = "CREATE TABLE {$prefix}bookings (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            resource_id bigint(20) unsigned NOT NULL,
            form_plugin varchar(50) NOT NULL DEFAULT 'manual',
            form_id varchar(100) NOT NULL DEFAULT '',
            start_datetime datetime NOT NULL,
            end_datetime datetime NOT NULL,
            quantity int(11) unsigned NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'pending',
            customer_email varchar(191) NOT NULL DEFAULT '',
            customer_name varchar(191) NOT NULL DEFAULT '',
            customer_phone varchar(50) NOT NULL DEFAULT '',
            manage_token varchar(64) NOT NULL DEFAULT '',
            meta_json longtext NULL,
            ical_uid varchar(255) NOT NULL DEFAULT '',
            hold_expires_at datetime NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY resource_window (resource_id,status,start_datetime,end_datetime),
            KEY manage_token (manage_token),
            KEY ical_uid (ical_uid(191)),
            KEY hold_expires_at (status,hold_expires_at)
        ) {$charset_collate};";

        $sql_overrides = "CREATE TABLE {$prefix}date_overrides (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            resource_id bigint(20) unsigned NOT NULL DEFAULT 0,
            override_date date NOT NULL,
            end_date date NULL,
            override_type varchar(20) NOT NULL DEFAULT 'closed',
            shifts_json longtext NULL,
            reason varchar(255) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY resource_date (resource_id,override_date)
        ) {$charset_collate};";

        $sql_ical_feeds = "CREATE TABLE {$prefix}ical_feeds (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            resource_id bigint(20) unsigned NOT NULL,
            name varchar(191) NOT NULL DEFAULT '',
            feed_url text NOT NULL,
            sync_interval int(11) unsigned NOT NULL DEFAULT 30,
            status varchar(20) NOT NULL DEFAULT 'active',
            last_synced_at datetime NULL,
            last_log text NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY resource_status (resource_id,status)
        ) {$charset_collate};";

        $sql_webhooks = "CREATE TABLE {$prefix}webhooks (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(191) NOT NULL DEFAULT '',
            target_url text NOT NULL,
            events varchar(255) NOT NULL DEFAULT 'booking.created,booking.cancelled,booking.rescheduled',
            secret varchar(128) NOT NULL DEFAULT '',
            is_active tinyint(1) NOT NULL DEFAULT 1,
            last_status_code smallint(5) unsigned NULL,
            last_triggered_at datetime NULL,
            last_log text NULL,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY is_active (is_active)
        ) {$charset_collate};";

        dbDelta($sql_resources);
        dbDelta($sql_bookings);
        dbDelta($sql_overrides);
        dbDelta($sql_ical_feeds);
        dbDelta($sql_webhooks);
    }

    /**
     * Grants custom capability to administrators.
     *
     * @return void
     */
    private static function add_capabilities(): void {
        $admin_role = get_role('administrator');
        if ($admin_role && !$admin_role->has_cap(self::CAPABILITY)) {
            $admin_role->add_cap(self::CAPABILITY);
        }
    }

    /**
     * Initializes default plugin options without seeding any fake data.
     *
     * @return void
     */
    private static function ensure_default_options(): void {
        if (false === get_option('padwp_settings')) {
            add_option('padwp_settings', Plugin::get_default_settings(), '', false);
        }
    }

    /**
     * Schedules recurring WP-Cron jobs used by the plugin.
     *
     * @return void
     */
    private static function schedule_cron_events(): void {
        if (!wp_next_scheduled('padwp_cleanup_expired_holds')) {
            wp_schedule_event(time() + 300, 'hourly', 'padwp_cleanup_expired_holds');
        }
    }

    /**
     * Returns the list of custom table names (with prefix).
     *
     * @return array<string, string>
     */
    public static function get_table_names(): array {
        global $wpdb;
        $prefix = $wpdb->prefix . 'padwp_';

        return array(
            'resources'      => $prefix . 'resources',
            'bookings'       => $prefix . 'bookings',
            'date_overrides' => $prefix . 'date_overrides',
            'ical_feeds'     => $prefix . 'ical_feeds',
            'webhooks'       => $prefix . 'webhooks',
        );
    }

    /**
     * Checks whether all required custom tables exist in the database.
     *
     * @return array<string, bool>
     */
    public static function verify_tables(): array {
        global $wpdb;

        $status = array();
        foreach (self::get_table_names() as $key => $table_name) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $found        = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name));
            $status[$key] = ($found === $table_name);
        }

        return $status;
    }
}
