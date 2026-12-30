<?php
/**
 * Admin CRUD Controller for Resources & On-Demand Quick Setup Presets.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Data\Presets;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Installer;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Resources_Page
 */
final class Resources_Page {

    /**
     * Weekday labels.
     *
     * @var array<string, string>
     */
    private const DAYS = array(
        'mon' => 'Lunes',
        'tue' => 'Martes',
        'wed' => 'Miércoles',
        'thu' => 'Jueves',
        'fri' => 'Viernes',
        'sat' => 'Sábado',
        'sun' => 'Domingo',
    );

    /**
     * Registers admin_post action hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_post_padwp_save_resource', array($this, 'handle_save'));
        add_action('admin_post_padwp_delete_resource', array($this, 'handle_delete'));
        add_action('admin_post_padwp_duplicate_resource', array($this, 'handle_duplicate'));
        add_action('admin_post_padwp_apply_preset', array($this, 'handle_apply_preset'));
    }

    /**
     * Verifies user capability for resource management.
     *
     * @return void
     */
    private function assert_can_manage(): void {
        if (!current_user_can('manage_options') && !current_user_can(Installer::CAPABILITY)) {
            wp_die(esc_html__('No tienes permisos para gestionar recursos.', 'pickadate-wp'), 403);
        }
    }

    /**
     * Handles create/update resource POST submission.
     *
     * @return void
     */
    public function handle_save(): void {
        $this->assert_can_manage();
        check_admin_referer('padwp_save_resource_action', 'padwp_resource_nonce');

        $resource_id = isset($_POST['resource_id']) ? absint($_POST['resource_id']) : 0;
        $raw         = isset($_POST['resource']) && is_array($_POST['resource']) ? wp_unslash($_POST['resource']) : array();

        // Parse weekly shifts from form arrays.
        $weekly = array();
        foreach (array_keys(self::DAYS) as $day) {
            $weekly[$day] = array();
            if (!empty($raw['weekly'][$day]['start']) && is_array($raw['weekly'][$day]['start'])) {
                $starts = $raw['weekly'][$day]['start'];
                $ends   = isset($raw['weekly'][$day]['end']) && is_array($raw['weekly'][$day]['end']) ? $raw['weekly'][$day]['end'] : array();
                foreach ($starts as $idx => $start_val) {
                    $end_val = $ends[$idx] ?? '';
                    if ('' !== trim((string) $start_val) && '' !== trim((string) $end_val)) {
                        $weekly[$day][] = array(
                            'start' => (string) $start_val,
                            'end'   => (string) $end_val,
                        );
                    }
                }
            }
        }

        // Parse scheduled sessions.
        $sessions = array();
        if (!empty($raw['sessions']['start']) && is_array($raw['sessions']['start'])) {
            $s_starts = $raw['sessions']['start'];
            $s_ends   = isset($raw['sessions']['end']) && is_array($raw['sessions']['end']) ? $raw['sessions']['end'] : array();
            $s_labels = isset($raw['sessions']['label']) && is_array($raw['sessions']['label']) ? $raw['sessions']['label'] : array();
            foreach ($s_starts as $idx => $start_val) {
                $end_val = $s_ends[$idx] ?? '';
                if ('' !== trim((string) $start_val) && '' !== trim((string) $end_val)) {
                    $sessions[] = array(
                        'start' => (string) $start_val,
                        'end'   => (string) $end_val,
                        'label' => (string) ($s_labels[$idx] ?? ''),
                    );
                }
            }
        }

        $raw['schedule']  = array(
            'weekly'   => $weekly,
            'sessions' => $sessions,
        );
        $raw['is_active'] = !empty($raw['is_active']) ? 1 : 0;

        if ($resource_id > 0) {
            Resource_Repository::update($resource_id, $raw);
            $notice = 'updated';
        } else {
            $created_id = Resource_Repository::create($raw);
            $notice     = $created_id ? 'created' : 'error';
        }

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-resources',
                    'padwp_notice' => $notice,
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Handles deleting a resource.
     *
     * @return void
     */
    public function handle_delete(): void {
        $this->assert_can_manage();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_delete_resource_' . $id);

        Resource_Repository::delete($id);

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-resources',
                    'padwp_notice' => 'deleted',
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Handles duplicating a resource.
     *
     * @return void
     */
    public function handle_duplicate(): void {
        $this->assert_can_manage();
        $id = isset($_GET['id']) ? absint($_GET['id']) : 0;
        check_admin_referer('padwp_duplicate_resource_' . $id);

        Resource_Repository::duplicate($id);

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-resources',
                    'padwp_notice' => 'duplicated',
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Handles applying one of the 6 Quick Setup Presets on demand.
     *
     * @return void
     */
    public function handle_apply_preset(): void {
        $this->assert_can_manage();
        $preset_key = isset($_GET['preset']) ? sanitize_key(wp_unslash((string) $_GET['preset'])) : '';
        check_admin_referer('padwp_apply_preset_' . $preset_key);

        $created_id = Presets::apply($preset_key);
        $notice     = $created_id ? 'preset_applied' : 'error';

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'         => 'padwp-resources',
                    'padwp_notice' => $notice,
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Renders either the Resources list or the Add/Edit Resource form.
     *
     * @return void
     */
    public function render(): void {
        $this->assert_can_manage();

        $action = isset($_GET['action']) ? sanitize_key(wp_unslash((string) $_GET['action'])) : 'list';
        $id     = isset($_GET['id']) ? absint($_GET['id']) : 0;

        if ('new' === $action || ('edit' === $action && $id > 0)) {
            $resource = ('edit' === $action) ? Resource_Repository::find($id) : null;
            $this->render_form($resource);
            return;
        }

        $this->render_list();
    }

    /**
     * Renders the Resources list and on-demand Quick Setup Presets.
     *
     * @return void
     */
    private function render_list(): void {
        $resources = Resource_Repository::get_all(false);
        $presets   = Presets::all();
        $notice    = isset($_GET['padwp_notice']) ? sanitize_key(wp_unslash((string) $_GET['padwp_notice'])) : '';
        ?>
        <div class="wrap padwp-wrap">
            <?php
            Admin_Menu::render_header(
                'padwp-resources',
                __('Recursos', 'pickadate-wp'),
                __('Crea y administra recursos, salas, profesionales, vehículos o equipos con reglas independientes y selector CSS propio.', 'pickadate-wp')
            );
            ?>

            <?php $this->render_notice($notice); ?>

            <section class="padwp-card">
                <div class="padwp-card-header">
                    <h2><?php esc_html_e('Tus Recursos', 'pickadate-wp'); ?></h2>
                    <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=padwp-resources&action=new')); ?>">
                        + <?php esc_html_e('Nuevo Recurso', 'pickadate-wp'); ?>
                    </a>
                </div>

                <?php if (empty($resources)) : ?>
                    <div class="padwp-empty-inline">
                        <p class="padwp-muted">
                            <?php esc_html_e('Aún no tienes recursos creados. Crea uno desde cero o aplica una de las 6 plantillas rápidas de abajo con un solo clic.', 'pickadate-wp'); ?>
                        </p>
                    </div>
                <?php else : ?>
                    <div class="padwp-table-wrap">
                        <table class="padwp-table">
                            <thead>
                                <tr>
                                    <th><?php esc_html_e('Recurso', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Tipo de Reserva', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Selector CSS', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Capacidad', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Duración / Aviso', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Estado', 'pickadate-wp'); ?></th>
                                    <th><?php esc_html_e('Acciones', 'pickadate-wp'); ?></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($resources as $res) : ?>
                                    <?php
                                    $edit_url = admin_url('admin.php?page=padwp-resources&action=edit&id=' . $res['id']);
                                    $dup_url  = wp_nonce_url(
                                        admin_url('admin-post.php?action=padwp_duplicate_resource&id=' . $res['id']),
                                        'padwp_duplicate_resource_' . $res['id']
                                    );
                                    $del_url  = wp_nonce_url(
                                        admin_url('admin-post.php?action=padwp_delete_resource&id=' . $res['id']),
                                        'padwp_delete_resource_' . $res['id']
                                    );
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><a href="<?php echo esc_url($edit_url); ?>"><?php echo esc_html((string) $res['name']); ?></a></strong>
                                            <div class="padwp-subtext"><?php echo esc_html((string) $res['timezone']); ?></div>
                                        </td>
                                        <td><?php echo esc_html(Resource_Repository::BOOKING_TYPES[$res['booking_type']] ?? (string) $res['booking_type']); ?></td>
                                        <td><code><?php echo esc_html((string) $res['css_selector']); ?></code></td>
                                        <td><?php echo esc_html((string) $res['capacity']); ?></td>
                                        <td>
                                            <?php
                                            echo esc_html(
                                                sprintf(
                                                    '%d min / %d min',
                                                    (int) $res['slot_duration'],
                                                    (int) $res['min_notice_minutes']
                                                )
                                            );
                                            ?>
                                        </td>
                                        <td>
                                            <span class="padwp-pill <?php echo !empty($res['is_active']) ? 'padwp-pill-success' : 'padwp-pill-warning'; ?>">
                                                <?php echo !empty($res['is_active']) ? esc_html__('Activo', 'pickadate-wp') : esc_html__('Inactivo', 'pickadate-wp'); ?>
                                            </span>
                                        </td>
                                        <td class="padwp-row-actions">
                                            <a href="<?php echo esc_url($edit_url); ?>"><?php esc_html_e('Editar', 'pickadate-wp'); ?></a> ·
                                            <a href="<?php echo esc_url($dup_url); ?>"><?php esc_html_e('Duplicar', 'pickadate-wp'); ?></a> ·
                                            <a class="padwp-link-danger" href="<?php echo esc_url($del_url); ?>" onclick="return confirm('<?php echo esc_js(__('¿Eliminar este recurso permanentemente?', 'pickadate-wp')); ?>');"><?php esc_html_e('Eliminar', 'pickadate-wp'); ?></a>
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
                    <h2><?php esc_html_e('Plantillas Rápidas (Quick Setup Presets)', 'pickadate-wp'); ?></h2>
                    <span class="padwp-pill padwp-pill-info"><?php esc_html_e('Bajo demanda · 1 clic', 'pickadate-wp'); ?></span>
                </div>
                <p class="padwp-muted">
                    <?php esc_html_e('Aplica cualquiera de las 6 configuraciones predefinidas para crear un recurso listo para usar y personalizar.', 'pickadate-wp'); ?>
                </p>
                <div class="padwp-presets-grid">
                    <?php foreach ($presets as $key => $preset) : ?>
                        <?php
                        $apply_url = wp_nonce_url(
                            admin_url('admin-post.php?action=padwp_apply_preset&preset=' . $key),
                            'padwp_apply_preset_' . $key
                        );
                        ?>
                        <div class="padwp-preset-card">
                            <h3><?php echo esc_html((string) $preset['label']); ?></h3>
                            <p class="padwp-muted"><?php echo esc_html((string) $preset['summary']); ?></p>
                            <a class="button button-secondary" href="<?php echo esc_url($apply_url); ?>">
                                <?php esc_html_e('Aplicar plantilla', 'pickadate-wp'); ?>
                            </a>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>
        <?php
    }

    /**
     * Renders the Add/Edit Resource form.
     *
     * @param array<string, mixed>|null $resource Existing resource or null.
     * @return void
     */
    private function render_form(?array $resource): void {
        $is_edit  = is_array($resource);
        $defaults = array(
            'id'                       => 0,
            'name'                     => '',
            'description'              => '',
            'booking_type'             => 'fixed_slots',
            'css_selector'             => '',
            'capacity'                 => 1,
            'slot_duration'            => 60,
            'min_notice_minutes'       => (int) Plugin::get_settings()['default_min_notice'],
            'buffer_before'            => 0,
            'buffer_after'             => 0,
            'min_duration'             => 1,
            'max_duration'             => 0,
            'availability_window_type' => 'dynamic',
            'availability_window_days' => 90,
            'availability_start_date'  => '',
            'availability_end_date'    => '',
            'base_price'               => 0.00,
            'currency'                 => 'USD',
            'timezone'                 => (string) Plugin::get_settings()['default_timezone'],
            'is_active'                => 1,
            'schedule'                 => Resource_Repository::default_schedule(),
            'settings'                 => array(
                'simple_mode'        => 'any',
                'fast_year_selector' => 0,
                'allow_multi_day'    => 0,
                'auto_confirm'       => 0,
            ),
        );

        $data      = $is_edit ? wp_parse_args($resource, $defaults) : $defaults;
        $timezones = timezone_identifiers_list();
        ?>
        <div class="wrap padwp-wrap">
            <?php
            Admin_Menu::render_header(
                'padwp-resources',
                $is_edit ? __('Editar Recurso', 'pickadate-wp') : __('Nuevo Recurso', 'pickadate-wp'),
                __('Configura el tipo de reserva, capacidad, horarios con múltiples turnos, buffers y ventana de disponibilidad.', 'pickadate-wp')
            );
            ?>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="padwp_save_resource" />
                <input type="hidden" name="resource_id" value="<?php echo esc_attr((string) $data['id']); ?>" />
                <?php wp_nonce_field('padwp_save_resource_action', 'padwp_resource_nonce'); ?>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Información General y Reglas', 'pickadate-wp'); ?></h2>
                        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=padwp-resources')); ?>">
                            ← <?php esc_html_e('Volver a Recursos', 'pickadate-wp'); ?>
                        </a>
                    </div>

                    <div class="padwp-form-grid">
                        <div class="padwp-field">
                            <label for="res_name"><?php esc_html_e('Nombre del recurso', 'pickadate-wp'); ?> *</label>
                            <input id="res_name" type="text" required name="resource[name]" value="<?php echo esc_attr((string) $data['name']); ?>" placeholder="<?php esc_attr_e('Ej. Consultorio 1, Sala VIP, Flota Sedán', 'pickadate-wp'); ?>" />
                        </div>

                        <div class="padwp-field">
                            <label for="res_type"><?php esc_html_e('Tipo de reserva', 'pickadate-wp'); ?></label>
                            <select id="res_type" name="resource[booking_type]">
                                <?php foreach (Resource_Repository::BOOKING_TYPES as $type_key => $type_label) : ?>
                                    <option value="<?php echo esc_attr($type_key); ?>" <?php selected($data['booking_type'], $type_key); ?>>
                                        <?php echo esc_html($type_label); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="padwp-field padwp-field-full">
                            <label for="res_desc"><?php esc_html_e('Descripción (opcional)', 'pickadate-wp'); ?></label>
                            <input id="res_desc" type="text" name="resource[description]" value="<?php echo esc_attr((string) $data['description']); ?>" />
                        </div>

                        <div class="padwp-field">
                            <label for="res_selector"><?php esc_html_e('Selector CSS personalizado', 'pickadate-wp'); ?></label>
                            <input id="res_selector" type="text" name="resource[css_selector]" value="<?php echo esc_attr((string) $data['css_selector']); ?>" placeholder=".padwp-resource-auto" />
                            <p class="description"><?php esc_html_e('Déjalo vacío para generar automáticamente .padwp-resource-{ID}.', 'pickadate-wp'); ?></p>
                        </div>

                        <div class="padwp-field">
                            <label for="res_tz"><?php esc_html_e('Zona horaria', 'pickadate-wp'); ?></label>
                            <select id="res_tz" name="resource[timezone]">
                                <?php foreach ($timezones as $tz) : ?>
                                    <option value="<?php echo esc_attr($tz); ?>" <?php selected($data['timezone'], $tz); ?>>
                                        <?php echo esc_html($tz); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="padwp-field">
                            <label for="res_capacity"><?php esc_html_e('Capacidad por slot / recurso', 'pickadate-wp'); ?></label>
                            <input id="res_capacity" type="number" min="1" name="resource[capacity]" value="<?php echo esc_attr((string) $data['capacity']); ?>" />
                            <p class="description"><?php esc_html_e('Ej. 1 para cita individual, 10 para bicicletas o 12 cupos por clase.', 'pickadate-wp'); ?></p>
                        </div>

                        <div class="padwp-field">
                            <label for="res_duration"><?php esc_html_e('Intervalo / duración del slot (minutos)', 'pickadate-wp'); ?></label>
                            <input id="res_duration" type="number" min="5" max="1440" name="resource[slot_duration]" value="<?php echo esc_attr((string) $data['slot_duration']); ?>" />
                            <p class="description"><?php esc_html_e('Ej. 15, 30, 45, 60 o personalizado.', 'pickadate-wp'); ?></p>
                        </div>

                        <div class="padwp-field">
                            <label for="res_notice"><?php esc_html_e('Aviso mínimo (minutos)', 'pickadate-wp'); ?></label>
                            <input id="res_notice" type="number" min="0" name="resource[min_notice_minutes]" value="<?php echo esc_attr((string) $data['min_notice_minutes']); ?>" />
                        </div>

                        <div class="padwp-field">
                            <label for="res_buf_before"><?php esc_html_e('Buffer antes / después (minutos)', 'pickadate-wp'); ?></label>
                            <div class="padwp-inline-pair">
                                <input id="res_buf_before" type="number" min="0" max="480" name="resource[buffer_before]" value="<?php echo esc_attr((string) $data['buffer_before']); ?>" placeholder="Antes" />
                                <input type="number" min="0" max="480" name="resource[buffer_after]" value="<?php echo esc_attr((string) $data['buffer_after']); ?>" placeholder="Después" />
                            </div>
                        </div>

                        <div class="padwp-field">
                            <label for="res_min_dur"><?php esc_html_e('Duración mínima / máxima (días u horas)', 'pickadate-wp'); ?></label>
                            <div class="padwp-inline-pair">
                                <input id="res_min_dur" type="number" min="1" name="resource[min_duration]" value="<?php echo esc_attr((string) $data['min_duration']); ?>" placeholder="Mín" />
                                <input type="number" min="0" name="resource[max_duration]" value="<?php echo esc_attr((string) $data['max_duration']); ?>" placeholder="Máx (0 = sin límite)" />
                            </div>
                        </div>

                        <div class="padwp-field">
                            <label for="res_price"><?php esc_html_e('Precio base y moneda', 'pickadate-wp'); ?></label>
                            <div class="padwp-inline-pair">
                                <input id="res_price" type="number" step="0.01" min="0" name="resource[base_price]" value="<?php echo esc_attr((string) $data['base_price']); ?>" />
                                <input type="text" maxlength="10" name="resource[currency]" value="<?php echo esc_attr((string) $data['currency']); ?>" placeholder="USD" />
                            </div>
                        </div>

                        <div class="padwp-field">
                            <label for="res_win_type"><?php esc_html_e('Ventana de disponibilidad', 'pickadate-wp'); ?></label>
                            <select id="res_win_type" name="resource[availability_window_type]">
                                <option value="dynamic" <?php selected($data['availability_window_type'], 'dynamic'); ?>><?php esc_html_e('Dinámica (próximos X días)', 'pickadate-wp'); ?></option>
                                <option value="fixed" <?php selected($data['availability_window_type'], 'fixed'); ?>><?php esc_html_e('Rango fijo de fechas', 'pickadate-wp'); ?></option>
                            </select>
                        </div>

                        <div class="padwp-field">
                            <label for="res_win_days"><?php esc_html_e('Días abiertos (si dinámica) o rango fijo', 'pickadate-wp'); ?></label>
                            <input id="res_win_days" type="number" min="1" max="730" name="resource[availability_window_days]" value="<?php echo esc_attr((string) $data['availability_window_days']); ?>" />
                            <div class="padwp-inline-pair" style="margin-top:6px;">
                                <input type="date" name="resource[availability_start_date]" value="<?php echo esc_attr((string) ($data['availability_start_date'] ?? '')); ?>" />
                                <input type="date" name="resource[availability_end_date]" value="<?php echo esc_attr((string) ($data['availability_end_date'] ?? '')); ?>" />
                            </div>
                        </div>

                        <div class="padwp-field">
                            <label for="res_simple_mode"><?php esc_html_e('Opciones de Modo Simple', 'pickadate-wp'); ?></label>
                            <select id="res_simple_mode" name="resource[settings][simple_mode]">
                                <option value="any" <?php selected($data['settings']['simple_mode'] ?? 'any', 'any'); ?>><?php esc_html_e('Cualquier fecha', 'pickadate-wp'); ?></option>
                                <option value="future_only" <?php selected($data['settings']['simple_mode'] ?? 'any', 'future_only'); ?>><?php esc_html_e('Solo fechas futuras', 'pickadate-wp'); ?></option>
                                <option value="past_only" <?php selected($data['settings']['simple_mode'] ?? 'any', 'past_only'); ?>><?php esc_html_e('Solo fechas pasadas (ej. nacimiento)', 'pickadate-wp'); ?></option>
                            </select>
                            <label class="padwp-checkbox" style="margin-top:6px;">
                                <input type="checkbox" name="resource[settings][fast_year_selector]" value="1" <?php checked(!empty($data['settings']['fast_year_selector'])); ?> />
                                <span><?php esc_html_e('Activar selector rápido de año', 'pickadate-wp'); ?></span>
                            </label>
                        </div>

                        <div class="padwp-field">
                            <label><?php esc_html_e('Estado y confirmación', 'pickadate-wp'); ?></label>
                            <label class="padwp-checkbox">
                                <input type="checkbox" name="resource[is_active]" value="1" <?php checked((int) $data['is_active'], 1); ?> />
                                <span><?php esc_html_e('Recurso activo', 'pickadate-wp'); ?></span>
                            </label>
                            <label class="padwp-checkbox">
                                <input type="checkbox" name="resource[settings][auto_confirm]" value="1" <?php checked(!empty($data['settings']['auto_confirm'])); ?> />
                                <span><?php esc_html_e('Confirmar reservas automáticamente', 'pickadate-wp'); ?></span>
                            </label>
                        </div>
                    </div>
                </section>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Horarios Semanales (Múltiples Turnos por Día)', 'pickadate-wp'); ?></h2>
                    </div>
                    <p class="padwp-muted">
                        <?php esc_html_e('Deja un día sin turnos para marcarlo como cerrado. Puedes añadir varios turnos por día (ej. mañana y tarde).', 'pickadate-wp'); ?>
                    </p>

                    <div class="padwp-schedule-editor">
                        <?php foreach (self::DAYS as $day_key => $day_label) : ?>
                            <?php $shifts = $data['schedule']['weekly'][$day_key] ?? array(); ?>
                            <div class="padwp-day-row" data-day="<?php echo esc_attr($day_key); ?>">
                                <div class="padwp-day-label">
                                    <strong><?php echo esc_html($day_label); ?></strong>
                                    <button type="button" class="button button-small padwp-add-shift" data-day="<?php echo esc_attr($day_key); ?>">+ <?php esc_html_e('Turno', 'pickadate-wp'); ?></button>
                                </div>
                                <div class="padwp-shifts-list" id="padwp-shifts-<?php echo esc_attr($day_key); ?>">
                                    <?php if (empty($shifts)) : ?>
                                        <span class="padwp-closed-tag"><?php esc_html_e('Cerrado', 'pickadate-wp'); ?></span>
                                    <?php else : ?>
                                        <?php foreach ($shifts as $shift) : ?>
                                            <div class="padwp-shift-item">
                                                <input type="time" name="resource[weekly][<?php echo esc_attr($day_key); ?>][start][]" value="<?php echo esc_attr((string) $shift['start']); ?>" />
                                                <span>a</span>
                                                <input type="time" name="resource[weekly][<?php echo esc_attr($day_key); ?>][end][]" value="<?php echo esc_attr((string) $shift['end']); ?>" />
                                                <button type="button" class="button-link padwp-remove-shift" aria-label="<?php esc_attr_e('Quitar turno', 'pickadate-wp'); ?>">✕</button>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Sesiones Programadas (solo para tipo Scheduled Sessions)', 'pickadate-wp'); ?></h2>
                        <button type="button" class="button button-small" id="padwp-add-session">+ <?php esc_html_e('Añadir sesión', 'pickadate-wp'); ?></button>
                    </div>
                    <div id="padwp-sessions-list" class="padwp-sessions-list">
                        <?php
                        $sessions = $data['schedule']['sessions'] ?? array();
                        foreach ($sessions as $session) :
                            ?>
                            <div class="padwp-shift-item">
                                <input type="time" name="resource[sessions][start][]" value="<?php echo esc_attr((string) $session['start']); ?>" />
                                <span>a</span>
                                <input type="time" name="resource[sessions][end][]" value="<?php echo esc_attr((string) $session['end']); ?>" />
                                <input type="text" name="resource[sessions][label][]" value="<?php echo esc_attr((string) ($session['label'] ?? '')); ?>" placeholder="<?php esc_attr_e('Etiqueta (opcional)', 'pickadate-wp'); ?>" />
                                <button type="button" class="button-link padwp-remove-shift">✕</button>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="padwp-submit-bar">
                        <button type="submit" class="button button-primary button-large">
                            <?php echo $is_edit ? esc_html__('Actualizar Recurso', 'pickadate-wp') : esc_html__('Crear Recurso', 'pickadate-wp'); ?>
                        </button>
                    </div>
                </section>
            </form>
        </div>

        <script>
        (function() {
            document.addEventListener('click', function(e) {
                if (e.target.classList.contains('padwp-add-shift')) {
                    var day = e.target.getAttribute('data-day');
                    var container = document.getElementById('padwp-shifts-' + day);
                    if (!container) return;
                    var closedTag = container.querySelector('.padwp-closed-tag');
                    if (closedTag) closedTag.remove();
                    var row = document.createElement('div');
                    row.className = 'padwp-shift-item';
                    row.innerHTML = '<input type="time" name="resource[weekly][' + day + '][start][]" value="09:00" />' +
                        '<span>a</span>' +
                        '<input type="time" name="resource[weekly][' + day + '][end][]" value="17:00" />' +
                        '<button type="button" class="button-link padwp-remove-shift">✕</button>';
                    container.appendChild(row);
                }
                if (e.target.id === 'padwp-add-session') {
                    var list = document.getElementById('padwp-sessions-list');
                    if (!list) return;
                    var row = document.createElement('div');
                    row.className = 'padwp-shift-item';
                    row.innerHTML = '<input type="time" name="resource[sessions][start][]" value="09:00" />' +
                        '<span>a</span>' +
                        '<input type="time" name="resource[sessions][end][]" value="11:00" />' +
                        '<input type="text" name="resource[sessions][label][]" value="" placeholder="Etiqueta (opcional)" />' +
                        '<button type="button" class="button-link padwp-remove-shift">✕</button>';
                    list.appendChild(row);
                }
                if (e.target.classList.contains('padwp-remove-shift')) {
                    var item = e.target.closest('.padwp-shift-item');
                    var parent = item ? item.parentNode : null;
                    if (item) item.remove();
                    if (parent && parent.classList.contains('padwp-shifts-list') && parent.children.length === 0) {
                        var tag = document.createElement('span');
                        tag.className = 'padwp-closed-tag';
                        tag.textContent = 'Cerrado';
                        parent.appendChild(tag);
                    }
                }
            });
        })();
        </script>
        <?php
    }

    /**
     * Renders feedback notices for resource operations.
     *
     * @param string $notice Notice code.
     * @return void
     */
    private function render_notice(string $notice): void {
        $messages = array(
            'created'        => __('Recurso creado correctamente.', 'pickadate-wp'),
            'updated'        => __('Recurso actualizado correctamente.', 'pickadate-wp'),
            'deleted'        => __('Recurso eliminado.', 'pickadate-wp'),
            'duplicated'     => __('Recurso duplicado correctamente.', 'pickadate-wp'),
            'preset_applied' => __('Plantilla rápida aplicada y recurso creado correctamente.', 'pickadate-wp'),
            'error'          => __('Ocurrió un error al procesar la solicitud.', 'pickadate-wp'),
        );

        if (isset($messages[$notice])) {
            $class = ('error' === $notice) ? 'notice-error' : 'notice-success';
            printf(
                '<div class="notice %s is-dismissible"><p>%s</p></div>',
                esc_attr($class),
                esc_html($messages[$notice])
            );
        }
    }
}
