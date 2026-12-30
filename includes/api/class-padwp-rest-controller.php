<?php
/**
 * REST API Controller (/wp-json/padwp/v1/*).
 *
 * Provides full-page-cache-compatible real-time availability queries,
 * Soft Lock hold creation, and authenticated Visual Field Connector saving.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Api;

use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Engine\Availability_Engine;
use PickAdateWP\Installer;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined('ABSPATH') || exit;

/**
 * Class Rest_Controller
 */
final class Rest_Controller {

    /**
     * REST namespace.
     */
    public const NAMESPACE = 'padwp/v1';

    /**
     * Cache version option key for O(1) transient invalidation.
     */
    private const CACHE_VERSION_OPTION = 'padwp_avail_cache_ver';

    /**
     * Registers WordPress REST and cache-invalidation hooks.
     *
     * @return void
     */
    public function init(): void {
        add_action('rest_api_init', array($this, 'register_routes'));
        add_action('padwp_booking_created', array(__CLASS__, 'bump_cache_version'));
        add_action('padwp_booking_status_changed', array(__CLASS__, 'bump_cache_version'));
    }

    /**
     * Bumps cache version so all cached availability transients invalidate instantly.
     *
     * @return void
     */
    public static function bump_cache_version(): void {
        $ver = (int) get_option(self::CACHE_VERSION_OPTION, 1);
        update_option(self::CACHE_VERSION_OPTION, $ver + 1, false);
    }

    /**
     * Registers all REST API routes.
     *
     * @return void
     */
    public function register_routes(): void {
        register_rest_route(
            self::NAMESPACE,
            '/availability',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_availability'),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'resource_id' => array(
                        'required'          => true,
                        'validate_callback' => static function ($param): bool {
                            return is_numeric($param) && (int) $param > 0;
                        },
                        'sanitize_callback' => 'absint',
                    ),
                    'year' => array(
                        'required'          => false,
                        'sanitize_callback' => 'absint',
                    ),
                    'month' => array(
                        'required'          => false,
                        'sanitize_callback' => 'absint',
                    ),
                    'date' => array(
                        'required'          => false,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'quantity' => array(
                        'required'          => false,
                        'default'           => 1,
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        register_rest_route(
            self::NAMESPACE,
            '/hold',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'create_hold'),
                'permission_callback' => '__return_true',
                'args'                => array(
                    'resource_id' => array(
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ),
                    'start_datetime' => array(
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'end_datetime' => array(
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'quantity' => array(
                        'required'          => false,
                        'default'           => 1,
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        register_rest_route(
            self::NAMESPACE,
            '/visual-connect',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'save_visual_connection'),
                'permission_callback' => array($this, 'can_manage_resources'),
                'args'                => array(
                    'resource_id' => array(
                        'required'          => true,
                        'sanitize_callback' => 'absint',
                    ),
                    'selector' => array(
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'field_role' => array(
                        'required'          => false,
                        'default'           => 'primary',
                        'sanitize_callback' => 'sanitize_key',
                    ),
                ),
            )
        );
    }

    /**
     * Permission callback for admin-only endpoints.
     *
     * @return bool
     */
    public function can_manage_resources(): bool {
        return current_user_can('manage_options') || current_user_can(Installer::CAPABILITY);
    }

    /**
     * GET /wp-json/padwp/v1/availability
     *
     * @param WP_REST_Request $request Incoming request.
     * @return WP_REST_Response|WP_Error
     */
    public function get_availability(WP_REST_Request $request) {
        $resource_id = absint($request->get_param('resource_id'));
        $quantity    = max(1, absint($request->get_param('quantity') ?: 1));
        $date        = trim((string) $request->get_param('date'));
        $year        = absint($request->get_param('year') ?: gmdate('Y'));
        $month       = absint($request->get_param('month') ?: gmdate('n'));

        if ($month < 1 || $month > 12 || $year < 1900 || $year > 2150) {
            return new WP_Error('padwp_invalid_period', __('Mes o año inválido.', 'pickadate-wp'), array('status' => 400));
        }

        $cache_ver = (int) get_option(self::CACHE_VERSION_OPTION, 1);
        $cache_key = sprintf('padwp_av_%d_%d_%d_%d_%s_%d', $cache_ver, $resource_id, $year, $month, md5($date), $quantity);
        $cached    = get_transient($cache_key);

        if (is_array($cached)) {
            $response = new WP_REST_Response($cached, 200);
            $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            return $response;
        }

        $payload = Availability_Engine::get_month_availability($resource_id, $year, $month, $quantity);
        if (!empty($payload['error'])) {
            return new WP_Error('padwp_resource_unavailable', (string) $payload['error'], array('status' => 404));
        }

        if ('' !== $date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $day_data         = Availability_Engine::get_day_slots($resource_id, $date, $quantity);
            $payload['slots'] = $day_data['slots'] ?? array();
            $payload['date']  = $date;
        }

        set_transient($cache_key, $payload, 45);

        $response = new WP_REST_Response($payload, 200);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');

        return $response;
    }

    /**
     * POST /wp-json/padwp/v1/hold — creates a short Soft Lock hold with basic IP throttling.
     *
     * @param WP_REST_Request $request Incoming request.
     * @return WP_REST_Response|WP_Error
     */
    public function create_hold(WP_REST_Request $request) {
        // Basic rate limit per IP (max 15 holds per 5 minutes).
        $ip        = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : 'unknown';
        $rate_key  = 'padwp_hold_rl_' . md5($ip);
        $rate_cnt  = (int) get_transient($rate_key);

        if ($rate_cnt >= 15) {
            return new WP_Error('padwp_rate_limited', __('Demasiadas solicitudes de retención. Intenta en unos minutos.', 'pickadate-wp'), array('status' => 429));
        }

        set_transient($rate_key, $rate_cnt + 1, 300);

        $result = Availability_Engine::create_hold(
            absint($request->get_param('resource_id')),
            (string) $request->get_param('start_datetime'),
            (string) $request->get_param('end_datetime'),
            max(1, absint($request->get_param('quantity') ?: 1))
        );

        if (!$result['success']) {
            return new WP_Error('padwp_hold_failed', $result['error'], array('status' => 409));
        }

        return new WP_REST_Response(
            array(
                'success'    => true,
                'booking_id' => $result['booking_id'],
                'hold_token' => $result['manage_token'],
            ),
            201
        );
    }

    /**
     * POST /wp-json/padwp/v1/visual-connect — saves a clicked field selector to a resource.
     *
     * @param WP_REST_Request $request Incoming request.
     * @return WP_REST_Response|WP_Error
     */
    public function save_visual_connection(WP_REST_Request $request) {
        $resource_id = absint($request->get_param('resource_id'));
        $selector    = trim((string) $request->get_param('selector'));
        $field_role  = (string) $request->get_param('field_role');

        if ('' === $selector || strlen($selector) > 180) {
            return new WP_Error('padwp_invalid_selector', __('Selector CSS inválido.', 'pickadate-wp'), array('status' => 400));
        }

        $resource = Resource_Repository::find($resource_id);
        if (!$resource) {
            return new WP_Error('padwp_not_found', __('Recurso no encontrado.', 'pickadate-wp'), array('status' => 404));
        }

        if ('secondary' === $field_role) {
            $resource['settings']['secondary_selector'] = $selector;
        } else {
            // Append selector cleanly if another exists, or replace if default.
            $existing = trim((string) $resource['css_selector']);
            if ('' === $existing || 0 === strpos($existing, '.padwp-resource-')) {
                $resource['css_selector'] = $selector;
            } elseif (false === strpos($existing, $selector)) {
                $resource['css_selector'] = $existing . ', ' . $selector;
            }
        }

        $updated = Resource_Repository::update($resource_id, $resource);
        if (!$updated) {
            return new WP_Error('padwp_update_failed', __('No se pudo guardar la conexión visual.', 'pickadate-wp'), array('status' => 500));
        }

        self::bump_cache_version();

        return new WP_REST_Response(
            array(
                'success'      => true,
                'resource_id'  => $resource_id,
                'css_selector' => $resource['css_selector'],
                'secondary'    => $resource['settings']['secondary_selector'] ?? '',
            ),
            200
        );
    }
}
