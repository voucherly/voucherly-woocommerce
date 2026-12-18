<?php

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined('ABSPATH') || exit;

/**
 * Voucherly_Blocks class.
 *
 * @extends AbstractPaymentMethodType
 */
final class Voucherly_Blocks extends AbstractPaymentMethodType
{
    /**
     * Payment method name defined by payment methods extending this class.
     *
     * @var string
     */
    protected $name = 'voucherly';

    /**
     * Initializes the payment method type.
     */
    public function initialize()
    {
        $this->settings = get_option('woocommerce_voucherly_settings', []);
    }

    /**
     * Returns if this payment method should be active. If false, the scripts will not be enqueued.
     *
     * @return bool
     */
    public function is_active()
    {
        if ('no' === $this->get_setting('enabled')) {
            return false;
        }

        return true;
    }

    /**
     * Returns an array of scripts/handles to be registered for this payment method.
     *
     * @return array
     */
    public function get_payment_method_script_handles()
    {
        $script_path = '/assets/js/frontend/blocks.js';
        $script_asset_path = Voucherly::plugin_abspath().'assets/js/frontend/blocks.asset.php';
        $script_asset = file_exists($script_asset_path)
            ? require ($script_asset_path)
            : [
                'dependencies' => [],
                'version' => '1.5.1',
            ];
        $script_url = Voucherly::plugin_url().$script_path;

        $dependencies = $script_asset['dependencies'];
        if ([] !== Voucherly::getComponentRows()) {
            voucherly_gateway()->registerComponentScript();
            $dependencies[] = 'voucherly-js';
        }

        wp_register_script(
            'voucherly-payments-blocks',
            $script_url,
            $dependencies,
            $script_asset['version'],
            true
        );

        if (function_exists('wp_set_script_translations')) {
            wp_set_script_translations('voucherly-payments-blocks', 'voucherly', Voucherly::plugin_abspath());
        }

        return ['voucherly-payments-blocks'];
    }

    /**
     * Returns an array of key=>value pairs of data made available to the payment methods script.
     *
     * @return array
     */
    public function get_payment_method_data()
    {
        $componentRows = [] !== Voucherly::getComponentRows();

        return [
            'title' => $this->get_setting('title') ?: Voucherly::TITLE,
            'description' => $this->get_setting('description', Voucherly::DESCRIPTION),
            'icon' => Voucherly::plugin_url().'/logo.svg',
            'icons' => $this->get_icons(),
            'supports' => array_merge(Voucherly::SUPPORTS, ['tokenization']),
            // With the component rows the single Voucherly row is off, and the component shows the saved cards inside each card row: Blocks would otherwise list them on top and pick one, on a row that cannot pay.
            'showSavedCards' => !$componentRows,
            'showSaveOption' => false,
            'component' => $componentRows ? voucherly_gateway()->getComponentSettings() : null,
        ];
    }

    private function get_icons()
    {
        if ('no' === $this->get_setting('showIcons')) {
            return [];
        }

        return Voucherly::getCheckoutGateways(Voucherly::getGatewaysJson());
    }
}
