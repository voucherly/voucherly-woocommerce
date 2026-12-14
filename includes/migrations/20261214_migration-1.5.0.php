<?php

/**
 * Migration 1.5.0.
 *
 * Shops that update keep the hosted checkout; only a new install starts with Voucherly components.
 * The finalize cron is gone: Voucherly refunds a payment whose callback fails, so no paid payment is left behind an unpaid order.
 */
defined('ABSPATH') || exit;

function voucherly_migrate_1_5_0_up()
{
    wp_clear_scheduled_hook('voucherly_finalize_orders_event');

    $settings = get_option('woocommerce_voucherly_settings');
    if (!is_array($settings)) {
        return;
    }

    if (!isset($settings['checkoutMode'])) {
        $settings['checkoutMode'] = 'hosted';
    }
    unset($settings['finalizeUnhandledTransactions'], $settings['finalizeMaxHours']);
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
