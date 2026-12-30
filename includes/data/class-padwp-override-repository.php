<?php
/**
 * Date Overrides Repository (CRUD for padwp_date_overrides).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Data;

use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Override_Repository
 */
final class Override_Repository {

    /**
     * Returns the date_overrides table name.
     *
     * @return string
     */
    public static function table(): string {
        $tables = Installer::get_table_names();
        return $tables['date_overrides'];
    }

    /**
     * Returns all overrides, optionally filtered by resource.
     *
     * @param int|null $resource_id Filter by resource ID (null for all).
     * @return array<int, array<string, mixed>>
     */
    public static function get_all(?int $resource_id = null): array {
        global $wpdb;
        $table           = self::table();
        $resources_table = Resource_Repository::table();

        if (null !== $resource_id) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT o.*, r.name AS resource_name FROM {$table} o LEFT JOIN {$resources_table} r ON r.id = o.resource_id WHERE o.resource_id IN (0, %d) ORDER BY o.override_date ASC",
                    $resource_id
                ),
                ARRAY_A
            );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = $wpdb->get_results(
                "SELECT o.*, r.name AS resource_name FROM {$table} o LEFT JOIN {$resources_table} r ON r.id = o.resource_id ORDER BY o.override_date DESC, o.id DESC",
                ARRAY_A
            );
        }

        if (!is_array($rows)) {
            return array();
        }

        return array_map(array(__CLASS__, 'hydrate'), $rows);
    }

    /**
     * Returns applicable overrides for a resource within a date range.
     *
     * @param int    $resource_id Resource ID.
     * @param string $start_date  YYYY-MM-DD.
     * @param string $end_date    YYYY-MM-DD.
     * @return array<int, array<string, mixed>>
     */
    public static function get_for_range(int $resource_id, string $start_date, string $end_date): array {
        global $wpdb;
        $table = self::table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                 WHERE resource_id IN (0, %d)
                   AND override_date <= %s
                   AND COALESCE(end_date, override_date) >= %s
                 ORDER BY resource_id DESC, id DESC",
                $resource_id,
                $end_date,
                $start_date
            ),
            ARRAY_A
        );

        if (!is_array($rows)) {
            return array();
        }

        return array_map(array(__CLASS__, 'hydrate'), $rows);
    }

    /**
     * Creates a new date override.
     *
     * @param array<string, mixed> $data Override data.
     * @return int|false
     */
    public static function create(array $data) {
        global $wpdb;
        $table = self::table();

        $override_date = trim((string) ($data['override_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $override_date)) {
            return false;
        }

        $end_date = trim((string) ($data['end_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end_date) || $end_date < $override_date) {
            $end_date = null;
        }

        $type = isset($data['override_type']) && in_array($data['override_type'], array('closed', 'custom_hours'), true)
            ? (string) $data['override_type']
            : 'closed';

        $shifts = array();
        if ('custom_hours' === $type && !empty($data['shifts']) && is_array($data['shifts'])) {
            foreach ($data['shifts'] as $shift) {
                if (!is_array($shift)) {
                    continue;
                }
                $start = Resource_Repository::sanitize_time((string) ($shift['start'] ?? ''));
                $end   = Resource_Repository::sanitize_time((string) ($shift['end'] ?? ''));
                if ($start && $end && $start < $end) {
                    $shifts[] = array('start' => $start, 'end' => $end);
                }
            }
        }

        $insert = array(
            'resource_id'   => absint($data['resource_id'] ?? 0),
            'override_date' => $override_date,
            'end_date'      => $end_date,
            'override_type' => $type,
            'shifts_json'   => wp_json_encode($shifts),
            'reason'        => sanitize_text_field((string) ($data['reason'] ?? '')),
            'created_at'    => current_time('mysql', true),
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $ok = $wpdb->insert($table, $insert);
        return $ok ? (int) $wpdb->insert_id : false;
    }

    /**
     * Deletes a date override by ID.
     *
     * @param int $id Override ID.
     * @return bool
     */
    public static function delete(int $id): bool {
        global $wpdb;
        if ($id <= 0) {
            return false;
        }
        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->delete($table, array('id' => $id), array('%d'));
    }

    /**
     * Hydrates a DB row.
     *
     * @param array<string, mixed> $row DB row.
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array {
        $shifts = json_decode((string) ($row['shifts_json'] ?? ''), true);
        $row['id']          = (int) $row['id'];
        $row['resource_id'] = (int) $row['resource_id'];
        $row['shifts']      = is_array($shifts) ? $shifts : array();
        return $row;
    }
}
