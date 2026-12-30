<?php
/**
 * Admin Menu and Base Screens Controller.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Frontend\Booking_Manager;
use PickAdateWP\Installer;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Admin_Menu
 */
final class Admin_Menu {

    /**
     * Settings page controller.
     *
     * @var Settings_Page
     */
    private $settings_page;

    /**
     * Resources page controller.
     *
     * @var Resources_Page
     */
    private $resources_page;

    /**
     * Bookings page controller.
     *
     * @var Bookings_Page
     */
    private $bookings_page;

    /**
     * Overrides page controller.
     *
     * @var Overrides_Page
     */
    private $overrides_page;

    /**
     * Integrations page controller.
     *
     * @var Integrations_Page
     */
    private $integrations_page;

    /**
     * Constructor.
     *
     * @param Settings_Page     $settings_page     Settings page controller.
     * @param Resources_Page    $resources_page    Resources page controller.
     * @param Bookings_Page     $bookings_page     Bookings page controller.
     * @param Overrides_Page    $overrides_page    Overrides page controller.
     * @param Integrations_Page $integrations_page Integrations page controller.
     */
    public function __construct(
        Settings_Page $settings_page,
        Resources_Page $resources_page,
        Bookings_Page $bookings_page,
        Overrides_Page $overrides_page,
        Integrations_Page $integrations_page
    ) {
        $this->settings_page     = $settings_page;
        $this->resources_page    = $resources_page;
        $this->bookings_page     = $bookings_page;
        $this->overrides_page    = $overrides_page;
        $this->integrations_page = $integrations_page;
    }

    /**
     * Registers WordPress admin hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_menu', array($this, 'register_menus'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_assets'));
    }

    /**
     * Registers the top-level PickAdateWP menu (position 56) and submenus.
     *
     * @return void
     */
    public function register_menus(): void {
        $capability = current_user_can('manage_options') ? 'manage_options' : Installer::CAPABILITY;

        add_menu_page(
            __('PickAdateWP', 'pickadate-wp'),
            __('PickAdateWP', 'pickadate-wp'),
            $capability,
            'padwp-dashboard',
            array($this, 'render_dashboard_page'),
            Plugin::get_menu_icon_svg(),
            56
        );

        add_submenu_page(
            'padwp-dashboard',
            __('Panel de Control — PickAdateWP', 'pickadate-wp'),
            __('Panel de Control', 'pickadate-wp'),
            $capability,
            'padwp-dashboard',
            array($this, 'render_dashboard_page')
        );

        add_submenu_page(
            'padwp-dashboard',
            __('Recursos — PickAdateWP', 'pickadate-wp'),
            __('Recursos', 'pickadate-wp'),
            $capability,
            'padwp-resources',
            array($this->resources_page, 'render')
        );

        add_submenu_page(
            'padwp-dashboard',
            __('Reservas — PickAdateWP', 'pickadate-wp'),
            __('Reservas', 'pickadate-wp'),
            $capability,
            'padwp-bookings',
            array($this->bookings_page, 'render')
        );

        add_submenu_page(
            'padwp-dashboard',
            __('Excepciones de Fecha — PickAdateWP', 'pickadate-wp'),
            __('Excepciones', 'pickadate-wp'),
            $capability,
            'padwp-overrides',
            array($this->overrides_page, 'render')
        );

        add_submenu_page(
            'padwp-dashboard',
            __('Integraciones — PickAdateWP', 'pickadate-wp'),
            __('Integraciones', 'pickadate-wp'),
            'manage_options',
            'padwp-integrations',
            array($this->integrations_page, 'render')
        );

        add_submenu_page(
            'padwp-dashboard',
            __('Configuración — PickAdateWP', 'pickadate-wp'),
            __('Configuración', 'pickadate-wp'),
            'manage_options',
            'padwp-settings',
            array($this->settings_page, 'render')
        );
    }

    /**
     * Enqueues admin stylesheet exclusively on PickAdateWP screens.
     *
     * @param string $hook_suffix Current admin page hook suffix.
     * @return void
     */
    public function enqueue_assets(string $hook_suffix): void {
        if (false === strpos($hook_suffix, 'padwp-')) {
            return;
        }

        wp_enqueue_style(
            'padwp-admin',
            PADWP_PLUGIN_URL . 'assets/css/admin.css',
            array(),
            PADWP_VERSION
        );

        if (false !== strpos($hook_suffix, 'padwp-settings')) {
            wp_enqueue_style(
                'padwp-picker',
                PADWP_PLUGIN_URL . 'assets/css/padwp-picker.css',
                array(),
                PADWP_VERSION
            );
            wp_enqueue_script(
                'padwp-picker',
                PADWP_PLUGIN_URL . 'assets/js/padwp-picker.js',
                array(),
                PADWP_VERSION,
                true
            );
        }
    }

    /**
     * Renders the shared top header for PickAdateWP admin pages.
     *
     * @param string $active_slug Active submenu slug.
     * @param string $title       Page heading.
     * @param string $subtitle    Short description.
     * @return void
     */
    public static function render_header(string $active_slug, string $title, string $subtitle): void {
        $nav_items = array(
            'padwp-dashboard'    => __('Panel de Control', 'pickadate-wp'),
            'padwp-resources'    => __('Recursos', 'pickadate-wp'),
            'padwp-bookings'     => __('Reservas', 'pickadate-wp'),
            'padwp-overrides'    => __('Excepciones', 'pickadate-wp'),
            'padwp-integrations' => __('Integraciones', 'pickadate-wp'),
            'padwp-settings'     => __('Configuración', 'pickadate-wp'),
        );
        ?>
        <div class="padwp-header">
            <div class="padwp-header-top">
                <div class="padwp-brand">
                    <span class="padwp-brand-icon" aria-hidden="true">
                        <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="4" width="18" height="17" rx="3"></rect>
                            <line x1="8" y1="2" x2="8" y2="6"></line>
                            <line x1="16" y1="2" x2="16" y2="6"></line>
                            <line x1="3" y1="9.5" x2="21" y2="9.5"></line>
                            <polyline points="9 15 11.2 17.2 15.5 12.8"></polyline>
                        </svg>
                    </span>
                    <div>
                        <div class="padwp-brand-title">
                            <strong>PickAdateWP</strong>
                            <span class="padwp-badge">v<?php echo esc_html(PADWP_VERSION); ?></span>
                        </div>
                        <p class="padwp-brand-subtitle"><?php echo esc_html($subtitle); ?></p>
                    </div>
                </div>
                <div class="padwp-header-actions">
                    <a class="padwp-btn padwp-btn-whatsapp" href="<?php echo esc_url(PADWP_SUPPORT_WHATSAPP_URL); ?>" target="_blank" rel="noopener noreferrer">
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: %s: WhatsApp phone number */
                                __('Soporte WhatsApp (%s)', 'pickadate-wp'),
                                PADWP_SUPPORT_WHATSAPP
                            )
                        );
                        ?>
                    </a>
                </div>
            </div>
            <nav class="padwp-tabs" aria-label="<?php esc_attr_e('Navegación de PickAdateWP', 'pickadate-wp'); ?>">
                <?php foreach ($nav_items as $slug => $label) : ?>
                    <?php
                    if ('padwp-settings' === $slug && !current_user_can('manage_options')) {
                        continue;
                    }
                    $is_active = ($slug === $active_slug);
                    ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=' . $slug)); ?>" class="padwp-tab<?php echo $is_active ? ' is-active' : ''; ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>
        </div>
        <h1 class="screen-reader-text"><?php echo esc_html($title); ?></h1>
        <?php
    }

    /**
     * Renders the Dashboard / System Overview screen.
     *
     * @return void
     */
    public function render_dashboard_page(): void {
        if (!current_user_can('manage_options') && !current_user_can(Installer::CAPABILITY)) {
            wp_die(esc_html__('No tienes permisos para acceder a esta página.', 'pickadate-wp'), 403);
        }

        $tables         = Installer::verify_tables();
        $all_ok         = !in_array(false, $tables, true);
        $settings       = Plugin::get_settings();
        $resource_count = Resource_Repository::count();
        $booking_counts = Booking_Repository::count_by_status();
        $analytics      = $this->get_lightweight_analytics();
        ?>
        <div class="wrap padwp-wrap">
            <?php
            self::render_header(
                'padwp-dashboard',
                __('Panel de Control', 'pickadate-wp'),
                __('Motor de disponibilidad, reservas y selector de fechas profesional para WordPress.', 'pickadate-wp')
            );
            ?>

            <div class="padwp-stats-strip">
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Recursos Activos', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $resource_count); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Reservas Confirmadas', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $booking_counts['confirmed']); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Pendientes', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $booking_counts['pending']); ?></strong>
                </div>
                <div class="padwp-stat-box">
                    <span class="padwp-stat-label"><?php esc_html_e('Canceladas', 'pickadate-wp'); ?></span>
                    <strong class="padwp-stat-value"><?php echo esc_html((string) $booking_counts['cancelled']); ?></strong>
                </div>
            </div>

            <div class="padwp-grid padwp-grid-2">
                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Estado del Sistema y Base de Datos', 'pickadate-wp'); ?></h2>
                        <span class="padwp-pill <?php echo $all_ok ? 'padwp-pill-success' : 'padwp-pill-warning'; ?>">
                            <?php echo $all_ok ? esc_html__('Operativo', 'pickadate-wp') : esc_html__('Requiere revisión', 'pickadate-wp'); ?>
                        </span>
                    </div>
                    <p class="padwp-muted">
                        <?php esc_html_e('Verificación en tiempo real del entorno PHP, WordPress y las 5 tablas SQL personalizadas creadas con dbDelta().', 'pickadate-wp'); ?>
                    </p>
                    <table class="padwp-status-table">
                        <tbody>
                            <tr>
                                <td><?php esc_html_e('Versión de PHP', 'pickadate-wp'); ?></td>
                                <td><code><?php echo esc_html(PHP_VERSION); ?></code></td>
                            </tr>
                            <tr>
                                <td><?php esc_html_e('Versión de WordPress', 'pickadate-wp'); ?></td>
                                <td><code><?php echo esc_html(get_bloginfo('version')); ?></code></td>
                            </tr>
                            <tr>
                                <td><?php esc_html_e('Versión de Esquema BD', 'pickadate-wp'); ?></td>
                                <td><code><?php echo esc_html((string) get_option('padwp_db_version', PADWP_DB_VERSION)); ?></code></td>
                            </tr>
                            <tr>
                                <td><?php esc_html_e('Zona horaria predeterminada', 'pickadate-wp'); ?></td>
                                <td><code><?php echo esc_html((string) $settings['default_timezone']); ?></code></td>
                            </tr>
                            <?php foreach ($tables as $key => $exists) : ?>
                                <tr>
                                    <td><?php echo esc_html('Tabla padwp_' . $key); ?></td>
                                    <td>
                                        <span class="padwp-pill <?php echo $exists ? 'padwp-pill-success' : 'padwp-pill-danger'; ?>">
                                            <?php echo $exists ? esc_html__('Activa', 'pickadate-wp') : esc_html__('Faltante', 'pickadate-wp'); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </section>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Inicio Rápido y Soporte', 'pickadate-wp'); ?></h2>
                        <span class="padwp-pill padwp-pill-success"><?php esc_html_e('Motor Activo', 'pickadate-wp'); ?></span>
                    </div>
                    <p class="padwp-muted">
                        <?php esc_html_e('PickAdateWP inicia completamente limpio (sin recursos ni reservas ficticias). Crea un recurso o aplica una plantilla rápida bajo demanda.', 'pickadate-wp'); ?>
                    </p>
                    <ul class="padwp-checklist">
                        <li><strong><?php esc_html_e('Bloqueo Atómico + Soft Lock:', 'pickadate-wp'); ?></strong> <?php esc_html_e('Transacciones MySQL FOR UPDATE y retenciones temporales.', 'pickadate-wp'); ?></li>
                        <li><strong><?php esc_html_e('6 Tipos de Reserva + Presets:', 'pickadate-wp'); ?></strong> <?php esc_html_e('Franjas fijas, por días, rango flexible, sesiones, días completos y modo simple.', 'pickadate-wp'); ?></li>
                        <li><strong><?php esc_html_e('Excepciones y Turnos Múltiples:', 'pickadate-wp'); ?></strong> <?php esc_html_e('Horarios por día, buffers, aviso mínimo y feriados.', 'pickadate-wp'); ?></li>
                    </ul>
                    <div class="padwp-actions-row">
                        <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=padwp-resources')); ?>">
                            <?php esc_html_e('Gestionar Recursos', 'pickadate-wp'); ?>
                        </a>
                        <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=padwp-bookings')); ?>">
                            <?php esc_html_e('Ver Reservas', 'pickadate-wp'); ?>
                        </a>
                    </div>
                    <p class="padwp-author-note">
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: 1: Author name, 2: WhatsApp number */
                                __('Desarrollado por %1$s · Soporte directo WhatsApp: %2$s', 'pickadate-wp'),
                                'Abel Daza',
                                PADWP_SUPPORT_WHATSAPP
                            )
                        );
                        ?>
                    </p>
                </section>
            </div>

            <!-- Lightweight Analytics Dashboard -->
            <div class="padwp-grid padwp-grid-2">
                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Ocupación por Recurso y Horarios Pico', 'pickadate-wp'); ?></h2>
                        <span class="padwp-pill padwp-pill-info"><?php esc_html_e('SQL Agregado', 'pickadate-wp'); ?></span>
                    </div>
                    <?php if (empty($analytics['by_resource'])) : ?>
                        <p class="padwp-muted"><?php esc_html_e('Aún no hay reservas registradas para calcular métricas de ocupación.', 'pickadate-wp'); ?></p>
                    <?php else : ?>
                        <table class="padwp-status-table">
                            <tbody>
                                <?php foreach ($analytics['by_resource'] as $row) : ?>
                                    <tr>
                                        <td><?php echo esc_html((string) $row['name']); ?></td>
                                        <td><strong><?php echo esc_html((string) $row['total']); ?></strong> <?php esc_html_e('reservas', 'pickadate-wp'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>

                    <?php if (!empty($analytics['peak_hours'])) : ?>
                        <h3 style="margin:16px 0 6px;font-size:13px;"><?php esc_html_e('Top 5 Horarios Pico', 'pickadate-wp'); ?></h3>
                        <table class="padwp-status-table">
                            <tbody>
                                <?php foreach ($analytics['peak_hours'] as $hr) : ?>
                                    <tr>
                                        <td><code><?php echo esc_html(sprintf('%02d:00', (int) $hr['hr'])); ?></code></td>
                                        <td><?php echo esc_html((string) $hr['total']); ?> <?php esc_html_e('reservas', 'pickadate-wp'); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>

                <section class="padwp-card">
                    <div class="padwp-card-header">
                        <h2><?php esc_html_e('Próximos Eventos', 'pickadate-wp'); ?></h2>
                    </div>
                    <?php if (empty($analytics['upcoming'])) : ?>
                        <p class="padwp-muted"><?php esc_html_e('No hay reservas próximas programadas.', 'pickadate-wp'); ?></p>
                    <?php else : ?>
                        <table class="padwp-status-table">
                            <tbody>
                                <?php foreach ($analytics['upcoming'] as $ev) : ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo esc_html((string) ($ev['resource_name'] ?: '#' . $ev['resource_id'])); ?></strong>
                                            <div class="padwp-subtext"><?php echo esc_html((string) $ev['start_datetime']); ?> · <?php echo esc_html((string) ($ev['customer_name'] ?: '—')); ?></div>
                                        </td>
                                        <td>
                                            <?php if (!empty($ev['manage_token'])) : ?>
                                                <a href="<?php echo esc_url(Booking_Manager::get_manage_url((string) $ev['manage_token'])); ?>" target="_blank" rel="noopener noreferrer">
                                                    <?php esc_html_e('Enlace cliente', 'pickadate-wp'); ?>
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </section>
            </div>
        </div>
        <?php
    }

    /**
     * Runs lightweight aggregated SQL queries for the Dashboard Analytics cards.
     *
     * @return array{by_resource:array<int, array<string, mixed>>, peak_hours:array<int, array<string, mixed>>, upcoming:array<int, array<string, mixed>>}
     */
    private function get_lightweight_analytics(): array {
        global $wpdb;
        $tables = Installer::get_table_names();
        $b      = $tables['bookings'];
        $r      = $tables['resources'];

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $by_resource = $wpdb->get_results(
            "SELECT r.name, COUNT(b.id) AS total
             FROM {$b} b
             INNER JOIN {$r} r ON r.id = b.resource_id
             WHERE b.status IN ('confirmed', 'pending')
             GROUP BY b.resource_id
             ORDER BY total DESC
             LIMIT 6",
            ARRAY_A
        );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $peak_hours = $wpdb->get_results(
            "SELECT HOUR(start_datetime) AS hr, COUNT(*) AS total
             FROM {$b}
             WHERE status IN ('confirmed', 'pending')
             GROUP BY HOUR(start_datetime)
             ORDER BY total DESC
             LIMIT 5",
            ARRAY_A
        );

        $now = current_time('mysql');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $upcoming = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT b.id, b.resource_id, b.start_datetime, b.customer_name, b.manage_token, r.name AS resource_name
                 FROM {$b} b
                 LEFT JOIN {$r} r ON r.id = b.resource_id
                 WHERE b.status IN ('confirmed', 'pending') AND b.start_datetime >= %s
                 ORDER BY b.start_datetime ASC
                 LIMIT 5",
                $now
            ),
            ARRAY_A
        );

        return array(
            'by_resource' => is_array($by_resource) ? $by_resource : array(),
            'peak_hours'  => is_array($peak_hours) ? $peak_hours : array(),
            'upcoming'    => is_array($upcoming) ? $upcoming : array(),
        );
    }

    /**
     * Renders placeholder for Phase 2 Resources module.
     *
     * @return void
     */
    public function render_resources_placeholder(): void {
        $this->render_module_placeholder(
            'padwp-resources',
            __('Recursos', 'pickadate-wp'),
            __('Gestión de salas, profesionales, vehículos, equipos, reglas de horario y 6 presets bajo demanda.', 'pickadate-wp'),
            __('Módulo planificado para la Fase 2 (Motor de Disponibilidad y Gestión Admin).', 'pickadate-wp')
        );
    }

    /**
     * Renders placeholder for Phase 2 Bookings module.
     *
     * @return void
     */
    public function render_bookings_placeholder(): void {
        $this->render_module_placeholder(
            'padwp-bookings',
            __('Reservas', 'pickadate-wp'),
            __('Panel CRUD de reservas con filtros por estado, recurso y fecha, aprobación, cancelación y bloqueos manuales.', 'pickadate-wp'),
            __('Módulo planificado para la Fase 2 (Motor de Disponibilidad y Gestión Admin).', 'pickadate-wp')
        );
    }

    /**
     * Renders placeholder for Phase 2 Date Overrides module.
     *
     * @return void
     */
    public function render_overrides_placeholder(): void {
        $this->render_module_placeholder(
            'padwp-overrides',
            __('Excepciones de Fecha', 'pickadate-wp'),
            __('Bloqueo de feriados, vacaciones, cierres o aperturas excepcionales con horarios especiales por recurso.', 'pickadate-wp'),
            __('Módulo planificado para la Fase 2 (Motor de Disponibilidad y Gestión Admin).', 'pickadate-wp')
        );
    }

    /**
     * Renders placeholder for Phase 4 Integrations module.
     *
     * @return void
     */
    public function render_integrations_placeholder(): void {
        $this->render_module_placeholder(
            'padwp-integrations',
            __('Integraciones PRO', 'pickadate-wp'),
            __('Sincronización iCal (.ics) bidireccional con protección SSRF, Webhooks HMAC-SHA256, WooCommerce e Import/Export CSV y JSON.', 'pickadate-wp'),
            __('Módulo planificado para la Fase 4 (Integraciones PRO y Empaquetado).', 'pickadate-wp')
        );
    }

    /**
     * Shared placeholder renderer for upcoming phase screens.
     *
     * @param string $slug     Submenu slug.
     * @param string $title    Screen title.
     * @param string $subtitle Screen subtitle.
     * @param string $message  Status note.
     * @return void
     */
    private function render_module_placeholder(string $slug, string $title, string $subtitle, string $message): void {
        if (!current_user_can('manage_options') && !current_user_can(Installer::CAPABILITY)) {
            wp_die(esc_html__('No tienes permisos para acceder a esta página.', 'pickadate-wp'), 403);
        }
        ?>
        <div class="wrap padwp-wrap">
            <?php self::render_header($slug, $title, $subtitle); ?>
            <div class="padwp-card padwp-empty-state">
                <h2><?php echo esc_html($title); ?></h2>
                <p class="padwp-muted"><?php echo esc_html($message); ?></p>
                <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=padwp-settings')); ?>">
                    <?php esc_html_e('Ir a Configuración General', 'pickadate-wp'); ?>
                </a>
            </div>
        </div>
        <?php
    }
}
