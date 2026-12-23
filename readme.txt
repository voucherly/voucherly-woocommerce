=== Voucherly ===
Contributors: voucherly
Tags: voucherly, meal vouchers, buoni pasto, welfare, payments
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.6.0
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Accept meal voucher payments on your online store with Voucherly. The best way to use meal vouchers!

== Description ==

Voucherly lets you accept digital payments with meal vouchers (buoni pasto), cards and alternative payment methods, affordably and securely. That makes it the best solution for your business!

It is just as easy for your customers:
- Select Voucherly on the checkout page.
- Choose their favourite meal vouchers and decide the amount to pay.
- Pay the remaining balance with other payment methods.
- The order is complete. All that is left is to wait for it to arrive!

A simple process lowers the barriers for customers and reduces abandoned carts at checkout.

To activate the service, complete the onboarding at [https://dashboard.voucherly.it](https://dashboard.voucherly.it). Registration is free, with no activation or cancellation fees.
By using the service you fully and unconditionally accept:
 - [Terms of Service](https://legal.voucherly.it/category/terms-of-service).
 - [Privacy Policy](https://legal.voucherly.it/privacy/privacy-policy).

For more information, visit [https://voucherly.it](https://voucherly.it).

The source code, including the unminified JavaScript and its build tools, is available at [https://github.com/voucherly/voucherly-woocommerce](https://github.com/voucherly/voucherly-woocommerce).

**Ready in minutes**
Create an account, enter your business details, configure your payment methods and start collecting payments right away.

**Grow your sales**
Increase your sales by attracting new customers who want to spend their meal vouchers.

**Everything under control**
Monitor sales, generate reports and manage your operations from a single interface.

== External services ==

This plugin connects to the Voucherly API (https://api.voucherly.it) to process payments. A Voucherly account is required.

* When a customer places an order, the plugin sends the order lines (product names, descriptions, images, prices, taxes), discounts, shipping costs and the customer's name, email, country and billing address to create the payment, then redirects the customer to the Voucherly hosted checkout (https://checkout.voucherly.it).
* With Voucherly components, the recommended checkout, each Voucherly payment method is its own row at checkout and the customer pays on the checkout page. The page loads the Voucherly.js script (https://js.voucherly.it), which shows the payment form from the Voucherly checkout (https://checkout.voucherly.it). When the checkout page is shown, the plugin sends the cart lines, discounts and shipping costs to learn which Voucherly methods can pay the cart, and shows only those. When the customer selects one of these rows, it sends them with the customer's name, email and country to create the payment, sends them again when the cart changes, and adds the order number once the order is placed.
* When the site's developer provides it through the `voucherly_payment_store` filter, the plugin also sends the store of the order (the store's own identifiers and name, or its Voucherly ID) with the payment, and sends the new store when the customer changes it before paying.
* When the site's developer provides it through the `voucherly_payment_company` filter, the plugin also sends the customer's company (its own ID and name, or its Voucherly ID) with the payment, and reads from the Voucherly API the prepaid amount the company gives the customer, to show it at checkout.
* For logged-in customers, the plugin reads their Voucherly credit from the Voucherly API to show it at checkout.
* When Voucherly confirms a payment, the plugin reads the payment status from the Voucherly API to complete the order.
* Refunds requested from WooCommerce are sent to the Voucherly API.
* For logged-in customers, the plugin reads their saved payment methods from the Voucherly API to show them at checkout.
* Once a day, and when the settings are saved, the plugin reads the list of payment methods enabled on the merchant's Voucherly account to show their icons at checkout.

The service is provided by Voucherly: [Terms of Service](https://legal.voucherly.it/category/terms-of-service), [Privacy Policy](https://legal.voucherly.it/privacy/privacy-policy).

== Frequently Asked Questions ==

= Can another plugin change the order lines sent to Voucherly? =

Yes, through the `voucherly_payment_line` filter. It receives the `VoucherlyApi\Request\PaymentLineRequest` of each product, the item and the order, and must return a `PaymentLineRequest`; any other value is ignored. With Voucherly components the payment is created before the order exists, so the item is the cart item and the order is `null`; with the hosted checkout and on the order's payment page the item is the order item, which answers the same keys, such as `$item['product_id']`. For example, to send a product as non-food:

`add_filter('voucherly_payment_line', function ($line, $item, $order) {
    if (123 === $item['product_id']) {
        $line->product->lineType = \VoucherlyApi\Enum\LineType::NON_FOOD;
    }
    return $line;
}, 10, 3);`

= Can a payment be assigned to one of the merchant's stores? =

Yes, through the `voucherly_payment_store` filter. It receives `null` and the order, and returns either a `VoucherlyApi\Request\CreatePaymentRequestStore`, which names the store by your own identifiers `externalId1` and `externalId2`, or the ID of a Voucherly store such as `sto_01jkqh8ksaeszr3kme0vcq0hbz`; any other value sends no store. When no store matches your identifiers, Voucherly creates one with the `name` you send. With Voucherly components the payment is created before the order exists, so the order is `null` and the store has to come from the customer's session. When the store changes before anything is paid, the plugin moves the payment to the new store; once part of it is paid, the payment keeps its store. The checkout also shows the payment methods of that store, which can differ from the merchant's default, unless your API key has a payment gateway configuration of its own. For example:

`add_filter('voucherly_payment_store', function ($store, $order) {
    $store = new \VoucherlyApi\Request\CreatePaymentRequestStore();
    $store->externalId1 = 'MI01';
    $store->name = 'Milano Centro';
    return $store;
}, 10, 2);`

= Can customers pay with the prepaid amount their company gives them? =

Yes, through the `voucherly_payment_company` filter, when the customer's company lives in your site's data, for example in a B2B or corporate-welfare plugin. It receives `null` and the order, and returns either a `VoucherlyApi\Request\CreatePaymentRequestCompany`, which names the company by your own `referenceId` and its `name`, or the ID of a Voucherly company; any other value sends no company. When no company matches your `referenceId`, Voucherly creates one, and the customer of the payment joins it. With Voucherly components, a logged-in customer whose company has an active prepaid policy on Voucherly sees a prepaid row at checkout, with the amount still available. The payment is created before the order exists, so the order is `null` and the company has to come from the logged-in user. When the company changes before anything is paid, the plugin creates a new payment. For example:

`add_filter('voucherly_payment_company', function ($company, $order) {
    $company = new \VoucherlyApi\Request\CreatePaymentRequestCompany();
    $company->referenceId = 'ACME';
    $company->name = 'Acme S.p.A.';
    return $company;
}, 10, 2);`

= Can I keep other payment methods enabled next to Voucherly? =

Yes. With Voucherly components a customer can pay part of the order with meal vouchers and the rest with any other Voucherly method. Once part is paid, the checkout shows only the Voucherly methods, because another payment method would charge the whole order again. To pay with another method instead, the customer cancels the Voucherly payment from the checkout page and what was paid is refunded.

Payment buttons that other plugins show outside the checkout, such as express buttons on the cart or product page, create the order on their own and do not know about the partial payment: a customer who uses one after paying part with Voucherly pays the whole order again. If you use Voucherly for meal vouchers, the safest setup is to keep Voucherly as the only payment method, or to turn off express buttons outside the checkout.

== Changelog ==
= 1.6.0 =
* With Voucherly components the checkout shows only the Voucherly methods that can pay the cart, in both the classic and the block checkout: a method below its minimum amount, meal vouchers when nothing left in the cart can be paid with them, and the Voucherly credit or company prepaid allowance the customer cannot use are left out
* When "Confirm the payment" is an order status, a paid order goes on hold, so the merchant can remove the products missing after picking; the confirmation then charges only the products delivered
* Coupons and negative fees go to Voucherly with their name and code, shown on the payment page, and the confirmation sends back what each one takes off the delivered order, also for a coupon applied in the admin; positive fees are sent as their own lines
* The payment matches the order total to the cent also on shops with prices entered excluding tax
* Fix the order's payment page, which charged the cart instead of the order and failed with an empty cart
* Update voucherly/voucherly-php-sdk to 2.6.0

= 1.5.1 =
* Fix the payment refused by Voucherly, in both the hosted checkout and Voucherly components, on shops with prices entered excluding tax
* Voucherly components are drawn without the box and arrow that WooCommerce and themes such as Astra put around payment methods
* When Apple Pay or Google Pay shows no button on the customer's device, the express row says so and asks to choose another method

= 1.5.0 =
* New Checkout setting: with Voucherly components, the default on a new install, each Voucherly payment method gets its own row at checkout and the customer pays without leaving the shop, in both the classic and the block checkout; shops that update keep the hosted checkout
* Meal vouchers share one "Pay with meal vouchers" row; names, logos and order of the rows come from Voucherly
* Express methods such as Apple Pay and Google Pay pay in one click with their own button in place of Place order
* Apple Pay and Google Pay rows are shown only where the customer's browser can pay with them
* The customer can pay part of the order with meal vouchers and the rest with another Voucherly method, or cancel the payment and get back what was paid; other payment methods are hidden until the order is paid
* Saved cards are listed among the WooCommerce saved payment methods in the block checkout and inside their row in the classic checkout, and can also pay the rest after a partial payment
* Customers can pay with their Voucherly credit and top it up at checkout
* Company prepaid allowance, through the new voucherly_payment_company filter
* New voucherly_payment_store filter to assign the payment to one of the merchant's stores; the checkout shows the payment methods of that store
* The billing and shipping details of the order, kept up to date as the customer fills them in, go to Voucherly with the payment and prefill the forms of payment methods such as Floa
* Remove the "Finalize unhandled payments" cron and its settings: Voucherly refunds a payment whose callback fails, so no paid payment is left behind an unpaid order
* New "Confirm the payment" setting: confirm every Voucherly payment as soon as the customer pays, or when the order reaches a chosen status and cancel it when the order is cancelled before; left empty, the auto-confirm of the Voucherly Dashboard applies as before
* When Voucherly issues receipts and invoices for the merchant, the customer can ask for the invoice among the billing details, with the tax code of a private person or the VAT number, SDI code and PEC of a business; Voucherly issues the invoice, or the receipt when none is asked, and the order keeps the invoice data
* Update voucherly/voucherly-php-sdk to 2.5.0

= 1.4.0 =
* Title and description of the payment method can be changed in the settings, for both the classic and the block checkout
* Option to hide the logos of the payment methods at checkout
* New "Categories excluded from meal vouchers" setting: products in these categories are always sent as non-food
* New voucherly_payment_line filter to adjust the order lines sent to Voucherly
* Update voucherly/voucherly-php-sdk to 2.1.0
* Tested up to WordPress 7.2

= 1.3.0 =
* Requires WordPress 6.5 or later and PHP 7.4 or later, tested up to WordPress 7.1
* Update voucherly/voucherly-php-sdk to 2.0.0
* Fix "Category for food products", which sent every product as non-food
* Fix cancellation of pending orders whose Voucherly payment was cancelled, voided or expired
* Fix fatal error at checkout when a product has no featured image
* Fix fatal error when saving an invalid API key
* Show an error instead of a fatal error when Voucherly cannot be reached from the settings page
* Make the payment callback idempotent when Voucherly delivers the same payment more than once
* Show a card saved during a payment at the next checkout without waiting for the cache to expire
* Hide expired saved cards
* Hide manual and custom payment methods from the checkout icons
* Fix "translation loading triggered too early" notice
* Fix the Voucherly Dashboard link in the configuration notice
* Plugin Check fixes

= 1.2.0 =
* Fix usermeta keys (with migration)
