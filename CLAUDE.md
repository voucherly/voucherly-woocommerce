# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

WooCommerce payment gateway plugin for Voucherly (Italian meal voucher payments). Supports both classic WooCommerce checkout and modern WooCommerce Blocks checkout.

## Build & Development Commands

```bash
# JavaScript (WooCommerce Blocks frontend)
npm run build          # Production build (resources/js → assets/js)
npm start              # Watch mode for development

# PHP code formatting
composer exec php-cs-fixer fix

# Translations
npm run i18n:build     # Build .pot + JSON translation files

# Packaging
scripts/generate-package-zip.bat   # Create distributable ZIP

# Local test environment (Docker: WordPress + WooCommerce + Plugin Check, plugin mounted live)
npm run env:start        # http://localhost:8888, admin / password
npm run env:tunnel       # Public HTTPS URL (Voucherly rejects non-HTTPS callback URLs); prints URL and a new admin password
npm run env:tunnel-stop
npm run env:debug-log
npm run plugin-check     # Same check WordPress.org runs on updates
npm run wp -- <command>  # Any WP-CLI command
npm run env:destroy      # Delete containers and data
```

## Release

Releases work as in the Voucherly SDKs. `.github/workflows/ci.yml` checks every pull request and every push to `main`: PHP 7.4 and 8.4 lint, php-cs-fixer, and Plugin Check in the Docker environment.

A release is a pushed tag `vX.Y.Z`. Bump the version and add the `= X.Y.Z =` section to `changelog.txt` and `readme.txt` first (see Version Management). `.github/workflows/release.yml` checks that the tag, the plugin header, the readme `Stable tag`, `package.json` and both changelogs agree, runs the CI, publishes to the WordPress.org SVN repository (slug `voucherly`) with `10up/action-wordpress-plugin-deploy`, which syncs `trunk` and creates `tags/X.Y.Z` in one commit, and then creates the GitHub release with the changelog section as notes and the ZIP. Never create a GitHub release by hand: one only exists once the version is on WordPress.org.

A manual run of the release workflow is a dry run by default. Files listed in `.distignore` are not published. Publishing needs the `SVN_USERNAME` and `SVN_PASSWORD` secrets (the SVN password from the WordPress.org profile, not the account password). Banners and icons live only in the SVN `assets/` folder.

`readme.txt` must be written in English; Italian texts come from translate.wordpress.org.

## Architecture

### Entry Point & Initialization

`woocommerce-gateway-voucherly.php` is the plugin entry point. On `plugins_loaded`, it calls `voucherly_init()` which:
1. Loads `voucherly.php` (main gateway class)
2. Registers the gateway with WooCommerce
3. Registers WooCommerce Blocks integration
4. Sets up cron jobs

### Core Classes

- **`voucherly`** (`voucherly.php`) — Extends `WC_Payment_Gateway`. Handles admin settings, payment processing, refunds, webhooks, and classic checkout rendering. This is the main class containing most business logic.
- **`Voucherly_Blocks`** (`includes/blocks/voucherly-blocks.php`) — Extends `AbstractPaymentMethodType`. Registers the payment method for WooCommerce Blocks checkout with tokenization support.

### Payment Flow

1. `process_payment()` creates a `CreatePaymentRequest` via the Voucherly PHP SDK and redirects the customer to Voucherly's hosted checkout
2. On completion, Voucherly redirects back to `gateway_api(?action=redirect)` which updates order status
3. Server-to-server webhook `gateway_api(?action=callback)` finalizes the order independently

### Component checkout (one row per gateway)

With a publishable key for the current environment (`publishableKey_live` / `publishableKey_sand`) and at least one cached checkout gateway, `Voucherly::getComponentRows()` returns the rows and the single `voucherly` row disappears from checkout, except on the order-pay page. Without the key nothing changes: shops that update keep the hosted page.

- The rows come from the cached `gateways` option, filled from `GET /v1/payment_gateways?include=Methods`: each gateway carries `methods` (`code`, `name`, `type`, `checkoutName`, `checkoutImages`, `isExpress`), the modalities the merchant switched on (`PaymentGateway::$methods`, `PaymentGatewayMethod`). Every modality whose own `type` is `MealVoucher` (also Satispay's `mealvouchers`, though Satispay is `Other`) joins one row "Pay with meal vouchers" with `allowed: ["MealVoucher"]`. Every other modality gets its own row with `allowed: ["GATEWAY:code"]` (row id `GATEWAY_code`), and a gateway without modalities gets a row with `allowed: ["GATEWAY"]`. A row's title and icons are the modality's `checkoutName` and `checkoutImages` (a PSP's express has two brands), the labels Voucherly's own component uses; the plugin never builds names, and no image means no icon. A gateway without modalities uses the gateway's own `checkoutName` and `checkoutImages` (an empty list means no icon, as for the credit, whose image is internal), and only when Voucherly gives neither its `name` and `src`.
- A store can have its own payment gateway configuration on Voucherly, so the rows, and the icons of the single row, follow the store of the checkout (`getCheckoutGatewaySelection()`, through `getGatewaysJson()`). `GET /v1/payment_gateways` resolves the configuration as `POST /v1/payments` does (configuration given, then the API key's default, then the store's, then the merchant's default) and answers with `paymentGatewayConfigurationId` besides `items`. With a store from `voucherly_payment_store` (read only with a cart session) the plugin calls it with `storeId`, or with `storeExternalId1` and `storeExternalId2` for a `CreatePaymentRequestStore` (Voucherly looks for `externalId1` first, then `externalId2`, as at creation, and never creates a store from the list), and keeps the configuration and the list per store for 15 minutes, because the configuration a store resolves to can change on the dashboard. The transient key carries the environment and `voucherly_gateways_generation`, which every refresh of the `gateways` option bumps. One cache per store, not one per configuration (Francesco, 2026-12-13): the call that reveals a store's configuration already returns its list, so splitting them would save no call. Without a store the rows come from the `gateways` option, the merchant's default, with its configuration in `gatewaysConfigurationId`. A list that cannot be read is cached as empty for five minutes, so the checkout falls back on the hosted page, which resolves the store itself, rather than offer the default gateways.
- The session Payment is created with `paymentGatewayConfigurationId` of the rows, so the customer pays on the configuration of the rows shown even if the merchant switches it meanwhile; a store the API could not look up sends none, because the default could take the Payment away from the store's own configuration. `PATCH /v1/payments/{id}` does not take a configuration, so the session keeps it next to the store and a configuration changed while nothing is paid gets a new Payment. A creation refused with `RESOURCE_MISSING` on `paymentGatewayConfigurationId` (switched off or deleted; Voucherly answers 400) reads the gateways again and creates the Payment once more on the configuration in force. In Blocks the rows are fixed when the page loads, so a store changed during checkout shows its rows only after a reload.
- The customer's Voucherly credit is a row too: `getCheckoutGateways()` keeps the Custom gateways `WALLET` and `PREPAID` for the rows, with `allowed: ["WALLET"]` and `allowed: ["PREPAID"]`. The row is available to a logged-in user with a Voucherly customer whose credit can be read, even at zero so the customer can top it up (`getCustomerWalletAmount()`, `GET /v1/customers/{id}?include=Wallet`, read once per request, `null` without a customer or on error), and shows the balance under its title, with the part topped up with meal vouchers, which pays only food products, tagged as in Voucherly's own component (`walletNote`, from `wallet.totalVoucherAmount`: in Blocks through the row label, in classic through the row's `get_title()`). The component keeps the default `paymentGateways.voucherlyCustoms.wallet.topUp: 'auto'`, so the customer can also top up the credit from the row: a top-up is a separate Voucherly Payment on Voucherly's own page, and `submit()` with the top-up panel open answers `no_method` and leaves the panel to the customer. Any `submit()` other than `done` locks the component again; in Blocks a `no_method` hands the checkout back through `handBackResponse()` with `choosePaymentMessage`, because the component already says what is missing. The WooCommerce order placed before `submit()` stays pending and is reused by the next attempt.
- The company prepaid quota needs the customer's company, which only the shop knows: the `voucherly_payment_company` filter gives a `CreatePaymentRequestCompany` (`referenceId`, `name`) or a Voucherly company id, sent as `company` or `companyId` on the Payment, whose customer then joins the company. The `PREPAID` row is available only to a logged-in user with a Voucherly customer, a company from the filter and an active prepaid policy with something left (`hasPrepaidBalance()`, `customers->retrievePrepaidBalance()` for today in the site's timezone, read once per request; a policy without `amount` has no cap and shows no note), and shows the available amount under its title (`prepaidNote`). `PATCH /v1/payments/{id}` does not take a company, so the session keeps the company key next to the store and a company changed while nothing is paid gets a new Payment.
- Each row is a `Voucherly_Gateway_Row` (`includes/class-voucherly-gateway-row.php`) with id `voucherly_<row id>` and empty `method_title`/`method_description`, so WooCommerce treats it as a shell and lists only Voucherly in Settings > Payments. The rows keep the order of `GET /v1/payment_gateways`, which is the hosted page's (credit, prepaid quota, meal vouchers, cards, alternative methods): the `option_woocommerce_gateway_order` filter drops every `voucherly_*` entry of the order saved in Settings > Payments and puts the rows right after `voucherly`, so the merchant still places Voucherly among the other gateways and Voucherly changes the order from its API.
- One Payment per checkout session, built from the cart (`getPaymentRequest(null)`), created by `wc-ajax=voucherly_payment` on the first row selection (through `createPayment()`, which, when Voucherly no longer has the customer kept on the user and answers `RESOURCE_MISSING`, drops it and creates the Payment without it, as `process_payment` does too). A customer who logs in during checkout keeps the guest session, whose Payment has a customer matched by email, for which Voucherly shows no saved cards: while that Payment is unpaid, a user whose Voucherly customer differs gets a new one. The Payment is kept in WC session `voucherly_payment` with a hash of its lines and the store given by the `voucherly_payment_store` filter. A store changed while nothing is paid is sent with the same PATCH as the lines (`store`, or `storeId`, where `null` takes the store off); once part of the Payment is paid Voucherly refuses a new store, so the Payment keeps its own. A changed cart is sent with `PATCH /v1/payments/{id}` (`updatePayment()`, `payments->update()` with an `UpdatePaymentRequest`); Voucherly then reloads the open component. The billing details (email, first and last name, phone stripped by `wc_sanitize_phone_number()` and cut to Voucherly's 50 characters) go on the Payment's `customer`, because methods such as Floa fill their forms with them: `wc-ajax=voucherly_payment` takes them from the form (Blocks: the billing address, sent a second after the customer stops typing; classic: `#billing_*`, on `change`), falling back on WooCommerce's customer, and the session keeps their hash. Changed details with an unchanged cart are sent alone with `updatePaymentCustomer()`, a PATCH without lines, so the component is not reloaded; a refusal is only logged, and nothing is sent once part of the Payment is paid. Voucherly overwrites the details of a customer the shop identified, and the Floa form reads them when its row opens.
- Voucherly.js mounts the component in the row with the row's `paymentGateways.allowed` and `locked: true`, and with `paymentGateways.savedPaymentMethods.save: 'never'` for a guest, whose saved card would never come back (`saveOffer`). In Blocks a row whose saved cards WooCommerce already lists on top mounts it with `paymentGateways.savedPaymentMethods.show: 'never'`, so they are not shown twice. The component shows the saved cards inside the row of their modality. Blocks also lists them on top as WooCommerce's own saved tokens: on the checkout `woocommerce_get_customer_payment_tokens` gives each saved card to the card row of its gateway (`getSavedCardGatewayId()`, `GATEWAY:cards` or else `GATEWAY`; a card with no such row is left out), `woocommerce_payment_methods_list_item` adds its Voucherly id as `method.voucherlyMethodId`, and the row's `savedTokenComponent` mounts the component hidden and pays with `Voucherly.submit({ customerPaymentMethodId })` on the checkout session's Payment, the rest after a partial payment included, as the hosted page does. A saved card is charged without the customer present, so a bank that asks for 3D Secure declines. Outside the checkout and on the order-pay page the tokens stay on the `voucherly` gateway; after a partial payment Voucherly lifts the limit and offers every method for the rest. A payment attempt while locked (`onLockedAttempt`) places the order; `processComponentPayment()` saves the order on the `voucherly` gateway with title "Voucherly", sets the transaction id and meta `voucherly_checkout=component`, keeps the Payment's `customerId` on a logged-in user, as the hosted page does, so the next session Payment carries it and the component can show the customer's saved cards, and PATCHes `metadata.orderId` and the customer, never the lines (a change of lines reloads the component and loses what the customer typed); after a partial payment Voucherly refuses the customer with 409 `PAYMENT_IN_PROGRESS`, so only the metadata is sent. The browser then unlocks the component and calls `Voucherly.submit()`: classic through the `#voucherly-pay` hash returned by `process_payment`, Blocks through `onCheckoutSuccess`.
- After a partial payment the checkout redraws and shows one notice with what is paid and what is left, the `paidMessage` of `ajax_payment` described below (Blocks hands the checkout back with an error response whose notice, `partialMessage`, `handBackResponse()` removes once the checkout is idle, because Blocks shows a generic error when a failed checkout leaves none): classic through `update_checkout`, Blocks by invalidating the `wc/store/cart` resolution so the available rows are read again. Voucherly keeps each row's `allowed` for the rest. The meal-voucher row is then hidden by `hasRemainingVoucherAmount()` when `min(finalAmount - paidAmount, foodAmount - paidVoucherAmount)` is 0, the domain's RemainingVoucherAmount, which the API does not expose.
- Once part of the Payment is paid Voucherly refuses new lines (409 `PAYMENT_IN_PROGRESS`), so a cart changed after a partial payment blocks the Voucherly rows: `ajax_payment` answers with `cancellable` and a message with the amount already paid, and the checkout shows it with a "Cancel the payment" link (classic: in the checkout notice, with the components unmounted; Blocks: in the row or in place of the wallet button, because Blocks notices take no links). Putting the cart back mounts the components again. The same link is offered whenever the session Payment is partly paid: `ajax_payment` then adds `paidMessage`, shown above the payment methods in classic (`.voucherly-paid-info` inside `#payment`, not among the checkout notices that WooCommerce replaces) and as an info banner in the selected row in Blocks, which reads the Payment again after `onPaymentPartialComplete`. The link, after a browser confirmation, calls `wc-ajax=voucherly_cancel_payment`, which voids the session Payment (`payments->void`), cancels the order joined to it if still unpaid, and drops it from the session, so the checkout draws again on a new Payment. Voucherly refunds what was paid asynchronously after the void and tells the shop nothing: a refund a voucher issuer refuses is not retried. While the session Payment is partly paid, `woocommerce_available_payment_gateways` keeps only the Voucherly rows (`hasPartialPayment()`, from the Payment read once per request with the meal-voucher check), because another gateway would charge the whole order again; WooCommerce checks the same list when the order is placed, so no request gets past it. Express buttons of other plugins outside the checkout create the order on their own and are not covered: the readme FAQ tells merchants to keep Voucherly alone or to turn them off.
- Express rows (`express: true`, from the modality's `isExpress`: paid with its own button, which opens a sheet or popup only from the customer's click, wallet or not) draw nothing inside the row: the Express component (`Voucherly.initExpress` with the row's `allowed`) takes the place of Place order, through `placeOrderButton` in Blocks and by hiding `#place_order` in classic. One click pays: `onWalletClick` checks the form before the sheet opens and must answer within a second, so it runs only client-side checks (Blocks: WooCommerce's `validate` prop, which also scrolls to the first error; classic: the visible `.validate-required` fields). `onWalletConfirm` runs after the customer approves in the sheet and before Voucherly charges: it places the order (Blocks: `onSubmit`, then waits for `onCheckoutSuccess` or a return to idle; classic: submits the form with a hidden `voucherly_wallet` field and waits for the `#voucherly-pay` hash or `checkout_error`), and a rejection closes the sheet with nothing charged. With `voucherly_wallet` set, `processComponentPayment()` refuses a cart that no longer matches the Payment instead of PATCHing it, because the customer approved that amount in the sheet. Only one of the two components is mounted at a time; use `destroyComponent('element' | 'express')`, never `destroy()`, which removes both. Whether this browser can pay with an express row is decided by Voucherly.js: `Voucherly.canMakePayment({ publicKey, baseUrl })` answers `{ applePay, googlePay }` from a hidden Checkout frame, needs no Payment, checks once per page and answers false for both after 5 seconds. `canPayWithRow()` (`resources/js/express.js`, shared by both checkouts) maps the row's `allowed` to its wallet: `GPAY` and `GATEWAY:googlepay` are Google Pay, `APLPAY` and `GATEWAY:applepay` Apple Pay, anything else, such as `STRIPE:express`, either. Blocks calls it from the row's `canMakePayment`; classic hides the row until it answers true and, if the hidden row was selected, selects the first visible method. A Voucherly.js without `canMakePayment` leaves the row shown.
- `redirect: 'always'` and `returnUrl` point at `gateway_api(?action=redirect)`, the same return as the hosted page. For a component order a Payment still `Requested` there means the rest is still to pay, so the customer goes back to checkout instead of the order being cancelled. Callback, refunds and the finalize cron are unchanged, because the order is a `voucherly` order with `metadata.orderId`.
- Classic: `resources/js/classic/index.js`, built to `assets/js/frontend/classic.js`. Blocks: `resources/js/frontend/component.js`, registered per row by `index.js` from the `component` data of `Voucherly_Blocks`. `npm run build` empties `assets/js` first, so every script there must be a webpack entry.
- Development hooks: `voucherly_client_options` (merged into the `VoucherlyClient` options, e.g. `baseUrl` and `transport` for a local API) and `voucherly_component_script` (`scriptUrl` of Voucherly.js and the checkout `baseUrl`).

### Cron Jobs

- **`voucherly_finalize_orders_event`** (every 4 hours) — Finalizes pending/on-hold orders that may have been paid but not webhook-confirmed
- **`voucherly_update_payment_gateways_event`** (daily) — Fetches available payment methods from Voucherly API for icon display

### Asset Pipeline

JavaScript source lives in `resources/js/frontend/` and is built via webpack (`@wordpress/scripts`) to `assets/js/frontend/blocks.js`. The webpack config in `webpack.config.js` sets custom entry/output paths. CSS is a single static file at `assets/css/voucherly-styles.css`.

### SDK Integration

The plugin depends on `voucherly/voucherly-php-sdk` (^2.3) via Composer. Every call goes through a `VoucherlyApi\VoucherlyClient` instance: `voucherly::getVoucherlyClient()` creates it on first use with the sandbox or live key and the telemetry headers, and every method of the gateway reuses it. The client is created lazily because it rejects an empty key, which is the state of a fresh install. A key typed in the settings is verified with a second client (`isApiKeyValid()`), where an `ApiException` with status 401 means an invalid key.

Key namespaces: `VoucherlyApi\VoucherlyClient`, `VoucherlyApi\Request\*` (request bodies and list parameters), `VoucherlyApi\Model\*` (responses), `VoucherlyApi\Enum\*` (string constants such as `PaymentStatus`, `PaymentMode`, `LineType`), `VoucherlyApi\Exception\*` (`ApiException` for HTTP errors, `ConnectionException` for network errors and timeouts).

Requests are `VoucherlyApi\Request\*` objects that send only the properties assigned to them, so the plugin sets `mode` explicitly. Each line carries a nested `PaymentLineRequestProduct` with its `lineType`: products are `Food` or `NonFood` by category, and the shipping line is `Food` when "Shipping as food" is on, `Shipping` otherwise. Responses are typed `VoucherlyApi\Model\*` objects: `Payment::$metadata` is an array, read as `$payment->metadata['orderId']`. A Payment counts as paid when its status is `PaymentStatus::PAID` or `PaymentStatus::CONFIRMED` (`isPaidOrConfirmed()`).

The `gateways` option stores plain JSON built by the plugin, not SDK objects. `paymentMethods->list()` is paged and returns only the 10 most recent methods by default, so the plugin asks for 100 with `ListCustomerPaymentMethodParams::$length`. The payment methods transient stores the `PaymentMethod` objects returned by the SDK for 60 seconds.

## Version Management

Version must be updated in three places:
1. `woocommerce-gateway-voucherly.php` — plugin header (primary source of truth)
2. `package.json` — `version` field
3. `readme.txt` — `Stable tag`

Changelog is manually maintained in `changelog.txt` and `readme.txt`.

## Code Standards

- PHP: PSR2-based rules via PHP-CS-Fixer (`.php-cs-fixer.php`) and WooCommerce-Core PHPCS rules (`phpcs.xml`)
- PHP-CS-Fixer is pinned to 3.68: later releases add `declare(strict_types=1)` and return types through the risky rule sets, which would change how WordPress calls the plugin. `composer.lock` is not versioned, so the pin lives in `composer.json`.
- PHP files are checked out with LF (`.gitattributes`), so PHP-CS-Fixer gives the same result on Windows as in CI.
- No automated test suite is configured
- Text domain for i18n: `voucherly`
