<?php
/**
 * Plugin Name:       PickAdateWP
 * Plugin URI:        https://github.com/AbelDM/PickAdateWP
 * Description:       Selector de fechas, horas y motor profesional de reservas con control de disponibilidad real, bloqueo atómico, compatibilidad con caché y soporte para múltiples constructores de formularios.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Abel Daza
 * Author URI:        https://wa.me/51994447715
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       pickadate-wp
 * Domain Path:       /languages
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// Plugin constants.
define('PADWP_VERSION', '1.0.0');
define('PADWP_DB_VERSION', '1.0.0');
define('PADWP_PLUGIN_FILE', __FILE__);
define('PADWP_PLUGIN_BASENAME', plugin_basename(__FILE__));
define('PADWP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('PADWP_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PADWP_SUPPORT_WHATSAPP', '+51 994447715');
define('PADWP_SUPPORT_WHATSAPP_URL', 'https://wa.me/51994447715');

// Load PSR-4 / WordPress hybrid autoloader.
require_once PADWP_PLUGIN_DIR . 'includes/class-padwp-autoloader.php';
\PickAdateWP\Autoloader::register();

// Activation and deactivation hooks.
register_activation_hook(__FILE__, array(\PickAdateWP\Installer::class, 'activate'));
register_deactivation_hook(__FILE__, array(\PickAdateWP\Installer::class, 'deactivate'));

/**
 * Returns the main plugin instance.
 *
 * @return \PickAdateWP\Plugin
 */
function padwp(): \PickAdateWP\Plugin {
    return \PickAdateWP\Plugin::instance();
}

// Bootstrap plugin after WordPress loads plugins.
add_action('plugins_loaded', 'padwp', 10);
