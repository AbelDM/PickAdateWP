<?php
/**
 * Conditional Frontend Asset Loader and [pickadate] Shortcode.
 *
 * Loads zero-dependency Vanilla JS/CSS strictly on pages with connected
 * forms, [pickadate] shortcode, or Visual Field Connector mode.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Frontend;

use PickAdateWP\Api\Rest_Controller;
use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Frontend
 */
final class Frontend {

    /**
     * Whether assets have already been enqueued in this request.
     *
     * @var bool
     */
    private $assets_enqueued = false;

    /**
     * Registers frontend hooks and shortcode.
     *
     * @return void
     */
    public function init(): void {
        add_shortcode('pickadate', array($this, 'render_shortcode'));
        add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_assets'));
    }

    /**
     * Shortcode: [pickadate resource="1" name="padwp_date" placeholder="Selecciona fecha y hora"]
     *
     * @param array<string, mixed> $atts Shortcode attributes.
     * @return string
     */
    public function render_shortcode($atts): string {
        $atts = shortcode_atts(
            array(
                'resource'    => 0,
                'name'        => 'padwp_date',
                'placeholder' => __('Selecciona fecha y hora', 'pickadate-wp'),
                'class'       => '',
            ),
            is_array($atts) ? $atts : array(),
            'pickadate'
        );

        $resource_id = absint($atts['resource']);
        if ($resource_id <= 0) {
            return '';
        }

        $this->enqueue_picker_assets();

        $classes = trim('padwp-input padwp-resource-' . $resource_id . ' ' . sanitize_html_class((string) $atts['class']));

        return sprintf(
            '<input type="text" name="%s" class="%s" placeholder="%s" readonly="readonly" />',
            esc_attr(sanitize_key((string) $atts['name'])),
            esc_attr($classes),
            esc_attr(sanitize_text_field((string) $atts['placeholder']))
        );
    }

    /**
     * Conditionally enqueues picker assets only where needed.
     *
     * @return void
     */
    public function maybe_enqueue_assets(): void {
        if ($this->should_enqueue_on_current_page()) {
            $this->enqueue_picker_assets();
        }
    }

    /**
     * Determines whether the current frontend page needs PickAdateWP assets.
     *
     * @return bool
     */
    private function should_enqueue_on_current_page(): bool {
        if (apply_filters('padwp_force_enqueue_assets', false)) {
            return true;
        }

        $resources = Resource_Repository::get_all(true);
        if (empty($resources)) {
            return false;
        }

        global $post;
        if (!$post instanceof \WP_Post) {
            return false;
        }

        $content = (string) $post->post_content;

        // Check for [pickadate] or any supported form builder shortcode/block.
        $form_markers = array(
            '[pickadate',
            '[contact-form-7',
            '[wpforms',
            '[ninja_form',
            '[forminator_form',
            '[formidable',
            '[fluentform',
            '[gravityform',
            'et_pb_contact_form',
            'padwp-resource-',
        );

        foreach ($form_markers as $marker) {
            if (false !== stripos($content, $marker)) {
                return true;
            }
        }

        // Check Elementor or Divi builder metadata.
        if (get_post_meta($post->ID, '_elementor_edit_mode', true) || get_post_meta($post->ID, '_et_pb_use_builder', true)) {
            return true;
        }

        // Check if any custom CSS selector class/id appears in post content.
        foreach ($resources as $res) {
            $sel = trim((string) $res['css_selector']);
            if ('' !== $sel) {
                $clean = ltrim($sel, '.#');
                if ('' !== $clean && false !== strpos($content, $clean)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Enqueues zero-dependency picker CSS/JS and minimal cache-safe config.
     *
     * @return void
     */
    public function enqueue_picker_assets(): void {
        if ($this->assets_enqueued) {
            return;
        }
        $this->assets_enqueued = true;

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

        $settings  = Plugin::get_settings();
        $resources = Resource_Repository::get_all(true);
        $public_resources = array();

        foreach ($resources as $res) {
            $public_resources[] = array(
                'id'                 => (int) $res['id'],
                'name'               => (string) $res['name'],
                'booking_type'       => (string) $res['booking_type'],
                'css_selector'       => (string) $res['css_selector'],
                'secondary_selector' => (string) ($res['settings']['secondary_selector'] ?? ''),
                'capacity'           => (int) $res['capacity'],
                'timezone'           => (string) $res['timezone'],
                'fast_year_selector' => !empty($res['settings']['fast_year_selector']),
                'allow_multi_day'    => !empty($res['settings']['allow_multi_day']),
            );
        }

        $config = array(
            'rest_url'          => esc_url_raw(rest_url(Rest_Controller::NAMESPACE)),
            'locale'            => get_locale(),
            'date_format'       => (string) $settings['date_format'],
            'time_format'       => (string) $settings['time_format'],
            'first_day_of_week' => (int) $settings['first_day_of_week'],
            'theme_mode'        => (string) $settings['theme_mode'],
            'display_mode'      => (string) $settings['display_mode'],
            'accent_color'      => (string) $settings['accent_color'],
            'border_radius'     => (int) $settings['border_radius'],
            'resources'         => $public_resources,
            'i18n'              => array(
                'loading'     => __('Consultando disponibilidad...', 'pickadate-wp'),
                'no_slots'    => __('No hay horarios disponibles para esta fecha.', 'pickadate-wp'),
                'select_time' => __('Selecciona un horario', 'pickadate-wp'),
                'prev_month'  => __('Mes anterior', 'pickadate-wp'),
                'next_month'  => __('Mes siguiente', 'pickadate-wp'),
            ),
        );

        wp_add_inline_script(
            'padwp-picker',
            'window.PadWPConfig = ' . wp_json_encode($config) . ';',
            'before'
        );
    }
}
