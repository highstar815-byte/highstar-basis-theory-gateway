<?php
/**
 * Plugin Name: High Star Payment Gateway
 * Description: WooCommerce custom payment gateway using Secure payment gateway configuration.
 * Version: 0.3.8
 * Author: High Star Payments
 * Requires at least: 6.0
 * Requires PHP: 8.2
 * WC requires at least: 7.0
 * Update URI: https://github.com/highstar815-byte/highstar-basis-theory-gateway
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Plugin constants. Each guarded with defined() so a double-load cannot fatal.
 */
if (!defined('HSBT_VERSION')) {
    define('HSBT_VERSION', '0.3.8');
}
if (!defined('HSBT_PLUGIN_FILE')) {
    define('HSBT_PLUGIN_FILE', __FILE__);
}
if (!defined('HSBT_PLUGIN_DIR')) {
    define('HSBT_PLUGIN_DIR', plugin_dir_path(__FILE__));
}
if (!defined('HSBT_PLUGIN_URL')) {
    define('HSBT_PLUGIN_URL', plugin_dir_url(__FILE__));
}

/**
 * GitHub Releases based updater. Loaded only if present so a missing updater
 * file can never break checkout (fail-safe: the gateway keeps working).
 */
if (file_exists(HSBT_PLUGIN_DIR . 'includes/class-hsbt-updater.php')) {
    require_once HSBT_PLUGIN_DIR . 'includes/class-hsbt-updater.php';
}

/**
 * Plugin Monitoring health endpoint (/wp-json/highstar/v1/health). Loaded at the
 * top level — independent of WooCommerce — so the High Star monitoring backend
 * can reach it even when WooCommerce is inactive. Guarded so a missing file can
 * never break the plugin.
 */
if (file_exists(HSBT_PLUGIN_DIR . 'includes/class-hsbt-health.php')) {
    require_once HSBT_PLUGIN_DIR . 'includes/class-hsbt-health.php';
}

add_action('plugins_loaded', 'hsbt_init_gateway');

function hsbt_init_gateway() {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    class WC_Gateway_HSBT extends WC_Payment_Gateway {

        /**
         * Gateway-specific properties.
         *
         * Declared explicitly (rather than being created dynamically in the
         * constructor) so the gateway emits no "Creation of dynamic property"
         * E_DEPRECATED notices on PHP 8.2–8.4 and stays safe on PHP 9.0, where
         * undeclared dynamic properties become a fatal Error. WC_Payment_Gateway
         * already declares the standard properties (id, title, enabled, …); only
         * the High Star / Basis Theory fields are declared here. Untyped on
         * purpose: assignment semantics are identical to the previous dynamic
         * properties, so payment behaviour is unchanged.
         *
         * @var string
         */
        public $highstar_api_url;

        /** @var string Basis Theory environment (hardcoded to 'us'). */
        public $bt_environment;

        /** @var string Basis Theory public (publishable) API key. */
        public $bt_public_key;

        /** @var string Basis Theory private / proxy key. */
        public $bt_private_key;

        /** @var string Connected (merchant) account id. */
        public $connected_account_id;

        /** @var string WooCommerce Subscriptions support enabled ('yes'/'no'). Off by default. */
        public $wcs_enabled;

        /**
         * Order/subscription meta key holding the reusable Basis Theory card token
         * saved at checkout for WooCommerce Subscriptions renewals.
         */
        const WCS_TOKEN_META = '_hsbt_reusable_token_id';

        /** Renewal hooks are registered once per request even if the gateway is constructed again. */
        private static $wcs_hooks_registered = false;

        public function __construct() {
            $this->id                 = 'hsbt_gateway';
            $this->method_title       = 'High Star Payments';
            $this->method_description = 'Secure payment gateway configuration.';
            $this->has_fields         = true;
            $this->supports           = array('products');

            // Hardcoded values requested by client.
            $this->highstar_api_url     = 'https://highstarpayments.com/api/payments/create';
            $this->bt_environment       = 'us';

            $this->init_form_fields();
            $this->init_settings();

            $this->enabled              = $this->get_option('enabled');
            $this->title                = $this->get_option('title');
            $this->description          = $this->get_option('description');

            $this->bt_public_key        = $this->get_option('bt_public_key');
            $this->bt_private_key       = $this->get_option('bt_private_key');
            $this->connected_account_id = $this->get_option('connected_account_id');

            // WooCommerce Subscriptions support — NEW, opt-in. Only when the
            // "WooCommerce Subscriptions" setting is on AND the WooCommerce
            // Subscriptions plugin is active. When off, nothing below runs and the
            // gateway behaves exactly as before.
            $this->wcs_enabled = $this->get_option('wcs_enabled', 'no');
            if ($this->wcs_support_active()) {
                // Declaring 'subscriptions' is what stops WooCommerce Subscriptions
                // from hiding this card option when a subscription is in the cart.
                $this->supports = array_merge($this->supports, array(
                    'subscriptions',
                    'subscription_cancellation',
                    'subscription_suspension',
                    'subscription_reactivation',
                    'subscription_amount_changes',
                    'subscription_date_changes',
                    'multiple_subscriptions',
                ));

                if (!self::$wcs_hooks_registered) {
                    self::$wcs_hooks_registered = true;
                    add_action(
                        'woocommerce_scheduled_subscription_payment_' . $this->id,
                        array($this, 'process_subscription_renewal'),
                        10,
                        2
                    );
                    add_action(
                        'woocommerce_subscription_failing_payment_method_updated_' . $this->id,
                        array($this, 'update_failing_payment_method'),
                        10,
                        2
                    );
                }
            }

            add_action(
                'woocommerce_update_options_payment_gateways_' . $this->id,
                array($this, 'process_admin_options')
            );

            add_action('wp_enqueue_scripts', array($this, 'enqueue_scripts'));
        }

        /**
         * Render the settings page. Adds a small version label next to the
         * gateway title. Display-only: no payment/tokenization logic here.
         */
        public function admin_options() {
            echo '<h2>' . esc_html($this->method_title);
            echo ' <span style="font-size:12px;color:#666;font-weight:normal;">v' . esc_html(HSBT_VERSION) . '</span>';
            echo '</h2>';

            if ($this->method_description) {
                echo '<p>' . esc_html($this->method_description) . '</p>';
            }

            echo '<table class="form-table">';
            $this->generate_settings_html();
            echo '</table>';
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title'   => 'Enable/Disable',
                    'type'    => 'checkbox',
                    'label'   => 'Enable High Star Payments',
                    'default' => 'yes',
                ),

                'title' => array(
                    'title'   => 'Title',
                    'type'    => 'text',
                    'default' => 'Credit Card',
                ),

                'description' => array(
                    'title'   => 'Description',
                    'type'    => 'textarea',
                    'default' => 'Pay securely by card.',
                ),

                'bt_public_key' => array(
                    'title' => 'Public API Key',
                    'type'  => 'text',
                ),

                'bt_private_key' => array(
                    'title' => 'Private/Proxy Key',
                    'type'  => 'password',
                ),

                'connected_account_id' => array(
                    'title' => 'Account ID',
                    'type'  => 'text',
                ),

                'wcs_enabled' => array(
                    'title'       => 'WooCommerce Subscriptions',
                    'type'        => 'checkbox',
                    'label'       => 'Enable WooCommerce Subscriptions support',
                    'description' => 'Shows this card option for subscription products, saves the customer\'s card at checkout, and charges renewal orders automatically through High Star. Requires the WooCommerce Subscriptions plugin. Leave unchecked to keep the current behaviour.',
                    'default'     => 'no',
                ),
            );
        }

        public function payment_fields() {
            if ($this->description) {
                echo wpautop(wp_kses_post($this->description));
            }

            echo '<div id="hsbt-card-wrapper" style="margin:10px 0;">';
            echo '  <div id="hsbt-card-number" style="min-height:44px;padding:12px;border:1px solid #ddd;border-radius:6px;margin-bottom:10px;background:#fff;"></div>';
            echo '  <div style="display:flex;gap:10px;">';
            echo '    <div id="hsbt-card-expiry" style="width:50%;min-height:44px;padding:12px;border:1px solid #ddd;border-radius:6px;background:#fff;"></div>';
            echo '    <div id="hsbt-card-cvc" style="width:50%;min-height:44px;padding:12px;border:1px solid #ddd;border-radius:6px;background:#fff;"></div>';
            echo '  </div>';
            echo '</div>';

            // Shown by bt-checkout.js until every card field fires its `ready`
            // event (i.e. the hosted iframes are not just visible but actually
            // interactive). Hidden the moment the fields are usable. This is what
            // keeps a buyer from typing into — or submitting through — a field
            // that looks present but hasn't finished loading.
            echo '<div id="hsbt-card-loading" style="display:none;margin-top:8px;font-size:13px;color:#666;">Loading secure card fields&hellip;</div>';

            // Fallback reload control. If the card fields never become interactive
            // within a few seconds (the hosted iframe code was cancelled mid-load),
            // bt-checkout.js first retries automatically and, if that still fails,
            // reveals this so the buyer is never stuck with dead fields. Reloading
            // only the fields preserves the address/details already entered.
            echo '<div id="hsbt-card-reload" style="display:none;margin-top:8px;font-size:13px;">';
            echo '  <button type="button" id="hsbt-card-reload-btn" class="button">Reload payment fields</button>';
            echo '</div>';

            echo '<input type="hidden" name="hsbt_token_intent_id" id="hsbt_token_intent_id" value="">';
            // Fresh per-submit idempotency nonce set by bt-checkout.js. Lets the
            // backend deduplicate an accidental retransmission of the same submit
            // while treating a deliberate retry as a new payment attempt.
            echo '<input type="hidden" name="hsbt_payment_nonce" id="hsbt_payment_nonce" value="">';
            // For VIP (recurring) products only, bt-checkout.js also mints a
            // reusable Basis Theory card token and stores its id here so the
            // backend can charge future billing cycles. Empty for normal products.
            echo '<input type="hidden" name="hsbt_reusable_token_id" id="hsbt_reusable_token_id" value="">';
            echo '<div id="hsbt-card-error" style="color:red;margin-top:8px;font-size:14px;"></div>';
        }

        public function enqueue_scripts() {
            if (!is_checkout() || $this->enabled !== 'yes') {
                return;
            }

            wp_enqueue_script(
                'hsbt-basis-theory-elements',
                'https://js.basistheory.com/web-elements/2.12.2/index.js',
                array(),
                null,
                true
            );

            wp_enqueue_script(
                'hsbt-checkout',
                HSBT_PLUGIN_URL . 'assets/bt-checkout.js',
                array('jquery', 'hsbt-basis-theory-elements'),
                HSBT_VERSION,
                true
            );

            wp_localize_script('hsbt-checkout', 'hsbtData', array(
                'publicKey'            => $this->bt_public_key,
                'environment'          => 'us',
                'gatewayId'            => $this->id,
                // When the cart holds a VIP (recurring) product, the checkout JS
                // additionally mints a reusable Basis Theory token for future
                // charges. The server is the source of truth for VIP detection.
                'vip'                  => $this->cart_has_vip_product() ? 1 : 0,
                // WooCommerce Subscriptions (opt-in): also mint the reusable token
                // so renewals can charge the saved card. '1' only when the option is
                // on and the cart / order being paid contains a subscription.
                'saveCard'             => $this->checkout_needs_saved_card() ? '1' : '0',
            ));
        }

        // -------------------------------------------------------------------
        // WooCommerce Subscriptions support (opt-in, see `wcs_enabled`).
        // -------------------------------------------------------------------

        /** True only when the setting is on AND WooCommerce Subscriptions is active. */
        private function wcs_support_active() {
            return $this->wcs_enabled === 'yes'
                && function_exists('wcs_order_contains_subscription')
                && function_exists('wcs_get_subscriptions_for_order');
        }

        /**
         * Whether an order belongs to WooCommerce Subscriptions (initial/parent,
         * renewal, resubscribe or switch order). Always false when the option is off.
         */
        private function is_wcs_order($order) {
            if (!$order || !$this->wcs_support_active()) {
                return false;
            }

            return (bool) wcs_order_contains_subscription($order, 'any');
        }

        /**
         * Whether the checkout being shown must save the card for renewals: the
         * cart contains a subscription (or a subscription renewal), or the
         * customer is paying a subscription order on the order-pay page.
         */
        private function checkout_needs_saved_card() {
            if (!$this->wcs_support_active()) {
                return false;
            }

            if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
                $order_id = absint(get_query_var('order-pay'));
                $order    = $order_id ? wc_get_order($order_id) : false;
                return $order ? $this->is_wcs_order($order) : false;
            }

            if (!function_exists('WC') || !WC()->cart) {
                return false;
            }

            if (class_exists('WC_Subscriptions_Cart') && WC_Subscriptions_Cart::cart_contains_subscription()) {
                return true;
            }

            return function_exists('wcs_cart_contains_renewal') && (bool) wcs_cart_contains_renewal();
        }

        /**
         * Save the reusable card token on the order and on every subscription
         * linked to it, so future renewals can charge it.
         */
        private function save_wcs_payment_token($order, $token_id) {
            if (empty($token_id) || !$order) {
                return;
            }

            $order->update_meta_data(self::WCS_TOKEN_META, $token_id);
            $order->save();

            foreach (wcs_get_subscriptions_for_order($order, array('order_type' => 'any')) as $subscription) {
                $subscription->update_meta_data(self::WCS_TOKEN_META, $token_id);
                $subscription->save();
            }
        }

        /** The saved token for a renewal order: subscription first, then the order's own copy. */
        private function get_wcs_renewal_token($renewal_order) {
            if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
                foreach (wcs_get_subscriptions_for_renewal_order($renewal_order) as $subscription) {
                    $token_id = $subscription->get_meta(self::WCS_TOKEN_META, true);
                    if (!empty($token_id)) {
                        return (string) $token_id;
                    }
                }
            }

            return (string) $renewal_order->get_meta(self::WCS_TOKEN_META, true);
        }

        /** First subscription id linked to a renewal order (for notes + metadata). */
        private function get_wcs_renewal_subscription_id($renewal_order) {
            if (function_exists('wcs_get_subscriptions_for_renewal_order')) {
                foreach (wcs_get_subscriptions_for_renewal_order($renewal_order) as $subscription) {
                    return (string) $subscription->get_id();
                }
            }

            return '';
        }

        /** High Star renewal endpoint, derived from the checkout endpoint (same host). */
        private function get_renewal_api_url() {
            return str_replace('/api/payments/create', '/api/payments/renewal', $this->highstar_api_url);
        }

        /**
         * WooCommerce Subscriptions → charge a renewal order.
         * Hook: woocommerce_scheduled_subscription_payment_{gateway id}.
         *
         * Charges the card saved at checkout through High Star (merchant's Stripe
         * account, normal fees) and marks the renewal order Paid or Failed.
         * WooCommerce Subscriptions then activates the subscription or puts it on
         * hold and runs its retry rules.
         */
        public function process_subscription_renewal($amount_to_charge, $renewal_order) {
            if (!$renewal_order instanceof WC_Order) {
                $renewal_order = wc_get_order($renewal_order);
            }
            if (!$renewal_order) {
                return;
            }

            if ($renewal_order->is_paid()) {
                $renewal_order->add_order_note('High Star: renewal order is already paid — no charge made.');
                return;
            }

            $amount = (int) round((float) $amount_to_charge * 100);
            if ($amount <= 0) {
                $renewal_order->payment_complete();
                return;
            }

            // Per-order lock so two overlapping scheduler runs can't both charge.
            // add_option() fails when the row exists, so only one run gets it.
            $order_id = $renewal_order->get_id();
            $lock_key = 'hsbt_wcs_renewal_lock_' . $order_id;
            if (!add_option($lock_key, time(), '', 'no')) {
                $locked_at = (int) get_option($lock_key);
                if ($locked_at && (time() - $locked_at) < 10 * MINUTE_IN_SECONDS) {
                    $renewal_order->add_order_note('High Star: a renewal charge for this order is already in progress — duplicate run skipped.');
                    return;
                }
                update_option($lock_key, time(), 'no'); // stale lock from a crashed run
            }

            try {
                $this->charge_subscription_renewal($amount, $renewal_order);
            } finally {
                delete_option($lock_key);
            }
        }

        private function charge_subscription_renewal($amount, $renewal_order) {
            $order_id = $renewal_order->get_id();

            if (empty($this->bt_private_key) || empty($this->connected_account_id)) {
                $renewal_order->update_status('failed', 'High Star: renewal payment failed — payment gateway is not configured.');
                return;
            }

            $token_id = $this->get_wcs_renewal_token($renewal_order);
            if ($token_id === '') {
                $renewal_order->update_status('failed', 'High Star: renewal payment failed — no saved card found for this subscription.');
                return;
            }

            $subscription_id = $this->get_wcs_renewal_subscription_id($renewal_order);
            $currency        = strtolower($renewal_order->get_currency());
            $billing_name    = $this->get_customer_name($renewal_order);

            $payload = array(
                'account_id'        => $this->connected_account_id,
                'private_proxy_key' => $this->bt_private_key,
                'saved_token_id'    => $token_id,

                'amount'      => $amount,
                'currency'    => $currency,
                'order_id'    => (string) $order_id,
                'order_key'   => $renewal_order->get_order_key(),
                'order_total' => (string) $renewal_order->get_total(),

                // No shopper IP: renewals run unattended (WP-Cron / Action
                // Scheduler), where the request IP is not the customer.

                'customer_data' => array(
                    'id'    => (string) $renewal_order->get_customer_id(),
                    'name'  => $billing_name,
                    'email' => $renewal_order->get_billing_email(),
                    'phone' => $renewal_order->get_billing_phone(),
                ),

                'billing_data' => array(
                    'first_name'  => $renewal_order->get_billing_first_name(),
                    'last_name'   => $renewal_order->get_billing_last_name(),
                    'name'        => $billing_name,
                    'email'       => $renewal_order->get_billing_email(),
                    'phone'       => $renewal_order->get_billing_phone(),
                    'address'     => $this->get_plain_billing_address($renewal_order),
                    'line1'       => $renewal_order->get_billing_address_1(),
                    'line2'       => $renewal_order->get_billing_address_2(),
                    'city'        => $renewal_order->get_billing_city(),
                    'state'       => $renewal_order->get_billing_state(),
                    'postal_code' => $renewal_order->get_billing_postcode(),
                    'country'     => $renewal_order->get_billing_country(),
                ),

                'shipping_data' => array(
                    'name'        => $this->get_shipping_name($renewal_order),
                    'phone'       => $renewal_order->get_billing_phone(),
                    'address'     => $this->get_plain_shipping_address($renewal_order),
                    'line1'       => $renewal_order->get_shipping_address_1() ? $renewal_order->get_shipping_address_1() : $renewal_order->get_billing_address_1(),
                    'line2'       => $renewal_order->get_shipping_address_2() ? $renewal_order->get_shipping_address_2() : $renewal_order->get_billing_address_2(),
                    'city'        => $renewal_order->get_shipping_city() ? $renewal_order->get_shipping_city() : $renewal_order->get_billing_city(),
                    'state'       => $renewal_order->get_shipping_state() ? $renewal_order->get_shipping_state() : $renewal_order->get_billing_state(),
                    'postal_code' => $renewal_order->get_shipping_postcode() ? $renewal_order->get_shipping_postcode() : $renewal_order->get_billing_postcode(),
                    'country'     => $renewal_order->get_shipping_country() ? $renewal_order->get_shipping_country() : $renewal_order->get_billing_country(),
                    'method'      => $renewal_order->get_shipping_method(),
                ),

                'metadata' => array(
                    'woo_order_id'        => (string) $order_id,
                    'payment_source'      => 'WooCommerce',
                    'gateway'             => 'High Star Payment Gateway',
                    'charge_type'         => 'direct_charge',
                    'connected_account'   => $this->connected_account_id,
                    'customer_email'      => $this->clean_meta_value($renewal_order->get_billing_email()),
                    'order_currency'      => $this->clean_meta_value($renewal_order->get_currency()),
                    'order_total'         => $this->clean_meta_value($renewal_order->get_total()),
                    'wcs_renewal'         => 'true',
                    'wcs_subscription_id' => $subscription_id,
                ),

                'line_items'    => $this->get_line_items_payload($renewal_order),
                'order_details' => $this->get_order_details_payload($renewal_order),

                // Fresh per attempt: a WooCommerce retry of the same renewal order
                // is a new attempt. The backend still refuses to charge an order
                // that already has a successful charge.
                'payment_nonce' => 'wcs_' . $order_id . '_' . wp_generate_uuid4(),

                'wc_subscription' => array(
                    'renewal'         => true,
                    'subscription_id' => $subscription_id,
                ),
            );

            $api_result = $this->call_highstar_backend($payload, $renewal_order, $this->get_renewal_api_url());
            $result     = isset($api_result['result']) && is_array($api_result['result']) ? $api_result['result'] : array();
            $status     = !empty($result['status']) ? $result['status'] : '';

            if (
                !empty($api_result['success']) &&
                !empty($result['success']) &&
                in_array($status, array('succeeded', 'processing'), true)
            ) {
                $payment_intent_id = !empty($result['payment_intent_id']) ? $result['payment_intent_id'] : '';
                $app_fee_amount    = isset($result['application_fee_amount']) ? (int) $result['application_fee_amount'] : 0;

                $renewal_order->add_order_note('High Star: subscription renewal charged to the saved card. Stripe status: ' . $status);
                if ($app_fee_amount > 0) {
                    $renewal_order->add_order_note(
                        'Application fee amount: ' . wc_price($app_fee_amount / 100, array('currency' => strtoupper($currency)))
                    );
                }
                $renewal_order->payment_complete($payment_intent_id);
                return;
            }

            $message = !empty($api_result['message'])
                ? $api_result['message']
                : $this->get_error_message($result, 'Renewal payment failed.');
            if ($status !== '') {
                $message .= ' Stripe status: ' . $status;
            }

            $renewal_order->update_status('failed', 'High Star: subscription renewal payment failed: ' . $message);
        }

        /**
         * WooCommerce Subscriptions → the customer paid a failed renewal order
         * with a new card: copy that card's token onto the subscription so the
         * next renewals use it.
         * Hook: woocommerce_subscription_failing_payment_method_updated_{gateway id}.
         */
        public function update_failing_payment_method($subscription, $renewal_order) {
            $token_id = $renewal_order ? $renewal_order->get_meta(self::WCS_TOKEN_META, true) : '';
            if (!empty($token_id) && $subscription) {
                $subscription->update_meta_data(self::WCS_TOKEN_META, $token_id);
                $subscription->save();
            }
        }

        /**
         * WooCommerce Subscriptions hides every gateway that does not support
         * 'subscription_payment_method_change_customer' when the customer pays a
         * FAILED renewal at checkout — which would leave them no way to pay with
         * a new card. Report that support only in exactly that situation (the
         * normal checkout form, which saves the new card), so the separate
         * My Account "Change payment method" screen stays switched off.
         * Every other feature check is unchanged.
         */
        public function supports($feature) {
            if ('subscription_payment_method_change_customer' === $feature && $this->is_wcs_failed_renewal_checkout()) {
                return true;
            }

            return parent::supports($feature);
        }

        /** True on the checkout page / checkout AJAX while the cart holds a failed renewal. */
        private function is_wcs_failed_renewal_checkout() {
            if (!$this->wcs_support_active() || !function_exists('wcs_cart_contains_failed_renewal_order_payment')) {
                return false;
            }

            // Conditional tags only work once the main query has run.
            if (!did_action('wp') || !empty($_GET['change_payment_method'])) {
                return false;
            }

            if (!function_exists('is_checkout') || !is_checkout()) {
                return false;
            }

            if (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
                return false;
            }

            if (!function_exists('WC') || !WC()->cart) {
                return false;
            }

            return (bool) wcs_cart_contains_failed_renewal_order_payment();
        }

        /**
         * Whether the current cart contains a product tagged `VIP` (the recurring
         * marker). Tags live on the PARENT product, so variations resolve to the
         * parent id — the same rule get_product_category_names() uses.
         */
        private function cart_has_vip_product() {
            if (!function_exists('WC') || !WC()->cart) {
                return false;
            }

            foreach (WC()->cart->get_cart() as $cart_item) {
                $product = isset($cart_item['data']) ? $cart_item['data'] : null;
                if (!$product) {
                    continue;
                }

                $tag_source_id = $product->is_type('variation')
                    ? $product->get_parent_id()
                    : $product->get_id();

                if (has_term(array('VIP', 'vip'), 'product_tag', $tag_source_id)) {
                    return true;
                }
            }

            return false;
        }

        /**
         * The first ordered line-item product carrying the `VIP` product tag, or
         * null. This is the server-side source of truth for whether a completed
         * order belongs to the recurring-billing flow.
         */
        private function get_first_vip_product($order) {
            foreach ($order->get_items() as $item) {
                $product = $item->get_product();
                if (!$product) {
                    continue;
                }

                $tag_source_id = $product->is_type('variation')
                    ? $product->get_parent_id()
                    : $product->get_id();

                if (has_term(array('VIP', 'vip'), 'product_tag', $tag_source_id)) {
                    return $product;
                }
            }

            return null;
        }

        private function get_error_message($result, $fallback = 'Payment failed.') {
            if (!empty($result['error']['message'])) {
                return $result['error']['message'];
            }

            if (!empty($result['message'])) {
                return $result['message'];
            }

            if (!empty($result['error'])) {
                return is_string($result['error']) ? $result['error'] : $fallback;
            }

            return $fallback;
        }

        private function clean_meta_value($value, $max_length = 450) {
            $value = is_scalar($value) ? (string) $value : '';
            $value = wp_strip_all_tags($value);
            $value = preg_replace('/\s+/', ' ', $value);
            $value = trim($value);

            if (strlen($value) > $max_length) {
                $value = substr($value, 0, $max_length);
            }

            return $value;
        }

        private function get_customer_name($order) {
            $name = trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name());

            if (empty($name)) {
                $name = $order->get_billing_email();
            }

            return $name;
        }

        private function get_shipping_name($order) {
            $shipping_name = trim($order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name());

            if (empty($shipping_name)) {
                $shipping_name = $this->get_customer_name($order);
            }

            return $shipping_name;
        }

        private function get_plain_billing_address($order) {
            $parts = array_filter(array(
                $order->get_billing_address_1(),
                $order->get_billing_address_2(),
                $order->get_billing_city(),
                $order->get_billing_state(),
                $order->get_billing_postcode(),
                $order->get_billing_country(),
            ));

            return implode(', ', $parts);
        }

        private function get_plain_shipping_address($order) {
            $line1 = $order->get_shipping_address_1();
            if (empty($line1)) {
                $line1 = $order->get_billing_address_1();
            }

            $line2 = $order->get_shipping_address_2();
            if (empty($line2)) {
                $line2 = $order->get_billing_address_2();
            }

            $city = $order->get_shipping_city();
            if (empty($city)) {
                $city = $order->get_billing_city();
            }

            $state = $order->get_shipping_state();
            if (empty($state)) {
                $state = $order->get_billing_state();
            }

            $postcode = $order->get_shipping_postcode();
            if (empty($postcode)) {
                $postcode = $order->get_billing_postcode();
            }

            $country = $order->get_shipping_country();
            if (empty($country)) {
                $country = $order->get_billing_country();
            }

            $parts = array_filter(array(
                $line1,
                $line2,
                $city,
                $state,
                $postcode,
                $country,
            ));

            return implode(', ', $parts);
        }

        private function get_line_items_payload($order) {
            $items = array();

            foreach ($order->get_items() as $item_id => $item) {
                $product = $item->get_product();

                $items[] = array(
                    'name'       => $this->clean_meta_value($item->get_name(), 200),
                    'quantity'   => (int) $item->get_quantity(),
                    'subtotal'   => (string) $order->get_line_subtotal($item, false, false),
                    'total'      => (string) $order->get_line_total($item, false, false),
                    'product_id' => $product ? (string) $product->get_id() : '',
                    'sku'        => $product ? $this->clean_meta_value($product->get_sku(), 100) : '',
                );
            }

            return $items;
        }

        /**
         * Best-effort resolution of the real shopper IP at the WordPress edge.
         *
         * The backend receives payments server-to-server (wp_remote_post), so the
         * connecting peer it sees is this WordPress/VPS host, not the buyer. The
         * shopper's true IP is only knowable here, so we resolve it and forward it
         * in the payload. Order matters: trusted edge/proxy headers first, then the
         * left-most X-Forwarded-For entry, then the raw REMOTE_ADDR fallback. Only a
         * well-formed, public (non-private/loopback) address is returned; the
         * backend also re-validates, so a bad value simply falls back there.
         *
         * @return string Resolved public IP, or '' when none could be determined.
         */
        private function get_client_ip() {
            $headers = array(
                'HTTP_CF_CONNECTING_IP', // Cloudflare
                'HTTP_TRUE_CLIENT_IP',   // Akamai / Cloudflare Enterprise
                'HTTP_X_REAL_IP',        // common reverse-proxy header
                'HTTP_X_FORWARDED_FOR',  // may be a comma-separated chain
                'REMOTE_ADDR',           // direct connection fallback
            );

            foreach ($headers as $header) {
                if (empty($_SERVER[$header])) {
                    continue;
                }

                $raw = wp_unslash($_SERVER[$header]);

                // X-Forwarded-For can be "client, proxy1, proxy2" — scan left→right
                // for the first public candidate.
                foreach (explode(',', $raw) as $candidate) {
                    $ip = $this->normalize_ip_candidate($candidate);
                    if ($ip !== '' && $this->is_public_ip($ip)) {
                        return $ip;
                    }
                }
            }

            return '';
        }

        /** Strip a port / IPv6 brackets / zone index and validate the IP format. */
        private function normalize_ip_candidate($value) {
            $ip = trim((string) $value);
            if ($ip === '') {
                return '';
            }

            // "[2001:db8::1]:443" -> "2001:db8::1"
            if (strpos($ip, '[') === 0) {
                $close = strpos($ip, ']');
                if ($close !== false) {
                    $ip = substr($ip, 1, $close - 1);
                }
            } elseif (substr_count($ip, ':') === 1 && filter_var(explode(':', $ip)[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                // "203.0.113.5:54321" -> "203.0.113.5"
                $ip = substr($ip, 0, strrpos($ip, ':'));
            }

            $ip = preg_replace('/%.*$/', '', $ip); // drop IPv6 zone index (fe80::1%eth0)

            // IPv4-mapped IPv6 (::ffff:203.0.113.5) -> 203.0.113.5
            if (preg_match('/^::ffff:(\d{1,3}(?:\.\d{1,3}){3})$/i', $ip, $m)) {
                $ip = $m[1];
            }

            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
        }

        /** A routable public address (rejects private / loopback / link-local / CGNAT). */
        private function is_public_ip($ip) {
            return (bool) filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
        }

        /** First product-category names for an ordered product (for order details). */
        private function get_product_category_names($product) {
            if (!$product) {
                return '';
            }

            // Variations carry no categories of their own — read the parent's.
            $category_source_id = $product->is_type('variation')
                ? $product->get_parent_id()
                : $product->get_id();

            $terms = get_the_terms($category_source_id, 'product_cat');

            if (empty($terms) || is_wp_error($terms)) {
                return '';
            }

            $names = wp_list_pluck($terms, 'name');

            return $this->clean_meta_value(implode(', ', $names), 200);
        }

        /** Variation/custom attributes for an order line item as name/value pairs. */
        private function get_item_attributes_payload($item) {
            $attributes = array();

            if (!method_exists($item, 'get_formatted_meta_data')) {
                return $attributes;
            }

            // Default args hide `_`-prefixed internal meta, so only customer-facing
            // attributes (e.g. variation options) are captured.
            foreach ($item->get_formatted_meta_data() as $meta) {
                $name  = isset($meta->display_key) ? $this->clean_meta_value($meta->display_key, 120) : '';
                $value = isset($meta->display_value) ? $this->clean_meta_value($meta->display_value, 300) : '';

                if ($name === '' && $value === '') {
                    continue;
                }

                $attributes[] = array(
                    'name'  => $name,
                    'value' => $value,
                );
            }

            return $attributes;
        }

        /**
         * WooCommerce order snapshot (products, per-unit prices, totals, tax,
         * shipping, coupons, fees) in MAJOR units. Internal/admin-only: the backend
         * stores it on the payment attempt for the Transaction detail view and the
         * price-mismatch review — it is never forwarded to Stripe and never affects
         * the charge (which uses the top-level cents `amount`).
         */
        private function get_order_details_payload($order) {
            $items = array();

            foreach ($order->get_items() as $item) {
                $product = $item->get_product();

                $items[] = array(
                    'name'         => $this->clean_meta_value($item->get_name(), 300),
                    // Parent product id (variation id is reported separately below).
                    'product_id'   => $item->get_product_id() ? (string) $item->get_product_id() : '',
                    'variation_id' => $item->get_variation_id() ? (string) $item->get_variation_id() : '',
                    'sku'          => $product ? $this->clean_meta_value($product->get_sku(), 120) : '',
                    'category'     => $this->get_product_category_names($product),
                    'quantity'     => (int) $item->get_quantity(),
                    // Per-unit listed price (ex-tax, pre-discount) — this is the
                    // "product price" the price-review compares to saved points.
                    'unit_price'   => (float) $order->get_item_subtotal($item, false, false),
                    'subtotal'     => (float) $order->get_line_subtotal($item, false, false),
                    'total'        => (float) $order->get_line_total($item, false, false),
                    'tax'          => (float) $order->get_line_tax($item),
                    'attributes'   => $this->get_item_attributes_payload($item),
                );
            }

            $coupons = array();
            foreach ($order->get_coupon_codes() as $code) {
                $clean = $this->clean_meta_value($code, 120);
                if ($clean !== '') {
                    $coupons[] = $clean;
                }
            }

            $fees = array();
            foreach ($order->get_fees() as $fee) {
                $fees[] = array(
                    'name'  => $this->clean_meta_value($fee->get_name(), 200),
                    'total' => (float) $fee->get_total(),
                );
            }

            return array(
                'currency'        => $order->get_currency(),
                'subtotal'        => (float) $order->get_subtotal(),
                'discount_total'  => (float) $order->get_total_discount(),
                'shipping_total'  => (float) $order->get_shipping_total(),
                'shipping_tax'    => (float) $order->get_shipping_tax(),
                'tax_total'       => (float) $order->get_total_tax(),
                'total'           => (float) $order->get_total(),
                'shipping_method' => $this->clean_meta_value($order->get_shipping_method(), 200),
                'coupons'         => $coupons,
                'fees'            => $fees,
                'items'           => $items,
            );
        }

        private function call_highstar_backend($payload, $order, $api_url = null) {
            // Checkout always uses the default endpoint; only subscription
            // renewals pass the renewal endpoint.
            $api_url = esc_url_raw($api_url ? $api_url : $this->highstar_api_url);

            $headers = array(
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            );

            $response = wp_remote_post($api_url, array(
                'timeout' => 60,
                'headers' => $headers,
                'body'    => wp_json_encode($payload),
            ));

            if (is_wp_error($response)) {
                return array(
                    'success' => false,
                    'message' => $response->get_error_message(),
                );
            }

            $status_code = (int) wp_remote_retrieve_response_code($response);
            $raw_body    = wp_remote_retrieve_body($response);
            $result      = json_decode($raw_body, true);

            if (!is_array($result)) {
                return array(
                    'success' => false,
                    'message' => 'Invalid response from High Star backend.',
                    'status'  => $status_code,
                );
            }

            if ($status_code < 200 || $status_code >= 300) {
                return array(
                    'success' => false,
                    'message' => $this->get_error_message($result, 'High Star backend payment failed.'),
                    'status'  => $status_code,
                    'result'  => $result,
                );
            }

            return array(
                'success' => true,
                'status'  => $status_code,
                'result'  => $result,
            );
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);

            if (!$order) {
                wc_add_notice('Invalid order.', 'error');
                return array('result' => 'failure');
            }

            $token_intent_id = isset($_POST['hsbt_token_intent_id'])
                ? sanitize_text_field(wp_unslash($_POST['hsbt_token_intent_id']))
                : '';

            if (empty($token_intent_id)) {
                wc_add_notice('Card tokenization failed. Please try again.', 'error');
                return array('result' => 'failure');
            }

            // Fresh per-submit idempotency nonce (see bt-checkout.js). The backend
            // uses it as the stable seed for its Stripe idempotency keys.
            $payment_nonce = isset($_POST['hsbt_payment_nonce'])
                ? sanitize_text_field(wp_unslash($_POST['hsbt_payment_nonce']))
                : '';

            // Reusable Basis Theory token minted client-side for VIP products only.
            // Empty for normal one-time products.
            $reusable_token_id = isset($_POST['hsbt_reusable_token_id'])
                ? sanitize_text_field(wp_unslash($_POST['hsbt_reusable_token_id']))
                : '';

            if (
                empty($this->bt_private_key) ||
                empty($this->connected_account_id)
            ) {
                wc_add_notice('Payment gateway is not configured.', 'error');
                return array('result' => 'failure');
            }

            // WooCommerce Subscriptions order (only possible when the opt-in
            // setting is on). Always false otherwise, so the checks below are
            // skipped and the normal flow is unchanged.
            $is_wcs_order = $this->is_wcs_order($order);

            if ($is_wcs_order) {
                // Renewals can only be charged if the card was saved — don't take
                // a subscription order without it.
                if (empty($reusable_token_id)) {
                    wc_add_notice('We could not save your card for future subscription payments. Please try again.', 'error');
                    return array('result' => 'failure');
                }

                // Nothing due today (e.g. free trial): save the card, no charge.
                if ((float) $order->get_total() <= 0) {
                    $this->save_wcs_payment_token($order, $reusable_token_id);
                    $order->add_order_note('High Star: card saved for subscription renewals (no payment due today).');
                    $order->payment_complete();

                    WC()->cart->empty_cart();

                    return array(
                        'result'   => 'success',
                        'redirect' => $this->get_return_url($order),
                    );
                }
            }

            $amount   = (int) round((float) $order->get_total() * 100);
            $currency = strtolower($order->get_currency());

            $billing_name    = $this->get_customer_name($order);
            $shipping_name   = $this->get_shipping_name($order);
            $billing_address = $this->get_plain_billing_address($order);
            $shipping_addr   = $this->get_plain_shipping_address($order);
            $client_ip       = $this->get_client_ip();

            $payload = array(
                'account_id'        => $this->connected_account_id,
                'token_intent_id'   => $token_intent_id,
                'private_proxy_key' => $this->bt_private_key,

                'amount'      => $amount,
                'currency'    => $currency,
                'order_id'    => (string) $order_id,
                'order_key'   => $order->get_order_key(),
                'order_total' => (string) $order->get_total(),

                // Real shopper IP resolved at the WordPress edge. The backend
                // reads client_ip/ip_address for the transaction audit trail
                // (server-to-server calls can't see the buyer's IP otherwise).
                'client_ip'   => $client_ip,
                'ip_address'  => $client_ip,

                'customer_data' => array(
                    'id'    => (string) $order->get_customer_id(),
                    'name'  => $billing_name,
                    'email' => $order->get_billing_email(),
                    'phone' => $order->get_billing_phone(),
                ),

                'billing_data' => array(
                    'first_name'  => $order->get_billing_first_name(),
                    'last_name'   => $order->get_billing_last_name(),
                    'name'        => $billing_name,
                    'email'       => $order->get_billing_email(),
                    'phone'       => $order->get_billing_phone(),
                    'address'     => $billing_address,
                    'line1'       => $order->get_billing_address_1(),
                    'line2'       => $order->get_billing_address_2(),
                    'city'        => $order->get_billing_city(),
                    'state'       => $order->get_billing_state(),
                    'postal_code' => $order->get_billing_postcode(),
                    'country'     => $order->get_billing_country(),
                ),

                'shipping_data' => array(
                    'name'        => $shipping_name,
                    'phone'       => $order->get_billing_phone(),
                    'address'     => $shipping_addr,
                    'line1'       => $order->get_shipping_address_1() ? $order->get_shipping_address_1() : $order->get_billing_address_1(),
                    'line2'       => $order->get_shipping_address_2() ? $order->get_shipping_address_2() : $order->get_billing_address_2(),
                    'city'        => $order->get_shipping_city() ? $order->get_shipping_city() : $order->get_billing_city(),
                    'state'       => $order->get_shipping_state() ? $order->get_shipping_state() : $order->get_billing_state(),
                    'postal_code' => $order->get_shipping_postcode() ? $order->get_shipping_postcode() : $order->get_billing_postcode(),
                    'country'     => $order->get_shipping_country() ? $order->get_shipping_country() : $order->get_billing_country(),
                    'method'      => $order->get_shipping_method(),
                ),

                'metadata' => array(
                    'woo_order_id'      => (string) $order_id,
                    'payment_source'    => 'WooCommerce',
                    'gateway'           => 'High Star Payment Gateway',
                    'charge_type'       => 'direct_charge',
                    'connected_account' => $this->connected_account_id,
                    'customer_email'    => $this->clean_meta_value($order->get_billing_email()),
                    'customer_phone'    => $this->clean_meta_value($order->get_billing_phone()),
                    'order_currency'    => $this->clean_meta_value($order->get_currency()),
                    'order_total'       => $this->clean_meta_value($order->get_total()),
                ),

                'line_items' => $this->get_line_items_payload($order),

                // Full order snapshot (per-unit prices, totals, tax, shipping,
                // coupons, fees) for the backend Transaction detail view and the
                // price-mismatch review. Internal only — never sent on to Stripe.
                'order_details' => $this->get_order_details_payload($order),

                // Fresh per-submit nonce — the backend's preferred idempotency seed.
                'payment_nonce' => $payment_nonce,

                // Legacy order-level key. Kept for backward compatibility only; the
                // backend no longer seeds Stripe idempotency from it (it is constant
                // for the whole order and caused "same key, different parameters").
                'idempotency_key' => 'woo_' . $order_id . '_' . $order->get_order_key(),
            );

            // VIP-tagged products belong to the recurring-billing flow. Include a
            // `recurring` block so the backend registers the subscription and stores
            // the reusable payment reference AFTER the initial charge succeeds.
            // Non-VIP orders never include it, so the one-time flow is unchanged.
            // WooCommerce Subscriptions orders never include it either: WooCommerce
            // bills those renewals itself, so VIP must not bill them a second time.
            $vip_product = $is_wcs_order ? null : $this->get_first_vip_product($order);
            if ($vip_product) {
                $payload['recurring'] = array(
                    'is_recurring'      => true,
                    'reusable_token_id' => $reusable_token_id,
                    'product_id'        => (string) $vip_product->get_id(),
                    'product_name'      => $this->clean_meta_value($vip_product->get_name(), 300),
                    'environment'       => $this->bt_environment,
                );
            }

            $api_result = $this->call_highstar_backend($payload, $order);

            if (empty($api_result['success'])) {
                $message = !empty($api_result['message'])
                    ? $api_result['message']
                    : 'Payment failed through High Star backend.';

                $order->add_order_note('High Star backend payment failed: ' . $message);
                wc_add_notice($message, 'error');

                return array('result' => 'failure');
            }

            $result = $api_result['result'];

            if (empty($result['success'])) {
                $message = $this->get_error_message($result, 'Payment failed.');
                $order->add_order_note('High Star backend payment failed: ' . $message);
                wc_add_notice($message, 'error');

                return array('result' => 'failure');
            }

            $payment_intent_id = !empty($result['payment_intent_id']) ? $result['payment_intent_id'] : '';
            $stripe_status     = !empty($result['status']) ? $result['status'] : '';
            $app_fee_amount    = isset($result['application_fee_amount']) ? (int) $result['application_fee_amount'] : 0;

            $order->add_order_note('High Star backend payment status: ' . $stripe_status);

            if (!empty($payment_intent_id)) {
                $order->add_order_note('Stripe PaymentIntent ID: ' . $payment_intent_id);
            }

            $order->add_order_note('Direct charge connected account: ' . $this->connected_account_id);

            if ($app_fee_amount > 0) {
                $order->add_order_note(
                    'Application fee amount: ' . wc_price($app_fee_amount / 100, array('currency' => strtoupper($currency)))
                );
            }

            if (in_array($stripe_status, array('succeeded', 'processing'), true)) {
                // Save the card on the subscription(s) BEFORE payment_complete(),
                // which is when WooCommerce Subscriptions activates them.
                if ($is_wcs_order) {
                    $this->save_wcs_payment_token($order, $reusable_token_id);
                }

                $order->payment_complete($payment_intent_id);
                $order->add_order_note('Payment successful through High Star backend. Stripe PaymentIntent: ' . $payment_intent_id);

                WC()->cart->empty_cart();

                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url($order),
                );
            }

            if ($stripe_status === 'requires_action') {
                wc_add_notice('This card requires additional authentication. Please use another card or try again.', 'error');
                return array('result' => 'failure');
            }

            $message = 'Payment failed. Stripe status: ' . $stripe_status;
            $order->add_order_note($message);
            wc_add_notice($message, 'error');

            return array('result' => 'failure');
        }
    }
}

add_filter('woocommerce_payment_gateways', 'hsbt_add_gateway');

function hsbt_add_gateway($gateways) {
    $gateways[] = 'WC_Gateway_HSBT';
    return $gateways;
}
