<?php

/**
 * Migration 1.5.0.
 *
 * Shops that update keep the hosted checkout; only a new install starts with Voucherly components.
 */
defined('ABSPATH') || exit;

function voucherly_migrate_1_5_0_up()
{
    $settings = get_option('woocommerce_voucherly_settings');
    if (!is_array($settings) || isset($settings['checkoutMode'])) {
        return;
    }

    $settings['checkoutMode'] = 'hosted';
    update_option('woocommerce_voucherly_settings', $settings);
}

function voucherly_migrate_1_5_0_down()
{
    $settings = get_option('woocommerce_voucherly_settings');
    if (!is_array($settings) || !isset($settings['checkoutMode'])) {
        return;
    }

    unset($settings['checkoutMode']);
    update_option('woocommerce_voucherly_settings', $settings);
}
