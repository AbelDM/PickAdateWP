<?php
/**
 * WooCommerce Integration — Dynamic Pricing, Soft Lock Holds & Atomic Order Confirmation.
 *
 * Activates automatically only when WooCommerce is installed and active.
 *
 * @package PickAdateWP
 */

declare(strict_types=1);

namespace PickAdateWP\Integrations;

use PickAdateWP\Data\Resource_Repository;
use PickAdateWP\Engine\Availability_Engine;
use PickAdateWP\Frontend\Frontend;

defined('ABSPATH') || exit;

/**
 * Class WooCommerce
 */
final class WooCommerce {

    /**
     * Product meta key storing the linked PickAdateWP resource ID.
     */
    private const META_RESOURCE_ID = '_padwp_resource_id';

    /**
     * Frontend loader reference.
     *
     * @var Frontend
     */
    private $frontend;

    /**
     * Constructor.
     *
     * @param Frontend $frontend Frontend asset loader.
     */
    public function __construct(Frontend $frontend) {
        $this->frontend = $frontend;
    }

    /**
     * Registers WooCommerce hooks if WooCommerce is active.
     *
     * @return void
     */
    public function init(): void {
        if (!class_exists('WooCommerce')) {
            return;
        }

        // Product admin meta field.
        add_action('woocommerce_product_options_general_product_data', array($this, 'render_product_field'));
        add_action('woocommerce_process_product_meta', array($this, 'save_product_field'));

        // Product page picker + cart validation + dynamic pricing.
        add_action('woocommerce_before_add_to_cart_button', array($this, 'render_picker_on_product'));
        add_filter('woocommerce_add_to_cart_validation', array($this, 'validate_add_to_cart'), 10, 3);
        add_filter('woocommerce_add_cart_item_data', array($this, 'attach_cart_item_data'), 10, 3);
        add_filter('woocommerce_get_item_data', array($this, 'display_cart_item_data'), 10, 2);
        add_action('woocommerce_before_calculate_totals', array($this, 'apply_dynamic_price'), 20, 1);

        // Order lifecycle confirmation / release.
        add_action('woocommerce_checkout_create_order_line_item', array($this, 'save_order_item_meta'), 10, 4);
        add_action('woocommerce_order_status_processing', array($this, 'confirm_order_bookings'));
        add_action('woocommerce_order_status_completed', array($this, 'confirm_order_bookings'));
        add_action('woocommerce_order_status_cancelled', array($this, 'release_order_bookings'));
    }

    /**
     * Adds a PickAdateWP Resource dropdown to the WooCommerce Product General tab.
     *
     * @return void
     */
    public function render_product_field(): void {
        $resources = Resource_Repository::get_all(true);
        $options   = array('' => __('— Ninguno (producto normal) —', 'pickadate-wp'));

        foreach ($resources as $res) {
            $options[(string) $res['id']] = sprintf('%s (%s)', $res['name'], $res['booking_type']);
        }

        woocommerce_wp_select(
            array(
                'id'          => self::META_RESOURCE_ID,
                'label'       => __('Recurso PickAdateWP', 'pickadate-wp'),
                'description' => __('Vincula este producto a un recurso de reservas para calcular precio por días/horas y retener cupo.', 'pickadate-wp'),
                'desc_tip'    => true,
                'options'     => $options,
            )
        );
    }

    /**
     * Saves the linked resource ID on the product.
     *
     * @param int $post_id Product ID.
     * @return void
     */
    public function save_product_field(int $post_id): void {
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }
        $val = isset($_POST[self::META_RESOURCE_ID]) ? absint($_POST[self::META_RESOURCE_ID]) : 0;
        if ($val > 0) {
            update_post_meta($post_id, self::META_RESOURCE_ID, $val);
        } else {
            delete_post_meta($post_id, self::META_RESOURCE_ID);
        }
    }

    /**
     * Renders the PickAdateWP datepicker input on linked WooCommerce product pages.
     *
     * @return void
     */
    public function render_picker_on_product(): void {
        global $product;
        if (!$product || !is_object($product)) {
            return;
        }

        $resource_id = absint(get_post_meta($product->get_id(), self::META_RESOURCE_ID, true));
        if ($resource_id <= 0) {
            return;
        }

        $this->frontend->enqueue_picker_assets();
        ?>
        <div class="padwp-wc-field" style="margin-bottom:14px;">
            <label for="padwp_wc_booking_display" style="display:block;font-weight:600;margin-bottom:6px;">
                <?php esc_html_e('Fecha y horario de reserva', 'pickadate-wp'); ?> *
            </label>
            <input
                type="text"
                id="padwp_wc_booking_display"
                name="padwp_wc_booking"
                class="padwp-input padwp-resource-<?php echo esc_attr((string) $resource_id); ?>"
                placeholder="<?php esc_attr_e('Selecciona fecha y hora disponible', 'pickadate-wp'); ?>"
                readonly="readonly"
                required="required"
                style="width:100%;"
            />
        </div>
        <?php
    }

    /**
     * Server-side validation when adding a linked product to the WooCommerce cart.
     *
     * @param bool $passed     Existing validation status.
     * @param int  $product_id Product ID.
     * @param int  $quantity   Cart quantity.
     * @return bool
     */
    public function validate_add_to_cart(bool $passed, int $product_id, int $quantity): bool {
        $resource_id = absint(get_post_meta($product_id, self::META_RESOURCE_ID, true));
        if ($resource_id <= 0) {
            return $passed;
        }

        $payload = $this->extract_wc_payload();
        if (!$payload) {
            wc_add_notice(__('Por favor selecciona una fecha y horario válidos antes de añadir al carrito.', 'pickadate-wp'), 'error');
            return false;
        }

        $check = Availability_Engine::validate_booking_request(
            $resource_id,
            (string) $payload['start_datetime'],
            (string) $payload['end_datetime'],
            max(1, $quantity)
        );

        if (!$check['valid']) {
            wc_add_notice($check['error'], 'error');
            return false;
        }

        return $passed;
    }

    /**
     * Creates a Soft Lock hold and attaches booking metadata to the cart item.
     *
     * @param array<string, mixed> $cart_item_data Cart item data.
     * @param int                  $product_id     Product ID.
     * @param int                  $variation_id   Variation ID.
     * @return array<string, mixed>
     */
    public function attach_cart_item_data(array $cart_item_data, int $product_id, int $variation_id): array {
        $resource_id = absint(get_post_meta($product_id, self::META_RESOURCE_ID, true));
        if ($resource_id <= 0) {
            return $cart_item_data;
        }

        $payload = $this->extract_wc_payload();
        if (!$payload) {
            return $cart_item_data;
        }

        $qty  = isset($_POST['quantity']) ? max(1, absint($_POST['quantity'])) : 1;
        $hold = Availability_Engine::create_hold(
            $resource_id,
            (string) $payload['start_datetime'],
            (string) $payload['end_datetime'],
            $qty
        );

        if ($hold['success']) {
            $cart_item_data['padwp_booking'] = array(
                'resource_id'    => $resource_id,
                'start_datetime' => (string) $payload['start_datetime'],
                'end_datetime'   => (string) $payload['end_datetime'],
                'display'        => isset($_POST['padwp_wc_booking']) ? sanitize_text_field(wp_unslash((string) $_POST['padwp_wc_booking'])) : '',
                'hold_token'     => $hold['manage_token'],
                'booking_id'     => $hold['booking_id'],
            );
        }

        return $cart_item_data;
    }

    /**
     * Displays selected booking date/time in Cart and Checkout.
     *
     * @param array<int, array<string, string>> $item_data Existing display rows.
     * @param array<string, mixed>              $cart_item Cart item.
     * @return array<int, array<string, string>>
     */
    public function display_cart_item_data(array $item_data, array $cart_item): array {
        if (!empty($cart_item['padwp_booking']['display'])) {
            $item_data[] = array(
                'key'   => __('Reserva', 'pickadate-wp'),
                'value' => sanitize_text_field((string) $cart_item['padwp_booking']['display']),
            );
        }
        return $item_data;
    }

    /**
     * Dynamically adjusts cart item price based on booked days or hours.
     *
     * @param \WC_Cart $cart WooCommerce cart instance.
     * @return void
     */
    public function apply_dynamic_price($cart): void {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            if (empty($cart_item['padwp_booking']) || empty($cart_item['data'])) {
                continue;
            }

            $meta     = $cart_item['padwp_booking'];
            $resource = Resource_Repository::find((int) $meta['resource_id']);
            if (!$resource) {
                continue;
            }

            $tz    = Availability_Engine::resolve_timezone((string) $resource['timezone']);
            $start = Availability_Engine::parse_datetime((string) $meta['start_datetime'], $tz);
            $end   = Availability_Engine::parse_datetime((string) $meta['end_datetime'], $tz);
            if (!$start || !$end) {
                continue;
            }

            $unit_price = (float) $resource['base_price'];
            if ($unit_price <= 0) {
                $unit_price = (float) $cart_item['data']->get_price();
            }

            $seconds    = max(1, $end->getTimestamp() - $start->getTimestamp());
            $multiplier = 1.0;

            if (in_array($resource['booking_type'], array('day_based', 'whole_days'), true)) {
                $multiplier = max(1.0, ceil($seconds / 86400));
            } elseif ('flexible_range' === $resource['booking_type']) {
                $multiplier = max(1.0, ceil($seconds / 3600));
            }

            $cart_item['data']->set_price(round($unit_price * $multiplier, 2));
        }
    }

    /**
     * Persists booking metadata onto the WooCommerce order line item.
     *
     * @param \WC_Order_Item_Product $item          Order item.
     * @param string                 $cart_item_key Cart key.
     * @param array<string, mixed>   $values        Cart item values.
     * @param \WC_Order              $order         Order instance.
     * @return void
     */
    public function save_order_item_meta($item, string $cart_item_key, array $values, $order): void {
        if (empty($values['padwp_booking'])) {
            return;
        }
        $meta = $values['padwp_booking'];
        $item->add_meta_data(__('Reserva', 'pickadate-wp'), (string) $meta['display'], true);
        $item->add_meta_data('_padwp_hold_token', (string) $meta['hold_token'], true);
    }

    /**
     * Confirms all PickAdateWP holds attached to a paid WooCommerce order.
     *
     * @param int $order_id Order ID.
     * @return void
     */
    public function confirm_order_bookings(int $order_id): void {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        $customer = array(
            'customer_name'  => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'customer_email' => $order->get_billing_email(),
            'customer_phone' => $order->get_billing_phone(),
            'form_plugin'    => 'woocommerce',
            'form_id'        => (string) $order_id,
        );

        foreach ($order->get_items() as $item) {
            $token = (string) $item->get_meta('_padwp_hold_token', true);
            if ('' !== $token) {
                Availability_Engine::confirm_hold($token, $customer, 'confirmed');
            }
        }
    }

    /**
     * Releases PickAdateWP holds if a WooCommerce order is cancelled.
     *
     * @param int $order_id Order ID.
     * @return void
     */
    public function release_order_bookings(int $order_id): void {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        foreach ($order->get_items() as $item) {
            $token = (string) $item->get_meta('_padwp_hold_token', true);
            if ('' !== $token) {
                Availability_Engine::release_hold($token);
            }
        }
    }

    /**
     * Extracts decoded booking payload posted by padwp-picker.js on the product page.
     *
     * @return array<string, mixed>|null
     */
    private function extract_wc_payload(): ?array {
        if (empty($_POST['padwp_booking_payload']['padwp_wc_booking'])) {
            return null;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $raw     = wp_unslash((string) $_POST['padwp_booking_payload']['padwp_wc_booking']);
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || empty($decoded['start_datetime']) || empty($decoded['end_datetime'])) {
            return null;
        }
        return $decoded;
    }
}
