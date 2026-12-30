<?php
/**
 * General Settings Page Controller.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Plugin;
use PickAdateWP\Updater;

defined('ABSPATH') || exit;

/**
 * Class Settings_Page
 */
final class Settings_Page {

    /**
     * GitHub Updater instance.
     *
     * @var Updater
     */
    private $updater;

    /**
     * Supported date formats (19 standard formats).
     *
     * @var array<string, string>
     */
    private const DATE_FORMATS = array(
        'Y-m-d'  => 'YYYY-MM-DD (2026-12-30)',
        'd/m/Y'  => 'DD/MM/YYYY (30/12/2026)',
        'm/d/Y'  => 'MM/DD/YYYY (12/30/2026)',
        'd-m-Y'  => 'DD-MM-YYYY (30-12-2026)',
        'm-d-Y'  => 'MM-DD-YYYY (12-30-2026)',
        'd.m.Y'  => 'DD.MM.YYYY (30.12.2026)',
        'm.d.Y'  => 'MM.DD.YYYY (12.30.2026)',
        'Y/m/d'  => 'YYYY/MM/DD (2026/12/30)',
        'Y.m.d'  => 'YYYY.MM.DD (2026.12.30)',
        'j F Y'  => '30 Diciembre 2026',
        'F j, Y' => 'Diciembre 30, 2026',
        'j M Y'  => '30 Dic 2026',
        'M j, Y' => 'Dic 30, 2026',
        'D, j M Y' => 'Mié, 30 Dic 2026',
        'l, j F Y' => 'Miércoles, 30 Diciembre 2026',
        'd/m/y'  => 'DD/MM/YY (30/12/26)',
        'm/d/y'  => 'MM/DD/YY (12/30/26)',
        'y-m-d'  => 'YY-MM-DD (26-12-30)',
        'j/n/Y'  => 'D/M/YYYY (30/12/2026)',
    );

    /**
     * Constructor.
     *
     * @param Updater $updater Updater instance.
     */
    public function __construct(Updater $updater) {
        $this->updater = $updater;
    }

    /**
     * Registers hooks for saving settings.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_post_padwp_save_settings', array($this, 'handle_save'));
    }

    /**
     * Handles POST submission of general settings with nonce and capability verification.
     *
     * @return void
     */
    public function handle_save(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para guardar esta configuración.', 'pickadate-wp'), 403);
        }

        check_admin_referer('padwp_save_settings_action', 'padwp_settings_nonce');

        $raw = isset($_POST['padwp_settings']) && is_array($_POST['padwp_settings'])
            ? wp_unslash($_POST['padwp_settings'])
            : array();

        $defaults  = Plugin::get_default_settings();
        $sanitized = $this->sanitize_settings($raw, $defaults);

        update_option('padwp_settings', $sanitized, false);

        // If the remote info.json URL changed, clear the updater cache.
        delete_transient(Updater::CACHE_KEY);

        $redirect = add_query_arg(
            array(
                'page'          => 'padwp-settings',
                'padwp_saved'   => '1',
            ),
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * Sanitizes submitted settings strictly.
     *
     * @param array<string, mixed> $raw      Submitted values.
     * @param array<string, mixed> $defaults Default values.
     * @return array<string, mixed>
     */
    private function sanitize_settings(array $raw, array $defaults): array {
        $timezone = isset($raw['default_timezone']) ? sanitize_text_field((string) $raw['default_timezone']) : $defaults['default_timezone'];
        if (!in_array($timezone, timezone_identifiers_list(), true)) {
            $timezone = $defaults['default_timezone'];
        }

        $date_format = isset($raw['date_format']) ? sanitize_text_field((string) $raw['date_format']) : $defaults['date_format'];
        if (!array_key_exists($date_format, self::DATE_FORMATS)) {
            $date_format = $defaults['date_format'];
        }

        $time_format = isset($raw['time_format']) && in_array($raw['time_format'], array('12h', '24h'), true)
            ? (string) $raw['time_format']
            : '24h';

        $first_day = isset($raw['first_day_of_week']) ? absint($raw['first_day_of_week']) : 1;
        if ($first_day > 6) {
            $first_day = 1;
        }

        $hold_mins = isset($raw['hold_duration_mins']) ? absint($raw['hold_duration_mins']) : 10;
        $hold_mins = max(1, min(120, $hold_mins));

        $min_notice = isset($raw['default_min_notice']) ? absint($raw['default_min_notice']) : 60;
        $min_notice = min(43200, $min_notice);

        $theme_mode = isset($raw['theme_mode']) && in_array($raw['theme_mode'], array('light', 'dark', 'auto'), true)
            ? (string) $raw['theme_mode']
            : 'auto';

        $display_mode = isset($raw['display_mode']) && in_array($raw['display_mode'], array('popup', 'inline'), true)
            ? (string) $raw['display_mode']
            : 'popup';

        $accent_color = isset($raw['accent_color']) ? sanitize_hex_color((string) $raw['accent_color']) : '';
        if (empty($accent_color)) {
            $accent_color = $defaults['accent_color'];
        }

        $border_radius = isset($raw['border_radius']) ? absint($raw['border_radius']) : 10;
        $border_radius = min(24, $border_radius);

        $whatsapp_number = isset($raw['whatsapp_number'])
            ? preg_replace('/[^0-9+\s\-]/', '', sanitize_text_field((string) $raw['whatsapp_number']))
            : '';

        $update_info_url = isset($raw['update_info_url']) ? esc_url_raw(trim((string) $raw['update_info_url'])) : '';

        $delete_on_uninstall = !empty($raw['delete_on_uninstall']) ? 1 : 0;

        return array(
            'default_timezone'    => $timezone,
            'date_format'         => $date_format,
            'time_format'         => $time_format,
            'first_day_of_week'   => $first_day,
            'hold_duration_mins'  => $hold_mins,
            'default_min_notice'  => $min_notice,
            'theme_mode'          => $theme_mode,
            'display_mode'        => $display_mode,
            'accent_color'        => $accent_color,
            'border_radius'       => $border_radius,
            'whatsapp_number'     => (string) $whatsapp_number,
            'update_info_url'     => $update_info_url,
            'delete_on_uninstall' => $delete_on_uninstall,
        );
    }

    /**
     * Renders the General Settings page.
     *
     * @return void
     */
    public function render(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para acceder a la configuración.', 'pickadate-wp'), 403);
        }

        $settings         = Plugin::get_settings();
        $remote_info      = $this->updater->get_remote_info(false);
        $has_update       = $this->updater->has_update($remote_info);
        $last_checked     = $this->updater->get_last_checked();
        $url_locked       = $this->updater->is_url_locked_by_constant();
        $effective_url    = $this->updater->get_info_url();
        $check_update_url = $this->updater->get_manual_check_url(admin_url('admin.php?page=padwp-settings'));
        $timezones        = timezone_identifiers_list();
        ?>
        <div class="wrap padwp-wrap">
            <?php
            Admin_Menu::render_header(
                'padwp-settings',
                __('Configuración General', 'pickadate-wp'),
                __('Ajustes globales de disponibilidad, apariencia del datepicker, notificaciones WhatsApp y actualizaciones GitHub.', 'pickadate-wp')
            );
            ?>

            <?php if (isset($_GET['padwp_saved']) && '1' === $_GET['padwp_saved']) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php esc_html_e('Configuración guardada correctamente.', 'pickadate-wp'); ?></p>
                </div>
            <?php endif; ?>

            <div class="padwp-settings-layout">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="padwp-settings-main">
                    <input type="hidden" name="action" value="padwp_save_settings" />
                    <?php wp_nonce_field('padwp_save_settings_action', 'padwp_settings_nonce'); ?>

                    <section class="padwp-card">
                        <div class="padwp-card-header">
                            <h2><?php esc_html_e('Reglas Globales de Fecha, Hora y Retención', 'pickadate-wp'); ?></h2>
                        </div>
                        <div class="padwp-form-grid">
                            <div class="padwp-field">
                                <label for="padwp_default_timezone"><?php esc_html_e('Zona horaria predeterminada', 'pickadate-wp'); ?></label>
                                <select id="padwp_default_timezone" name="padwp_settings[default_timezone]">
                                    <?php foreach ($timezones as $tz) : ?>
                                        <option value="<?php echo esc_attr($tz); ?>" <?php selected($settings['default_timezone'], $tz); ?>>
                                            <?php echo esc_html($tz); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="description"><?php esc_html_e('Cada recurso puede sobrescribir esta zona horaria de forma independiente.', 'pickadate-wp'); ?></p>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_date_format"><?php esc_html_e('Formato de fecha', 'pickadate-wp'); ?></label>
                                <select id="padwp_date_format" name="padwp_settings[date_format]">
                                    <?php foreach (self::DATE_FORMATS as $format_key => $format_label) : ?>
                                        <option value="<?php echo esc_attr($format_key); ?>" <?php selected($settings['date_format'], $format_key); ?>>
                                            <?php echo esc_html($format_label); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_time_format"><?php esc_html_e('Formato de hora', 'pickadate-wp'); ?></label>
                                <select id="padwp_time_format" name="padwp_settings[time_format]">
                                    <option value="24h" <?php selected($settings['time_format'], '24h'); ?>><?php esc_html_e('24 horas (14:30)', 'pickadate-wp'); ?></option>
                                    <option value="12h" <?php selected($settings['time_format'], '12h'); ?>><?php esc_html_e('12 horas (2:30 PM)', 'pickadate-wp'); ?></option>
                                </select>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_first_day"><?php esc_html_e('Primer día de la semana', 'pickadate-wp'); ?></label>
                                <select id="padwp_first_day" name="padwp_settings[first_day_of_week]">
                                    <option value="1" <?php selected((int) $settings['first_day_of_week'], 1); ?>><?php esc_html_e('Lunes', 'pickadate-wp'); ?></option>
                                    <option value="0" <?php selected((int) $settings['first_day_of_week'], 0); ?>><?php esc_html_e('Domingo', 'pickadate-wp'); ?></option>
                                    <option value="6" <?php selected((int) $settings['first_day_of_week'], 6); ?>><?php esc_html_e('Sábado', 'pickadate-wp'); ?></option>
                                </select>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_hold_duration"><?php esc_html_e('Retención temporal Soft Lock (minutos)', 'pickadate-wp'); ?></label>
                                <input id="padwp_hold_duration" type="number" min="1" max="120" name="padwp_settings[hold_duration_mins]" value="<?php echo esc_attr((string) $settings['hold_duration_mins']); ?>" />
                                <p class="description"><?php esc_html_e('Tiempo que un horario queda reservado en estado hold mientras el cliente finaliza el formulario o checkout.', 'pickadate-wp'); ?></p>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_default_min_notice"><?php esc_html_e('Aviso mínimo predeterminado (minutos)', 'pickadate-wp'); ?></label>
                                <input id="padwp_default_min_notice" type="number" min="0" max="43200" name="padwp_settings[default_min_notice]" value="<?php echo esc_attr((string) $settings['default_min_notice']); ?>" />
                                <p class="description"><?php esc_html_e('Ej. 60 = 1 hora, 1440 = 24 horas de anticipación.', 'pickadate-wp'); ?></p>
                            </div>
                        </div>
                    </section>

                    <section class="padwp-card">
                        <div class="padwp-card-header">
                            <h2><?php esc_html_e('Apariencia del Datepicker y WhatsApp de Reservas', 'pickadate-wp'); ?></h2>
                        </div>
                        <div class="padwp-form-grid">
                            <div class="padwp-field">
                                <label for="padwp_theme_mode"><?php esc_html_e('Tema visual', 'pickadate-wp'); ?></label>
                                <select id="padwp_theme_mode" name="padwp_settings[theme_mode]">
                                    <option value="auto" <?php selected($settings['theme_mode'], 'auto'); ?>><?php esc_html_e('Automático (preferencia del sistema)', 'pickadate-wp'); ?></option>
                                    <option value="light" <?php selected($settings['theme_mode'], 'light'); ?>><?php esc_html_e('Claro (Light)', 'pickadate-wp'); ?></option>
                                    <option value="dark" <?php selected($settings['theme_mode'], 'dark'); ?>><?php esc_html_e('Oscuro (Dark)', 'pickadate-wp'); ?></option>
                                </select>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_display_mode"><?php esc_html_e('Modo de visualización', 'pickadate-wp'); ?></label>
                                <select id="padwp_display_mode" name="padwp_settings[display_mode]">
                                    <option value="popup" <?php selected($settings['display_mode'], 'popup'); ?>><?php esc_html_e('Pop-up (al enfocar el campo)', 'pickadate-wp'); ?></option>
                                    <option value="inline" <?php selected($settings['display_mode'], 'inline'); ?>><?php esc_html_e('Inline (calendario siempre visible)', 'pickadate-wp'); ?></option>
                                </select>
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_accent_color"><?php esc_html_e('Color de acento', 'pickadate-wp'); ?></label>
                                <input id="padwp_accent_color" type="color" name="padwp_settings[accent_color]" value="<?php echo esc_attr((string) $settings['accent_color']); ?>" />
                            </div>

                            <div class="padwp-field">
                                <label for="padwp_border_radius"><?php esc_html_e('Radio de bordes (px)', 'pickadate-wp'); ?></label>
                                <input id="padwp_border_radius" type="number" min="0" max="24" name="padwp_settings[border_radius]" value="<?php echo esc_attr((string) $settings['border_radius']); ?>" />
                            </div>

                            <div class="padwp-field padwp-field-full">
                                <label for="padwp_whatsapp_number"><?php esc_html_e('Número de WhatsApp del negocio (para notificaciones de reserva)', 'pickadate-wp'); ?></label>
                                <input id="padwp_whatsapp_number" type="text" placeholder="+51 999999999" name="padwp_settings[whatsapp_number]" value="<?php echo esc_attr((string) $settings['whatsapp_number']); ?>" />
                                <p class="description"><?php esc_html_e('Formato internacional con código de país. Se usará para generar enlaces rápidos de confirmación al cliente.', 'pickadate-wp'); ?></p>
                            </div>
                        </div>
                    </section>

                    <section class="padwp-card">
                        <div class="padwp-card-header">
                            <h2><?php esc_html_e('Actualizador GitHub y Datos', 'pickadate-wp'); ?></h2>
                        </div>
                        <div class="padwp-form-grid">
                            <div class="padwp-field padwp-field-full">
                                <label for="padwp_update_info_url"><?php esc_html_e('URL de info.json en GitHub', 'pickadate-wp'); ?></label>
                                <input
                                    id="padwp_update_info_url"
                                    type="url"
                                    name="padwp_settings[update_info_url]"
                                    value="<?php echo esc_attr((string) $settings['update_info_url']); ?>"
                                    placeholder="<?php echo esc_attr($effective_url); ?>"
                                    <?php disabled($url_locked, true); ?>
                                />
                                <p class="description">
                                    <?php if ($url_locked) : ?>
                                        <?php esc_html_e('Definido mediante la constante PHP PADWP_UPDATE_INFO_URL.', 'pickadate-wp'); ?>
                                    <?php else : ?>
                                        <?php esc_html_e('Opcional. También puede definirse con la constante PADWP_UPDATE_INFO_URL o el filtro padwp_update_info_url.', 'pickadate-wp'); ?>
                                    <?php endif; ?>
                                </p>
                            </div>

                            <div class="padwp-field padwp-field-full">
                                <label class="padwp-checkbox">
                                    <input type="checkbox" name="padwp_settings[delete_on_uninstall]" value="1" <?php checked((int) $settings['delete_on_uninstall'], 1); ?> />
                                    <span><?php esc_html_e('Eliminar todas las tablas SQL y opciones al desinstalar el plugin', 'pickadate-wp'); ?></span>
                                </label>
                                <p class="description"><?php esc_html_e('Déjalo desactivado si planeas reinstalar o actualizar manualmente sin perder tus reservas.', 'pickadate-wp'); ?></p>
                            </div>
                        </div>

                        <div class="padwp-submit-bar">
                            <button type="submit" class="button button-primary button-large">
                                <?php esc_html_e('Guardar Configuración', 'pickadate-wp'); ?>
                            </button>
                        </div>
                    </section>
                </form>

                <aside class="padwp-settings-sidebar">
                    <section class="padwp-card">
                        <div class="padwp-card-header">
                            <h2><?php esc_html_e('Vista Previa en Vivo', 'pickadate-wp'); ?></h2>
                            <span class="padwp-pill padwp-pill-info"><?php esc_html_e('Live Preview', 'pickadate-wp'); ?></span>
                        </div>
                        <p class="padwp-muted">
                            <?php esc_html_e('Cambia el tema, color de acento, bordes o formatos y observa el calendario actualizarse al instante.', 'pickadate-wp'); ?>
                        </p>
                        <div id="padwp-live-preview" style="display:flex;justify-content:center;"></div>
                    </section>

                    <section class="padwp-card">
                        <div class="padwp-card-header">
                            <h2><?php esc_html_e('Actualizaciones', 'pickadate-wp'); ?></h2>
                            <span class="padwp-pill <?php echo $has_update ? 'padwp-pill-info' : 'padwp-pill-success'; ?>">
                                <?php echo $has_update ? esc_html__('Actualización disponible', 'pickadate-wp') : esc_html__('Al día', 'pickadate-wp'); ?>
                            </span>
                        </div>

                        <table class="padwp-status-table">
                            <tbody>
                                <tr>
                                    <td><?php esc_html_e('Versión instalada', 'pickadate-wp'); ?></td>
                                    <td><code>v<?php echo esc_html(PADWP_VERSION); ?></code></td>
                                </tr>
                                <tr>
                                    <td><?php esc_html_e('Última en GitHub', 'pickadate-wp'); ?></td>
                                    <td>
                                        <code>
                                            <?php
                                            echo is_array($remote_info) && !empty($remote_info['version'])
                                                ? esc_html('v' . $remote_info['version'])
                                                : esc_html__('Sin comprobar', 'pickadate-wp');
                                            ?>
                                        </code>
                                    </td>
                                </tr>
                                <tr>
                                    <td><?php esc_html_e('Última revisión', 'pickadate-wp'); ?></td>
                                    <td>
                                        <?php
                                        if ($last_checked) {
                                            echo esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $last_checked));
                                        } else {
                                            esc_html_e('Nunca', 'pickadate-wp');
                                        }
                                        ?>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <div class="padwp-actions-stack">
                            <a href="<?php echo esc_url($check_update_url); ?>" class="button button-secondary">
                                <?php esc_html_e('Buscar actualizaciones', 'pickadate-wp'); ?>
                            </a>
                            <?php if ($has_update) : ?>
                                <a href="<?php echo esc_url(admin_url('plugins.php')); ?>" class="button button-primary">
                                    <?php esc_html_e('Actualizar ahora en Plugins', 'pickadate-wp'); ?>
                                </a>
                            <?php endif; ?>
                        </div>

                        <?php if (is_array($remote_info) && !empty($remote_info['changelog'])) : ?>
                            <div class="padwp-changelog">
                                <h3><?php esc_html_e('Historial de cambios', 'pickadate-wp'); ?></h3>
                                <div class="padwp-changelog-body">
                                    <?php echo wp_kses_post($remote_info['changelog']); ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </section>

                    <section class="padwp-card padwp-support-card">
                        <h2><?php esc_html_e('Soporte Técnico Directo', 'pickadate-wp'); ?></h2>
                        <p class="padwp-muted">
                            <?php esc_html_e('¿Necesitas ayuda con la integración en tu formulario, configuración de horarios o soporte prioritario?', 'pickadate-wp'); ?>
                        </p>
                        <p class="padwp-support-meta">
                            <strong><?php esc_html_e('Autor:', 'pickadate-wp'); ?></strong> Abel Daza<br />
                            <strong><?php esc_html_e('WhatsApp:', 'pickadate-wp'); ?></strong> <?php echo esc_html(PADWP_SUPPORT_WHATSAPP); ?>
                        </p>
                        <a class="padwp-btn padwp-btn-whatsapp padwp-btn-block" href="<?php echo esc_url(PADWP_SUPPORT_WHATSAPP_URL); ?>" target="_blank" rel="noopener noreferrer">
                            <?php esc_html_e('Escribir por WhatsApp', 'pickadate-wp'); ?>
                        </a>
                    </section>
                </aside>
            </div>
        </div>
        <script>
        (function() {
            function renderLivePreview() {
                var container = document.getElementById('padwp-live-preview');
                if (!container || !window.PickAdateWP) return;
                window.PickAdateWP.createPreview(container, {
                    locale: <?php echo wp_json_encode(get_locale()); ?>,
                    theme_mode: document.getElementById('padwp_theme_mode').value,
                    accent_color: document.getElementById('padwp_accent_color').value,
                    border_radius: document.getElementById('padwp_border_radius').value,
                    date_format: document.getElementById('padwp_date_format').value,
                    time_format: document.getElementById('padwp_time_format').value,
                    first_day_of_week: document.getElementById('padwp_first_day').value,
                    default_timezone: document.getElementById('padwp_default_timezone').value
                });
            }
            document.addEventListener('DOMContentLoaded', function() {
                renderLivePreview();
                ['padwp_theme_mode','padwp_accent_color','padwp_border_radius','padwp_date_format','padwp_time_format','padwp_first_day','padwp_default_timezone'].forEach(function(id) {
                    var el = document.getElementById(id);
                    if (el) {
                        el.addEventListener('change', renderLivePreview);
                        el.addEventListener('input', renderLivePreview);
                    }
                });
            });
        })();
        </script>
        <?php
    }
}
