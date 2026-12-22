<?php

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/*
 * Plugin Name: Voucherly
 * Plugin URI: https://github.com/voucherly/voucherly-woocommerce
 * Description: Accetta buoni pasto con il tuo ecommerce. Non perdere neanche una vendita, incassa online in totale sicurezza e in qualsiasi modalità. Il modo migliore per usare i buoni pasto!
 * Author: Voucherly
 * Author URI: https://voucherly.it/
 * Version: 1.6.0
 * Requires Plugins: woocommerce
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Text Domain: voucherly
 * Domain Path: /languages/
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html.
 */
defined('ABSPATH') || exit;

add_action('before_woocommerce_init', static function () {
    if (class_exists(FeaturesUtil::class)) {
        FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
add_action('plugins_loaded', 'voucherly_init', 0);
add_filter('cron_schedules', 'voucherly_cron_schedule');

function voucherly_init()
{
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    require_once __DIR__.'/includes/migrations/_voucherly-migrator.php';
    Voucherly_Migrator::run();

    include_once 'voucherly.php';

    require_once __DIR__.'/includes/class-voucherly-gateway-row.php';

    require_once __DIR__.'/includes/class-voucherly-invoice-fields.php';
    Voucherly_Invoice_Fields::register();

    // Make the Voucherly gateway available to WC.
    add_filter('woocommerce_payment_gateways', 'voucherly_add_gateway', 15);
    function voucherly_add_gateway($methods)
    {
        $methods[] = 'Voucherly';

        foreach (Voucherly::getComponentRows() as $row) {
            $methods[] = new Voucherly_Gateway_Row($row);
        }

        return $methods;
    }

    // The rows keep Voucherly's order, the one of its hosted page, which comes from the checkout of Voucherly's API: the merchant cannot see them in Settings > Payments, so an order saved there would be stale.
    // They take the place of Voucherly in the saved order, which still decides where Voucherly sits among the other gateways.
    add_filter('option_woocommerce_gateway_order', 'voucherly_gateway_order');
    function voucherly_gateway_order($ordering)
    {
        $rows = Voucherly::getComponentRows();
        if (!is_array($ordering) || [] === $rows || !isset($ordering['voucherly'])) {
            return $ordering;
        }

        asort($ordering, SORT_NUMERIC);
        $ids = [];
        foreach (array_keys($ordering) as $id) {
            if (0 === strpos((string) $id, 'voucherly_')) {
                continue;
            }
            $ids[] = $id;
            if ('voucherly' === $id) {
                foreach ($rows as $row) {
                    $ids[] = 'voucherly_'.$row->id;
                }
            }
        }

        return array_flip($ids);
    }

    // WooCommerce also checks this list when the order is placed, so no request can pay the rest with another gateway.
    add_filter('woocommerce_available_payment_gateways', 'voucherly_available_payment_gateways');
    function voucherly_available_payment_gateways($gateways)
    {
        if (!is_array($gateways) || (is_admin() && !wp_doing_ajax()) || is_checkout_pay_page() || [] === Voucherly::getComponentRows() || !voucherly_gateway()->hasPartialPayment()) {
            return $gateways;
        }

        return array_filter($gateways, static function ($gateway) {
            return 0 === strpos((string) $gateway->id, 'voucherly_');
        });
    }

    // Classic and block checkout both create the order lines through WC_Checkout::create_order_line_items().
    add_action('woocommerce_checkout_create_order_line_item', 'voucherly_checkout_create_order_line_item', 10, 2);
    function voucherly_checkout_create_order_line_item($item, $cartItemKey)
    {
        $item->update_meta_data(Voucherly::LINE_ID_META, (string) $cartItemKey);
    }

    add_action('woocommerce_order_status_changed', 'voucherly_order_status_changed', 10, 4);
    function voucherly_order_status_changed($orderId, $from, $to, $order)
    {
        voucherly_gateway()->onOrderStatusChanged($order, $to);
    }

    add_action('wc_ajax_voucherly_payment', 'voucherly_ajax_payment');
    function voucherly_ajax_payment()
    {
        voucherly_gateway()->ajax_payment();
    }

    add_action('wc_ajax_voucherly_cancel_payment', 'voucherly_ajax_cancel_payment');
    function voucherly_ajax_cancel_payment()
    {
        voucherly_gateway()->ajax_cancel_payment();
    }

    // Registers WooCommerce Blocks integration.
    add_action('woocommerce_blocks_loaded', 'voucherly_woocommerce_block_support');
    function voucherly_woocommerce_block_support()
    {
        if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
            require_once 'includes/blocks/voucherly-blocks.php';
            add_action(
                'woocommerce_blocks_payment_method_type_registration',
                static function (PaymentMethodRegistry $payment_method_registry) {
                    $payment_method_registry->register(new Voucherly_Blocks());
                }
            );
        }

        // The credit and prepaid notes change after a partial payment, and Blocks reads the cart again then, not the page's settings.
        if (function_exists('woocommerce_store_api_register_endpoint_data')) {
            woocommerce_store_api_register_endpoint_data([
                'endpoint' => 'cart',
                'namespace' => 'voucherly',
                'data_callback' => 'voucherly_store_api_cart_data',
                'schema_callback' => 'voucherly_store_api_cart_schema',
                'schema_type' => ARRAY_A,
            ]);
        }
    }

    function voucherly_store_api_cart_data(): array
    {
        if ([] === Voucherly::getComponentRows()) {
            return ['walletNote' => null, 'prepaidNote' => null];
        }

        return ['walletNote' => voucherly_gateway()->getWalletNote(), 'prepaidNote' => voucherly_gateway()->getPrepaidNote()];
    }

    function voucherly_store_api_cart_schema(): array
    {
        return [
            'walletNote' => ['description' => 'The balance of the Voucherly credit shown under its payment method.', 'type' => ['string', 'null'], 'context' => ['view', 'edit'], 'readonly' => true],
            'prepaidNote' => ['description' => 'The prepaid quota left shown under its payment method.', 'type' => ['string', 'null'], 'context' => ['view', 'edit'], 'readonly' => true],
        ];
    }

    add_filter('plugin_action_links_'.plugin_basename(__FILE__), 'voucherly_action_links');
    function voucherly_action_links($links)
    {
        $pluginLinks = [
            '<a href="'.admin_url('admin.php?page=wc-settings&tab=checkout&section=voucherly').'">'.__('Settings', 'voucherly').'</a>',
        ];

        return array_merge($pluginLinks, $links);
    }

    add_filter('woocommerce_get_customer_payment_tokens', 'voucherly_get_customer_payment_tokens', 10, 3);
    function voucherly_get_customer_payment_tokens($tokens, $customer_id, $gateway_id)
    {
        $filteredTokens = (new Voucherly())->getVoucherlyCustomerPaymentMethodsAsWoocommercePaymentTokens($customer_id, $gateway_id);
        if (!empty($filteredTokens)) {
            $tokens = $filteredTokens;
        }

        return $tokens;
    }

    add_filter('woocommerce_payment_methods_list_item', 'voucherly_payment_methods_list_item', 10, 2);
    function voucherly_payment_methods_list_item($item, $payment_token)
    {
        // The component row pays a saved card with Voucherly.submit(), which takes the Voucherly id of the card.
        if (0 === strpos($payment_token->get_gateway_id(), 'voucherly_')) {
            $item['method']['voucherlyMethodId'] = $payment_token->get_token();
        }

        return $item;
    }

    add_action('voucherly_update_payment_gateways_event', 'voucherly_update_payment_gateways');
    function voucherly_update_payment_gateways()
    {
        $model = new Voucherly();
        $model->update_payment_gateways();
    }
}

function voucherly_gateway(): Voucherly
{
    return WC()->payment_gateways()->payment_gateways()['voucherly'];
}

/**
 * Add more cron schedules.
 *
 * @param array $schedules list of WP scheduled cron jobs
 *
 * @return array
 */
function voucherly_cron_schedule($schedules)
{
    $schedules['every_day'] = [
        'interval' => 86400,
        'display' => 'Every day',
    ];

    return $schedules;
}

function voucherly_activate()
{
    if (!wp_next_scheduled('voucherly_update_payment_gateways_event')) {
        wp_schedule_event(time(), 'every_day', 'voucherly_update_payment_gateways_event'); // voucherly_update_payment_gateways_event is a hook
    }
}
register_activation_hook(__FILE__, 'voucherly_activate');

function voucherly_deactivate()
{
    wp_clear_scheduled_hook('voucherly_update_payment_gateways_event');
}
register_deactivation_hook(__FILE__, 'voucherly_deactivate');
