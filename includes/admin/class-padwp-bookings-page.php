<?php
/**
 * Admin CRUD Controller for Bookings & Manual Blocks.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Engine\Availability_Engine;
use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Bookings_Page
 */
final class Bookings_Page {

    /**
     * Registers admin_post hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_post_padwp_create_manual_booking', array($this, 'handle_create_manual'));
        add_action('admin_post_padwp_booking_status', array($this, 'handle_status_change'));
        add_action('admin_post_padwp_delete_booking', array($this, 'handle_delete'));
        add_action('admin_post_padwp_purge_holds', array($this, 'handle_purge_holds'));
    }

    /**
     * Verifies user capability.
     *
     * @return void
     */
    private function assert_can_manage(): void {
        if (!current_user_can('manage_options') && !current_user_can(Installer::CAPABILITY)) {
            wp_die(esc_html__('No tienes permisos para gestionar reservas.', 'pickadate-wp'), 403);
        }
    }

    /**
     * Handles creating a manual booking or manual block atomically.
     *
     * @return void
     */
    public function handle_create_manual(): void {
        $this->assert_can_manage();
        check_admin_referer('padwp_create_manual_booking_action', 'padwp_booking_nonce');

        $resource_id = isset($_POST['resource_id']) ? absint($_POST['resource_id']) : 0;
        $date_start  = isset($_POST['date_start']) ? sanitize_text_field(wp_unslash((string) $_POST['date_start'])) : '';
        $time_start  = isset($_POST['time_start']) ? sanitize_text_field(wp_unslash((string) $_POST['time_start'])) : '09:00';
        $date_end    = isset($_POST['date_end']) ? sanitize_text_field(wp_unslash((string) $_POST['date_end'])) : $date_start;
        $time_end    = isset($_POST['time_end']) ? sanitize_text_field(wp_unslash((string) $_POST['time_end'])) : '10:00';
        $status      = isset($_POST['status']) ? sanitize_key(wp_unslash((string) $_POST['status'])) : 'confirmed';

        if ('' === $date_end) {
            $date_end = $date_start;
        }

        $result = Availability_Engine::create_booking(
            array(
                'resource_id'    => $resource_id,
                'form_plugin'    => 'manual',
                'start_datetime' => $date_start . ' ' . $time_start . ':00',
                'end_datetime'   => $date_end . ' ' . $time_end . ':00',
                'quantity'       => isset($_POST['quantity']) ? absint($_POST['quantity']) : 1,
                'status'         => $status,
                'customer_name'  => isset($_POST['customer_name']) ? sanitize_text_field(wp_unslash((string) $_POST['customer_name'])) : '',
                'customer_email' => isset($_POST['customer_email']) ? sanitize_email(wp_unslash((string) $_POST['customer_email'])) : '',
                'customer_phone' => isset($_POST['customer_phone']) ? sanitize_text_field(wp_unslash((string) $_POST['customer_phone'])) : '',
                'bypass_rules'   => ('blocked' === $status),
            )
        );

        $args = array(
            'page'         => 'padwp-bookings',
            'padwp_notice' => $result['success'] ? 'created' : 'error',
        );
        if (!$result['success']) {
            $args['padwp_msg'] = rawurlencode($result['error']);
        }

        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Handles quick status transition (approve/cancel).
     *
     * @return void
     */
    public function handle_status_change(): void {
        $this->assert_can_manage();
        $id     = isset($_GET['id']) ? absint($_GET['id']) : 0;
        $status = isset($_GET['status']) ? sanitize_key(wp_unslash((string) $_GET['status'])) : '';

        check_admin_referer('padwp_booking_status_' . $id . '_' . $status);

        $existing = Booking_Repository::find($id);
        if ($existing && Booking_Repository::update_status($id, $status)) {
            do_action('padwp_booking_status_changed', $id, $status, (string) $existing['status']);
            $notice = 'status_updated';
        } else {
            $notice = 'error';
        }

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-bookings',
                    'padwp_notice' => $notice,
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Handles permanent booking deletion.
     *
     * @return void
     */
    public function handle_delete(): void {
        $this->assert_can_manage();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_delete_booking_' . $id);

        Booking_Repository::delete($id);

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-bookings',
                    'padwp_notice' => 'deleted',
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Purges expired Soft Lock holds immediately.
     *
     * @return void
     */
    public function handle_purge_holds(): void {
        $this->assert_can_manage();
        check_admin_referer('padwp_purge_holds');

        Booking_Repository::purge_expired_holds();

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-bookings',
                    'padwp_notice' => 'holds_purged',
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Renders the Bookings CRUD screen.
     *
     * @return void
     */
    public function render(): void {
        $this->assert_can_manage();

        // Lazy cleanup before listing.
        Booking_Repository::purge_expired_holds();

        $filters = array(
            'resource_id' => isset($_GET['resource_id']) ? absint($_GET['resource_id']) : 0,
            'status'      => isset($_GET['status']) ? sanitize_key(wp_unslash((string) $_GET['status'])) : '',
            'date_from'   => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash((string) $_GET['date_from'])) : '',
            'date_to'     => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash((string) $_GET['date_to'])) : '',
            'search'      => isset($_GET['s']) ? sanitize_text_field(wp_unslash((string) $_GET['s'])) : '',
            'limit'       => 100,
        );

        $resources = Resource_Repository::get_all(false);
        $bookings  = Booking_Repository::query($filters);
        $counts    = Booking_Repository::count_by_status();
        $notice    = isset($_GET['padwp_notice']) ? sanitize_key(wp_unslash((string) $_GET['padwp_notice'])) : '';
        $error_msg = isset($_GET['padwp_msg']) ? sanitize_text_field(rawurldecode(wp_unslash((string) $_GET['padwp_msg']))) : '';
        $purge_url = wp_nonce_url(admin_url('admin-post.php?action=padwp_purge_holds'), 'padwp_purge_holds');
        ?>
        <div class="wrap padwp-wrap">
            <?php
            Admin_Menu::render_header(
                'padwp-bookings',
                __('Reservas', 'pickadate-wp'),
                __('Administra reservas, aprueba o cancela cupos y crea bloqueos manuales con validación atómica.', 'pickadate-wp')
            );
            ?>

            <?php $this->render_notice($notice, $error_msg); ?>

            <div class="padwp-stats-strip">
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Total', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $counts['total']); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Confirmadas', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $counts['confirmed']); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Pendientes', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $counts['pending']); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Bloqueos', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $counts['blocked']); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Canceladas', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $counts['cancelled']); ?></strong>
                </div>
            </div>

            <section class="padwp-card">
                <div class="padwp-card-header">
                    <h2><?php esc_html_e('Listado de Reservas', 'pickadate-wp'); ?></h2>
                    <a class="button button-secondary" href="<?php echo esc_url($purge_url); ?>">
                        <?php esc_html_e('Liberar Holds Expirados', 'pickadate-wp'); ?>
                    </a>
                </div>

                <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="padwp-filter-bar">
                    <input type="hidden" name="page" value="padwp-bookings" />
                    <select name="resource_id">
                        <option value="0"><?php esc_html_e('Todos los recursos', 'pickadate-wp'); ?></option>
                        <?php foreach ($resources as $res) : ?>
                            <option value="<?php echo esc_attr((string) $res['id']); ?>" <?php selected($filters['resource_id'], (int) $res['id']); ?>>
                                <?php echo esc_html((string) $res['name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <select name="status">
                        <option value=""><?php esc_html_e('Todos los estados', 'pickadate-wp'); ?></option>
                        <?php foreach (Booking_Repository::STATUSES as $st_key => $st_label) : ?>
                            <option value="<?php echo esc_attr($st_key); ?>" <?php selected($filters['status'], $st_key); ?>>
                                <?php echo esc_html($st_label); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <input type="date" name="date_from" value="<?php echo esc_attr($filters['date_from']); ?>" aria-label="<?php esc_attr_e('Desde', 'pickadate-wp'); ?>" />
                    <input type="date" name="date_to" value="<?php echo esc_attr($filters['date_to']); ?>" aria-label="<?php esc_attr_e('Hasta', 'pickadate-wp'); ?>" />
                    <input type="text" name="s" value="<?php echo esc_attr($filters['search']); ?>" placeholder="<?php esc_attr_e('Buscar cliente, email o teléfono...', 'pickadate-wp'); ?>" />
                    <button type="submit" class="button"><?php esc_html_e('Filtrar', 'pickadate-wp'); ?></button>
                </form>

                <?php if (empty($bookings)) : ?>
                    <p class="padwp-muted" style="margin-top:16px;">
                        <?php esc_html_e('No se encontraron reservas con los filtros seleccionados.', 'pickadate-wp'); ?>
                    </p>
                <?php else : ?>
                    <div class="padwp-table-wrap">
                        <table class="padwp-table">
                            <thead>
                                <tr>
                                    <th>#</th>
                                    <th><?php esc_html_e('Recurso', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Fecha y Hora', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Cliente', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Cant.', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Origen', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Estado', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Acciones', 'pickadate-wp'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($bookings as $b) : ?>
                                    <?php
                                    $bid         = (int) $b['id'];
                                    $st          = (string) $b['status'];
                                    $pill_class  = $this->status_pill_class($st);
                                    $confirm_url = wp_nonce_url(admin_url("admin-post.php?action=padwp_booking_status&id={$bid}&status=confirmed"), "padwp_booking_status_{$bid}_confirmed");
                                    $cancel_url  = wp_nonce_url(admin_url("admin-post.php?action=padwp_booking_status&id={$bid}&status=cancelled"), "padwp_booking_status_{$bid}_cancelled");
                                    $delete_url  = wp_nonce_url(admin_url("admin-post.php?action=padwp_delete_booking&id={$bid}"), "padwp_delete_booking_{$bid}");
                                    $clean_phone = preg_replace('/[^0-9]/', '', (string) $b['customer_phone']);
                                    ?>
                                    <tr>
                                        <td><strong>#<?php echo esc_html((string) $bid); ?></strong></td>
                                        <td><?php echo esc_html((string) ($b['resource_name'] ?: ('#' . $b['resource_id']))); ?></td>
                                        <td>
                                            <div><strong><?php echo esc_html((string) $b['start_datetime']); ?></strong></div>
                                            <div class="padwp-subtext">→ <?php echo esc_html((string) $b['end_datetime']); ?></div>
                                        </td>
                                        <td>
                                            <div><?php echo esc_html((string) ($b['customer_name'] ?: '—')); ?></div>
                                            <?php if (!empty($b['customer_email'])) : ?>
                                                <div class="padwp-subtext"><?php echo esc_html((string) $b['customer_email']); ?></div>
                                            <?php endif; ?>
                                            <?php if ('' !== $clean_phone) : ?>
                                                <div class="padwp-subtext">
                                                    <a href="<?php echo esc_url('https://wa.me/' . $clean_phone); ?>" target="_blank" rel="noopener noreferrer">
                                                        WhatsApp: <?php echo esc_html((string) $b['customer_phone']); ?>
                                                    </a>
                                                </div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo esc_html((string) $b['quantity']); ?></td>
                                        <td><code><?php echo esc_html((string) $b['form_plugin']); ?></code></td>
                                        <td>
                                            <span class="padwp-pill <?php echo esc_attr($pill_class); ?>">
                                                <?php echo esc_html(Booking_Repository::STATUSES[$st] ?? $st); ?>
                                            </span>
                                        </td>
                                        <td class="padwp-row-actions">
                                            <?php if ('confirmed' !== $st && 'blocked' !== $st) : ?>
                                                <a href="<?php echo esc_url($confirm_url); ?>"><?php esc_html_e('Aprobar', 'pickadate-wp'); ?></a> ·
                                            <?php endif; ?>
                                            <?php if ('cancelled' !== $st) : ?>
                                                <a href="<?php echo esc_url($cancel_url); ?>"><?php esc_html_e('Cancelar', 'pickadate-wp'); ?></a> ·
                                            <?php endif; ?>
                                            <a class="padwp-link-danger" href="<?php echo esc_url($delete_url); ?>" onclick="return confirm('<?php echo esc_js(__('¿Eliminar esta reserva permanentemente?', 'pickadate-wp')); ?>');"><?php esc_html_e('Eliminar', 'pickadate-wp'); ?></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <section class="padwp-card">
                <div class="padwp-card-header">
                    <h2><?php esc_html_e('Nueva Reserva o Bloqueo Manual', 'pickadate-wp'); ?></h2>
                </div>
                <?php if (empty($resources)) : ?>
                    <p class="padwp-muted">
                        <?php esc_html_e('Primero crea al menos un recurso en la pestaña Recursos para poder registrar reservas o bloqueos manuales.', 'pickadate-wp'); ?>
                    </p>
                <?php else : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="padwp-form-grid">
                        <input type="hidden" name="action" value="padwp_create_manual_booking" />
                        <?php wp_nonce_field('padwp_create_manual_booking_action', 'padwp_booking_nonce'); ?>

                        <div class="padwp-field">
                            <label for="mb_resource"><?php esc_html_e('Recurso', 'pickadate-wp'); ?> *</label>
                            <select id="mb_resource" name="resource_id" required>
                                <?php foreach ($resources as $res) : ?>
                                    <option value="<?php echo esc_attr((string) $res['id']); ?>"><?php echo esc_html((string) $res['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="padwp-field">
                            <label for="mb_status"><?php esc_html_e('Tipo / Estado', 'pickadate-wp'); ?></label>
                            <select id="mb_status" name="status">
                                <option value="confirmed"><?php esc_html_e('Reserva Confirmada', 'pickadate-wp'); ?></option>
                                <option value="pending"><?php esc_html_e('Reserva Pendiente', 'pickadate-wp'); ?></option>
                                <option value="blocked"><?php esc_html_e('Bloqueo Manual (cierra cupo sin validar horario)', 'pickadate-wp'); ?></option>
                            </select>
                        </div>

                        <div class="padwp-field">
                            <label for="mb_date_start"><?php esc_html_e('Inicio (Fecha y Hora)', 'pickadate-wp'); ?> *</label>
                            <div class="padwp-inline-pair">
                                <input id="mb_date_start" type="date" name="date_start" required />
                                <input type="time" name="time_start" value="09:00" required />
                            </div>
                        </div>

                        <div class="padwp-field">
                            <label for="mb_date_end"><?php esc_html_e('Fin (Fecha y Hora)', 'pickadate-wp'); ?> *</label>
                            <div class="padwp-inline-pair">
                                <input id="mb_date_end" type="date" name="date_end" required />
                                <input type="time" name="time_end" value="10:00" required />
                            </div>
                        </div>

                        <div class="padwp-field">
                            <label for="mb_name"><?php esc_html_e('Nombre del cliente / Motivo', 'pickadate-wp'); ?></label>
                            <input id="mb_name" type="text" name="customer_name" />
                        </div>

                        <div class="padwp-field">
                            <label for="mb_email"><?php esc_html_e('Email del cliente', 'pickadate-wp'); ?></label>
                            <input id="mb_email" type="email" name="customer_email" />
                        </div>

                        <div class="padwp-field">
                            <label for="mb_phone"><?php esc_html_e('Teléfono / WhatsApp', 'pickadate-wp'); ?></label>
                            <input id="mb_phone" type="text" name="customer_phone" placeholder="+51 999999999" />
                        </div>

                        <div class="padwp-field">
                            <label for="mb_qty"><?php esc_html_e('Cantidad / Cupos', 'pickadate-wp'); ?></label>
                            <input id="mb_qty" type="number" min="1" name="quantity" value="1" />
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <button type="submit" class="button button-primary">
                                <?php esc_html_e('Registrar Reserva / Bloqueo', 'pickadate-wp'); ?>
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    /**
     * Maps booking status to pill CSS class.
     *
     * @param string $status Status key.
     * @return string
     */
    private function status_pill_class(string $status): string {
        switch ($status) {
            case 'confirmed':
                return 'padwp-pill-success';
            case 'pending':
            case 'hold':
                return 'padwp-pill-warning';
            case 'cancelled':
            case 'blocked':
                return 'padwp-pill-danger';
            default:
                return 'padwp-pill-info';
        }
    }

    /**
     * Renders notices for booking actions.
     *
     * @param string $notice    Notice key.
     * @param string $error_msg Optional error detail.
     * @return void
     */
    private function render_notice(string $notice, string $error_msg): void {
        if ('' === $notice) {
            return;
        }

        if ('error' === $notice) {
            printf(
                '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html('' !== $error_msg ? $error_msg : __('No se pudo completar la operación.', 'pickadate-wp'))
            );
            return;
        }

        $messages = array(
            'created'        => __('Reserva / bloqueo registrado correctamente.', 'pickadate-wp'),
            'status_updated' => __('Estado de reserva actualizado.', 'pickadate-wp'),
            'deleted'        => __('Reserva eliminada permanentemente.', 'pickadate-wp'),
            'holds_purged'   => __('Retenciones temporales (holds) expiradas liberadas.', 'pickadate-wp'),
        );

        if (isset($messages[$notice])) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html($messages[$notice])
            );
        }
    }
}
