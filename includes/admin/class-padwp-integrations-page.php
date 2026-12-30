<?php
/**
 * Admin Controller for PRO Integrations (iCal Sync, HMAC Webhooks, WooCommerce & Portability).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Integrations\Ical_Sync;
use PickAdateWP\Integrations\Webhooks;

defined('ABSPATH') || exit;

/**
 * Class Integrations_Page
 */
final class Integrations_Page {

    /**
     * Registers admin_post hooks for iCal and Webhook management.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_post_padwp_add_ical_feed', array($this, 'handle_add_ical'));
        add_action('admin_post_padwp_sync_ical_feed', array($this, 'handle_sync_ical'));
        add_action('admin_post_padwp_delete_ical_feed', array($this, 'handle_delete_ical'));
        add_action('admin_post_padwp_revoke_ical_token', array($this, 'handle_revoke_token'));
        add_action('admin_post_padwp_add_webhook', array($this, 'handle_add_webhook'));
        add_action('admin_post_padwp_delete_webhook', array($this, 'handle_delete_webhook'));
    }

    /**
     * Verifies admin capability.
     *
     * @return void
     */
    private function assert_admin(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para administrar integraciones.', 'pickadate-wp'), 403);
        }
    }

    /**
     * Handles adding an external iCal feed.
     *
     * @return void
     */
    public function handle_add_ical(): void {
        $this->assert_admin();
        check_admin_referer('padwp_add_ical_action', 'padwp_ical_nonce');

        $res = Ical_Sync::add_feed(
            isset($_POST['resource_id']) ? absint($_POST['resource_id']) : 0,
            isset($_POST['feed_name']) ? sanitize_text_field(wp_unslash((string) $_POST['feed_name'])) : '',
            isset($_POST['feed_url']) ? trim((string) wp_unslash($_POST['feed_url'])) : '',
            isset($_POST['sync_interval']) ? absint($_POST['sync_interval']) : 30
        );

        $args = array(
            'page'         => 'padwp-integrations',
            'padwp_notice' => $res['success'] ? 'ical_added' : 'error',
        );
        if (!$res['success']) {
            $args['padwp_msg'] = rawurlencode($res['error']);
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Handles manual iCal feed synchronization.
     *
     * @return void
     */
    public function handle_sync_ical(): void {
        $this->assert_admin();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_sync_ical_' . $id);

        $res  = Ical_Sync::sync_feed($id);
        $args = array(
            'page'         => 'padwp-integrations',
            'padwp_notice' => $res['success'] ? 'ical_synced' : 'error',
            'padwp_msg'    => rawurlencode($res['message']),
        );
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Handles deleting an external iCal feed.
     *
     * @return void
     */
    public function handle_delete_ical(): void {
        $this->assert_admin();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_delete_ical_' . $id);

        Ical_Sync::delete_feed($id);
        wp_safe_redirect(admin_url('admin.php?page=padwp-integrations&padwp_notice=ical_deleted'));
        exit;
    }

    /**
     * Handles revoking and regenerating a resource's iCal export token.
     *
     * @return void
     */
    public function handle_revoke_token(): void {
        $this->assert_admin();
        $resource_id = isset($_GET['resource_id']) ? absint($_GET['resource_id']) : 0;
        check_admin_referer('padwp_revoke_ical_' . $resource_id);

        Ical_Sync::revoke_and_regenerate_token($resource_id);
        wp_safe_redirect(admin_url('admin.php?page=padwp-integrations&padwp_notice=token_revoked'));
        exit;
    }

    /**
     * Handles creating a signed HMAC-SHA256 webhook.
     *
     * @return void
     */
    public function handle_add_webhook(): void {
        $this->assert_admin();
        check_admin_referer('padwp_add_webhook_action', 'padwp_webhook_nonce');

        $events = isset($_POST['events']) && is_array($_POST['events'])
            ? array_map('sanitize_text_field', wp_unslash($_POST['events']))
            : array();

        $res = Webhooks::create(
            isset($_POST['webhook_name']) ? sanitize_text_field(wp_unslash((string) $_POST['webhook_name'])) : '',
            isset($_POST['target_url']) ? trim((string) wp_unslash($_POST['target_url'])) : '',
            $events,
            isset($_POST['secret']) ? sanitize_text_field(wp_unslash((string) $_POST['secret'])) : ''
        );

        $args = array(
            'page'         => 'padwp-integrations',
            'padwp_notice' => $res['success'] ? 'webhook_added' : 'error',
        );
        if (!$res['success']) {
            $args['padwp_msg'] = rawurlencode($res['error']);
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    /**
     * Handles deleting a webhook.
     *
     * @return void
     */
    public function handle_delete_webhook(): void {
        $this->assert_admin();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_delete_webhook_' . $id);

        Webhooks::delete($id);
        wp_safe_redirect(admin_url('admin.php?page=padwp-integrations&padwp_notice=webhook_deleted'));
        exit;
    }

    /**
     * Renders the PRO Integrations screen.
     *
     * @return void
     */
    public function render(): void {
        $this->assert_admin();

        $resources = Resource_Repository::get_all(false);
        $feeds     = Ical_Sync::get_all_feeds();
        $webhooks  = Webhooks::get_all();
        $notice    = isset($_GET['padwp_notice']) ? sanitize_key(wp_unslash((string) $_GET['padwp_notice'])) : '';
        $msg       = isset($_GET['padwp_msg']) ? sanitize_text_field(rawurldecode(wp_unslash((string) $_GET['padwp_msg']))) : '';
        $imported  = isset($_GET['padwp_imported']) ? absint($_GET['padwp_imported']) : 0;

        $export_json_url = wp_nonce_url(admin_url('admin-post.php?action=padwp_export_json'), 'padwp_export_json');
        $export_csv_url  = wp_nonce_url(admin_url('admin-post.php?action=padwp_export_csv'), 'padwp_export_csv');
        $wc_active       = class_exists('WooCommerce');
        ?>
        <div class="wrap padwp-wrap">
            <?php
            Admin_Menu::render_header(
                'padwp-integrations',
                __('Integraciones PRO', 'pickadate-wp'),
                __('Sincronización iCal (.ics) bidireccional con protección SSRF, Webhooks HMAC-SHA256, WooCommerce y Portabilidad CSV/JSON.', 'pickadate-wp')
            );
            ?>

            <?php $this->render_notice($notice, $msg, $imported); ?>

            <!-- iCal Sync -->
            <section class="padwp-card">
                <div class="padwp-card-header">
                    <h2><?php esc_html_e('Sincronización iCal (.ics) Bidireccional', 'pickadate-wp'); ?></h2>
                    <span class="padwp-pill padwp-pill-success"><?php esc_html_e('Protección SSRF Activa', 'pickadate-wp'); ?></span>
                </div>
                <p class="padwp-muted">
                    <?php esc_html_e('Importa calendarios externos (.ics de Google Calendar, Outlook, Airbnb o Booking.com) para bloquear fechas automáticamente, y comparte el feed de exportación privado de cada recurso.', 'pickadate-wp'); ?>
                </p>

                <?php if (!empty($resources)) : ?>
                    <h3 style="margin:14px 0 8px;font-size:14px;"><?php esc_html_e('Feeds de Exportación (.ics) por Recurso', 'pickadate-wp'); ?></h3>
                    <div class="padwp-table-wrap">
                        <table class="padwp-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Recurso', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('URL de suscripción .ics (privada)', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Seguridad', 'pickadate-wp'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($resources as $res) : ?>
                                    <?php
                                    $export_url = Ical_Sync::get_export_url($res);
                                    $revoke_url = wp_nonce_url(
                                        admin_url('admin-post.php?action=padwp_revoke_ical_token&resource_id=' . $res['id']),
                                        'padwp_revoke_ical_' . $res['id']
                                    );
                                    ?>
                                    <tr>
                                        <td><strong><?php echo esc_html((string) $res['name']); ?></strong></td>
                                        <td><input type="text" readonly value="<?php echo esc_attr($export_url); ?>" style="width:100%;font-size:12px;" onclick="this.select();" /></td>
                                        <td><a class="button button-small" href="<?php echo esc_url($revoke_url); ?>"><?php esc_html_e('Revocar token', 'pickadate-wp'); ?></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <h3 style="margin:20px 0 8px;font-size:14px;"><?php esc_html_e('Importar Feed Externo (.ics)', 'pickadate-wp'); ?></h3>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="padwp-form-grid">
                        <input type="hidden" name="action" value="padwp_add_ical_feed" />
                        <?php wp_nonce_field('padwp_add_ical_action', 'padwp_ical_nonce'); ?>

                        <div class="padwp-field">
                            <label for="ical_res"><?php esc_html_e('Recurso destino', 'pickadate-wp'); ?></label>
                            <select id="ical_res" name="resource_id" required>
                                <?php foreach ($resources as $res) : ?>
                                    <option value="<?php echo esc_attr((string) $res['id']); ?>"><?php echo esc_html((string) $res['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="padwp-field">
                            <label for="ical_name"><?php esc_html_e('Nombre del calendario', 'pickadate-wp'); ?></label>
                            <input id="ical_name" type="text" name="feed_name" placeholder="Google Calendar / Airbnb" required />
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <label for="ical_url"><?php esc_html_e('URL del archivo .ics (https://...)', 'pickadate-wp'); ?></label>
                            <input id="ical_url" type="url" name="feed_url" placeholder="https://calendar.google.com/calendar/ical/.../basic.ics" required />
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <button type="submit" class="button button-primary"><?php esc_html_e('Añadir Feed iCal', 'pickadate-wp'); ?></button>
                        </div>
                    </form>
                <?php else : ?>
                    <p class="padwp-muted"><?php esc_html_e('Crea primero un recurso para configurar feeds iCal.', 'pickadate-wp'); ?></p>
                <?php endif; ?>

                <?php if (!empty($feeds)) : ?>
                    <div class="padwp-table-wrap" style="margin-top:16px;">
                        <table class="padwp-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Feed', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Recurso', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Estado / Último Log', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Acciones', 'pickadate-wp'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($feeds as $f) : ?>
                                    <?php
                                    $fid      = (int) $f['id'];
                                    $sync_url = wp_nonce_url(admin_url('admin-post.php?action=padwp_sync_ical_feed&id=' . $fid), 'padwp_sync_ical_' . $fid);
                                    $del_url  = wp_nonce_url(admin_url('admin-post.php?action=padwp_delete_ical_feed&id=' . $fid), 'padwp_delete_ical_' . $fid);
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html((string) $f['name']); ?></strong>
                                            <div class="padwp-subtext"><?php echo esc_html((string) $f['feed_url']); ?></div>
                                        </td>
                                        <td><?php echo esc_html((string) ($f['resource_name'] ?: '#' . $f['resource_id'])); ?></td>
                                        <td>
                                            <span class="padwp-pill <?php echo 'active' === $f['status'] ? 'padwp-pill-success' : 'padwp-pill-danger'; ?>">
                                                <?php echo esc_html((string) $f['status']); ?>
                                            </span>
                                            <div class="padwp-subtext"><?php echo esc_html((string) ($f['last_log'] ?: __('Pendiente de primera sincronización', 'pickadate-wp'))); ?></div>
                                        </td>
                                        <td class="padwp-row-actions">
                                            <a href="<?php echo esc_url($sync_url); ?>"><?php esc_html_e('Sincronizar ahora', 'pickadate-wp'); ?></a> ·
                                            <a class="padwp-link-danger" href="<?php echo esc_url($del_url); ?>"><?php esc_html_e('Eliminar', 'pickadate-wp'); ?></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Webhooks -->
            <section class="padwp-card">
                <div class="padwp-card-header">
                    <h2><?php esc_html_e('Webhooks Salientes (HMAC-SHA256)', 'pickadate-wp'); ?></h2>
                    <span class="padwp-pill padwp-pill-info"><?php esc_html_e('Zapier · Make · n8n · Slack', 'pickadate-wp'); ?></span>
                </div>
                <p class="padwp-muted">
                    <?php esc_html_e('Envía notificaciones JSON en tiempo real firmadas con la cabecera X-PadWP-Signature (HMAC-SHA256).', 'pickadate-wp'); ?>
                </p>

                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="padwp-form-grid">
                    <input type="hidden" name="action" value="padwp_add_webhook" />
                    <?php wp_nonce_field('padwp_add_webhook_action', 'padwp_webhook_nonce'); ?>

                    <div class="padwp-field">
                        <label for="wh_name"><?php esc_html_e('Nombre', 'pickadate-wp'); ?></label>
                        <input id="wh_name" type="text" name="webhook_name" placeholder="Zapier / n8n Reservas" required />
                    </div>

                    <div class="padwp-field">
                        <label for="wh_url"><?php esc_html_e('URL de destino (https://...)', 'pickadate-wp'); ?></label>
                        <input id="wh_url" type="url" name="target_url" placeholder="https://hooks.zapier.com/hooks/catch/..." required />
                    </div>

                    <div class="padwp-field">
                        <label for="wh_secret"><?php esc_html_e('Secreto HMAC (vacío = generar automático)', 'pickadate-wp'); ?></label>
                        <input id="wh_secret" type="text" name="secret" placeholder="whsec_..." />
                    </div>

                    <div class="padwp-field">
                        <label><?php esc_html_e('Eventos suscritos', 'pickadate-wp'); ?></label>
                        <?php foreach (Webhooks::EVENTS as $ev_key => $ev_label) : ?>
                            <label class="padwp-checkbox">
                                <input type="checkbox" name="events[]" value="<?php echo esc_attr($ev_key); ?>" checked />
                                <span><?php echo esc_html($ev_label); ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="padwp-field padwp-field-full">
                        <button type="submit" class="button button-primary"><?php esc_html_e('Guardar Webhook', 'pickadate-wp'); ?></button>
                    </div>
                </form>

                <?php if (!empty($webhooks)) : ?>
                    <div class="padwp-table-wrap" style="margin-top:16px;">
                        <table class="padwp-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Webhook', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Eventos', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Secreto HMAC', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Último Envío', 'pickadate-wp'); ?></th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($webhooks as $wh) : ?>
                                    <?php
                                    $wid     = (int) $wh['id'];
                                    $del_url = wp_nonce_url(admin_url('admin-post.php?action=padwp_delete_webhook&id=' . $wid), 'padwp_delete_webhook_' . $wid);
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html((string) $wh['name']); ?></strong>
                                            <div class="padwp-subtext"><?php echo esc_html((string) $wh['target_url']); ?></div>
                                        </td>
                                        <td><code><?php echo esc_html((string) $wh['events']); ?></code></td>
                                        <td><code><?php echo esc_html(substr((string) $wh['secret'], 0, 14) . '…'); ?></code></td>
                                        <td><?php echo esc_html((string) ($wh['last_log'] ?: '—')); ?></td>
                                        <td><a class="padwp-link-danger" href="<?php echo esc_url($del_url); ?>"><?php esc_html_e('Eliminar', 'pickadate-wp'); ?></a></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>

            <!-- Portability & WooCommerce -->
            <div class="padwp-grid padwp-grid-2">
                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Portabilidad (Import / Export)', 'pickadate-wp'); ?></h2>
                    </div>
                    <p class="padwp-muted">
                        <?php esc_html_e('Exporta tus reservas en CSV (protegido contra CSV Formula Injection) o respalda/migra tus recursos en JSON.', 'pickadate-wp'); ?>
                    </p>
                    <div class="padwp-actions-row">
                        <a class="button button-primary" href="<?php echo esc_url($export_csv_url); ?>">
                            <?php esc_html_e('Exportar Reservas (CSV)', 'pickadate-wp'); ?>
                        </a>
                        <a class="button button-secondary" href="<?php echo esc_url($export_json_url); ?>">
                            <?php esc_html_e('Exportar Recursos (JSON)', 'pickadate-wp'); ?>
                        </a>
                    </div>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" style="margin-top:16px;padding-top:14px;border-top:1px solid var(--padwp-border);">
                        <input type="hidden" name="action" value="padwp_import_json" />
                        <?php wp_nonce_field('padwp_import_json_action', 'padwp_import_nonce'); ?>
                        <label style="display:block;font-weight:600;margin-bottom:6px;font-size:13px;"><?php esc_html_e('Importar Recursos desde JSON', 'pickadate-wp'); ?></label>
                        <input type="file" name="padwp_json_file" accept=".json,application/json" required />
                        <button type="submit" class="button" style="margin-left:6px;"><?php esc_html_e('Importar', 'pickadate-wp'); ?></button>
                    </form>
                </section>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('WooCommerce & Autogestión', 'pickadate-wp'); ?></h2>
                        <span class="padwp-pill <?php echo $wc_active ? 'padwp-pill-success' : 'padwp-pill-warning'; ?>">
                            <?php echo $wc_active ? esc_html__('WooCommerce Activo', 'pickadate-wp') : esc_html__('WooCommerce No Detectado', 'pickadate-wp'); ?>
                        </span>
                    </div>
                    <p class="padwp-muted">
                        <?php esc_html_e('Cuando WooCommerce está activo, cada producto muestra el selector "Recurso PickAdateWP" en la pestaña General para calcular precios dinámicos por días/horas y retener cupos con Soft Lock durante el checkout.', 'pickadate-wp'); ?>
                    </p>
                    <p class="padwp-muted">
                        <strong><?php esc_html_e('Autogestión del Cliente:', 'pickadate-wp'); ?></strong>
                        <?php esc_html_e('Usa el shortcode [pickadate_manage] o el enlace directo /?padwp_manage={token} para permitir cancelación/reprogramación segura y confirmación por WhatsApp.', 'pickadate-wp'); ?>
                    </p>
                </section>
            </div>
        </div>
        <?php
    }

    /**
     * Renders feedback notices.
     *
     * @param string $notice   Notice key.
     * @param string $msg      Optional custom message.
     * @param int    $imported Number of imported resources.
     * @return void
     */
    private function render_notice(string $notice, string $msg, int $imported): void {
        if ('' === $notice) {
            return;
        }
        if ('error' === $notice || 'import_error' === $notice) {
            printf(
                '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                esc_html('' !== $msg ? $msg : __('No se pudo completar la operación.', 'pickadate-wp'))
            );
            return;
        }

        $map = array(
            'ical_added'      => __('Feed iCal externo añadido correctamente.', 'pickadate-wp'),
            'ical_synced'     => '' !== $msg ? $msg : __('Sincronización iCal completada.', 'pickadate-wp'),
            'ical_deleted'    => __('Feed iCal eliminado.', 'pickadate-wp'),
            'token_revoked'   => __('Token de exportación .ics revocado y regenerado.', 'pickadate-wp'),
            'webhook_added'   => __('Webhook HMAC-SHA256 guardado correctamente.', 'pickadate-wp'),
            'webhook_deleted' => __('Webhook eliminado.', 'pickadate-wp'),
            'imported'        => sprintf(__('Importación completada: %d recurso(s) creados.', 'pickadate-wp'), $imported),
        );

        if (isset($map[$notice])) {
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($map[$notice]));
        }
    }
}
