<?php

defined('ABSPATH') || exit;

// One checkout row of Voucherly::getComponentRows(), paid inline with the Voucherly.js component; the order is then saved on the Voucherly gateway.
final class Voucherly_Gateway_Row extends WC_Payment_Gateway
{
    private array $allowed;

    private array $icons;

    public function __construct(object $row)
    {
        $this->id = 'voucherly_'.$row->id;
        $this->title = (string) $row->name;
        $this->allowed = (array) $row->allowed;
        $this->icons = (array) $row->icons;
        // Empty titles make WooCommerce treat the row as a shell of the Voucherly gateway, so Settings > Payments lists Voucherly alone.
        $this->method_title = '';
        $this->method_description = '';
        $this->enabled = 'yes';
        // An express row draws nothing inside: its button takes the place of Place order.
        $this->has_fields = !$row->express;
        $this->supports = ['products'];
    }

    public function is_available()
    {
        if (!parent::is_available() || is_checkout_pay_page()) {
            return false;
        }

        if ([Voucherly::WALLET_GATEWAY_ID] === $this->allowed) {
            // A customer without credit still sees the row, to top it up from the checkout.
            return null !== voucherly_gateway()->getCustomerWalletAmount();
        }

        if ([Voucherly::PREPAID_GATEWAY_ID] === $this->allowed) {
            return voucherly_gateway()->hasPrepaidBalance();
        }

        return [Voucherly::MEAL_VOUCHER_TYPE] !== $this->allowed || voucherly_gateway()->hasRemainingVoucherAmount();
    }

    // The classic checkout prints the title as it is, so the credit and prepaid rows carry their balance under it.
    public function get_title()
    {
        $title = parent::get_title();
        $note = null;
        if (!is_admin() && [Voucherly::WALLET_GATEWAY_ID] === $this->allowed) {
            $note = voucherly_gateway()->getWalletNote();
        } elseif (!is_admin() && [Voucherly::PREPAID_GATEWAY_ID] === $this->allowed) {
            $note = voucherly_gateway()->getPrepaidNote();
        }

        if (null === $note) {
            return $title;
        }

        return '<span class="voucherly_row_title"><span>'.esc_html($title).'</span><small class="voucherly_row_note">'.esc_html($note).'</small></span>';
    }

    public function get_icon()
    {
        if ([] === $this->icons) {
            return '';
        }

        $icons = '';
        foreach ($this->icons as $src) {
            $icons .= '<img src="'.esc_url($src).'" alt="" class="voucherly_icon" />';
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
        return apply_filters('woocommerce_gateway_icon', '<span class="voucherly_row_icons">'.$icons.'</span>', $this->id);
    }

    public function payment_fields()
    {
        echo '<div class="voucherly-component" id="'.esc_attr('voucherly-component-'.$this->id).'"></div>';
    }

    public function process_payment($order_id)
    {
        return voucherly_gateway()->processComponentPayment(wc_get_order($order_id));
    }
}
