<?php
/**
 * Customer Self-Service Booking Manager (Token Cancel/Reschedule) + WhatsApp Quick Links.
 *
 * Accessible via [pickadate_manage] shortcode or direct URL /?padwp_manage={manage_token}.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Frontend;

use DateInterval;
use DateTimeImmutable;
use PickAdateWP\Api\Rest_Controller;
use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Engine\Availability_Engine;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Booking_Manager
 */
final class Booking_Manager {

    /**
     * Registers shortcode and customer action handlers.
     *
     * @return void
     */
    public function init(): void {
        add_shortcode('pickadate_manage', array($this, 'render_shortcode'));
        add_action('template_redirect', array($this, 'maybe_render_standalone'));
    }

    /**
     * Returns the customer self-service management URL for a booking token.
     *
     * @param string $manage_token Booking manage_token.
     * @return string
     */
    public static function get_manage_url(string $manage_token): string {
        return add_query_arg('padwp_manage', rawurlencode($manage_token), home_url('/'));
    }

    /**
     * Builds a pre-filled WhatsApp confirmation/contact URL for a booking.
     *
     * @param array<string, mixed>      $booking  Booking row.
     * @param array<string, mixed>|null $resource Resource row.
     * @return string
     */
    public static function get_whatsapp_url(array $booking, ?array $resource = null): string {
        $settings = Plugin::get_settings();
        $target   = !empty($settings['whatsapp_number'])
            ? (string) $settings['whatsapp_number']
            : (string) ($booking['customer_phone'] ?? '');

        $digits = preg_replace('/[^0-9]/', '', $target);
        if ('' === $digits) {
            return '';
        }

        $res_name = is_array($resource) ? (string) $resource['name'] : ('#' . ($booking['resource_id'] ?? ''));
        $message  = sprintf(
            /* translators: 1: Booking ID, 2: Resource name, 3: Start datetime, 4: Customer name */
            __('Hola, confirmo mi reserva #%1$d para %2$s el %3$s. Nombre: %4$s', 'pickadate-wp'),
            (int) ($booking['id'] ?? 0),
            $res_name,
            (string) ($booking['start_datetime'] ?? ''),
            (string) ($booking['customer_name'] ?? '')
        );

        return 'https://wa.me/' . $digits . '?text=' . rawurlencode($message);
    }

    /**
     * Renders a clean standalone self-service page when /?padwp_manage={token} is visited directly.
     *
     * @return void
     */
    public function maybe_render_standalone(): void {
        if (is_admin() || !isset($_GET['padwp_manage'])) {
            return;
        }

        $token = sanitize_text_field(wp_unslash((string) $_GET['padwp_manage']));
        if ('' === $token) {
            return;
        }

        nocache_headers();
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>" />
            <meta name="viewport" content="width=device-width, initial-scale=1" />
            <title><?php esc_html_e('Gestionar mi Reserva — PickAdateWP', 'pickadate-wp'); ?></title>
            <style>
                body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f8fafc; color: #0f172a; margin: 0; padding: 32px 16px; }
                .padwp-manage-shell { max-width: 560px; margin: 0 auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 28px; box-shadow: 0 4px 20px rgba(15,23,42,0.06); }
                .padwp-manage-shell h1 { margin: 0 0 12px; font-size: 20px; }
                .padwp-manage-meta { background: #f8fafc; border-radius: 10px; padding: 14px; margin: 16px 0; font-size: 14px; line-height: 1.7; }
                .padwp-manage-actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 16px; }
                .padwp-mbtn { display: inline-block; padding: 10px 16px; border-radius: 8px; border: none; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; }
                .padwp-mbtn-wa { background: #16a34a; color: #fff; }
                .padwp-mbtn-danger { background: #dc2626; color: #fff; }
                .padwp-mbtn-primary { background: #2563eb; color: #fff; }
                .padwp-mnotice { padding: 12px 14px; border-radius: 8px; margin-bottom: 14px; font-size: 14px; }
                .padwp-mnotice-ok { background: #dcfce7; color: #166534; }
                .padwp-mnotice-err { background: #fee2e2; color: #991b1b; }
                .padwp-resched-form { margin-top: 18px; padding-top: 16px; border-top: 1px solid #e2e8f0; display: grid; gap: 10px; }
                .padwp-resched-form input { padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; }
            </style>
        </head>
        <body>
            <div class="padwp-manage-shell">
                <?php
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                echo $this->render_manager_html($token);
                ?>
            </div>
        </body>
        </html>
        <?php
        exit;
    }

    /**
     * Shortcode [pickadate_manage] renderer.
     *
     * @return string
     */
    public function render_shortcode(): string {
        $token = isset($_GET['padwp_manage']) ? sanitize_text_field(wp_unslash((string) $_GET['padwp_manage'])) : '';
        return '<div class="padwp-manage-shell">' . $this->render_manager_html($token) . '</div>';
    }

    /**
     * Processes cancel/reschedule POST requests and builds the management UI HTML.
     *
     * @param string $token Manage token.
     * @return string
     */
    private function render_manager_html(string $token): string {
        if ('' === $token) {
            return '<p>' . esc_html__('Enlace de gestión inválido o incompleto.', 'pickadate-wp') . '</p>';
        }

        $booking = Booking_Repository::find_by_token($token);
        if (!$booking) {
            return '<p>' . esc_html__('No se encontró ninguna reserva asociada a este enlace.', 'pickadate-wp') . '</p>';
        }

        $resource   = Resource_Repository::find((int) $booking['resource_id']);
        $notice_ok  = '';
        $notice_err = '';

        // Handle POST actions (cancel or reschedule).
        if ('POST' === ($_SERVER['REQUEST_METHOD'] ?? '') && isset($_POST['padwp_manage_action'])) {
            $nonce = isset($_POST['padwp_manage_nonce']) ? sanitize_text_field(wp_unslash((string) $_POST['padwp_manage_nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'padwp_manage_' . $token)) {
                $notice_err = __('Sesión expirada. Recarga la página e intenta nuevamente.', 'pickadate-wp');
            } else {
                $action = sanitize_key(wp_unslash((string) $_POST['padwp_manage_action']));

                if (!$this->within_notice_window($booking, $resource)) {
                    $notice_err = __('Esta reserva ya no puede modificarse ni cancelarse porque supera el límite de aviso mínimo.', 'pickadate-wp');
                } elseif ('cancel' === $action) {
                    $old_status = (string) $booking['status'];
                    if (Booking_Repository::update_status((int) $booking['id'], 'cancelled')) {
                        do_action('padwp_booking_status_changed', (int) $booking['id'], 'cancelled', $old_status);
                        Rest_Controller::bump_cache_version();
                        $booking['status'] = 'cancelled';
                        $notice_ok         = __('Tu reserva ha sido cancelada correctamente.', 'pickadate-wp');
                    }
                } elseif ('reschedule' === $action) {
                    $new_date  = isset($_POST['new_date']) ? sanitize_text_field(wp_unslash((string) $_POST['new_date'])) : '';
                    $new_start = isset($_POST['new_start']) ? sanitize_text_field(wp_unslash((string) $_POST['new_start'])) : '';
                    $new_end   = isset($_POST['new_end']) ? sanitize_text_field(wp_unslash((string) $_POST['new_end'])) : '';

                    $start_dt = $new_date . ' ' . $new_start . ':00';
                    $end_dt   = $new_date . ' ' . $new_end . ':00';

                    $check = Availability_Engine::validate_booking_request(
                        (int) $booking['resource_id'],
                        $start_dt,
                        $end_dt,
                        (int) $booking['quantity'],
                        (int) $booking['id']
                    );

                    if (!$check['valid']) {
                        $notice_err = $check['error'];
                    } else {
                        global $wpdb;
                        $table = Booking_Repository::table();
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                        $wpdb->update(
                            $table,
                            array(
                                'start_datetime' => $start_dt,
                                'end_datetime'   => $end_dt,
                                'updated_at'     => current_time('mysql', true),
                            ),
                            array('id' => (int) $booking['id'])
                        );
                        $booking['start_datetime'] = $start_dt;
                        $booking['end_datetime']   = $end_dt;
                        do_action('padwp_booking_rescheduled', (int) $booking['id'], $booking);
                        Rest_Controller::bump_cache_version();
                        $notice_ok = __('Tu reserva ha sido reprogramada correctamente.', 'pickadate-wp');
                    }
                }
            }
        }

        $wa_url     = self::get_whatsapp_url($booking, $resource);
        $can_modify = in_array((string) $booking['status'], array('pending', 'confirmed'), true) && $this->within_notice_window($booking, $resource);

        ob_start();
        ?>
        <h1><?php esc_html_e('Gestión de tu Reserva', 'pickadate-wp'); ?> #<?php echo esc_html((string) $booking['id']); ?></h1>

        <?php if ('' !== $notice_ok) : ?>
            <div class="padwp-mnotice padwp-mnotice-ok"><?php echo esc_html($notice_ok); ?></div>
        <?php endif; ?>
        <?php if ('' !== $notice_err) : ?>
            <div class="padwp-mnotice padwp-mnotice-err"><?php echo esc_html($notice_err); ?></div>
        <?php endif; ?>

        <div class="padwp-manage-meta">
            <div><strong><?php esc_html_e('Recurso:', 'pickadate-wp'); ?></strong> <?php echo esc_html((string) ($resource['name'] ?? ('#' . $booking['resource_id']))); ?></div>
            <div><strong><?php esc_html_e('Inicio:', 'pickadate-wp'); ?></strong> <?php echo esc_html((string) $booking['start_datetime']); ?></div>
            <div><strong><?php esc_html_e('Fin:', 'pickadate-wp'); ?></strong> <?php echo esc_html((string) $booking['end_datetime']); ?></div>
            <div><strong><?php esc_html_e('Estado:', 'pickadate-wp'); ?></strong> <?php echo esc_html(Booking_Repository::STATUSES[$booking['status']] ?? (string) $booking['status']); ?></div>
        </div>

        <div class="padwp-manage-actions">
            <?php if ('' !== $wa_url) : ?>
                <a class="padwp-mbtn padwp-mbtn-wa" href="<?php echo esc_url($wa_url); ?>" target="_blank" rel="noopener noreferrer">
                    <?php esc_html_e('Confirmar / Consultar por WhatsApp', 'pickadate-wp'); ?>
                </a>
            <?php endif; ?>

            <?php if ($can_modify) : ?>
                <form method="post" style="display:inline;" onsubmit="return confirm('<?php echo esc_js(__('¿Seguro que deseas cancelar tu reserva?', 'pickadate-wp')); ?>');">
                    <?php wp_nonce_field('padwp_manage_' . $token, 'padwp_manage_nonce'); ?>
                    <input type="hidden" name="padwp_manage_action" value="cancel" />
                    <button type="submit" class="padwp-mbtn padwp-mbtn-danger">
                        <?php esc_html_e('Cancelar Reserva', 'pickadate-wp'); ?>
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($can_modify) : ?>
            <form method="post" class="padwp-resched-form">
                <strong><?php esc_html_e('Reprogramar fecha y hora', 'pickadate-wp'); ?></strong>
                <?php wp_nonce_field('padwp_manage_' . $token, 'padwp_manage_nonce'); ?>
                <input type="hidden" name="padwp_manage_action" value="reschedule" />
                <input type="date" name="new_date" required />
                <input type="time" name="new_start" value="09:00" required />
                <input type="time" name="new_end" value="10:00" required />
                <button type="submit" class="padwp-mbtn padwp-mbtn-primary">
                    <?php esc_html_e('Guardar Nueva Fecha', 'pickadate-wp'); ?>
                </button>
            </form>
        <?php endif; ?>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Checks whether the booking is still outside the resource's minimum notice lock window.
     *
     * @param array<string, mixed>      $booking  Booking row.
     * @param array<string, mixed>|null $resource Resource row.
     * @return bool
     */
    private function within_notice_window(array $booking, ?array $resource): bool {
        $tz         = Availability_Engine::resolve_timezone((string) ($resource['timezone'] ?? 'UTC'));
        $now        = new DateTimeImmutable('now', $tz);
        $min_notice = (int) ($resource['min_notice_minutes'] ?? 0);
        $start_dt   = Availability_Engine::parse_datetime((string) $booking['start_datetime'], $tz);

        if (!$start_dt) {
            return false;
        }

        $cutoff = $now->add(new DateInterval('PT' . max(0, $min_notice) . 'M'));
        return $start_dt >= $cutoff;
    }
}
