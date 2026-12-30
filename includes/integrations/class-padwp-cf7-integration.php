<?php
/**
 * Native Strict Contact Form 7 Integration.
 *
 * Enforces mandatory server-side validation on wpcf7_validate_text / wpcf7_validate_text*
 * and atomically captures bookings on wpcf7_before_send_mail (preventing DevTools
 * tampering, stale cached pages, and race conditions).
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Integrations;

use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Engine\Availability_Engine;

defined('ABSPATH') || exit;

/**
 * Class Cf7_Integration
 */
final class Cf7_Integration {

    /**
     * Registers Contact Form 7 hooks.
     *
     * @return void
     */
    public function init(): void {
        add_filter('wpcf7_validate_text', array($this, 'validate_field'), 20, 2);
        add_filter('wpcf7_validate_text*', array($this, 'validate_field'), 20, 2);
        add_action('wpcf7_before_send_mail', array($this, 'capture_booking'), 10, 3);
    }

    /**
     * Mandatory server-side validation for CF7 text fields bound to a PickAdateWP resource.
     *
     * @param \WPCF7_Validation $result Validation result object.
     * @param \WPCF7_FormTag    $tag    Form tag object.
     * @return \WPCF7_Validation
     */
    public function validate_field($result, $tag) {
        if (!is_object($tag) || empty($tag->name)) {
            return $result;
        }

        $field_name  = (string) $tag->name;
        $resource_id = $this->detect_resource_id_for_tag($tag);
        $payload     = $this->extract_payload_for_field($field_name);

        if (null === $payload && $resource_id <= 0) {
            return $result;
        }

        $raw_value = isset($_POST[$field_name]) ? trim(sanitize_text_field(wp_unslash((string) $_POST[$field_name]))) : '';

        // If optional field left completely empty, allow CF7's own required check to handle it.
        if ('' === $raw_value && !$tag->is_required()) {
            return $result;
        }

        if (null === $payload) {
            $result->invalidate(
                $tag,
                __('Debes seleccionar una fecha y horario válidos usando el selector de disponibilidad.', 'pickadate-wp')
            );
            return $result;
        }

        $effective_resource_id = $resource_id > 0 ? $resource_id : absint($payload['resource_id'] ?? 0);
        $start_datetime        = sanitize_text_field((string) ($payload['start_datetime'] ?? ''));
        $end_datetime          = sanitize_text_field((string) ($payload['end_datetime'] ?? ''));
        $quantity              = max(1, absint($payload['quantity'] ?? 1));

        if ($effective_resource_id <= 0 || '' === $start_datetime || '' === $end_datetime) {
            $result->invalidate(
                $tag,
                __('Los datos de reserva enviados no son válidos. Selecciona nuevamente una fecha disponible.', 'pickadate-wp')
            );
            return $result;
        }

        $check = Availability_Engine::validate_booking_request(
            $effective_resource_id,
            $start_datetime,
            $end_datetime,
            $quantity
        );

        if (!$check['valid']) {
            $result->invalidate($tag, $check['error']);
        }

        return $result;
    }

    /**
     * Atomically saves the booking before CF7 sends the email.
     *
     * Aborts mail delivery if a race condition exhausted the slot.
     *
     * @param \WPCF7_ContactForm $contact_form Contact form object.
     * @param bool               $abort        Abort flag (by reference).
     * @param \WPCF7_Submission  $submission   Submission instance.
     * @return void
     */
    public function capture_booking($contact_form, &$abort, $submission): void {
        if ($abort || !is_object($submission)) {
            return;
        }

        $all_payloads = $this->extract_all_payloads();
        if (empty($all_payloads)) {
            return;
        }

        $posted = $submission->get_posted_data();
        if (!is_array($posted)) {
            $posted = array();
        }

        $customer_name  = $this->pick_first_value($posted, array('your-name', 'nombre', 'name', 'full-name', 'cliente'));
        $customer_email = $this->pick_first_value($posted, array('your-email', 'email', 'correo', 'e-mail'));
        $customer_phone = $this->pick_first_value($posted, array('your-tel', 'tel', 'telefono', 'phone', 'whatsapp', 'celular'));
        $form_id        = is_object($contact_form) && method_exists($contact_form, 'id') ? (string) $contact_form->id() : '';

        foreach ($all_payloads as $field_name => $payload) {
            $resource_id    = absint($payload['resource_id'] ?? 0);
            $start_datetime = sanitize_text_field((string) ($payload['start_datetime'] ?? ''));
            $end_datetime   = sanitize_text_field((string) ($payload['end_datetime'] ?? ''));
            $quantity       = max(1, absint($payload['quantity'] ?? 1));
            $hold_token     = sanitize_text_field((string) ($payload['hold_token'] ?? ''));

            if ($resource_id <= 0 || '' === $start_datetime || '' === $end_datetime) {
                continue;
            }

            $resource = Resource_Repository::find($resource_id);
            if (!$resource) {
                continue;
            }

            $target_status = !empty($resource['settings']['auto_confirm']) ? 'confirmed' : 'pending';

            // If a valid Soft Lock hold token was supplied, promote it directly.
            if ('' !== $hold_token) {
                $promoted = Availability_Engine::confirm_hold(
                    $hold_token,
                    array(
                        'customer_name'  => $customer_name,
                        'customer_email' => $customer_email,
                        'customer_phone' => $customer_phone,
                        'form_plugin'    => 'cf7',
                        'form_id'        => $form_id,
                    ),
                    $target_status
                );

                if ($promoted) {
                    continue;
                }
            }

            $created = Availability_Engine::create_booking(
                array(
                    'resource_id'    => $resource_id,
                    'form_plugin'    => 'cf7',
                    'form_id'        => $form_id,
                    'start_datetime' => $start_datetime,
                    'end_datetime'   => $end_datetime,
                    'quantity'       => $quantity,
                    'status'         => $target_status,
                    'customer_name'  => $customer_name,
                    'customer_email' => $customer_email,
                    'customer_phone' => $customer_phone,
                    'meta'           => array(
                        'cf7_field' => $field_name,
                    ),
                )
            );

            if (!$created['success']) {
                $abort = true;
                if (method_exists($submission, 'set_response')) {
                    $submission->set_response($created['error']);
                }
                return;
            }
        }
    }

    /**
     * Detects resource ID from a CF7 tag's CSS classes (e.g., class:padwp-resource-3).
     *
     * @param \WPCF7_FormTag $tag CF7 form tag.
     * @return int
     */
    private function detect_resource_id_for_tag($tag): int {
        if (!method_exists($tag, 'get_option')) {
            return 0;
        }

        $classes = $tag->get_option('class', 'class', false);
        if (!is_array($classes)) {
            return 0;
        }

        foreach ($classes as $cls) {
            if (preg_match('/^padwp-resource-(\d+)$/', (string) $cls, $m)) {
                return (int) $m[1];
            }
        }

        return 0;
    }

    /**
     * Extracts decoded JSON payload for a specific field name from POST data.
     *
     * @param string $field_name Form field name.
     * @return array<string, mixed>|null
     */
    private function extract_payload_for_field(string $field_name): ?array {
        $all = $this->extract_all_payloads();
        return $all[$field_name] ?? null;
    }

    /**
     * Extracts all submitted PickAdateWP payloads from $_POST['padwp_booking_payload'].
     *
     * @return array<string, array<string, mixed>>
     */
    private function extract_all_payloads(): array {
        if (empty($_POST['padwp_booking_payload']) || !is_array($_POST['padwp_booking_payload'])) {
            return array();
        }

        $result = array();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $raw_map = wp_unslash($_POST['padwp_booking_payload']);

        foreach ($raw_map as $field_key => $json_str) {
            if (!is_string($json_str) || '' === trim($json_str)) {
                continue;
            }
            $decoded = json_decode($json_str, true);
            if (is_array($decoded) && !empty($decoded['resource_id'])) {
                $result[sanitize_key((string) $field_key)] = $decoded;
            }
        }

        return $result;
    }

    /**
     * Returns the first non-empty string value from candidate CF7 field names.
     *
     * @param array<string, mixed> $posted     CF7 posted data.
     * @param array<int, string>   $candidates Candidate field names.
     * @return string
     */
    private function pick_first_value(array $posted, array $candidates): string {
        foreach ($candidates as $key) {
            if (!empty($posted[$key])) {
                $val = is_array($posted[$key]) ? implode(', ', $posted[$key]) : (string) $posted[$key];
                $val = trim($val);
                if ('' !== $val) {
                    return $val;
                }
            }
        }
        return '';
    }
}
