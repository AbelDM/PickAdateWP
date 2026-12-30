<?php
/**
 * Core Availability Engine with Atomic Locking and Soft Lock (Hold) Support.
 *
 * Handles weekly multi-shift schedules, date overrides, availability windows,
 * minimum notice, before/after buffers, duration limits, capacity, explicit
 * timezones, and MySQL transactional row-level locking (FOR UPDATE).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Engine;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Override_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Availability_Engine
 */
final class Availability_Engine {

    /**
     * Weekday map from ISO-8601 numeric day (1=Mon..7=Sun) to schedule keys.
     */
    private const DAY_MAP = array(
        1 => 'mon',
        2 => 'tue',
        3 => 'wed',
        4 => 'thu',
        5 => 'fri',
        6 => 'sat',
        7 => 'sun',
    );

    /**
     * Registers WP-Cron cleanup hook.
     *
     * @return void
     */
    public static function init(): void {
        add_action('padwp_cleanup_expired_holds', array(Booking_Repository::class, 'purge_expired_holds'));
    }

    /**
     * Returns availability summary for every day of a given month.
     *
     * @param int $resource_id Resource ID.
     * @param int $year        4-digit year.
     * @param int $month       Month (1-12).
     * @param int $quantity    Requested units/seats.
     * @return array<string, mixed>
     */
    public static function get_month_availability(int $resource_id, int $year, int $month, int $quantity = 1): array {
        Booking_Repository::purge_expired_holds();

        $resource = Resource_Repository::find($resource_id);
        if (!$resource || empty($resource['is_active'])) {
            return array(
                'error' => __('Recurso no encontrado o inactivo.', 'pickadate-wp'),
                'days'  => array(),
            );
        }

        $quantity = max(1, $quantity);
        $tz       = self::resolve_timezone((string) $resource['timezone']);
        $now      = new DateTimeImmutable('now', $tz);

        $first_day_str = sprintf('%04d-%02d-01', $year, $month);
        $first_day     = DateTimeImmutable::createFromFormat('!Y-m-d', $first_day_str, $tz);
        if (!$first_day) {
            return array('error' => __('Fecha inválida.', 'pickadate-wp'), 'days' => array());
        }

        $days_in_month = (int) $first_day->format('t');
        $last_day_str  = sprintf('%04d-%02d-%02d', $year, $month, $days_in_month);

        $overrides = Override_Repository::get_for_range($resource_id, $first_day_str, $last_day_str);
        $bookings  = self::fetch_active_bookings_in_range(
            $resource_id,
            $first_day_str . ' 00:00:00',
            $last_day_str . ' 23:59:59'
        );

        $days = array();
        for ($d = 1; $d <= $days_in_month; $d++) {
            $date_str = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $day_info = self::evaluate_single_day($resource, $date_str, $now, $tz, $overrides, $bookings, $quantity);
            $days[$date_str] = $day_info;
        }

        return array(
            'resource_id'  => $resource_id,
            'booking_type' => $resource['booking_type'],
            'timezone'     => $tz->getName(),
            'capacity'     => $resource['capacity'],
            'year'         => $year,
            'month'        => $month,
            'days'         => $days,
        );
    }

    /**
     * Returns available time slots for a specific date.
     *
     * @param int    $resource_id Resource ID.
     * @param string $date        Date in YYYY-MM-DD.
     * @param int    $quantity    Requested units/seats.
     * @return array<string, mixed>
     */
    public static function get_day_slots(int $resource_id, string $date, int $quantity = 1): array {
        Booking_Repository::purge_expired_holds();

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return array('error' => __('Formato de fecha inválido.', 'pickadate-wp'), 'slots' => array());
        }

        $resource = Resource_Repository::find($resource_id);
        if (!$resource || empty($resource['is_active'])) {
            return array('error' => __('Recurso no encontrado o inactivo.', 'pickadate-wp'), 'slots' => array());
        }

        $quantity  = max(1, $quantity);
        $tz        = self::resolve_timezone((string) $resource['timezone']);
        $now       = new DateTimeImmutable('now', $tz);
        $overrides = Override_Repository::get_for_range($resource_id, $date, $date);
        $bookings  = self::fetch_active_bookings_in_range($resource_id, $date . ' 00:00:00', $date . ' 23:59:59');

        if (!self::is_date_within_window($resource, $date, $now)) {
            return array(
                'date'  => $date,
                'open'  => false,
                'slots' => array(),
            );
        }

        $shifts = self::resolve_day_shifts($resource, $date, $tz, $overrides);
        if (empty($shifts)) {
            return array(
                'date'  => $date,
                'open'  => false,
                'slots' => array(),
            );
        }

        $slots = self::build_slots_for_day($resource, $date, $shifts, $now, $tz, $bookings, $quantity);

        return array(
            'date'         => $date,
            'open'         => true,
            'booking_type' => $resource['booking_type'],
            'timezone'     => $tz->getName(),
            'slots'        => $slots,
        );
    }

    /**
     * Validates a booking request server-side against all resource rules and current capacity.
     *
     * @param int      $resource_id        Resource ID.
     * @param string   $start_datetime     YYYY-MM-DD HH:MM:SS (in resource timezone).
     * @param string   $end_datetime       YYYY-MM-DD HH:MM:SS (in resource timezone).
     * @param int      $quantity           Requested quantity.
     * @param int|null $exclude_booking_id Optional booking ID to ignore (for rescheduling).
     * @param bool     $bypass_rules       True for admin manual blocks.
     * @return array{valid:bool, error:string, remaining:int}
     */
    public static function validate_booking_request(
        int $resource_id,
        string $start_datetime,
        string $end_datetime,
        int $quantity = 1,
        ?int $exclude_booking_id = null,
        bool $bypass_rules = false
    ): array {
        Booking_Repository::purge_expired_holds();

        $resource = Resource_Repository::find($resource_id);
        if (!$resource || (!$bypass_rules && empty($resource['is_active']))) {
            return array(
                'valid'     => false,
                'error'     => __('El recurso seleccionado no está disponible.', 'pickadate-wp'),
                'remaining' => 0,
            );
        }

        $quantity = max(1, $quantity);
        $tz       = self::resolve_timezone((string) $resource['timezone']);
        $now      = new DateTimeImmutable('now', $tz);

        $start_dt = self::parse_datetime($start_datetime, $tz);
        $end_dt   = self::parse_datetime($end_datetime, $tz);

        if (!$start_dt || !$end_dt || $end_dt <= $start_dt) {
            return array(
                'valid'     => false,
                'error'     => __('El rango de fecha y hora seleccionado no es válido.', 'pickadate-wp'),
                'remaining' => 0,
            );
        }

        // Simple mode does not enforce slot capacity or schedule blocks, only past/future constraints.
        if ('simple' === $resource['booking_type'] && !$bypass_rules) {
            $simple_mode = (string) ($resource['settings']['simple_mode'] ?? 'any');
            if ('future_only' === $simple_mode && $start_dt < $now) {
                return array(
                    'valid'     => false,
                    'error'     => __('Debes seleccionar una fecha futura.', 'pickadate-wp'),
                    'remaining' => 0,
                );
            }
            if ('past_only' === $simple_mode && $start_dt > $now) {
                return array(
                    'valid'     => false,
                    'error'     => __('Debes seleccionar una fecha pasada.', 'pickadate-wp'),
                    'remaining' => 0,
                );
            }
            return array('valid' => true, 'error' => '', 'remaining' => (int) $resource['capacity']);
        }

        if (!$bypass_rules) {
            // 1. Minimum notice check.
            $min_notice = (int) $resource['min_notice_minutes'];
            $earliest   = $now->add(new DateInterval('PT' . $min_notice . 'M'));
            if ($start_dt < $earliest) {
                return array(
                    'valid'     => false,
                    'error'     => __('La fecha u hora seleccionada no cumple con el tiempo mínimo de anticipación.', 'pickadate-wp'),
                    'remaining' => 0,
                );
            }

            // 2. Availability window check.
            $start_date_str = $start_dt->format('Y-m-d');
            if (!self::is_date_within_window($resource, $start_date_str, $now)) {
                return array(
                    'valid'     => false,
                    'error'     => __('La fecha seleccionada está fuera de la ventana de disponibilidad.', 'pickadate-wp'),
                    'remaining' => 0,
                );
            }

            // 3. Duration limits check.
            $duration_check = self::check_duration_limits($resource, $start_dt, $end_dt);
            if (!$duration_check['valid']) {
                return array(
                    'valid'     => false,
                    'error'     => $duration_check['error'],
                    'remaining' => 0,
                );
            }

            // 4. Business hours & date overrides check for each covered date.
            $overrides = Override_Repository::get_for_range($resource_id, $start_dt->format('Y-m-d'), $end_dt->format('Y-m-d'));
            $shifts    = self::resolve_day_shifts($resource, $start_date_str, $tz, $overrides);
            if (empty($shifts)) {
                return array(
                    'valid'     => false,
                    'error'     => __('El recurso se encuentra cerrado en la fecha seleccionada.', 'pickadate-wp'),
                    'remaining' => 0,
                );
            }

            if (in_array($resource['booking_type'], array('fixed_slots', 'scheduled_sessions'), true)) {
                $start_hm = $start_dt->format('H:i');
                $end_hm   = $end_dt->format('H:i');
                $fits     = false;
                foreach ($shifts as $shift) {
                    if ($start_hm >= $shift['start'] && $end_hm <= $shift['end']) {
                        $fits = true;
                        break;
                    }
                }
                if (!$fits) {
                    return array(
                        'valid'     => false,
                        'error'     => __('El horario seleccionado está fuera de los turnos de atención.', 'pickadate-wp'),
                        'remaining' => 0,
                    );
                }
            }
        }

        // 5. Capacity & buffer overlap check.
        $buffered_start = $start_dt->sub(new DateInterval('PT' . (int) $resource['buffer_before'] . 'M'))->format('Y-m-d H:i:s');
        $buffered_end   = $end_dt->add(new DateInterval('PT' . (int) $resource['buffer_after'] . 'M'))->format('Y-m-d H:i:s');

        $used      = self::count_overlapping_quantity($resource_id, $buffered_start, $buffered_end, $exclude_booking_id, false);
        $remaining = max(0, (int) $resource['capacity'] - $used);

        if (!$bypass_rules && ($used + $quantity) > (int) $resource['capacity']) {
            return array(
                'valid'     => false,
                'error'     => __('Lo sentimos, el horario o cupo seleccionado ya no está disponible.', 'pickadate-wp'),
                'remaining' => $remaining,
            );
        }

        return array(
            'valid'     => true,
            'error'     => '',
            'remaining' => max(0, $remaining - $quantity),
        );
    }

    /**
     * Atomically validates and creates a booking inside a MySQL transaction (FOR UPDATE).
     *
     * Prevents race conditions when multiple visitors submit the same slot simultaneously.
     *
     * @param array<string, mixed> $data Booking payload.
     * @return array{success:bool, booking_id:int, manage_token:string, error:string}
     */
    public static function create_booking(array $data): array {
        global $wpdb;

        $resource_id    = absint($data['resource_id'] ?? 0);
        $start_datetime = sanitize_text_field((string) ($data['start_datetime'] ?? ''));
        $end_datetime   = sanitize_text_field((string) ($data['end_datetime'] ?? ''));
        $quantity       = max(1, absint($data['quantity'] ?? 1));
        $status         = isset($data['status']) && array_key_exists((string) $data['status'], Booking_Repository::STATUSES)
            ? (string) $data['status']
            : 'pending';
        $bypass_rules   = ('blocked' === $status) || !empty($data['bypass_rules']);

        $resource = Resource_Repository::find($resource_id);
        if (!$resource) {
            return array(
                'success'      => false,
                'booking_id'   => 0,
                'manage_token' => '',
                'error'        => __('Recurso no encontrado.', 'pickadate-wp'),
            );
        }

        $resources_table = Resource_Repository::table();
        $bookings_table  = Booking_Repository::table();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query('START TRANSACTION');

        try {
            // Acquire row-level mutex on the resource to serialize concurrent bookings.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $locked_id = $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM {$resources_table} WHERE id = %d FOR UPDATE", $resource_id)
            );

            if (!$locked_id) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query('ROLLBACK');
                return array(
                    'success'      => false,
                    'booking_id'   => 0,
                    'manage_token' => '',
                    'error'        => __('No se pudo bloquear el recurso para validar la reserva.', 'pickadate-wp'),
                );
            }

            // Purge expired holds inside the lock.
            Booking_Repository::purge_expired_holds();

            // Re-run validation under lock.
            $validation = self::validate_booking_request($resource_id, $start_datetime, $end_datetime, $quantity, null, $bypass_rules);
            if (!$validation['valid']) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query('ROLLBACK');
                return array(
                    'success'      => false,
                    'booking_id'   => 0,
                    'manage_token' => '',
                    'error'        => $validation['error'],
                );
            }

            // Double-check capacity with FOR UPDATE on overlapping bookings.
            if (!$bypass_rules && 'simple' !== $resource['booking_type']) {
                $tz             = self::resolve_timezone((string) $resource['timezone']);
                $start_dt       = self::parse_datetime($start_datetime, $tz);
                $end_dt         = self::parse_datetime($end_datetime, $tz);
                $buffered_start = $start_dt->sub(new DateInterval('PT' . (int) $resource['buffer_before'] . 'M'))->format('Y-m-d H:i:s');
                $buffered_end   = $end_dt->add(new DateInterval('PT' . (int) $resource['buffer_after'] . 'M'))->format('Y-m-d H:i:s');

                $used = self::count_overlapping_quantity($resource_id, $buffered_start, $buffered_end, null, true);
                if (($used + $quantity) > (int) $resource['capacity']) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->query('ROLLBACK');
                    return array(
                        'success'      => false,
                        'booking_id'   => 0,
                        'manage_token' => '',
                        'error'        => __('Otro usuario acaba de reservar este mismo horario. Por favor elige otro.', 'pickadate-wp'),
                    );
                }
            }

            $manage_token = Resource_Repository::generate_token();
            $ical_uid     = !empty($data['ical_uid'])
                ? sanitize_text_field((string) $data['ical_uid'])
                : 'padwp-' . $manage_token . '@' . wp_parse_url(home_url(), PHP_URL_HOST);

            $now_utc         = current_time('mysql', true);
            $hold_expires_at = null;
            if ('hold' === $status) {
                $hold_mins       = max(1, (int) ($data['hold_minutes'] ?? Plugin::get_settings()['hold_duration_mins']));
                $hold_expires_at = gmdate('Y-m-d H:i:s', time() + ($hold_mins * 60));
            }

            $meta = isset($data['meta']) && is_array($data['meta']) ? $data['meta'] : array();

            $insert = array(
                'resource_id'     => $resource_id,
                'form_plugin'     => sanitize_key((string) ($data['form_plugin'] ?? 'manual')),
                'form_id'         => sanitize_text_field((string) ($data['form_id'] ?? '')),
                'start_datetime'  => $start_datetime,
                'end_datetime'    => $end_datetime,
                'quantity'        => $quantity,
                'status'          => $status,
                'customer_email'  => sanitize_email((string) ($data['customer_email'] ?? '')),
                'customer_name'   => sanitize_text_field((string) ($data['customer_name'] ?? '')),
                'customer_phone'  => preg_replace('/[^0-9+\s\-()]/', '', sanitize_text_field((string) ($data['customer_phone'] ?? ''))),
                'manage_token'    => $manage_token,
                'meta_json'       => wp_json_encode($meta),
                'ical_uid'        => $ical_uid,
                'hold_expires_at' => $hold_expires_at,
                'created_at'      => $now_utc,
                'updated_at'      => $now_utc,
            );

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $inserted = $wpdb->insert($bookings_table, $insert);
            if (!$inserted) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->query('ROLLBACK');
                return array(
                    'success'      => false,
                    'booking_id'   => 0,
                    'manage_token' => '',
                    'error'        => __('Error interno al registrar la reserva.', 'pickadate-wp'),
                );
            }

            $booking_id = (int) $wpdb->insert_id;

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query('COMMIT');

            do_action('padwp_booking_created', $booking_id, $insert, $resource);

            return array(
                'success'      => true,
                'booking_id'   => $booking_id,
                'manage_token' => $manage_token,
                'error'        => '',
            );
        } catch (\Throwable $e) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->query('ROLLBACK');
            return array(
                'success'      => false,
                'booking_id'   => 0,
                'manage_token' => '',
                'error'        => __('No se pudo completar la transacción de reserva.', 'pickadate-wp'),
            );
        }
    }

    /**
     * Creates a temporary Soft Lock (hold) for a slot while a user finishes checkout/form.
     *
     * @param int    $resource_id    Resource ID.
     * @param string $start_datetime Start datetime.
     * @param string $end_datetime   End datetime.
     * @param int    $quantity       Quantity.
     * @param int    $hold_minutes   Optional custom hold TTL in minutes.
     * @return array{success:bool, booking_id:int, manage_token:string, error:string}
     */
    public static function create_hold(
        int $resource_id,
        string $start_datetime,
        string $end_datetime,
        int $quantity = 1,
        int $hold_minutes = 0
    ): array {
        $settings = Plugin::get_settings();
        $ttl      = $hold_minutes > 0 ? $hold_minutes : (int) $settings['hold_duration_mins'];

        return self::create_booking(
            array(
                'resource_id'    => $resource_id,
                'start_datetime' => $start_datetime,
                'end_datetime'   => $end_datetime,
                'quantity'       => $quantity,
                'status'         => 'hold',
                'form_plugin'    => 'soft_lock',
                'hold_minutes'   => $ttl,
            )
        );
    }

    /**
     * Promotes a valid non-expired hold to pending or confirmed status.
     *
     * @param string               $manage_token  Hold token.
     * @param array<string, mixed> $customer_data Optional customer info to attach.
     * @param string               $target_status Target status (confirmed|pending).
     * @return bool
     */
    public static function confirm_hold(string $manage_token, array $customer_data = array(), string $target_status = 'confirmed'): bool {
        global $wpdb;

        Booking_Repository::purge_expired_holds();
        $booking = Booking_Repository::find_by_token($manage_token);
        if (!$booking || 'hold' !== $booking['status']) {
            return false;
        }

        if (!in_array($target_status, array('confirmed', 'pending'), true)) {
            $target_status = 'confirmed';
        }

        $update = array(
            'status'          => $target_status,
            'hold_expires_at' => null,
            'updated_at'      => current_time('mysql', true),
        );

        if (!empty($customer_data['customer_name'])) {
            $update['customer_name'] = sanitize_text_field((string) $customer_data['customer_name']);
        }
        if (!empty($customer_data['customer_email'])) {
            $update['customer_email'] = sanitize_email((string) $customer_data['customer_email']);
        }
        if (!empty($customer_data['customer_phone'])) {
            $update['customer_phone'] = preg_replace('/[^0-9+\s\-()]/', '', sanitize_text_field((string) $customer_data['customer_phone']));
        }
        if (!empty($customer_data['form_plugin'])) {
            $update['form_plugin'] = sanitize_key((string) $customer_data['form_plugin']);
        }
        if (!empty($customer_data['form_id'])) {
            $update['form_id'] = sanitize_text_field((string) $customer_data['form_id']);
        }

        $table = Booking_Repository::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $ok = $wpdb->update($table, $update, array('id' => (int) $booking['id']));

        if (false !== $ok) {
            do_action('padwp_booking_status_changed', (int) $booking['id'], $target_status, 'hold');
            return true;
        }

        return false;
    }

    /**
     * Releases a hold immediately.
     *
     * @param string $manage_token Hold token.
     * @return bool
     */
    public static function release_hold(string $manage_token): bool {
        $booking = Booking_Repository::find_by_token($manage_token);
        if (!$booking || 'hold' !== $booking['status']) {
            return false;
        }

        return Booking_Repository::update_status((int) $booking['id'], 'cancelled');
    }

    /**
     * Evaluates availability for a single day inside a month summary.
     *
     * @param array<string, mixed>             $resource  Resource record.
     * @param string                           $date_str  YYYY-MM-DD.
     * @param DateTimeImmutable                $now       Current time in resource TZ.
     * @param DateTimeZone                     $tz        Resource timezone.
     * @param array<int, array<string, mixed>> $overrides Overrides covering the month.
     * @param array<int, array<string, mixed>> $bookings  Active bookings covering the month.
     * @param int                              $quantity  Requested quantity.
     * @return array<string, mixed>
     */
    private static function evaluate_single_day(
        array $resource,
        string $date_str,
        DateTimeImmutable $now,
        DateTimeZone $tz,
        array $overrides,
        array $bookings,
        int $quantity
    ): array {
        $today_str = $now->format('Y-m-d');

        if ('simple' === $resource['booking_type']) {
            $mode = (string) ($resource['settings']['simple_mode'] ?? 'any');
            if ('future_only' === $mode && $date_str < $today_str) {
                return array('status' => 'past', 'available' => false, 'remaining' => 0);
            }
            if ('past_only' === $mode && $date_str > $today_str) {
                return array('status' => 'out_of_window', 'available' => false, 'remaining' => 0);
            }
            return array('status' => 'available', 'available' => true, 'remaining' => (int) $resource['capacity']);
        }

        if ($date_str < $today_str) {
            return array('status' => 'past', 'available' => false, 'remaining' => 0);
        }

        if (!self::is_date_within_window($resource, $date_str, $now)) {
            return array('status' => 'out_of_window', 'available' => false, 'remaining' => 0);
        }

        $shifts = self::resolve_day_shifts($resource, $date_str, $tz, $overrides);
        if (empty($shifts)) {
            return array('status' => 'closed', 'available' => false, 'remaining' => 0);
        }

        if (in_array($resource['booking_type'], array('day_based', 'whole_days'), true)) {
            $day_start = $date_str . ' 00:00:00';
            $day_end   = $date_str . ' 23:59:59';
            $used      = self::sum_overlapping_from_list($bookings, $day_start, $day_end, (int) $resource['buffer_before'], (int) $resource['buffer_after'], $tz);
            $remaining = max(0, (int) $resource['capacity'] - $used);
            $available = $remaining >= $quantity;

            return array(
                'status'    => $available ? 'available' : 'full',
                'available' => $available,
                'remaining' => $remaining,
            );
        }

        $slots           = self::build_slots_for_day($resource, $date_str, $shifts, $now, $tz, $bookings, $quantity);
        $available_slots = 0;
        $max_remaining   = 0;

        foreach ($slots as $slot) {
            if (!empty($slot['available'])) {
                $available_slots++;
                $max_remaining = max($max_remaining, (int) $slot['remaining']);
            }
        }

        return array(
            'status'          => $available_slots > 0 ? 'available' : 'full',
            'available'       => $available_slots > 0,
            'remaining'       => $max_remaining,
            'available_slots' => $available_slots,
        );
    }

    /**
     * Generates slots for a single day according to booking type, shifts, notice, buffers, and bookings.
     *
     * @param array<string, mixed>             $resource Resource record.
     * @param string                           $date_str YYYY-MM-DD.
     * @param array<int, array<string,string>> $shifts   Resolved shifts for the day.
     * @param DateTimeImmutable                $now      Current time in resource TZ.
     * @param DateTimeZone                     $tz       Resource timezone.
     * @param array<int, array<string, mixed>> $bookings Active bookings covering the day.
     * @param int                              $quantity Requested quantity.
     * @return array<int, array<string, mixed>>
     */
    private static function build_slots_for_day(
        array $resource,
        string $date_str,
        array $shifts,
        DateTimeImmutable $now,
        DateTimeZone $tz,
        array $bookings,
        int $quantity
    ): array {
        $slots      = array();
        $min_notice = (int) $resource['min_notice_minutes'];
        $earliest   = $now->add(new DateInterval('PT' . $min_notice . 'M'));
        $capacity   = (int) $resource['capacity'];
        $buf_before = (int) $resource['buffer_before'];
        $buf_after  = (int) $resource['buffer_after'];

        if ('scheduled_sessions' === $resource['booking_type'] && !empty($resource['schedule']['sessions'])) {
            foreach ($resource['schedule']['sessions'] as $session) {
                $slot_start = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date_str . ' ' . $session['start'], $tz);
                $slot_end   = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date_str . ' ' . $session['end'], $tz);
                if (!$slot_start || !$slot_end || $slot_end <= $slot_start) {
                    continue;
                }

                $used      = self::sum_overlapping_from_list($bookings, $slot_start->format('Y-m-d H:i:s'), $slot_end->format('Y-m-d H:i:s'), $buf_before, $buf_after, $tz);
                $remaining = max(0, $capacity - $used);
                $is_past   = $slot_start < $earliest;

                $slots[] = array(
                    'start'          => $slot_start->format('H:i'),
                    'end'            => $slot_end->format('H:i'),
                    'start_datetime' => $slot_start->format('Y-m-d H:i:s'),
                    'end_datetime'   => $slot_end->format('Y-m-d H:i:s'),
                    'label'          => !empty($session['label']) ? (string) $session['label'] : ($slot_start->format('H:i') . ' - ' . $slot_end->format('H:i')),
                    'remaining'      => $is_past ? 0 : $remaining,
                    'available'      => !$is_past && $remaining >= $quantity,
                );
            }

            return $slots;
        }

        $duration_mins = max(5, (int) $resource['slot_duration']);
        $interval      = new DateInterval('PT' . $duration_mins . 'M');

        foreach ($shifts as $shift) {
            $cursor    = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date_str . ' ' . $shift['start'], $tz);
            $shift_end = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date_str . ' ' . $shift['end'], $tz);

            if (!$cursor || !$shift_end) {
                continue;
            }

            while (true) {
                $slot_end = $cursor->add($interval);
                if ($slot_end > $shift_end) {
                    break;
                }

                $used      = self::sum_overlapping_from_list($bookings, $cursor->format('Y-m-d H:i:s'), $slot_end->format('Y-m-d H:i:s'), $buf_before, $buf_after, $tz);
                $remaining = max(0, $capacity - $used);
                $is_past   = $cursor < $earliest;

                $slots[] = array(
                    'start'          => $cursor->format('H:i'),
                    'end'            => $slot_end->format('H:i'),
                    'start_datetime' => $cursor->format('Y-m-d H:i:s'),
                    'end_datetime'   => $slot_end->format('Y-m-d H:i:s'),
                    'label'          => $cursor->format('H:i') . ' - ' . $slot_end->format('H:i'),
                    'remaining'      => $is_past ? 0 : $remaining,
                    'available'      => !$is_past && $remaining >= $quantity,
                );

                $cursor = $slot_end;
            }
        }

        return $slots;
    }

    /**
     * Resolves effective shifts for a date, honoring resource-specific and global overrides.
     *
     * @param array<string, mixed>             $resource  Resource record.
     * @param string                           $date_str  YYYY-MM-DD.
     * @param DateTimeZone                     $tz        Timezone.
     * @param array<int, array<string, mixed>> $overrides Preloaded overrides.
     * @return array<int, array<string, string>>
     */
    private static function resolve_day_shifts(array $resource, string $date_str, DateTimeZone $tz, array $overrides): array {
        // Check overrides first (list is already ordered resource-specific DESC, id DESC).
        foreach ($overrides as $ov) {
            $ov_start = (string) $ov['override_date'];
            $ov_end   = !empty($ov['end_date']) ? (string) $ov['end_date'] : $ov_start;

            if ($date_str >= $ov_start && $date_str <= $ov_end) {
                if ('closed' === $ov['override_type']) {
                    return array();
                }
                if ('custom_hours' === $ov['override_type']) {
                    return is_array($ov['shifts']) ? $ov['shifts'] : array();
                }
            }
        }

        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $date_str, $tz);
        if (!$dt) {
            return array();
        }

        $day_key = self::DAY_MAP[(int) $dt->format('N')] ?? 'mon';
        $weekly  = $resource['schedule']['weekly'] ?? array();

        return isset($weekly[$day_key]) && is_array($weekly[$day_key]) ? $weekly[$day_key] : array();
    }

    /**
     * Checks whether a date falls inside the resource's dynamic or fixed availability window.
     *
     * @param array<string, mixed> $resource Resource record.
     * @param string               $date_str YYYY-MM-DD.
     * @param DateTimeImmutable    $now      Current time in resource TZ.
     * @return bool
     */
    private static function is_date_within_window(array $resource, string $date_str, DateTimeImmutable $now): bool {
        $today_str = $now->format('Y-m-d');

        if ('fixed' === $resource['availability_window_type']) {
            if (!empty($resource['availability_start_date']) && $date_str < (string) $resource['availability_start_date']) {
                return false;
            }
            if (!empty($resource['availability_end_date']) && $date_str > (string) $resource['availability_end_date']) {
                return false;
            }
            return $date_str >= $today_str;
        }

        $max_days = max(1, (int) $resource['availability_window_days']);
        $max_date = $now->add(new DateInterval('P' . $max_days . 'D'))->format('Y-m-d');

        return ($date_str >= $today_str && $date_str <= $max_date);
    }

    /**
     * Validates min/max stay or duration constraints.
     *
     * @param array<string, mixed> $resource Resource record.
     * @param DateTimeImmutable    $start_dt Start datetime.
     * @param DateTimeImmutable    $end_dt   End datetime.
     * @return array{valid:bool, error:string}
     */
    private static function check_duration_limits(array $resource, DateTimeImmutable $start_dt, DateTimeImmutable $end_dt): array {
        $type = (string) $resource['booking_type'];
        $min  = (int) $resource['min_duration'];
        $max  = (int) $resource['max_duration'];

        if (in_array($type, array('day_based', 'whole_days'), true)) {
            $seconds = $end_dt->getTimestamp() - $start_dt->getTimestamp();
            $days    = (int) ceil($seconds / 86400);
            if ($min > 0 && $days < $min) {
                return array(
                    'valid' => false,
                    'error' => sprintf(
                        /* translators: %d: minimum days */
                        __('La estancia mínima permitida es de %d día(s).', 'pickadate-wp'),
                        $min
                    ),
                );
            }
            if ($max > 0 && $days > $max) {
                return array(
                    'valid' => false,
                    'error' => sprintf(
                        /* translators: %d: maximum days */
                        __('La estancia máxima permitida es de %d día(s).', 'pickadate-wp'),
                        $max
                    ),
                );
            }
        } elseif ('flexible_range' === $type) {
            $hours = ($end_dt->getTimestamp() - $start_dt->getTimestamp()) / 3600;
            if ($min > 0 && $hours < $min) {
                return array(
                    'valid' => false,
                    'error' => sprintf(
                        /* translators: %d: minimum hours */
                        __('La duración mínima permitida es de %d hora(s).', 'pickadate-wp'),
                        $min
                    ),
                );
            }
            if ($max > 0 && $hours > $max) {
                return array(
                    'valid' => false,
                    'error' => sprintf(
                        /* translators: %d: maximum hours */
                        __('La duración máxima permitida es de %d hora(s).', 'pickadate-wp'),
                        $max
                    ),
                );
            }
        }

        return array('valid' => true, 'error' => '');
    }

    /**
     * Fetches active bookings overlapping a date range.
     *
     * @param int    $resource_id Resource ID.
     * @param string $range_start YYYY-MM-DD HH:MM:SS.
     * @param string $range_end   YYYY-MM-DD HH:MM:SS.
     * @return array<int, array<string, mixed>>
     */
    private static function fetch_active_bookings_in_range(int $resource_id, string $range_start, string $range_end): array {
        global $wpdb;
        $table   = Booking_Repository::table();
        $now_utc = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, start_datetime, end_datetime, quantity, status
                 FROM {$table}
                 WHERE resource_id = %d
                   AND (
                       status IN ('pending', 'confirmed', 'blocked')
                       OR (status = 'hold' AND (hold_expires_at IS NULL OR hold_expires_at > %s))
                   )
                   AND start_datetime < %s
                   AND end_datetime > %s",
                $resource_id,
                $now_utc,
                $range_end,
                $range_start
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : array();
    }

    /**
     * Counts overlapping booked quantity directly in SQL (optionally with FOR UPDATE).
     *
     * @param int      $resource_id        Resource ID.
     * @param string   $start_datetime     Buffered start datetime.
     * @param string   $end_datetime       Buffered end datetime.
     * @param int|null $exclude_booking_id Optional booking ID to exclude.
     * @param bool     $for_update         Whether to append FOR UPDATE lock.
     * @return int
     */
    private static function count_overlapping_quantity(
        int $resource_id,
        string $start_datetime,
        string $end_datetime,
        ?int $exclude_booking_id = null,
        bool $for_update = false
    ): int {
        global $wpdb;
        $table   = Booking_Repository::table();
        $now_utc = current_time('mysql', true);

        $sql = "SELECT COALESCE(SUM(quantity), 0)
                FROM {$table}
                WHERE resource_id = %d
                  AND (
                      status IN ('pending', 'confirmed', 'blocked')
                      OR (status = 'hold' AND (hold_expires_at IS NULL OR hold_expires_at > %s))
                  )
                  AND start_datetime < %s
                  AND end_datetime > %s";

        $params = array($resource_id, $now_utc, $end_datetime, $start_datetime);

        if (null !== $exclude_booking_id && $exclude_booking_id > 0) {
            $sql     .= ' AND id != %d';
            $params[] = $exclude_booking_id;
        }

        if ($for_update) {
            $sql .= ' FOR UPDATE';
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
        return (int) $wpdb->get_var($wpdb->prepare($sql, $params));
    }

    /**
     * Sums overlapping quantities from a preloaded list of bookings, applying buffers.
     *
     * @param array<int, array<string, mixed>> $bookings      Bookings list.
     * @param string                           $slot_start    Slot start YYYY-MM-DD HH:MM:SS.
     * @param string                           $slot_end      Slot end YYYY-MM-DD HH:MM:SS.
     * @param int                              $buffer_before Buffer before in minutes.
     * @param int                              $buffer_after  Buffer after in minutes.
     * @param DateTimeZone                     $tz            Timezone.
     * @return int
     */
    private static function sum_overlapping_from_list(
        array $bookings,
        string $slot_start,
        string $slot_end,
        int $buffer_before,
        int $buffer_after,
        DateTimeZone $tz
    ): int {
        if (empty($bookings)) {
            return 0;
        }

        $s_start = self::parse_datetime($slot_start, $tz);
        $s_end   = self::parse_datetime($slot_end, $tz);
        if (!$s_start || !$s_end) {
            return 0;
        }

        $check_start = $s_start->sub(new DateInterval('PT' . $buffer_before . 'M'))->getTimestamp();
        $check_end   = $s_end->add(new DateInterval('PT' . $buffer_after . 'M'))->getTimestamp();

        $total = 0;
        foreach ($bookings as $b) {
            $b_start = self::parse_datetime((string) $b['start_datetime'], $tz);
            $b_end   = self::parse_datetime((string) $b['end_datetime'], $tz);
            if (!$b_start || !$b_end) {
                continue;
            }
            if ($b_start->getTimestamp() < $check_end && $b_end->getTimestamp() > $check_start) {
                $total += max(1, (int) $b['quantity']);
            }
        }

        return $total;
    }

    /**
     * Resolves a valid DateTimeZone with safe fallback to UTC.
     *
     * @param string $tz_name Timezone identifier.
     * @return DateTimeZone
     */
    public static function resolve_timezone(string $tz_name): DateTimeZone {
        try {
            return new DateTimeZone('' !== $tz_name ? $tz_name : 'UTC');
        } catch (\Throwable $e) {
            return new DateTimeZone('UTC');
        }
    }

    /**
     * Parses a YYYY-MM-DD HH:MM:SS or YYYY-MM-DD HH:MM string into DateTimeImmutable.
     *
     * @param string       $value Datetime string.
     * @param DateTimeZone $tz    Timezone.
     * @return DateTimeImmutable|null
     */
    public static function parse_datetime(string $value, DateTimeZone $tz): ?DateTimeImmutable {
        $value = trim($value);
        $dt    = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, $tz);
        if ($dt) {
            return $dt;
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $value, $tz);
        return $dt ?: null;
    }
}
