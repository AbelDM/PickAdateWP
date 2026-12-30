<?php
/**
 * Visual Field Connector — Point-and-click form field binding from the WP Admin Bar.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Frontend;

use PickAdateWP\Api\Rest_Controller;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Installer;

defined('ABSPATH') || exit;

/**
 * Class Visual_Connector
 */
final class Visual_Connector {

    /**
     * Registers admin bar and frontend connector asset hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_bar_menu', array($this, 'add_admin_bar_node'), 95);
        add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_connector'));
    }

    /**
     * Checks whether the current user is allowed to use the Visual Field Connector.
     *
     * @return bool
     */
    private function can_connect(): bool {
        return is_user_logged_in() && (current_user_can('manage_options') || current_user_can(Installer::CAPABILITY));
    }

    /**
     * Adds "Conectar Campos de Fecha" button to the WordPress Admin Bar on frontend pages.
     *
     * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
     * @return void
     */
    public function add_admin_bar_node(\WP_Admin_Bar $wp_admin_bar): void {
        if (is_admin() || !$this->can_connect()) {
            return;
        }

        $is_active = isset($_GET['padwp_connect']) && '1' === $_GET['padwp_connect'];
        $url       = $is_active
            ? remove_query_arg('padwp_connect')
            : add_query_arg('padwp_connect', '1');

        $wp_admin_bar->add_node(
            array(
                'id'    => 'padwp-visual-connector',
                'title' => $is_active
                    ? esc_html__('✕ Salir de Conectar Campos (PickAdateWP)', 'pickadate-wp')
                    : esc_html__('📅 Conectar Campos de Fecha', 'pickadate-wp'),
                'href'  => esc_url($url),
            )
        );
    }

    /**
     * Enqueues the Visual Field Connector overlay when ?padwp_connect=1 is active.
     *
     * @return void
     */
    public function maybe_enqueue_connector(): void {
        if (is_admin() || !$this->can_connect()) {
            return;
        }

        if (!isset($_GET['padwp_connect']) || '1' !== $_GET['padwp_connect']) {
            return;
        }

        wp_enqueue_script(
            'padwp-connector',
            PADWP_PLUGIN_URL . 'assets/js/padwp-connector.js',
            array(),
            PADWP_VERSION,
            true
        );

        $resources = Resource_Repository::get_all(false);
        $list      = array();
        foreach ($resources as $res) {
            $list[] = array(
                'id'           => (int) $res['id'],
                'name'         => (string) $res['name'],
                'booking_type' => (string) $res['booking_type'],
                'css_selector' => (string) $res['css_selector'],
            );
        }

        $payload = array(
            'rest_url'      => esc_url_raw(rest_url(Rest_Controller::NAMESPACE . '/visual-connect')),
            'nonce'         => wp_create_nonce('wp_rest'),
            'resources'     => $list,
            'resources_url' => esc_url_raw(admin_url('admin.php?page=padwp-resources')),
        );

        wp_add_inline_script(
            'padwp-connector',
            'window.PadWPConnector = ' . wp_json_encode($payload) . ';',
            'before'
        );
    }
}
