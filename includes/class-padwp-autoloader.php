<?php
/**
 * PSR-4 Autoloader for PickAdateWP.
 *
 * Maps the PickAdateWP\ namespace to the includes/ directory using
 * WordPress-style class filenames (class-padwp-*.php) with a standard
 * PSR-4 filename fallback.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP;

defined('ABSPATH') || exit;

/**
 * Class Autoloader
 */
final class Autoloader {

    /**
     * Root namespace prefix.
     */
    private const PREFIX = 'PickAdateWP\\';

    /**
     * Whether the autoloader has been registered.
     *
     * @var bool
     */
    private static $registered = false;

    /**
     * Registers the SPL autoloader.
     *
     * @return void
     */
    public static function register(): void {
        if (self::$registered) {
            return;
        }

        spl_autoload_register(array(__CLASS__, 'autoload'));
        self::$registered = true;
    }

    /**
     * Autoloads a class within the PickAdateWP namespace.
     *
     * @param string $class Fully-qualified class name.
     * @return void
     */
    public static function autoload(string $class): void {
        $prefix_len = strlen(self::PREFIX);
        if (strncmp(self::PREFIX, $class, $prefix_len) !== 0) {
            return;
        }

        $relative_class = substr($class, $prefix_len);
        $parts          = explode('\\', $relative_class);
        $class_name     = array_pop($parts);

        $sub_dir = '';
        if (!empty($parts)) {
            $sub_dir = strtolower(implode(DIRECTORY_SEPARATOR, $parts)) . DIRECTORY_SEPARATOR;
        }

        $wp_filename = 'class-padwp-' . strtolower(str_replace('_', '-', $class_name)) . '.php';
        $wp_path     = PADWP_PLUGIN_DIR . 'includes' . DIRECTORY_SEPARATOR . $sub_dir . $wp_filename;

        if (is_readable($wp_path)) {
            require_once $wp_path;
            return;
        }

        // Standard PSR-4 fallback (e.g., includes/SubDir/ClassName.php).
        $psr4_path = PADWP_PLUGIN_DIR . 'includes' . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative_class) . '.php';

        if (is_readable($psr4_path)) {
            require_once $psr4_path;
        }
    }
}
