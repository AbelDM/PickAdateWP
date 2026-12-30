<?php
/**
 * Native GitHub Plugin Updater via info.json.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP;

defined('ABSPATH') || exit;

/**
 * Class Updater
 */
final class Updater {

    /**
     * Transient key for cached remote info.json payload.
     */
    public const CACHE_KEY = 'padwp_github_update_info';

    /**
     * Transient key for last check timestamp.
     */
    public const CHECKED_AT_KEY = 'padwp_github_update_checked_at';

    /**
     * Cache TTL in seconds (12 hours).
     */
    public const CACHE_TTL = 43200;

    /**
     * Default GitHub raw info.json URL.
     */
    private const DEFAULT_INFO_URL = 'https://raw.githubusercontent.com/AbelDM/wp-plugins-updates/main/pickadate-wp/info.json';

    /**
     * Plugin slug.
     */
    private const SLUG = 'pickadate-wp';

    /**
     * Registers WordPress hooks for updates and manual check action.
     *
     * @return void
     */
    public function init(): void {
        add_filter('pre_set_site_transient_update_plugins', array($this, 'inject_update'));
        add_filter('plugins_api', array($this, 'plugin_info'), 20, 3);
        add_action('upgrader_process_complete', array($this, 'purge_after_upgrade'), 10, 2);
        add_filter('plugin_action_links_' . PADWP_PLUGIN_BASENAME, array($this, 'add_plugin_action_links'));
        add_action('admin_post_padwp_check_updates', array($this, 'handle_manual_check'));
        add_action('admin_notices', array($this, 'render_update_notice'));
    }

    /**
     * Resolves the effective info.json URL using constant, settings, and filter.
     *
     * Priority:
     * 1. Constant PADWP_UPDATE_INFO_URL (if defined and non-empty)
     * 2. Saved setting update_info_url (if non-empty)
     * 3. Default GitHub raw URL
     * All passed through the `padwp_update_info_url` filter.
     *
     * @return string
     */
    public function get_info_url(): string {
        $url = self::DEFAULT_INFO_URL;

        if (defined('PADWP_UPDATE_INFO_URL') && is_string(PADWP_UPDATE_INFO_URL) && '' !== trim(PADWP_UPDATE_INFO_URL)) {
            $url = trim(PADWP_UPDATE_INFO_URL);
        } else {
            $settings = Plugin::get_settings();
            if (!empty($settings['update_info_url']) && is_string($settings['update_info_url'])) {
                $url = trim($settings['update_info_url']);
            }
        }

        $filtered = apply_filters('padwp_update_info_url', $url);

        return is_string($filtered) ? esc_url_raw($filtered) : '';
    }

    /**
     * Returns whether the info.json URL is locked via PHP constant.
     *
     * @return bool
     */
    public function is_url_locked_by_constant(): bool {
        return defined('PADWP_UPDATE_INFO_URL') && is_string(PADWP_UPDATE_INFO_URL) && '' !== trim(PADWP_UPDATE_INFO_URL);
    }

    /**
     * Fetches remote update metadata from info.json with 12-hour transient cache.
     *
     * @param bool $force_refresh Whether to bypass the cached transient.
     * @return array<string, mixed>|null
     */
    public function get_remote_info(bool $force_refresh = false): ?array {
        if (!$force_refresh) {
            $cached = get_transient(self::CACHE_KEY);
            if (is_array($cached) && !empty($cached['version'])) {
                return $cached;
            }
            if ('error' === $cached) {
                return null;
            }
        }

        $url = $this->get_info_url();
        if ('' === $url || !preg_match('#^https?://#i', $url)) {
            return null;
        }

        $response = wp_safe_remote_get(
            $url,
            array(
                'timeout'     => 10,
                'redirection' => 3,
                'headers'     => array(
                    'Accept'     => 'application/json',
                    'User-Agent' => 'PickAdateWP/' . PADWP_VERSION . '; ' . home_url('/'),
                ),
            )
        );

        set_transient(self::CHECKED_AT_KEY, time(), self::CACHE_TTL);

        if (is_wp_error($response)) {
            set_transient(self::CACHE_KEY, 'error', HOUR_IN_SECONDS);
            return null;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if (200 !== $code || '' === $body) {
            set_transient(self::CACHE_KEY, 'error', HOUR_IN_SECONDS);
            return null;
        }

        $data = json_decode($body, true);
        if (!is_array($data) || empty($data['version']) || !is_string($data['version'])) {
            set_transient(self::CACHE_KEY, 'error', HOUR_IN_SECONDS);
            return null;
        }

        $sanitized = $this->sanitize_remote_info($data);
        set_transient(self::CACHE_KEY, $sanitized, self::CACHE_TTL);

        return $sanitized;
    }

    /**
     * Sanitizes the decoded info.json payload.
     *
     * @param array<string, mixed> $data Raw JSON array.
     * @return array<string, mixed>
     */
    private function sanitize_remote_info(array $data): array {
        $sections = array();
        if (!empty($data['sections']) && is_array($data['sections'])) {
            foreach ($data['sections'] as $key => $value) {
                if (is_string($key) && is_string($value)) {
                    $sections[sanitize_key($key)] = wp_kses_post($value);
                }
            }
        }

        return array(
            'name'          => isset($data['name']) ? sanitize_text_field((string) $data['name']) : 'PickAdateWP',
            'slug'          => self::SLUG,
            'version'       => sanitize_text_field((string) $data['version']),
            'author'        => isset($data['author']) ? wp_kses_post((string) $data['author']) : 'Abel Daza',
            'homepage'      => isset($data['homepage']) ? esc_url_raw((string) $data['homepage']) : 'https://github.com/AbelDM/PickAdateWP',
            'download_url'  => isset($data['download_url']) ? esc_url_raw((string) $data['download_url']) : '',
            'requires'      => isset($data['requires']) ? sanitize_text_field((string) $data['requires']) : '6.0',
            'tested'        => isset($data['tested']) ? sanitize_text_field((string) $data['tested']) : '6.7',
            'requires_php'  => isset($data['requires_php']) ? sanitize_text_field((string) $data['requires_php']) : '7.4',
            'last_updated'  => isset($data['last_updated']) ? sanitize_text_field((string) $data['last_updated']) : '',
            'sections'      => $sections,
            'changelog'     => isset($data['changelog']) && is_string($data['changelog'])
                ? wp_kses_post($data['changelog'])
                : ($sections['changelog'] ?? ''),
        );
    }

    /**
     * Checks if a newer version is available compared to PADWP_VERSION.
     *
     * @param array<string, mixed>|null $remote Remote info array.
     * @return bool
     */
    public function has_update(?array $remote = null): bool {
        $info = $remote ?? $this->get_remote_info(false);
        if (!is_array($info) || empty($info['version'])) {
            return false;
        }

        return version_compare(PADWP_VERSION, (string) $info['version'], '<');
    }

    /**
     * Injects update information into WordPress update_plugins transient.
     *
     * @param object $transient WordPress update transient.
     * @return object
     */
    public function inject_update($transient) {
        if (!is_object($transient) || empty($transient->checked)) {
            return $transient;
        }

        $remote = $this->get_remote_info(false);
        if (!is_array($remote) || empty($remote['download_url'])) {
            return $transient;
        }

        $wp_ok  = version_compare(get_bloginfo('version'), (string) $remote['requires'], '>=');
        $php_ok = version_compare(PHP_VERSION, (string) $remote['requires_php'], '>=');

        if ($this->has_update($remote) && $wp_ok && $php_ok) {
            $item               = new \stdClass();
            $item->slug         = self::SLUG;
            $item->plugin       = PADWP_PLUGIN_BASENAME;
            $item->new_version  = $remote['version'];
            $item->url          = $remote['homepage'];
            $item->package      = $remote['download_url'];
            $item->tested       = $remote['tested'];
            $item->requires     = $remote['requires'];
            $item->requires_php = $remote['requires_php'];

            $transient->response[PADWP_PLUGIN_BASENAME] = $item;
        } else {
            $item              = new \stdClass();
            $item->slug        = self::SLUG;
            $item->plugin      = PADWP_PLUGIN_BASENAME;
            $item->new_version = PADWP_VERSION;
            $item->url         = $remote['homepage'];
            $item->package     = '';

            $transient->no_update[PADWP_PLUGIN_BASENAME] = $item;
        }

        return $transient;
    }

    /**
     * Supplies plugin modal details (including changelog) in WP Plugins screen.
     *
     * @param false|object|array<string, mixed> $result Existing result.
     * @param string                            $action API action.
     * @param object                            $args   Request args.
     * @return false|object|array<string, mixed>
     */
    public function plugin_info($result, string $action, $args) {
        if ('plugin_information' !== $action || !is_object($args) || empty($args->slug) || self::SLUG !== $args->slug) {
            return $result;
        }

        $remote = $this->get_remote_info(false);
        if (!is_array($remote)) {
            return $result;
        }

        $info                = new \stdClass();
        $info->name          = $remote['name'];
        $info->slug          = self::SLUG;
        $info->version       = $remote['version'];
        $info->author        = $remote['author'];
        $info->homepage      = $remote['homepage'];
        $info->requires      = $remote['requires'];
        $info->tested        = $remote['tested'];
        $info->requires_php  = $remote['requires_php'];
        $info->last_updated  = $remote['last_updated'];
        $info->download_link = $remote['download_url'];
        $info->sections      = !empty($remote['sections'])
            ? $remote['sections']
            : array(
                'description' => __('Selector de fechas, horas y motor avanzado de reservas para WordPress.', 'pickadate-wp'),
                'changelog'   => $remote['changelog'],
            );

        return $info;
    }

    /**
     * Clears cached update metadata after an upgrade finishes.
     *
     * @param \WP_Upgrader         $upgrader Upgrader instance.
     * @param array<string, mixed> $options  Upgrade options.
     * @return void
     */
    public function purge_after_upgrade($upgrader, array $options): void {
        if (
            isset($options['action'], $options['type'])
            && 'update' === $options['action']
            && 'plugin' === $options['type']
        ) {
            delete_transient(self::CACHE_KEY);
        }
    }

    /**
     * Adds Settings and "Buscar actualizaciones" links in the Plugins list table.
     *
     * @param array<int, string> $links Existing action links.
     * @return array<int, string>
     */
    public function add_plugin_action_links(array $links): array {
        if (!current_user_can('manage_options')) {
            return $links;
        }

        $settings_url = admin_url('admin.php?page=padwp-settings');
        $check_url    = $this->get_manual_check_url(admin_url('plugins.php'));

        $custom = array(
            sprintf(
                '<a href="%s">%s</a>',
                esc_url($settings_url),
                esc_html__('Configuración', 'pickadate-wp')
            ),
            sprintf(
                '<a href="%s">%s</a>',
                esc_url($check_url),
                esc_html__('Buscar actualizaciones', 'pickadate-wp')
            ),
        );

        return array_merge($custom, $links);
    }

    /**
     * Builds the nonce-protected URL to trigger a manual update check.
     *
     * @param string $redirect_to Target redirect URL after checking.
     * @return string
     */
    public function get_manual_check_url(string $redirect_to = ''): string {
        $args = array(
            'action' => 'padwp_check_updates',
        );

        if ('' !== $redirect_to) {
            $args['redirect_to'] = $redirect_to;
        }

        return wp_nonce_url(add_query_arg($args, admin_url('admin-post.php')), 'padwp_check_updates');
    }

    /**
     * Handles the manual "Buscar actualizaciones" button click.
     *
     * @return void
     */
    public function handle_manual_check(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para buscar actualizaciones.', 'pickadate-wp'), 403);
        }

        check_admin_referer('padwp_check_updates');

        delete_transient(self::CACHE_KEY);
        delete_site_transient('update_plugins');

        $remote = $this->get_remote_info(true);

        if (null === $remote) {
            $status = 'error';
        } elseif ($this->has_update($remote)) {
            $status = 'available';
        } else {
            $status = 'uptodate';
        }

        $redirect = isset($_GET['redirect_to']) ? wp_validate_redirect(esc_url_raw(wp_unslash((string) $_GET['redirect_to'])), admin_url('admin.php?page=padwp-settings')) : admin_url('admin.php?page=padwp-settings');
        $redirect = add_query_arg(
            array(
                'padwp_update_status' => $status,
                'padwp_remote_ver'    => is_array($remote) ? $remote['version'] : '',
            ),
            $redirect
        );

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * Displays admin notices after a manual update check.
     *
     * @return void
     */
    public function render_update_notice(): void {
        if (!current_user_can('manage_options') || !isset($_GET['padwp_update_status'])) {
            return;
        }

        $status     = sanitize_key(wp_unslash((string) $_GET['padwp_update_status']));
        $remote_ver = isset($_GET['padwp_remote_ver']) ? sanitize_text_field(wp_unslash((string) $_GET['padwp_remote_ver'])) : '';

        if ('available' === $status) {
            $plugins_url = admin_url('plugins.php');
            printf(
                '<div class="notice notice-info is-dismissible"><p><strong>PickAdateWP:</strong> %s <a href="%s">%s</a></p></div>',
                esc_html(
                    sprintf(
                        /* translators: %s: new plugin version */
                        __('Hay una nueva versión disponible (%s).', 'pickadate-wp'),
                        $remote_ver
                    )
                ),
                esc_url($plugins_url),
                esc_html__('Actualizar en un clic desde Plugins →', 'pickadate-wp')
            );
        } elseif ('uptodate' === $status) {
            printf(
                '<div class="notice notice-success is-dismissible"><p><strong>PickAdateWP:</strong> %s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: %s: current plugin version */
                        __('Ya tienes la última versión instalada (v%s).', 'pickadate-wp'),
                        PADWP_VERSION
                    )
                )
            );
        } elseif ('error' === $status) {
            printf(
                '<div class="notice notice-warning is-dismissible"><p><strong>PickAdateWP:</strong> %s</p></div>',
                esc_html__('No se pudo consultar el archivo info.json en GitHub. Verifica la URL configurada o la conexión del servidor.', 'pickadate-wp')
            );
        }
    }

    /**
     * Returns the last checked Unix timestamp, if available.
     *
     * @return int|null
     */
    public function get_last_checked(): ?int {
        $ts = get_transient(self::CHECKED_AT_KEY);
        return is_numeric($ts) ? (int) $ts : null;
    }
}
