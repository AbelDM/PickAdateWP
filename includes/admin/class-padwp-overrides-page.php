<?php
/**
 * Admin CRUD Controller for Date Overrides (Holidays, Closures & Special Hours).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Data\Override_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Overrides_Page
 */
final class Overrides_Page {

    /**
     * Registers admin_post hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_post_padwp_save_override', array($this, 'handle_save'));
        add_action('admin_post_padwp_delete_override', array($this, 'handle_delete'));
    }

    /**
     * Verifies user capability.
     *
     * @return void
     */
    private function assert_can_manage(): void {
        if (!current_user_can('manage_options') && !current_user_can(Installer::CAPABILITY)) {
            wp_die(esc_html__('No tienes permisos para gestionar excepciones.', 'pickadate-wp'), 403);
        }
    }

    /**
     * Handles creating a new date override.
     *
     * @return void
     */
    public function handle_save(): void {
        $this->assert_can_manage();
        check_admin_referer('padwp_save_override_action', 'padwp_override_nonce');

        $shifts = array();
        if (!empty($_POST['shift_start']) && !empty($_POST['shift_end'])) {
            $shifts[] = array(
                'start' => sanitize_text_field(wp_unslash((string) $_POST['shift_start'])),
                'end'   => sanitize_text_field(wp_unslash((string) $_POST['shift_end'])),
            );
        }

        $created = Override_Repository::create(
            array(
                'resource_id'   => isset($_POST['resource_id']) ? absint($_POST['resource_id']) : 0,
                'override_date' => isset($_POST['override_date']) ? sanitize_text_field(wp_unslash((string) $_POST['override_date'])) : '',
                'end_date'      => isset($_POST['end_date']) ? sanitize_text_field(wp_unslash((string) $_POST['end_date'])) : '',
                'override_type' => isset($_POST['override_type']) ? sanitize_key(wp_unslash((string) $_POST['override_type'])) : 'closed',
                'shifts'        => $shifts,
                'reason'        => isset($_POST['reason']) ? sanitize_text_field(wp_unslash((string) $_POST['reason'])) : '',
            )
        );

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-overrides',
                    'padwp_notice' => $created ? 'created' : 'error',
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Handles deleting a date override.
     *
     * @return void
     */
    public function handle_delete(): void {
        $this->assert_can_manage();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_delete_override_' . $id);

        Override_Repository::delete($id);

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-overrides',
                    'padwp_notice' => 'deleted',
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Renders the Date Overrides screen.
     *
     * @return void
     */
    public function render(): void {
        $this->assert_can_manage();

        $resources = Resource_Repository::get_all(false);
        $overrides = Override_Repository::get_all(null);
        $notice    = isset($_GET['padwp_notice']) ? sanitize_key(wp_unslash((string) $_GET['padwp_notice'])) : '';
        ?>
        <div class="wrap padwp-wrap">
            <?php
            Admin_Menu::render_header(
                'padwp-overrides',
                __('Excepciones de Fecha', 'pickadate-wp'),
                __('Bloquea feriados, vacaciones o abre excepcionalmente días cerrados con horarios especiales por recurso o de forma global.', 'pickadate-wp')
            );
            ?>

            <?php if ('created' === $notice) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Excepción guardada correctamente.', 'pickadate-wp'); ?></p></div>
            <?php elseif ('deleted' === $notice) : ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Excepción eliminada.', 'pickadate-wp'); ?></p></div>
            <?php elseif ('error' === $notice) : ?>
                <div class="notice notice-error is-dismissible"><p><?php esc_html_e('Verifica la fecha ingresada e intenta nuevamente.', 'pickadate-wp'); ?></p></div>
            <?php endif; ?>

            <div class="padwp-grid padwp-grid-2">
                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Añadir Excepción / Feriado', 'pickadate-wp'); ?></h2>
                    </div>

                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="padwp-form-grid">
                        <input type="hidden" name="action" value="padwp_save_override" />
                        <?php wp_nonce_field('padwp_save_override_action', 'padwp_override_nonce'); ?>

                        <div class="padwp-field padwp-field-full">
                            <label for="ov_resource"><?php esc_html_e('Aplicar a', 'pickadate-wp'); ?></label>
                            <select id="ov_resource" name="resource_id">
                                <option value="0"><?php esc_html_e('Todos los recursos (Global)', 'pickadate-wp'); ?></option>
                                <?php foreach ($resources as $res) : ?>
                                    <option value="<?php echo esc_attr((string) $res['id']); ?>"><?php echo esc_html((string) $res['name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="padwp-field">
                            <label for="ov_date"><?php esc_html_e('Fecha inicio', 'pickadate-wp'); ?> *</label>
                            <input id="ov_date" type="date" name="override_date" required />
                        </div>

                        <div class="padwp-field">
                            <label for="ov_end"><?php esc_html_e('Fecha fin (opcional, para rangos)', 'pickadate-wp'); ?></label>
                            <input id="ov_end" type="date" name="end_date" />
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <label for="ov_type"><?php esc_html_e('Tipo de excepción', 'pickadate-wp'); ?></label>
                            <select id="ov_type" name="override_type">
                                <option value="closed"><?php esc_html_e('Cerrado (Feriado / Vacaciones / Mantenimiento)', 'pickadate-wp'); ?></option>
                                <option value="custom_hours"><?php esc_html_e('Horario especial (sobrescribe el horario semanal)', 'pickadate-wp'); ?></option>
                            </select>
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <label><?php esc_html_e('Turno especial (si eliges Horario especial)', 'pickadate-wp'); ?></label>
                            <div class="padwp-inline-pair">
                                <input type="time" name="shift_start" value="09:00" />
                                <input type="time" name="shift_end" value="14:00" />
                            </div>
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <label for="ov_reason"><?php esc_html_e('Motivo / Etiqueta', 'pickadate-wp'); ?></label>
                            <input id="ov_reason" type="text" name="reason" placeholder="<?php esc_attr_e('Ej. Feriado Nacional, Vacaciones de verano', 'pickadate-wp'); ?>" />
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <button type="submit" class="button button-primary">
                                <?php esc_html_e('Guardar Excepción', 'pickadate-wp'); ?>
                            </button>
                        </div>
                    </form>
                </section>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Excepciones Activas', 'pickadate-wp'); ?></h2>
                    </div>

                    <?php if (empty($overrides)) : ?>
                        <p class="padwp-muted"><?php esc_html_e('No hay feriados ni horarios especiales configurados.', 'pickadate-wp'); ?></p>
                    <?php else : ?>
                        <div class="padwp-table-wrap">
                            <table class="padwp-table">
                                <thead>
                                    <tr>
                                        <th><?php esc_html_e('Fechas', 'pickadate-wp'); ?></th>
                                        <th><?php esc_html_e('Recurso', 'pickadate-wp'); ?></th>
                                        <th><?php esc_html_e('Tipo', 'pickadate-wp'); ?></th>
                                        <th><?php esc_html_e('Motivo', 'pickadate-wp'); ?></th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($overrides as $ov) : ?>
                                        <?php
                                        $del_url = wp_nonce_url(
                                            admin_url('admin-post.php?action=padwp_delete_override&id=' . $ov['id']),
                                            'padwp_delete_override_' . $ov['id']
                                        );
                                        $date_label = (string) $ov['override_date'];
                                        if (!empty($ov['end_date']) && $ov['end_date'] !== $ov['override_date']) {
                                            $date_label .= ' → ' . $ov['end_date'];
                                        }
                                        ?>
                                        <tr>
                                            <td><strong><?php echo esc_html($date_label); ?></strong></td>
                                            <td><?php echo $ov['resource_id'] > 0 ? esc_html((string) ($ov['resource_name'] ?: '#' . $ov['resource_id'])) : esc_html__('Global', 'pickadate-wp'); ?></td>
                                            <td>
                                                <?php if ('closed' === $ov['override_type']) : ?>
                                                    <span class="padwp-pill padwp-pill-danger"><?php esc_html_e('Cerrado', 'pickadate-wp'); ?></span>
                                                <?php else : ?>
                                                    <span class="padwp-pill padwp-pill-info"><?php esc_html_e('Horario especial', 'pickadate-wp'); ?></span>
                                                    <?php foreach ($ov['shifts'] as $s) : ?>
                                                        <div class="padwp-subtext"><?php echo esc_html($s['start'] . ' - ' . $s['end']); ?></div>
                                                    <?php endforeach; ?>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo esc_html((string) ($ov['reason'] ?: '—')); ?></td>
                                            <td>
                                                <a class="padwp-link-danger" href="<?php echo esc_url($del_url); ?>" onclick="return confirm('<?php echo esc_js(__('¿Eliminar esta excepción?', 'pickadate-wp')); ?>');"><?php esc_html_e('Eliminar', 'pickadate-wp'); ?></a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </div>
        <?php
    }
}
