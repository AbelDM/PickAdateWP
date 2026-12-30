<?php
/**
 * On-Demand Quick Setup Presets (6 industry templates).
 *
 * Never seeded automatically — applied exclusively when the administrator
 * clicks "Aplicar plantilla".
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Data;

use PickAdateWP\Plugin;

defined('ABSPATH') || exit;

/**
 * Class Presets
 */
final class Presets {

    /**
     * Returns all 6 quick-setup presets.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array {
        $tz = (string) Plugin::get_settings()['default_timezone'];

        return array(
            'clinic' => array(
                'label'       => __('Clínica / Doctor', 'pickadate-wp'),
                'summary'     => __('Citas de 30 min, doble turno mañana/tarde, buffer de 5 min y aviso mínimo de 2h.', 'pickadate-wp'),
                'resource'    => array(
                    'name'                     => __('Consulta Médica General', 'pickadate-wp'),
                    'description'              => __('Citas médicas con franjas de 30 minutos y pausa de desinfección.', 'pickadate-wp'),
                    'booking_type'             => 'fixed_slots',
                    'capacity'                 => 1,
                    'slot_duration'            => 30,
                    'min_notice_minutes'       => 120,
                    'buffer_before'            => 0,
                    'buffer_after'             => 5,
                    'min_duration'             => 1,
                    'max_duration'             => 1,
                    'availability_window_type' => 'dynamic',
                    'availability_window_days' => 60,
                    'base_price'               => 0.00,
                    'timezone'                 => $tz,
                    'schedule'                 => array(
                        'weekly' => array(
                            'mon' => array(array('start' => '08:30', 'end' => '13:00'), array('start' => '15:00', 'end' => '19:00')),
                            'tue' => array(array('start' => '08:30', 'end' => '13:00'), array('start' => '15:00', 'end' => '19:00')),
                            'wed' => array(array('start' => '08:30', 'end' => '13:00'), array('start' => '15:00', 'end' => '19:00')),
                            'thu' => array(array('start' => '08:30', 'end' => '13:00'), array('start' => '15:00', 'end' => '19:00')),
                            'fri' => array(array('start' => '08:30', 'end' => '13:00'), array('start' => '15:00', 'end' => '18:30')),
                            'sat' => array(array('start' => '09:00', 'end' => '13:00')),
                            'sun' => array(),
                        ),
                        'sessions' => array(),
                    ),
                ),
            ),
            'salon' => array(
                'label'       => __('Salón de Belleza', 'pickadate-wp'),
                'summary'     => __('Turnos de 45 min, 3 estilistas en paralelo (capacidad 3), buffer de 10 min.', 'pickadate-wp'),
                'resource'    => array(
                    'name'                     => __('Salón de Belleza y Estética', 'pickadate-wp'),
                    'description'              => __('Reservas simultáneas para 3 puestos de atención.', 'pickadate-wp'),
                    'booking_type'             => 'fixed_slots',
                    'capacity'                 => 3,
                    'slot_duration'            => 45,
                    'min_notice_minutes'       => 60,
                    'buffer_before'            => 0,
                    'buffer_after'             => 10,
                    'min_duration'             => 1,
                    'max_duration'             => 1,
                    'availability_window_type' => 'dynamic',
                    'availability_window_days' => 45,
                    'base_price'               => 0.00,
                    'timezone'                 => $tz,
                    'schedule'                 => array(
                        'weekly' => array(
                            'mon' => array(),
                            'tue' => array(array('start' => '09:00', 'end' => '20:00')),
                            'wed' => array(array('start' => '09:00', 'end' => '20:00')),
                            'thu' => array(array('start' => '09:00', 'end' => '20:00')),
                            'fri' => array(array('start' => '09:00', 'end' => '20:00')),
                            'sat' => array(array('start' => '09:00', 'end' => '19:00')),
                            'sun' => array(),
                        ),
                        'sessions' => array(),
                    ),
                ),
            ),
            'hotel' => array(
                'label'       => __('Hotel / B&B', 'pickadate-wp'),
                'summary'     => __('Check-in y Check-out por noches, estancia de 1 a 30 noches, 5 habitaciones.', 'pickadate-wp'),
                'resource'    => array(
                    'name'                     => __('Habitación Estándar (Hotel / B&B)', 'pickadate-wp'),
                    'description'              => __('Reservas por noches con control de disponibilidad de 5 habitaciones.', 'pickadate-wp'),
                    'booking_type'             => 'day_based',
                    'capacity'                 => 5,
                    'slot_duration'            => 1440,
                    'min_notice_minutes'       => 1440,
                    'buffer_before'            => 0,
                    'buffer_after'             => 0,
                    'min_duration'             => 1,
                    'max_duration'             => 30,
                    'availability_window_type' => 'dynamic',
                    'availability_window_days' => 365,
                    'base_price'               => 0.00,
                    'timezone'                 => $tz,
                    'schedule'                 => array(
                        'weekly' => array(
                            'mon' => array(array('start' => '00:00', 'end' => '23:59')),
                            'tue' => array(array('start' => '00:00', 'end' => '23:59')),
                            'wed' => array(array('start' => '00:00', 'end' => '23:59')),
                            'thu' => array(array('start' => '00:00', 'end' => '23:59')),
                            'fri' => array(array('start' => '00:00', 'end' => '23:59')),
                            'sat' => array(array('start' => '00:00', 'end' => '23:59')),
                            'sun' => array(array('start' => '00:00', 'end' => '23:59')),
                        ),
                        'sessions' => array(),
                    ),
                ),
            ),
            'car_rental' => array(
                'label'       => __('Alquiler de Autos', 'pickadate-wp'),
                'summary'     => __('Rango flexible fecha+hora, mínimo 2h, buffer de 30 min, flota de 4 vehículos.', 'pickadate-wp'),
                'resource'    => array(
                    'name'                     => __('Flota Sedán — Alquiler de Autos', 'pickadate-wp'),
                    'description'              => __('Retiro y devolución por fecha y hora con limpieza entre alquileres.', 'pickadate-wp'),
                    'booking_type'             => 'flexible_range',
                    'capacity'                 => 4,
                    'slot_duration'            => 60,
                    'min_notice_minutes'       => 180,
                    'buffer_before'            => 15,
                    'buffer_after'             => 30,
                    'min_duration'             => 2,
                    'max_duration'             => 168,
                    'availability_window_type' => 'dynamic',
                    'availability_window_days' => 180,
                    'base_price'               => 0.00,
                    'timezone'                 => $tz,
                    'schedule'                 => array(
                        'weekly' => array(
                            'mon' => array(array('start' => '08:00', 'end' => '20:00')),
                            'tue' => array(array('start' => '08:00', 'end' => '20:00')),
                            'wed' => array(array('start' => '08:00', 'end' => '20:00')),
                            'thu' => array(array('start' => '08:00', 'end' => '20:00')),
                            'fri' => array(array('start' => '08:00', 'end' => '20:00')),
                            'sat' => array(array('start' => '08:00', 'end' => '18:00')),
                            'sun' => array(array('start' => '09:00', 'end' => '16:00')),
                        ),
                        'sessions' => array(),
                    ),
                ),
            ),
            'equipment_rental' => array(
                'label'       => __('Alquiler de Equipos', 'pickadate-wp'),
                'summary'     => __('Días completos (1 a 14 días), inventario de 10 unidades con control de stock.', 'pickadate-wp'),
                'resource'    => array(
                    'name'                     => __('Equipos Audiovisuales / Bicicletas', 'pickadate-wp'),
                    'description'              => __('Alquiler por días completos con inventario de 10 unidades.', 'pickadate-wp'),
                    'booking_type'             => 'whole_days',
                    'capacity'                 => 10,
                    'slot_duration'            => 1440,
                    'min_notice_minutes'       => 720,
                    'buffer_before'            => 0,
                    'buffer_after'             => 0,
                    'min_duration'             => 1,
                    'max_duration'             => 14,
                    'availability_window_type' => 'dynamic',
                    'availability_window_days' => 120,
                    'base_price'               => 0.00,
                    'timezone'                 => $tz,
                    'schedule'                 => array(
                        'weekly' => array(
                            'mon' => array(array('start' => '08:00', 'end' => '18:00')),
                            'tue' => array(array('start' => '08:00', 'end' => '18:00')),
                            'wed' => array(array('start' => '08:00', 'end' => '18:00')),
                            'thu' => array(array('start' => '08:00', 'end' => '18:00')),
                            'fri' => array(array('start' => '08:00', 'end' => '18:00')),
                            'sat' => array(array('start' => '09:00', 'end' => '14:00')),
                            'sun' => array(),
                        ),
                        'sessions' => array(),
                    ),
                ),
            ),
            'meeting_room' => array(
                'label'       => __('Sala de Reuniones', 'pickadate-wp'),
                'summary'     => __('Sesiones fijas de 2 horas (4 bloques diarios) con 15 min de preparación.', 'pickadate-wp'),
                'resource'    => array(
                    'name'                     => __('Sala de Directorio Principal', 'pickadate-wp'),
                    'description'              => __('Bloques programados de 2 horas con margen de limpieza.', 'pickadate-wp'),
                    'booking_type'             => 'scheduled_sessions',
                    'capacity'                 => 1,
                    'slot_duration'            => 120,
                    'min_notice_minutes'       => 60,
                    'buffer_before'            => 0,
                    'buffer_after'             => 15,
                    'min_duration'             => 1,
                    'max_duration'             => 1,
                    'availability_window_type' => 'dynamic',
                    'availability_window_days' => 90,
                    'base_price'               => 0.00,
                    'timezone'                 => $tz,
                    'schedule'                 => array(
                        'weekly' => array(
                            'mon' => array(array('start' => '09:00', 'end' => '19:30')),
                            'tue' => array(array('start' => '09:00', 'end' => '19:30')),
                            'wed' => array(array('start' => '09:00', 'end' => '19:30')),
                            'thu' => array(array('start' => '09:00', 'end' => '19:30')),
                            'fri' => array(array('start' => '09:00', 'end' => '19:30')),
                            'sat' => array(),
                            'sun' => array(),
                        ),
                        'sessions' => array(
                            array('start' => '09:00', 'end' => '11:00', 'label' => __('Bloque Mañana 1', 'pickadate-wp')),
                            array('start' => '11:30', 'end' => '13:30', 'label' => __('Bloque Mañana 2', 'pickadate-wp')),
                            array('start' => '15:00', 'end' => '17:00', 'label' => __('Bloque Tarde 1', 'pickadate-wp')),
                            array('start' => '17:30', 'end' => '19:30', 'label' => __('Bloque Tarde 2', 'pickadate-wp')),
                        ),
                    ),
                ),
            ),
        );
    }

    /**
     * Applies a preset by key and creates a new resource.
     *
     * @param string $preset_key Preset key.
     * @return int|false Created resource ID or false.
     */
    public static function apply(string $preset_key) {
        $presets = self::all();
        if (!isset($presets[$preset_key])) {
            return false;
        }

        return Resource_Repository::create($presets[$preset_key]['resource']);
    }
}
