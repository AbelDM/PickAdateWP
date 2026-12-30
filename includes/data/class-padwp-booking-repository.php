<?php
/**
 * Booking Repository (CRUD and Filtered Queries for padwp_bookings).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Data;

use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Booking_Repository
 */
final class Booking_Repository {

    /**
     * Valid booking statuses.
     */
    public const STATUSES = array(
        'pending'   => 'Pendiente',
        'confirmed' => 'Confirmada',
        'cancelled' => 'Cancelada',
        'blocked'   => 'Bloqueo Manual',
        'hold'      => 'Retención Temporal (Hold)',
    );

    /**
     * Statuses that actively consume capacity.
     */
    public const ACTIVE_STATUSES = array('pending', 'confirmed', 'blocked', 'hold');

    /**
     * Returns the bookings table name.
     *
     * @return string
     */
    public static function table(): string {
        $tables = Installer::get_table_names();
        return $tables['bookings'];
    }

    /**
     * Queries bookings with optional filters.
     *
     * @param array<string, mixed> $filters Filter criteria.
     * @return array<int, array<string, mixed>>
     */
    public static function query(array $filters = array()): array {
        global $wpdb;

        $bookings_table  = self::table();
        $resources_table = Resource_Repository::table();

        $where  = array('1=1');
        $params = array();

        if (!empty($filters['resource_id'])) {
            $where[]  = 'b.resource_id = %d';
            $params[] = absint($filters['resource_id']);
        }

        if (!empty($filters['status']) && array_key_exists((string) $filters['status'], self::STATUSES)) {
            $where[]  = 'b.status = %s';
            $params[] = (string) $filters['status'];
        }

        if (!empty($filters['date_from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_from'])) {
            $where[]  = 'b.start_datetime >= %s';
            $params[] = $filters['date_from'] . ' 00:00:00';
        }

        if (!empty($filters['date_to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['date_to'])) {
            $where[]  = 'b.start_datetime <= %s';
            $params[] = $filters['date_to'] . ' 23:59:59';
        }

        if (!empty($filters['search'])) {
            $like     = '%' . $wpdb->esc_like(sanitize_text_field((string) $filters['search'])) . '%';
            $where[]  = '(b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $limit  = isset($filters['limit']) ? max(1, min(500, absint($filters['limit']))) : 50;
        $offset = isset($filters['offset']) ? absint($filters['offset']) : 0;

        $sql = "SELECT b.*, r.name AS resource_name, r.timezone AS resource_timezone
                FROM {$bookings_table} b
                LEFT JOIN {$resources_table} r ON r.id = b.resource_id
                WHERE " . implode(' AND ', $where) . '
                ORDER BY b.start_datetime DESC, b.id DESC
                LIMIT %d OFFSET %d';

        $params[] = $limit;
        $params[] = $offset;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        $rows = $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);

        return is_array($rows) ? $rows : array();
    }

    /**
     * Finds a single booking by ID.
     *
     * @param int $id Booking ID.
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

        return is_array($row) ? $row : null;
    }

    /**
     * Finds a single booking by its secure manage_token.
     *
     * @param string $token Manage token.
     * @return array<string, mixed>|null
     */
    public static function find_by_token(string $token): ?array {
        global $wpdb;
        $token = trim($token);
        if ('' === $token) {
            return null;
        }

        $table = self::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE manage_token = %s LIMIT 1", $token),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Updates booking status.
     *
     * @param int    $id     Booking ID.
     * @param string $status New status.
     * @return bool
     */
    public static function update_status(int $id, string $status): bool {
        global $wpdb;
        if ($id <= 0 || !array_key_exists($status, self::STATUSES)) {
            return false;
        }

        $table  = self::table();
        $fields = array(
            'status'     => $status,
            'updated_at' => current_time('mysql', true),
        );
        $formats = array('%s', '%s');

        if ('hold' !== $status) {
            $fields['hold_expires_at'] = null;
            $formats[]                 = '%s';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $updated = $wpdb->update($table, $fields, array('id' => $id), $formats, array('%d'));

        return false !== $updated;
    }

    /**
     * Deletes a booking record permanently.
     *
     * @param int $id Booking ID.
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
     * Expires all hold bookings whose hold_expires_at has passed.
     *
     * @return int Number of expired holds released.
     */
    public static function purge_expired_holds(): int {
        global $wpdb;
        $table   = self::table();
        $now_utc = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $affected = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET status = %s, updated_at = %s WHERE status = %s AND hold_expires_at IS NOT NULL AND hold_expires_at <= %s",
                'cancelled',
                $now_utc,
                'hold',
                $now_utc
            )
        );

        return is_numeric($affected) ? (int) $affected : 0;
    }

    /**
     * Returns aggregate counts grouped by booking status.
     *
     * @return array<string, int>
     */
    public static function count_by_status(): array {
        global $wpdb;
        $table = self::table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results("SELECT status, COUNT(*) AS total FROM {$table} GROUP BY status", ARRAY_A);

        $counts = array(
            'pending'   => 0,
            'confirmed' => 0,
            'cancelled' => 0,
            'blocked'   => 0,
            'hold'      => 0,
            'total'     => 0,
        );

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $status = (string) ($row['status'] ?? '');
                $total  = (int) ($row['total'] ?? 0);
                if (isset($counts[$status])) {
                    $counts[$status] = $total;
                }
                $counts['total'] += $total;
            }
        }

        return $counts;
    }
}
