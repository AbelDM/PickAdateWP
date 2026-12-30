<?php
/**
 * Resource Repository (CRUD for padwp_resources).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Data;

use PickAdateWP\Installer;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Resource_Repository
 */
final class Resource_Repository {

    /**
     * Allowed booking types.
     */
    public const BOOKING_TYPES = array(
        'fixed_slots'        => 'Franjas Horarias Fijas (Fixed Time Slots)',
        'day_based'          => 'Por Días / Check-in y Check-out (Day Based)',
        'flexible_range'     => 'Rango Flexible Fecha + Hora (Flexible Range)',
        'scheduled_sessions' => 'Sesiones Programadas (Scheduled Sessions)',
        'whole_days'         => 'Días Completos (Whole Days)',
        'simple'             => 'Modo Simple (Solo selector de fecha/hora)',
    );

    /**
     * Returns the resources table name.
     *
     * @return string
     */
    public static function table(): string {
        $tables = Installer::get_table_names();
        return $tables['resources'];
    }

    /**
     * Returns all resources.
     *
     * @param bool $only_active Whether to return only active resources.
     * @return array<int, array<string, mixed>>
     */
    public static function get_all(bool $only_active = false): array {
        global $wpdb;
        $table = self::table();

        if ($only_active) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results(
                $wpdb->prepare("SELECT * FROM {$table} WHERE is_active = %d ORDER BY id DESC", 1),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY id DESC", ARRAY_A);
        }

        if (!is_array($rows)) {
            return array();
        }

        return array_map(array(__CLASS__, 'hydrate'), $rows);
    }

    /**
     * Finds a resource by ID.
     *
     * @param int $id Resource ID.
     * @return array<string, mixed>|null
     */
    public static function find(int $id): ?array {
        global $wpdb;
        if ($id <= 0) {
            return null;
        }

        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id),
            ARRAY_A
        );

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * Creates a new resource and assigns its automatic CSS selector (.padwp-resource-{id}).
     *
     * @param array<string, mixed> $data Raw resource fields.
     * @return int|false Inserted ID or false on failure.
     */
    public static function create(array $data) {
        global $wpdb;
        $table = self::table();

        $prepared = self::prepare_for_storage($data, true);
        $now      = current_time('mysql', true);

        $prepared['created_at'] = $now;
        $prepared['updated_at'] = $now;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $inserted = $wpdb->insert($table, $prepared);
        if (!$inserted) {
            return false;
        }

        $id = (int) $wpdb->insert_id;

        if ('' === $prepared['css_selector']) {
            $selector = '.padwp-resource-' . $id;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update(
                $table,
                array('css_selector' => $selector),
                array('id' => $id),
                array('%s'),
                array('%d')
            );
        }

        return $id;
    }

    /**
     * Updates an existing resource.
     *
     * @param int                  $id   Resource ID.
     * @param array<string, mixed> $data Updated fields.
     * @return bool
     */
    public static function update(int $id, array $data): bool {
        global $wpdb;
        if ($id <= 0) {
            return false;
        }

        $existing = self::find($id);
        if (!$existing) {
            return false;
        }

        $table                  = self::table();
        $prepared               = self::prepare_for_storage($data, false, $existing);
        $prepared['updated_at'] = current_time('mysql', true);

        if ('' === $prepared['css_selector']) {
            $prepared['css_selector'] = '.padwp-resource-' . $id;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $result = $wpdb->update($table, $prepared, array('id' => $id));

        return false !== $result;
    }

    /**
     * Deletes a resource and its associated overrides/feeds.
     *
     * @param int $id Resource ID.
     * @return bool
     */
    public static function delete(int $id): bool {
        global $wpdb;
        if ($id <= 0) {
            return false;
        }

        $tables = Installer::get_table_names();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($tables['date_overrides'], array('resource_id' => $id), array('%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->delete($tables['ical_feeds'], array('resource_id' => $id), array('%d'));
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->delete($tables['resources'], array('id' => $id), array('%d'));

        return (bool) $deleted;
    }

    /**
     * Duplicates an existing resource cleanly.
     *
     * @param int $id Source resource ID.
     * @return int|false New resource ID or false.
     */
    public static function duplicate(int $id) {
        $source = self::find($id);
        if (!$source) {
            return false;
        }

        unset($source['id'], $source['slug'], $source['css_selector'], $source['ical_export_token'], $source['created_at'], $source['updated_at']);
        $source['name'] = $source['name'] . ' ' . __('(Copia)', 'pickadate-wp');

        return self::create($source);
    }

    /**
     * Counts total resources.
     *
     * @return int
     */
    public static function count(): int {
        global $wpdb;
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    /**
     * Returns default weekly schedule (Mon-Fri 09:00-17:00).
     *
     * @return array<string, mixed>
     */
    public static function default_schedule(): array {
        return array(
            'weekly' => array(
                'mon' => array(array('start' => '09:00', 'end' => '17:00')),
                'tue' => array(array('start' => '09:00', 'end' => '17:00')),
                'wed' => array(array('start' => '09:00', 'end' => '17:00')),
                'thu' => array(array('start' => '09:00', 'end' => '17:00')),
                'fri' => array(array('start' => '09:00', 'end' => '17:00')),
                'sat' => array(),
                'sun' => array(),
            ),
            'sessions' => array(),
        );
    }

    /**
     * Hydrates a database row into a structured array.
     *
     * @param array<string, mixed> $row Raw DB row.
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array {
        $schedule = json_decode((string) ($row['schedule_json'] ?? ''), true);
        if (!is_array($schedule)) {
            $schedule = self::default_schedule();
        }
        if (!isset($schedule['weekly']) || !is_array($schedule['weekly'])) {
            $schedule['weekly'] = self::default_schedule()['weekly'];
        }
        if (!isset($schedule['sessions']) || !is_array($schedule['sessions'])) {
            $schedule['sessions'] = array();
        }

        $settings = json_decode((string) ($row['settings_json'] ?? ''), true);
        if (!is_array($settings)) {
            $settings = array();
        }

        $row['id']                       = (int) $row['id'];
        $row['capacity']                 = max(1, (int) $row['capacity']);
        $row['slot_duration']            = max(5, (int) $row['slot_duration']);
        $row['min_notice_minutes']       = max(0, (int) $row['min_notice_minutes']);
        $row['buffer_before']            = max(0, (int) $row['buffer_before']);
        $row['buffer_after']             = max(0, (int) $row['buffer_after']);
        $row['min_duration']             = max(1, (int) $row['min_duration']);
        $row['max_duration']             = max(0, (int) $row['max_duration']);
        $row['availability_window_days'] = max(1, (int) $row['availability_window_days']);
        $row['base_price']               = (float) $row['base_price'];
        $row['is_active']                = (int) $row['is_active'];
        $row['schedule']                 = $schedule;
        $row['settings']                 = $settings;

        return $row;
    }

    /**
     * Sanitizes and normalizes fields prior to DB insert/update.
     *
     * @param array<string, mixed>      $data     Input data.
     * @param bool                      $is_new   Whether inserting a new record.
     * @param array<string, mixed>|null $existing Existing record for updates.
     * @return array<string, mixed>
     */
    private static function prepare_for_storage(array $data, bool $is_new, ?array $existing = null): array {
        $global_settings = Plugin::get_settings();

        $name = isset($data['name']) ? sanitize_text_field((string) $data['name']) : '';
        if ('' === $name) {
            $name = __('Recurso sin nombre', 'pickadate-wp');
        }

        $base_slug = !empty($data['slug']) ? sanitize_title((string) $data['slug']) : sanitize_title($name);
        if ('' === $base_slug) {
            $base_slug = 'recurso';
        }
        $slug = $is_new ? self::ensure_unique_slug($base_slug) : self::ensure_unique_slug($base_slug, (int) ($existing['id'] ?? 0));

        $booking_type = isset($data['booking_type']) && array_key_exists((string) $data['booking_type'], self::BOOKING_TYPES)
            ? (string) $data['booking_type']
            : 'fixed_slots';

        $css_selector = isset($data['css_selector']) ? trim(sanitize_text_field((string) $data['css_selector'])) : '';

        $window_type = isset($data['availability_window_type']) && in_array($data['availability_window_type'], array('dynamic', 'fixed'), true)
            ? (string) $data['availability_window_type']
            : 'dynamic';

        $start_date = self::sanitize_date_nullable($data['availability_start_date'] ?? null);
        $end_date   = self::sanitize_date_nullable($data['availability_end_date'] ?? null);

        $timezone = isset($data['timezone']) ? sanitize_text_field((string) $data['timezone']) : (string) $global_settings['default_timezone'];
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = (string) $global_settings['default_timezone'];
        }

        $currency = isset($data['currency']) ? strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $data['currency'])) : 'USD';
        if ('' === $currency) {
            $currency = 'USD';
        }

        $schedule = isset($data['schedule']) && is_array($data['schedule'])
            ? self::sanitize_schedule($data['schedule'])
            : ($existing['schedule'] ?? self::default_schedule());

        $settings = isset($data['settings']) && is_array($data['settings'])
            ? self::sanitize_resource_settings($data['settings'])
            : ($existing['settings'] ?? array());

        $ical_token = !empty($existing['ical_export_token'])
            ? (string) $existing['ical_export_token']
            : self::generate_token();

        return array(
            'name'                     => $name,
            'slug'                     => $slug,
            'description'              => isset($data['description']) ? sanitize_textarea_field((string) $data['description']) : '',
            'booking_type'             => $booking_type,
            'css_selector'             => $css_selector,
            'capacity'                 => max(1, absint($data['capacity'] ?? 1)),
            'slot_duration'            => max(5, min(1440, absint($data['slot_duration'] ?? 60))),
            'min_notice_minutes'       => min(43200, absint($data['min_notice_minutes'] ?? $global_settings['default_min_notice'])),
            'buffer_before'            => min(480, absint($data['buffer_before'] ?? 0)),
            'buffer_after'             => min(480, absint($data['buffer_after'] ?? 0)),
            'min_duration'             => max(1, absint($data['min_duration'] ?? 1)),
            'max_duration'             => absint($data['max_duration'] ?? 0),
            'availability_window_type' => $window_type,
            'availability_window_days' => max(1, min(730, absint($data['availability_window_days'] ?? 90))),
            'availability_start_date'  => $start_date,
            'availability_end_date'    => $end_date,
            'base_price'               => round(max(0.0, (float) ($data['base_price'] ?? 0)), 2),
            'currency'                 => substr($currency, 0, 10),
            'timezone'                 => $timezone,
            'schedule_json'            => wp_json_encode($schedule),
            'settings_json'            => wp_json_encode($settings),
            'ical_export_token'        => $ical_token,
            'is_active'                => isset($data['is_active']) ? (int) ((bool) $data['is_active']) : 1,
        );
    }

    /**
     * Sanitizes weekly shifts and scheduled sessions.
     *
     * @param array<string, mixed> $schedule Raw schedule array.
     * @return array<string, mixed>
     */
    public static function sanitize_schedule(array $schedule): array {
        $days   = array('mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun');
        $weekly = array();

        foreach ($days as $day) {
            $weekly[$day] = array();
            if (empty($schedule['weekly'][$day]) || !is_array($schedule['weekly'][$day])) {
                continue;
            }
            foreach ($schedule['weekly'][$day] as $shift) {
                if (!is_array($shift)) {
                    continue;
                }
                $start = self::sanitize_time((string) ($shift['start'] ?? ''));
                $end   = self::sanitize_time((string) ($shift['end'] ?? ''));
                if ($start && $end && $start < $end) {
                    $weekly[$day][] = array(
                        'start' => $start,
                        'end'   => $end,
                    );
                }
            }
            usort(
                $weekly[$day],
                static function (array $a, array $b): int {
                    return strcmp($a['start'], $b['start']);
                }
            );
        }

        $sessions = array();
        if (!empty($schedule['sessions']) && is_array($schedule['sessions'])) {
            foreach ($schedule['sessions'] as $session) {
                if (!is_array($session)) {
                    continue;
                }
                $start = self::sanitize_time((string) ($session['start'] ?? ''));
                $end   = self::sanitize_time((string) ($session['end'] ?? ''));
                $label = sanitize_text_field((string) ($session['label'] ?? ''));
                if ($start && $end && $start < $end) {
                    $sessions[] = array(
                        'start' => $start,
                        'end'   => $end,
                        'label' => $label,
                    );
                }
            }
        }

        return array(
            'weekly'   => $weekly,
            'sessions' => $sessions,
        );
    }

    /**
     * Sanitizes per-resource UI/behavior settings.
     *
     * @param array<string, mixed> $settings Raw settings.
     * @return array<string, mixed>
     */
    private static function sanitize_resource_settings(array $settings): array {
        $simple_mode = isset($settings['simple_mode']) && in_array($settings['simple_mode'], array('any', 'future_only', 'past_only'), true)
            ? (string) $settings['simple_mode']
            : 'any';

        return array(
            'simple_mode'         => $simple_mode,
            'fast_year_selector'  => !empty($settings['fast_year_selector']) ? 1 : 0,
            'allow_multi_day'     => !empty($settings['allow_multi_day']) ? 1 : 0,
            'wc_product_id'       => absint($settings['wc_product_id'] ?? 0),
            'secondary_selector'  => sanitize_text_field((string) ($settings['secondary_selector'] ?? '')),
            'auto_confirm'        => !empty($settings['auto_confirm']) ? 1 : 0,
        );
    }

    /**
     * Ensures slug uniqueness in padwp_resources.
     *
     * @param string $base_slug  Base slug.
     * @param int    $exclude_id Optional resource ID to exclude.
     * @return string
     */
    private static function ensure_unique_slug(string $base_slug, int $exclude_id = 0): string {
        global $wpdb;
        $table     = self::table();
        $candidate = $base_slug;
        $suffix    = 2;

        while (true) {
            if ($exclude_id > 0) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $exists = $wpdb->get_var(
                    $wpdb->prepare("SELECT id FROM {$table} WHERE slug = %s AND id != %d LIMIT 1", $candidate, $exclude_id)
                );
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $exists = $wpdb->get_var(
                    $wpdb->prepare("SELECT id FROM {$table} WHERE slug = %s LIMIT 1", $candidate)
                );
            }

            if (!$exists) {
                return $candidate;
            }

            $candidate = $base_slug . '-' . $suffix;
            $suffix++;
        }
    }

    /**
     * Sanitizes HH:MM time string.
     *
     * @param string $time Time string.
     * @return string
     */
    public static function sanitize_time(string $time): string {
        $time = trim($time);
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $time)) {
            return $time;
        }
        return '';
    }

    /**
     * Sanitizes nullable YYYY-MM-DD date string.
     *
     * @param mixed $date Raw date.
     * @return string|null
     */
    private static function sanitize_date_nullable($date): ?string {
        $str = trim((string) $date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
            return $str;
        }
        return null;
    }

    /**
     * Generates a cryptographically secure random hex token.
     *
     * @return string
     */
    public static function generate_token(): string {
        try {
            return bin2hex(random_bytes(24));
        } catch (\Throwable $e) {
            return wp_generate_password(48, false, false);
        }
    }
}
