<?php
/**
 * Outgoing HMAC-SHA256 Signed Webhooks (Zapier, Make, n8n, Slack, Google Sheets).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Integrations;

use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Webhooks
 */
final class Webhooks {

    /**
     * Supported webhook events.
     */
    public const EVENTS = array(
        'booking.created'     => 'Nueva reserva creada',
        'booking.confirmed'   => 'Reserva confirmada',
        'booking.cancelled'   => 'Reserva cancelada',
        'booking.rescheduled' => 'Reserva reprogramada',
    );

    /**
     * Registers booking lifecycle hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('padwp_booking_created', array($this, 'on_booking_created'), 10, 3);
        add_action('padwp_booking_status_changed', array($this, 'on_booking_status_changed'), 10, 3);
        add_action('padwp_booking_rescheduled', array($this, 'on_booking_rescheduled'), 10, 2);
    }

    /**
     * Lists all configured webhooks.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_all(): array {
        global $wpdb;
        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results("SELECT * FROM {$tables['webhooks']} ORDER BY id DESC", ARRAY_A);
        return is_array($rows) ? $rows : array();
    }

    /**
     * Creates a new webhook after SSRF URL validation.
     *
     * @param string             $name   Webhook label.
     * @param string             $url    Target URL.
     * @param array<int, string> $events Subscribed events.
     * @param string             $secret Optional custom HMAC secret.
     * @return array{success:bool, id:int, error:string}
     */
    public static function create(string $name, string $url, array $events, string $secret = ''): array {
        global $wpdb;

        $check = Ical_Sync::validate_safe_external_url($url);
        if (!$check['valid']) {
            return array('success' => false, 'id' => 0, 'error' => $check['error']);
        }

        $valid_events = array_values(array_intersect($events, array_keys(self::EVENTS)));
        if (empty($valid_events)) {
            $valid_events = array('booking.created', 'booking.cancelled', 'booking.rescheduled');
        }

        if ('' === trim($secret)) {
            $secret = 'whsec_' . Resource_Repository::generate_token();
        }

        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $ok = $wpdb->insert(
            $tables['webhooks'],
            array(
                'name'       => sanitize_text_field($name ?: __('Webhook Saliente', 'pickadate-wp')),
                'target_url' => esc_url_raw($url),
                'events'     => implode(',', $valid_events),
                'secret'     => sanitize_text_field($secret),
                'is_active'  => 1,
                'created_at' => current_time('mysql', true),
            )
        );

        return array(
            'success' => (bool) $ok,
            'id'      => $ok ? (int) $wpdb->insert_id : 0,
            'error'   => $ok ? '' : __('No se pudo guardar el webhook.', 'pickadate-wp'),
        );
    }

    /**
     * Deletes a webhook by ID.
     *
     * @param int $id Webhook ID.
     * @return bool
     */
    public static function delete(int $id): bool {
        global $wpdb;
        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->delete($tables['webhooks'], array('id' => $id), array('%d'));
    }

    /**
     * Dispatches booking.created event.
     *
     * @param int                  $booking_id Booking ID.
     * @param array<string, mixed> $booking    Inserted booking fields.
     * @param array<string, mixed> $resource   Resource record.
     * @return void
     */
    public function on_booking_created(int $booking_id, array $booking, array $resource): void {
        if (in_array((string) ($booking['status'] ?? ''), array('hold', 'blocked'), true)) {
            return;
        }
        $this->dispatch('booking.created', $booking_id, $booking, $resource);
    }

    /**
     * Dispatches booking.confirmed / booking.cancelled events.
     *
     * @param int    $booking_id Booking ID.
     * @param string $new_status New status.
     * @param string $old_status Previous status.
     * @return void
     */
    public function on_booking_status_changed(int $booking_id, string $new_status, string $old_status): void {
        if ($new_status === $old_status) {
            return;
        }
        $event = '';
        if ('confirmed' === $new_status) {
            $event = 'booking.confirmed';
        } elseif ('cancelled' === $new_status) {
            $event = 'booking.cancelled';
        }
        if ('' === $event) {
            return;
        }

        $booking = Booking_Repository::find($booking_id);
        if (!$booking) {
            return;
        }
        $resource = Resource_Repository::find((int) $booking['resource_id']);
        $this->dispatch($event, $booking_id, $booking, $resource ?: array());
    }

    /**
     * Dispatches booking.rescheduled event.
     *
     * @param int                  $booking_id Booking ID.
     * @param array<string, mixed> $booking    Updated booking.
     * @return void
     */
    public function on_booking_rescheduled(int $booking_id, array $booking): void {
        $resource = Resource_Repository::find((int) ($booking['resource_id'] ?? 0));
        $this->dispatch('booking.rescheduled', $booking_id, $booking, $resource ?: array());
    }

    /**
     * Sends signed HMAC-SHA256 POST requests to all active webhooks subscribed to $event.
     *
     * @param string               $event      Event name.
     * @param int                  $booking_id Booking ID.
     * @param array<string, mixed> $booking    Booking data.
     * @param array<string, mixed> $resource   Resource data.
     * @return void
     */
    private function dispatch(string $event, int $booking_id, array $booking, array $resource): void {
        global $wpdb;
        $tables   = Installer::get_table_names();
        $webhooks = self::get_all();

        if (empty($webhooks)) {
            return;
        }

        $timestamp = time();
        $payload   = array(
            'event'      => $event,
            'timestamp'  => $timestamp,
            'site_url'   => home_url('/'),
            'booking_id' => $booking_id,
            'booking'    => array(
                'resource_id'    => (int) ($booking['resource_id'] ?? 0),
                'resource_name'  => (string) ($resource['name'] ?? ''),
                'start_datetime' => (string) ($booking['start_datetime'] ?? ''),
                'end_datetime'   => (string) ($booking['end_datetime'] ?? ''),
                'quantity'       => (int) ($booking['quantity'] ?? 1),
                'status'         => (string) ($booking['status'] ?? ''),
                'customer_name'  => (string) ($booking['customer_name'] ?? ''),
                'customer_email' => (string) ($booking['customer_email'] ?? ''),
                'customer_phone' => (string) ($booking['customer_phone'] ?? ''),
                'form_plugin'    => (string) ($booking['form_plugin'] ?? ''),
            ),
        );

        $body = wp_json_encode($payload);
        if (!is_string($body)) {
            return;
        }

        foreach ($webhooks as $wh) {
            if (empty($wh['is_active'])) {
                continue;
            }
            $subscribed = array_map('trim', explode(',', (string) $wh['events']));
            if (!in_array($event, $subscribed, true)) {
                continue;
            }

            $ssrf = Ical_Sync::validate_safe_external_url((string) $wh['target_url']);
            if (!$ssrf['valid']) {
                continue;
            }

            $signature = hash_hmac('sha256', $body, (string) $wh['secret']);
            $response  = wp_safe_remote_post(
                (string) $wh['target_url'],
                array(
                    'timeout' => 8,
                    'headers' => array(
                        'Content-Type'      => 'application/json; charset=utf-8',
                        'X-PadWP-Event'     => $event,
                        'X-PadWP-Timestamp' => (string) $timestamp,
                        'X-PadWP-Signature' => 'sha256=' . $signature,
                    ),
                    'body' => $body,
                )
            );

            $status_code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            $log_msg     = is_wp_error($response)
                ? $response->get_error_message()
                : sprintf('HTTP %d (%s)', $status_code, $event);

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->update(
                $tables['webhooks'],
                array(
                    'last_status_code'  => $status_code,
                    'last_triggered_at' => current_time('mysql', true),
                    'last_log'          => substr(sanitize_text_field($log_msg), 0, 255),
                ),
                array('id' => (int) $wh['id']),
                array('%d', '%s', '%s'),
                array('%d')
            );
        }
    }
}
