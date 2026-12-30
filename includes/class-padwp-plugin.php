<?php
/**
 * Main Plugin Bootstrapper.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP;

use PickAdateWP\Admin\Admin_Menu;
use PickAdateWP\Admin\Bookings_Page;
use PickAdateWP\Admin\Integrations_Page;
use PickAdateWP\Admin\Overrides_Page;
use PickAdateWP\Admin\Portability;
use PickAdateWP\Admin\Resources_Page;
use PickAdateWP\Admin\Settings_Page;
use PickAdateWP\Api\Rest_Controller;
use PickAdateWP\Engine\Availability_Engine;
use PickAdateWP\Frontend\Booking_Manager;
use PickAdateWP\Frontend\Frontend;
use PickAdateWP\Frontend\Visual_Connector;
use PickAdateWP\Integrations\Cf7_Integration;
use PickAdateWP\Integrations\Ical_Sync;
use PickAdateWP\Integrations\Webhooks;
use PickAdateWP\Integrations\WooCommerce;

defined('ABSPATH') || exit;

/**
 * Class Plugin
 */
final class Plugin {

    /**
     * Singleton instance.
     *
     * @var Plugin|null
     */
    private static $instance = null;

    /**
     * GitHub Updater instance.
     *
     * @var Updater|null
     */
    private $updater = null;

    /**
     * Admin menu handler.
     *
     * @var Admin_Menu|null
     */
    private $admin_menu = null;

    /**
     * Settings page handler.
     *
     * @var Settings_Page|null
     */
    private $settings_page = null;

    /**
     * Returns the singleton instance.
     *
     * @return Plugin
     */
    public static function instance(): Plugin {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Constructor.
     */
    private function __construct() {
        $this->init_hooks();
    }

    /**
     * Registers core WordPress hooks.
     *
     * @return void
     */
    private function init_hooks(): void {
        add_action('init', array($this, 'load_textdomain'));
        add_action('init', array($this, 'maybe_upgrade_database'), 5);

        $this->updater = new Updater();
        $this->updater->init();

        Availability_Engine::init();

        $rest = new Rest_Controller();
        $rest->init();

        $frontend = new Frontend();
        $frontend->init();

        $connector = new Visual_Connector();
        $connector->init();

        $cf7 = new Cf7_Integration();
        $cf7->init();

        $ical = new Ical_Sync();
        $ical->init();

        $webhooks = new Webhooks();
        $webhooks->init();

        $woocommerce = new WooCommerce($frontend);
        $woocommerce->init();

        $booking_manager = new Booking_Manager();
        $booking_manager->init();

        if (is_admin()) {
            $resources_page = new Resources_Page();
            $resources_page->init();

            $bookings_page = new Bookings_Page();
            $bookings_page->init();

            $overrides_page = new Overrides_Page();
            $overrides_page->init();

            $integrations_page = new Integrations_Page();
            $integrations_page->init();

            $portability = new Portability();
            $portability->init();

            $this->settings_page = new Settings_Page($this->updater);
            $this->settings_page->init();

            $this->admin_menu = new Admin_Menu(
                $this->settings_page,
                $resources_page,
                $bookings_page,
                $overrides_page,
                $integrations_page
            );
            $this->admin_menu->init();
        }
    }

    /**
     * Loads plugin translation files.
     *
     * @return void
     */
    public function load_textdomain(): void {
        load_plugin_textdomain(
            'pickadate-wp',
            false,
            dirname(PADWP_PLUGIN_BASENAME) . '/languages'
        );
    }

    /**
     * Checks if database schema requires an upgrade.
     *
     * @return void
     */
    public function maybe_upgrade_database(): void {
        $installed_version = get_option('padwp_db_version', '');
        if ($installed_version !== PADWP_DB_VERSION) {
            Installer::install_tables();
            update_option('padwp_db_version', PADWP_DB_VERSION, false);
        }
    }

    /**
     * Returns the updater instance.
     *
     * @return Updater|null
     */
    public function updater(): ?Updater {
        return $this->updater;
    }

    /**
     * Retrieves plugin settings merged with defaults.
     *
     * @return array<string, mixed>
     */
    public static function get_settings(): array {
        $defaults = self::get_default_settings();
        $saved    = get_option('padwp_settings', array());

        if (!is_array($saved)) {
            $saved = array();
        }

        return wp_parse_args($saved, $defaults);
    }

    /**
     * Default plugin settings.
     *
     * @return array<string, mixed>
     */
    public static function get_default_settings(): array {
        $wp_timezone = function_exists('wp_timezone_string') ? wp_timezone_string() : 'UTC';
        if (empty($wp_timezone)) {
            $wp_timezone = 'UTC';
        }

        return array(
            'default_timezone'    => $wp_timezone,
            'date_format'         => 'Y-m-d',
            'time_format'         => '24h',
            'first_day_of_week'   => 1,
            'hold_duration_mins'  => 10,
            'default_min_notice'  => 60,
            'theme_mode'          => 'auto',
            'display_mode'        => 'popup',
            'accent_color'        => '#2563eb',
            'border_radius'       => 10,
            'whatsapp_number'     => '',
            'update_info_url'     => '',
            'delete_on_uninstall' => 0,
        );
    }

    /**
     * Returns the inline base64-encoded SVG icon for the WP admin menu.
     *
     * Minimalist calendar with an availability checkmark.
     *
     * @return string
     */
    public static function get_menu_icon_svg(): string {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            . '<rect x="3" y="4" width="18" height="17" rx="3" fill="none" stroke="#a7aaad"/>'
            . '<line x1="8" y1="2" x2="8" y2="6" stroke="#a7aaad"/>'
            . '<line x1="16" y1="2" x2="16" y2="6" stroke="#a7aaad"/>'
            . '<line x1="3" y1="9.5" x2="21" y2="9.5" stroke="#a7aaad"/>'
            . '<polyline points="9 15 11.2 17.2 15.5 12.8" stroke="#a7aaad"/>'
            . '</svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
