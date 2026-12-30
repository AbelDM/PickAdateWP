<?php
/**
 * Bidirectional iCal (.ics) Synchronization with Strict SSRF Protection.
 *
 * - Exports per-resource .ics calendar feeds authenticated by a revocable secret token.
 * - Imports external .ics feeds (Google Calendar, Outlook, Airbnb, Booking.com) via WP-Cron
 *   and on-demand manual sync with strict URL/IP SSRF validation and size/timeout limits.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Integrations;

use DateTimeImmutable;
use DateTimeZone;
use PickAdateWP\Api\Rest_Controller;
use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Engine\Availability_Engine;
use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Ical_Sync
 */
final class Ical_Sync {

    /**
     * Maximum allowed .ics response size in bytes (1 MB).
     */
    private const MAX_BYTES = 1048576;

    /**
     * Registers hooks for .ics export endpoint and WP-Cron sync.
     *
     * @return void
     */
    public function init(): void {
        add_action('init', array($this, 'maybe_serve_export_feed'));
        add_action('padwp_sync_ical_feeds', array($this, 'sync_all_active_feeds'));
        add_filter('cron_schedules', array($this, 'register_cron_schedule'));

        if (!wp_next_scheduled('padwp_sync_ical_feeds')) {
            wp_schedule_event(time() + 600, 'padwp_every_30_min', 'padwp_sync_ical_feeds');
        }
    }

    /**
     * Adds a 30-minute WP-Cron schedule.
     *
     * @param array<string, array<string, mixed>> $schedules Existing schedules.
     * @return array<string, array<string, mixed>>
     */
    public function register_cron_schedule(array $schedules): array {
        if (!isset($schedules['padwp_every_30_min'])) {
            $schedules['padwp_every_30_min'] = array(
                'interval' => 1800,
                'display'  => __('Cada 30 minutos (PickAdateWP)', 'pickadate-wp'),
            );
        }
        return $schedules;
    }

    /**
     * Returns the export URL for a given resource.
     *
     * @param array<string, mixed> $resource Resource record.
     * @return string
     */
    public static function get_export_url(array $resource): string {
        return add_query_arg(
            array(
                'padwp_ical_export' => '1',
                'resource_id'       => (int) $resource['id'],
                'token'             => (string) $resource['ical_export_token'],
            ),
            home_url('/')
        );
    }

    /**
     * Regenerates and saves a new secret export token for a resource.
     *
     * @param int $resource_id Resource ID.
     * @return bool
     */
    public static function revoke_and_regenerate_token(int $resource_id): bool {
        global $wpdb;
        if ($resource_id <= 0) {
            return false;
        }
        $table = Resource_Repository::table();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $updated = $wpdb->update(
            $table,
            array(
                'ical_export_token' => Resource_Repository::generate_token(),
                'updated_at'        => current_time('mysql', true),
            ),
            array('id' => $resource_id),
            array('%s', '%s'),
            array('%d')
        );
        return false !== $updated;
    }

    /**
     * Serves RFC 5545 .ics export feed when ?padwp_ical_export=1&resource_id=X&token=Y is requested.
     *
     * @return void
     */
    public function maybe_serve_export_feed(): void {
        if (!isset($_GET['padwp_ical_export']) || '1' !== $_GET['padwp_ical_export']) {
            return;
        }

        $resource_id = isset($_GET['resource_id']) ? absint($_GET['resource_id']) : 0;
        $token       = isset($_GET['token']) ? sanitize_text_field(wp_unslash((string) $_GET['token'])) : '';

        $resource = Resource_Repository::find($resource_id);
        if (
            !$resource
            || '' === $token
            || '' === (string) $resource['ical_export_token']
            || !hash_equals((string) $resource['ical_export_token'], $token)
        ) {
            status_header(403);
            exit('Forbidden');
        }

        $bookings = Booking_Repository::query(
            array(
                'resource_id' => $resource_id,
                'limit'       => 500,
            )
        );

        $tz    = Availability_Engine::resolve_timezone((string) $resource['timezone']);
        $utc   = new DateTimeZone('UTC');
        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//PickAdateWP//Booking Calendar//ES',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escape_ical_text((string) $resource['name']),
        );

        $dtstamp = gmdate('Ymd\THis\Z');

        foreach ($bookings as $b) {
            if (!in_array((string) $b['status'], array('confirmed', 'pending', 'blocked'), true)) {
                continue;
            }
            // Avoid echoing back externally imported events in a loop.
            if ('ical_import' === (string) $b['form_plugin']) {
                continue;
            }

            $start_dt = Availability_Engine::parse_datetime((string) $b['start_datetime'], $tz);
            $end_dt   = Availability_Engine::parse_datetime((string) $b['end_datetime'], $tz);
            if (!$start_dt || !$end_dt) {
                continue;
            }

            $uid     = !empty($b['ical_uid']) ? (string) $b['ical_uid'] : ('padwp-' . $b['id'] . '@' . wp_parse_url(home_url(), PHP_URL_HOST));
            $summary = ('blocked' === $b['status'])
                ? __('Bloqueo', 'pickadate-wp')
                : trim((string) $b['customer_name'] ?: __('Reserva', 'pickadate-wp'));

            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . self::escape_ical_text($uid);
            $lines[] = 'DTSTAMP:' . $dtstamp;
            $lines[] = 'DTSTART:' . $start_dt->setTimezone($utc)->format('Ymd\THis\Z');
            $lines[] = 'DTEND:' . $end_dt->setTimezone($utc)->format('Ymd\THis\Z');
            $lines[] = 'SUMMARY:' . self::escape_ical_text($summary . ' (#' . $b['id'] . ')');
            $lines[] = 'STATUS:' . ('confirmed' === $b['status'] ? 'CONFIRMED' : 'TENTATIVE');
            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';

        nocache_headers();
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: inline; filename="pickadate-resource-' . $resource_id . '.ics"');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo implode("\r\n", $lines) . "\r\n";
        exit;
    }

    /**
     * Validates an external URL against SSRF attacks (scheme + non-private/non-reserved IP check).
     *
     * @param string $url Candidate URL.
     * @return array{valid:bool, error:string}
     */
    public static function validate_safe_external_url(string $url): array {
        $url = trim($url);
        if ('' === $url || !filter_var($url, FILTER_VALIDATE_URL)) {
            return array('valid' => false, 'error' => __('URL inválida.', 'pickadate-wp'));
        }

        $parts  = wp_parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, array('http', 'https'), true) || '' === $host) {
            return array('valid' => false, 'error' => __('Solo se permiten URLs http:// o https://.', 'pickadate-wp'));
        }

        if (
            'localhost' === $host
            || '127.0.0.1' === $host
            || '::1' === $host
            || preg_match('/\.(local|internal|localhost)$/', $host)
        ) {
            return array('valid' => false, 'error' => __('Bloqueado por protección SSRF (host local).', 'pickadate-wp'));
        }

        // If host is already an IP literal, validate directly.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return array('valid' => false, 'error' => __('Bloqueado por protección SSRF (IP privada o reservada).', 'pickadate-wp'));
            }
            return array('valid' => true, 'error' => '');
        }

        // Resolve DNS records and ensure every resolved IP is public.
        $ips = @gethostbynamel($host);
        if (!is_array($ips) || empty($ips)) {
            return array('valid' => false, 'error' => __('No se pudo resolver el dominio del feed.', 'pickadate-wp'));
        }

        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return array('valid' => false, 'error' => __('Bloqueado por protección SSRF (IP privada/reservada detectada).', 'pickadate-wp'));
            }
        }

        return array('valid' => true, 'error' => '');
    }

    /**
     * Lists all configured external iCal feeds.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function get_all_feeds(): array {
        global $wpdb;
        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows = $wpdb->get_results(
            "SELECT f.*, r.name AS resource_name
             FROM {$tables['ical_feeds']} f
             LEFT JOIN {$tables['resources']} r ON r.id = f.resource_id
             ORDER BY f.id DESC",
            ARRAY_A
        );
        return is_array($rows) ? $rows : array();
    }

    /**
     * Adds an external iCal feed after SSRF validation.
     *
     * @param int    $resource_id Resource ID.
     * @param string $name        Feed label.
     * @param string $url         Feed URL.
     * @param int    $interval    Sync interval in minutes.
     * @return array{success:bool, id:int, error:string}
     */
    public static function add_feed(int $resource_id, string $name, string $url, int $interval = 30): array {
        global $wpdb;

        $check = self::validate_safe_external_url($url);
        if (!$check['valid']) {
            return array('success' => false, 'id' => 0, 'error' => $check['error']);
        }

        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $ok = $wpdb->insert(
            $tables['ical_feeds'],
            array(
                'resource_id'   => max(1, $resource_id),
                'name'          => sanitize_text_field($name ?: __('Calendario Externo', 'pickadate-wp')),
                'feed_url'      => esc_url_raw($url),
                'sync_interval' => max(15, min(1440, $interval)),
                'status'        => 'active',
                'created_at'    => current_time('mysql', true),
            )
        );

        return array(
            'success' => (bool) $ok,
            'id'      => $ok ? (int) $wpdb->insert_id : 0,
            'error'   => $ok ? '' : __('No se pudo guardar el feed iCal.', 'pickadate-wp'),
        );
    }

    /**
     * Deletes an external iCal feed.
     *
     * @param int $feed_id Feed ID.
     * @return bool
     */
    public static function delete_feed(int $feed_id): bool {
        global $wpdb;
        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return (bool) $wpdb->delete($tables['ical_feeds'], array('id' => $feed_id), array('%d'));
    }

    /**
     * Syncs all active external iCal feeds (invoked by WP-Cron).
     *
     * @return void
     */
    public function sync_all_active_feeds(): void {
        foreach (self::get_all_feeds() as $feed) {
            if ('active' === (string) $feed['status']) {
                self::sync_feed((int) $feed['id']);
            }
        }
    }

    /**
     * Downloads, validates, parses, and imports events for a single external .ics feed.
     *
     * @param int $feed_id Feed ID.
     * @return array{success:bool, imported:int, message:string}
     */
    public static function sync_feed(int $feed_id): array {
        global $wpdb;
        $tables = Installer::get_table_names();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $feed = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$tables['ical_feeds']} WHERE id = %d LIMIT 1", $feed_id),
            ARRAY_A
        );

        if (!is_array($feed)) {
            return array('success' => false, 'imported' => 0, 'message' => __('Feed no encontrado.', 'pickadate-wp'));
        }

        $resource = Resource_Repository::find((int) $feed['resource_id']);
        if (!$resource) {
            self::update_feed_log($feed_id, 'error', __('Recurso asociado no encontrado.', 'pickadate-wp'));
            return array('success' => false, 'imported' => 0, 'message' => __('Recurso asociado no encontrado.', 'pickadate-wp'));
        }

        $ssrf = self::validate_safe_external_url((string) $feed['feed_url']);
        if (!$ssrf['valid']) {
            self::update_feed_log($feed_id, 'error', $ssrf['error']);
            return array('success' => false, 'imported' => 0, 'message' => $ssrf['error']);
        }

        $response = wp_safe_remote_get(
            (string) $feed['feed_url'],
            array(
                'timeout'             => 8,
                'redirection'         => 2,
                'limit_response_size' => self::MAX_BYTES,
                'headers'             => array(
                    'Accept' => 'text/calendar, text/plain',
                ),
            )
        );

        if (is_wp_error($response)) {
            $err = $response->get_error_message();
            self::update_feed_log($feed_id, 'error', $err);
            return array('success' => false, 'imported' => 0, 'message' => $err);
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if (200 !== $code || false === stripos($body, 'BEGIN:VCALENDAR')) {
            $err = sprintf(__('Respuesta inválida del feed (HTTP %d).', 'pickadate-wp'), $code);
            self::update_feed_log($feed_id, 'error', $err);
            return array('success' => false, 'imported' => 0, 'message' => $err);
        }

        $events   = self::parse_ics_events($body, Availability_Engine::resolve_timezone((string) $resource['timezone']));
        $imported = 0;
        $b_table  = Booking_Repository::table();

        foreach ($events as $ev) {
            // Skip duplicate UID for this resource.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $exists = $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT id FROM {$b_table} WHERE resource_id = %d AND ical_uid = %s LIMIT 1",
                    (int) $resource['id'],
                    $ev['uid']
                )
            );

            if ($exists) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $wpdb->update(
                    $b_table,
                    array(
                        'start_datetime' => $ev['start'],
                        'end_datetime'   => $ev['end'],
                        'customer_name'  => $ev['summary'],
                        'updated_at'     => current_time('mysql', true),
                    ),
                    array('id' => (int) $exists)
                );
                $imported++;
                continue;
            }

            $created = Availability_Engine::create_booking(
                array(
                    'resource_id'    => (int) $resource['id'],
                    'form_plugin'    => 'ical_import',
                    'form_id'        => 'feed_' . $feed_id,
                    'start_datetime' => $ev['start'],
                    'end_datetime'   => $ev['end'],
                    'quantity'       => (int) $resource['capacity'],
                    'status'         => 'blocked',
                    'customer_name'  => $ev['summary'],
                    'ical_uid'       => $ev['uid'],
                    'bypass_rules'   => true,
                )
            );

            if ($created['success']) {
                $imported++;
            }
        }

        Rest_Controller::bump_cache_version();

        $msg = sprintf(
            /* translators: %d: number of synced events */
            __('Sincronización completada: %d evento(s) procesados.', 'pickadate-wp'),
            $imported
        );
        self::update_feed_log($feed_id, 'active', $msg);

        return array('success' => true, 'imported' => $imported, 'message' => $msg);
    }

    /**
     * Parses VEVENT blocks from an RFC 5545 .ics string.
     *
     * @param string       $ics Raw .ics content.
     * @param DateTimeZone $tz  Target resource timezone.
     * @return array<int, array{uid:string, start:string, end:string, summary:string}>
     */
    private static function parse_ics_events(string $ics, DateTimeZone $tz): array {
        // Unfold folded lines per RFC 5545.
        $normalized = preg_replace("/\r\n[ \t]/", '', str_replace("\r\n", "\n", $ics));
        $normalized = preg_replace("/\n[ \t]/", '', (string) $normalized);

        preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', (string) $normalized, $matches);
        if (empty($matches[1])) {
            return array();
        }

        $events = array();
        $utc    = new DateTimeZone('UTC');

        foreach ($matches[1] as $block) {
            $uid     = '';
            $dtstart = '';
            $dtend   = '';
            $summary = __('Evento externo (iCal)', 'pickadate-wp');

            foreach (explode("\n", $block) as $line) {
                $line = trim($line);
                if (0 === stripos($line, 'UID:')) {
                    $uid = trim(substr($line, 4));
                } elseif (0 === stripos($line, 'SUMMARY:')) {
                    $summary = sanitize_text_field(trim(substr($line, 8)));
                } elseif (preg_match('/^DTSTART(?:;[^:]*)?:(.+)$/i', $line, $m)) {
                    $dtstart = trim($m[1]);
                } elseif (preg_match('/^DTEND(?:;[^:]*)?:(.+)$/i', $line, $m)) {
                    $dtend = trim($m[1]);
                }
            }

            if ('' === $dtstart) {
                continue;
            }

            $start_obj = self::parse_ics_datetime($dtstart, $tz, $utc);
            if (!$start_obj) {
                continue;
            }

            $end_obj = '' !== $dtend ? self::parse_ics_datetime($dtend, $tz, $utc) : $start_obj->modify('+1 hour');
            if (!$end_obj || $end_obj <= $start_obj) {
                $end_obj = $start_obj->modify('+1 day');
            }

            if ('' === $uid) {
                $uid = 'ics-' . md5($dtstart . '|' . $dtend . '|' . $summary);
            }

            $events[] = array(
                'uid'     => substr($uid, 0, 240),
                'start'   => $start_obj->format('Y-m-d H:i:s'),
                'end'     => $end_obj->format('Y-m-d H:i:s'),
                'summary' => $summary,
            );
        }

        return $events;
    }

    /**
     * Parses basic iCal date/datetime formats (YYYYMMDD, YYYYMMDDTHHMMSS, YYYYMMDDTHHMMSSZ).
     *
     * @param string       $raw Raw value.
     * @param DateTimeZone $tz  Resource timezone.
     * @param DateTimeZone $utc UTC timezone.
     * @return DateTimeImmutable|null
     */
    private static function parse_ics_datetime(string $raw, DateTimeZone $tz, DateTimeZone $utc): ?DateTimeImmutable {
        if (preg_match('/^(\d{8})T(\d{6})Z$/', $raw)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $raw, $utc);
            return $dt ? $dt->setTimezone($tz) : null;
        }
        if (preg_match('/^(\d{8})T(\d{6})$/', $raw)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd\THis', $raw, $tz);
            return $dt ?: null;
        }
        if (preg_match('/^\d{8}$/', $raw)) {
            $dt = DateTimeImmutable::createFromFormat('!Ymd', $raw, $tz);
            return $dt ?: null;
        }
        return null;
    }

    /**
     * Updates a feed's last sync timestamp, status, and log message.
     *
     * @param int    $feed_id Feed ID.
     * @param string $status  active|error.
     * @param string $log     Log message.
     * @return void
     */
    private static function update_feed_log(int $feed_id, string $status, string $log): void {
        global $wpdb;
        $tables = Installer::get_table_names();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update(
            $tables['ical_feeds'],
            array(
                'status'         => $status,
                'last_synced_at' => current_time('mysql', true),
                'last_log'       => sanitize_text_field($log),
            ),
            array('id' => $feed_id),
            array('%s', '%s', '%s'),
            array('%d')
        );
    }

    /**
     * Escapes text values per RFC 5545.
     *
     * @param string $text Input text.
     * @return string
     */
    private static function escape_ical_text(string $text): string {
        $text = str_replace(array('\\', ';', ',', "\r\n", "\n"), array('\\\\', '\;', '\,', '\n', '\n'), $text);
        return $text;
    }
}
