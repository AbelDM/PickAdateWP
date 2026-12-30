<?php
/**
 * Portability Handler: JSON Config/Resources Import & Export + Formula-Safe CSV Bookings Export.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Admin;

use PickAdateWP\Data\Booking_Repository;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Installer;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Portability
 */
final class Portability {

    /**
     * Registers admin_post hooks for import/export.
     *
     * @return void
     */
    public function init(): void {
        add_action('admin_post_padwp_export_json', array($this, 'handle_export_json'));
        add_action('admin_post_padwp_import_json', array($this, 'handle_import_json'));
        add_action('admin_post_padwp_export_csv', array($this, 'handle_export_csv'));
    }

    /**
     * Exports plugin settings and all resources as a portable JSON file.
     *
     * @return void
     */
    public function handle_export_json(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para exportar la configuración.', 'pickadate-wp'), 403);
        }
        check_admin_referer('padwp_export_json');

        $payload = array(
            'plugin'      => 'PickAdateWP',
            'version'     => PADWP_VERSION,
            'exported_at' => gmdate('c'),
            'settings'    => Plugin::get_settings(),
            'resources'   => Resource_Repository::get_all(false),
        );

        $filename = 'pickadate-wp-config-' . gmdate('Y-m-d') . '.json';

        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo wp_json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Imports resources from an uploaded JSON export file.
     *
     * @return void
     */
    public function handle_import_json(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('No tienes permisos para importar configuraciones.', 'pickadate-wp'), 403);
        }
        check_admin_referer('padwp_import_json_action', 'padwp_import_nonce');

        if (empty($_FILES['padwp_json_file']['tmp_name']) || !is_uploaded_file((string) $_FILES['padwp_json_file']['tmp_name'])) {
            wp_safe_redirect(admin_url('admin.php?page=padwp-integrations&padwp_notice=import_error'));
            exit;
        }

        // Limit file size to 2 MB.
        if (isset($_FILES['padwp_json_file']['size']) && (int) $_FILES['padwp_json_file']['size'] > 2097152) {
            wp_safe_redirect(admin_url('admin.php?page=padwp-integrations&padwp_notice=import_error'));
            exit;
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $raw  = file_get_contents((string) $_FILES['padwp_json_file']['tmp_name']);
        $data = is_string($raw) ? json_decode($raw, true) : null;

        if (!is_array($data) || empty($data['resources']) || !is_array($data['resources'])) {
            wp_safe_redirect(admin_url('admin.php?page=padwp-integrations&padwp_notice=import_error'));
            exit;
        }

        $imported = 0;
        foreach ($data['resources'] as $res) {
            if (!is_array($res)) {
                continue;
            }
            unset($res['id'], $res['slug'], $res['ical_export_token'], $res['created_at'], $res['updated_at']);
            if (Resource_Repository::create($res)) {
                $imported++;
            }
        }

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'           => 'padwp-integrations',
                    'padwp_notice'   => 'imported',
                    'padwp_imported' => $imported,
                ),
                admin_url('admin.php')
            )
        );
        exit;
    }

    /**
     * Exports filtered bookings as a UTF-8 CSV protected against CSV Formula Injection.
     *
     * @return void
     */
    public function handle_export_csv(): void {
        if (!current_user_can('manage_options') && !current_user_can(Installer::CAPABILITY)) {
            wp_die(esc_html__('No tienes permisos para exportar reservas.', 'pickadate-wp'), 403);
        }
        check_admin_referer('padwp_export_csv');

        $filters = array(
            'resource_id' => isset($_GET['resource_id']) ? absint($_GET['resource_id']) : 0,
            'status'      => isset($_GET['status']) ? sanitize_key(wp_unslash((string) $_GET['status'])) : '',
            'date_from'   => isset($_GET['date_from']) ? sanitize_text_field(wp_unslash((string) $_GET['date_from'])) : '',
            'date_to'     => isset($_GET['date_to']) ? sanitize_text_field(wp_unslash((string) $_GET['date_to'])) : '',
            'limit'       => 500,
        );

        $bookings = Booking_Repository::query($filters);
        $filename = 'pickadate-wp-reservas-' . gmdate('Y-m-d') . '.csv';

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        if (false === $out) {
            exit;
        }

        // UTF-8 BOM for clean Excel compatibility.
        fwrite($out, "\xEF\xBB\xBF");

        fputcsv(
            $out,
            array('ID', 'Recurso', 'Inicio', 'Fin', 'Cantidad', 'Estado', 'Cliente', 'Email', 'Telefono', 'Origen', 'Creado')
        );

        foreach ($bookings as $b) {
            fputcsv(
                $out,
                array(
                    self::escape_csv_cell((string) $b['id']),
                    self::escape_csv_cell((string) ($b['resource_name'] ?? '')),
                    self::escape_csv_cell((string) $b['start_datetime']),
                    self::escape_csv_cell((string) $b['end_datetime']),
                    self::escape_csv_cell((string) $b['quantity']),
                    self::escape_csv_cell((string) $b['status']),
                    self::escape_csv_cell((string) $b['customer_name']),
                    self::escape_csv_cell((string) $b['customer_email']),
                    self::escape_csv_cell((string) $b['customer_phone']),
                    self::escape_csv_cell((string) $b['form_plugin']),
                    self::escape_csv_cell((string) $b['created_at']),
                )
            );
        }

        fclose($out);
        exit;
    }

    /**
     * Neutralizes CSV Formula Injection (DDE / Excel formulas starting with =, +, -, @, tab, CR).
     *
     * @param string $value Raw cell value.
     * @return string
     */
    public static function escape_csv_cell(string $value): string {
        if ('' !== $value && preg_match('/^[=+\-@\t\r]/', $value)) {
            return "'" . $value;
        }
        return $value;
    }
}
