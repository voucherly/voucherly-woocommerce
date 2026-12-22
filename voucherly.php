<?php

use VoucherlyApi\Enum\LineOrigin;
use VoucherlyApi\Enum\LineType;
use VoucherlyApi\Enum\PaymentInclude;
use VoucherlyApi\Enum\PaymentMode;
use VoucherlyApi\Enum\PaymentStatus;
use VoucherlyApi\Enum\RefundMode;
use VoucherlyApi\Exception\ApiException;
use VoucherlyApi\Model\Payment;
use VoucherlyApi\Model\PaymentAddress;
use VoucherlyApi\Model\PaymentBillingDetails;
use VoucherlyApi\Model\PaymentCheckout;
use VoucherlyApi\Model\PaymentContactDetails;
use VoucherlyApi\Model\PaymentLine;
use VoucherlyApi\Model\PaymentMethod;
use VoucherlyApi\Request\ConfirmPaymentRequest;
use VoucherlyApi\Request\ConfirmPaymentRequestDiscount;
use VoucherlyApi\Request\ConfirmPaymentRequestLine;
use VoucherlyApi\Request\ConfirmPaymentRequestLineProduct;
use VoucherlyApi\Request\CreatePaymentRequest;
use VoucherlyApi\Request\CreatePaymentRequestCompany;
use VoucherlyApi\Request\CreatePaymentRequestCustomer;
use VoucherlyApi\Request\CreatePaymentRequestStore;
use VoucherlyApi\Request\ListCustomerPaymentMethodParams;
use VoucherlyApi\Request\PaymentCheckoutRequest;
use VoucherlyApi\Request\PaymentDiscountPromotion;
use VoucherlyApi\Request\PaymentDiscountRequest;
use VoucherlyApi\Request\PaymentLineRequest;
use VoucherlyApi\Request\PaymentLineRequestProduct;
use VoucherlyApi\Request\RetrievePaymentParams;
use VoucherlyApi\Request\UpdatePaymentRequest;
use VoucherlyApi\Request\UpdatePaymentRequestCustomer;
use VoucherlyApi\VoucherlyClient;

defined('ABSPATH') || exit;

require_once __DIR__.'/vendor/autoload.php';

class voucherly extends WC_Payment_Gateway
{
    public const TITLE = 'Carte di debito o credito, buoni pasto e altri metodi — Paga con Voucherly';
    public const DESCRIPTION = 'Verrai reindirizzato al portale di Voucherly dove potrai pagare con i tuoi buoni pasto o con carta di credito.';
    public const SUPPORTS = [
        'products',
        'refunds',
        // 'tokenization' // La tokenizzazione comporta la gestione dei metodi di pagamento a db. https://developer.woocommerce.com/docs/woocommerce-payment-token-api/
    ];
    public const MEAL_VOUCHER_TYPE = 'MealVoucher';

    public const CHECKOUT_COMPONENTS = 'components';
    public const CHECKOUT_HOSTED = 'hosted';
    public const WALLET_GATEWAY_ID = 'WALLET';

    public const PREPAID_GATEWAY_ID = 'PREPAID';

    public const CONFIRM_ON_PAYMENT = 'payment';

    // The cart item key sent as the externalId of the Payment line, kept on the order line to pair the two at confirmation.
    public const LINE_ID_META = '_voucherly_line_id';

    // A payment cannot be confirmed by an order that is not going to be delivered, nor by on-hold, where a paid order waits for its confirmation.
    private const NON_CONFIRMING_ORDER_STATUSES = ['wc-pending', 'wc-failed', 'wc-cancelled', 'wc-refunded', 'wc-checkout-draft', 'wc-on-hold'];

    private const DASHBOARD_URL = 'https://dashboard.voucherly.it';

    private const DASHBOARD_API_KEY_URL = self::DASHBOARD_URL.'/developer/api-key';

    private const SESSION_PAYMENT_KEY = 'voucherly_payment';

    private const SESSION_CHECKOUT_KEY = 'voucherly_checkout';

    // The checkout is drawn again at every change of address, while the credit can change with a top-up: one minute spares the calls and keeps the balance fresh.
    private const CHECKOUT_TTL = 60;

    // The checkout of the cart is read while WooCommerce draws the payment methods, so a slow answer must not hold the page: without it every row is shown.
    private const CHECKOUT_TIMEOUTS = ['connectTimeout' => 3, 'timeout' => 5];

    // WooCommerce's address fields, with the property of PaymentContactDetails or PaymentAddress and the length Voucherly accepts.
    private const CONTACT_FIELDS = ['first_name' => ['firstName', 100], 'last_name' => ['lastName', 100], 'company' => ['company', 200], 'email' => ['email', 256], 'phone' => ['phoneNumber', 50]];

    private const ADDRESS_FIELDS = ['address_1' => ['line1', 200], 'address_2' => ['line2', 200], 'postcode' => ['postalCode', 20], 'city' => ['city', 100], 'state' => ['province', 50], 'country' => ['country', 2]];

    // Voucherly_Invoice_Fields::getOrderValues() already cuts them to the lengths Voucherly accepts.
    private const INVOICE_FIELDS = ['tax_code' => 'taxCode', 'vat_number' => 'vatNumber', 'sdi' => 'sdi', 'pec' => 'pec'];

    private const GATEWAYS_GENERATION_OPTION = 'voucherly_gateways_generation';

    // The gateway selection of each store, read once per request.
    private static $storeGatewaySelections = [];

    private ?array $paidSessionPayment = null;

    private ?array $cartCheckout = null;

    private ?VoucherlyClient $voucherlyClient = null;

    public function __construct()
    {
        $this->id = 'voucherly';
        $this->method_title = 'Voucherly';
        $this->method_description = 'Accetta buoni pasto con il tuo ecommerce. Non perdere neanche una vendita, incassa online in totale sicurezza e in qualsiasi modalità.';
        $this->has_fields = false;
        $this->supports = self::SUPPORTS;

        $this->icon = plugins_url('/logo.svg', __FILE__);

        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title') ?: self::TITLE;
        $this->description = $this->get_option('description');

        add_action('woocommerce_update_options_payment_gateways_'.$this->id, [$this, 'process_admin_options']);
        add_action('woocommerce_api_wc_gateway_'.$this->id, [$this, 'gateway_api']);

        add_action('woocommerce_available_payment_gateways', [$this, 'check_gateway'], 15);

        add_action('wp_enqueue_scripts', [$this, 'payment_scripts']);
    }

    public function init_form_fields()
    {
        $categories = get_terms([
            'taxonomy' => 'product_cat',
            'orderby' => 'name',
            'order' => 'ASC',
            'hide_empty' => true,
        ]);

        $categoryOptions = [];
        foreach ($categories as $category) {
            $categoryOptions[$category->term_id] = $category->name;
        }

        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'voucherly'),
                'type' => 'checkbox',
                'label' => __('Enable Voucherly', 'voucherly'),
                'default' => 'yes',
            ],
            'apiKey_live' => [
                'title' => 'API key live',
                'type' => 'text',
                // translators: %s is replaced with Voucherly Dashboard link
                'description' => sprintf(__('Locate API key in developer section on <a href="%s" target="_blank">Voucherly Dashboard</a>.', 'voucherly'), self::DASHBOARD_API_KEY_URL),
            ],
            'apiKey_sand' => [
                'title' => 'API key sandbox',
                'type' => 'text',
                // translators: %s is replaced with Voucherly Dashboard link
                'description' => sprintf(__('Locate API key in developer section on <a href="%s" target="_blank">Voucherly Dashboard</a>.', 'voucherly'), self::DASHBOARD_API_KEY_URL),
            ],
            'publishableKey_live' => [
                'title' => 'Publishable key live',
                'type' => 'text',
                // translators: %s is replaced with Voucherly Dashboard link
                'description' => sprintf(__('Required by Voucherly components. Locate it in developer section on <a href="%s" target="_blank">Voucherly Dashboard</a>.', 'voucherly'), self::DASHBOARD_API_KEY_URL),
            ],
            'publishableKey_sand' => [
                'title' => 'Publishable key sandbox',
                'type' => 'text',
                // translators: %s is replaced with Voucherly Dashboard link
                'description' => sprintf(__('Required by Voucherly components. Locate it in developer section on <a href="%s" target="_blank">Voucherly Dashboard</a>.', 'voucherly'), self::DASHBOARD_API_KEY_URL),
            ],
            'sandbox' => [
                'title' => __('Sandbox', 'voucherly'),
                'label' => __('Sandbox Mode', 'voucherly'),
                'type' => 'checkbox',
                'default' => 'no',
                'description' => __('Sandbox Mode can be used to test payments.', 'voucherly'),
            ],
            'checkoutMode' => [
                'title' => __('Checkout', 'voucherly'),
                'type' => 'select',
                'default' => self::CHECKOUT_COMPONENTS,
                'options' => [
                    self::CHECKOUT_COMPONENTS => __('Voucherly components (recommended)', 'voucherly'),
                    self::CHECKOUT_HOSTED => __('Hosted checkout', 'voucherly'),
                ],
                'description' => __('With Voucherly components each Voucherly payment method gets its own row at checkout and the customer pays without leaving the shop. With the hosted checkout the customer leaves the shop and pays on the Voucherly page.', 'voucherly'),
            ],
            'confirmPayment' => [
                'title' => __('Confirm the payment', 'voucherly'),
                'type' => 'select',
                'default' => '',
                'options' => ['' => '', self::CONFIRM_ON_PAYMENT => __('On payment', 'voucherly')] + $this->getConfirmingOrderStatuses(),
                'description' => __('Leave empty to follow the auto-confirm set on the Voucherly Dashboard. With "On payment" Voucherly confirms the payment as soon as the customer pays. With an order status the payment is confirmed when the order reaches that status, and an order cancelled before cancels the payment and refunds what was already charged. Until then the paid order stays on hold, where it can be edited: the products removed and the quantities lowered are not charged. A card authorization expires after a few days: a payment confirmed later is not collected.', 'voucherly'),
            ],
            'title' => [
                'title' => __('Title', 'voucherly'),
                'type' => 'text',
                'class' => 'voucherly-hosted-setting',
                'default' => self::TITLE,
                'description' => __('Name of the payment method shown to the customer at checkout.', 'voucherly'),
            ],
            'description' => [
                'title' => __('Description', 'voucherly'),
                'type' => 'textarea',
                'class' => 'voucherly-hosted-setting',
                'default' => self::DESCRIPTION,
                'description' => __('Text shown to the customer at checkout when the payment method is selected.', 'voucherly'),
            ],
            'showIcons' => [
                'title' => __('Payment method logos', 'voucherly'),
                'label' => __('Show the logos of the payment methods at checkout', 'voucherly'),
                'type' => 'checkbox',
                'class' => 'voucherly-hosted-setting',
                'default' => 'yes',
            ],
            'foodCategory' => [
                'title' => __('Category for food products', 'voucherly'),
                'type' => 'select',
                'default' => '',
                'options' => ['' => ''] + $categoryOptions,
                'description' => __('Select the category that determines whether a product qualifies as food (eligible for meal voucher payment). If no category is selected, all products will be considered food.', 'voucherly'),
            ],
            'nonFoodCategories' => [
                'title' => __('Categories excluded from meal vouchers', 'voucherly'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'default' => [],
                'options' => $categoryOptions,
                'description' => __('Products in these categories are never considered food, even when they also belong to the category for food products.', 'voucherly'),
            ],
            'shippingAsFood' => [
                'title' => __('Shipping as food', 'voucherly'),
                'label' => __('Consider shipping as food', 'voucherly'),
                'type' => 'checkbox',
                'default' => 'no',
                'description' => __('If shipping is considered food, the customer can pay for it with meal vouchers.', 'voucherly'),
            ],
        ];
    }

    public function onOrderStatusChanged(WC_Order $order, string $status)
    {
        $confirmPayment = $this->get_option('confirmPayment');
        if ('' === $confirmPayment || self::CONFIRM_ON_PAYMENT === $confirmPayment || $this->id !== $order->get_payment_method() || '' === (string) $order->get_transaction_id()) {
            return;
        }

        if ('wc-'.$status === $confirmPayment) {
            $this->confirmOrderPayment($order);
        } elseif ('cancelled' === $status) {
            $this->cancelOrderPayment($order);
        }
    }

    // Fired by filter woocommerce_get_customer_payment_tokens
    // It overrides WooCommerce payment tokens (in db)
    public function getVoucherlyCustomerPaymentMethodsAsWoocommercePaymentTokens($customerId, $gatewayId)
    {
        $customerPaymentMethods = $this->getCustomerPaymentMethods($customerId);
        $tokens = $this->customerPaymentMethodsToWoocommercePaymentTokens($customerId, $customerPaymentMethods);

        if (empty($gatewayId)) {
            return $tokens;
        }

        return array_values(array_filter($tokens, static function ($token) use ($gatewayId) {
            return $token->get_gateway_id() === $gatewayId;
        }));
    }

    public function payment_fields()
    {
        // if (!$this->supports('tokenization') || !is_user_logged_in()) {
        if (!is_user_logged_in()) {
            parent::payment_fields();

            return;
        }

        // I can't use them because tokenization is disabled
        // $this->tokenization_script(); // Load necessary tokenization scripts
        // $this->saved_payment_methods(); // Display saved payment methods

        $this->echoCustomPaymentFieldsForCustomerPaymentMethods(get_current_user_id());
    }

    public function get_transaction_url($order)
    {
        // The dashboard adds the signed-in merchant to the path, but not the environment, so a sandbox payment needs /test.
        $environment = 'sand' === $order->get_meta('voucherly_environment') ? '/test' : '';
        $this->view_transaction_url = self::DASHBOARD_URL.$environment.'/pay/payment/details?id=%s';

        return parent::get_transaction_url($order);
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);

        $request = $this->getPaymentRequest($order);

        try {
            $payment = $this->createPayment($request);
        } catch (Exception $e) {
            $this->logError('Order id - '.$order->get_id().' - Could not create the payment: '.$e->getMessage());

            // WooCommerce shows the message of the exception to the customer.
            $invoiceMessage = $e instanceof ApiException ? Voucherly_Invoice_Fields::getApiErrorMessage($e) : null;
            if (null !== $invoiceMessage) {
                throw new Exception(esc_html($invoiceMessage));
            }

            throw $e;
        }

        // The customer completes the invoice data here, where the order keeps them, rather than on the hosted page; the unpaid Payment expires on its own.
        $invoiceMessage = self::getInvoiceMissingMessage($payment);
        if (null !== $invoiceMessage) {
            throw new Exception(esc_html($invoiceMessage));
        }

        try {
            $order->set_transaction_id($payment->id);
            $order->update_meta_data('voucherly_environment', $payment->tenant);

            update_user_meta(get_current_user_id(), $this->getVoucherlyCustomerUserMetaKey(), $payment->customerId);

            $order->save();
        } catch (Exception $e) {
            if (function_exists('wc_get_logger')) {
                $logger = wc_get_logger();
                $logger->debug(
                    'Order id - '.$order->get_id().' - Could not save transaction Id for payment due to the following error: '.$e->getMessage(),
                    ['source' => 'voucherly']
                );
            }
        }

        return [
            'result' => 'success',
            'redirect' => $payment->checkoutUrl,
        ];
    }

    public function process_refund($order, $amount = null, $reason = '')
    {
        $order = new WC_Order($order);

        if (null !== $amount && $amount !== $order->get_total()) {
            return new WP_Error('partial', 'Se vuoi gestire un rimborso parziale utilizza la dashboard di Voucherly.');
        }

        try {
            $response = $this->getVoucherlyClient()->payments->refund($order->get_transaction_id());

            return in_array($response->status, [PaymentStatus::REFUNDED, PaymentStatus::CANCELLED], true);
        } catch (Exception $e) {
            if (function_exists('wc_get_logger')) {
                $logger = wc_get_logger();
                $logger->error(
                    'Order id - '.$order->get_id().' - Refund failed: '.$e->getMessage(),
                    ['source' => 'voucherly']
                );
            }
        }

        return false;
    }

    public function gateway_api()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Voucherly calls this endpoint from its hosted checkout and servers, so no WordPress nonce can exist; every payment is verified through the Voucherly API instead.
        if (!isset($_GET['action'])) {
            exit;
        }

        switch (sanitize_key(wp_unslash($_GET['action']))) {
            case 'redirect':
                if (!isset($_GET['success']) || !isset($_GET['status'])) {
                    header('Location: '.wc_get_checkout_url());

                    exit;
                }

                $success = sanitize_text_field(wp_unslash($_GET['success']));
                $status = sanitize_text_field(wp_unslash($_GET['status']));

                if (isset($_GET['paymentId'])) {
                    $paymentId = sanitize_text_field(wp_unslash($_GET['paymentId']));
                } elseif (isset($_GET['payment_Id'])) {
                    $paymentId = sanitize_text_field(wp_unslash($_GET['payment_Id']));
                } elseif (isset($_GET['p'])) {
                    $paymentId = sanitize_text_field(wp_unslash($_GET['p']));
                } else {
                    header('Location: '.$this->get_return_url(''));

                    exit;
                }

                try {
                    $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId);
                } catch (Exception $e) {
                    $this->logError('Payment '.$paymentId.' - Could not verify the payment on return from the checkout: '.$e->getMessage());

                    // The order is left as it is: Voucherly delivers the callback before this redirect, so the callback has already settled it.
                    header('Location: '.('OK' === $success ? $this->get_return_url('') : wc_get_checkout_url()));

                    exit;
                }

                // A card saved during this payment must show up at the next checkout.
                if (!empty($payment->customerId)) {
                    delete_transient($this->getCustomerPaymentMethodsCacheKey($payment->customerId));
                }

                $order = new WC_Order($payment->metadata['orderId']);
                if (self::isPaidOrConfirmed($payment)) {
                    header('Location: '.$this->get_return_url($order));

                    exit;
                }

                // The component pays one Payment in several transactions: one that leaves it open, paid in part or abandoned at a gateway, sends the customer back to pay the rest.
                if ('component' === $order->get_meta('voucherly_checkout') && PaymentStatus::REQUESTED === $payment->status) {
                    header('Location: '.wc_get_checkout_url());

                    exit;
                }

                // $this->warning[] = $this->l('An error occurred during the operation. Don\'t worry, the payment has already been reversed. If you need any assistance, please contact customer service.');

                if ($order->has_status(['pending'])) {
                    if ('Voided' === $status) {
                        $order->update_status('cancelled', 'Payment cancelled by user');
                    } else {
                        $order->update_status('cancelled', 'Payment failed');
                    }
                }

                header('Location: '.wc_get_checkout_url());

                break;

            case 'callback':
                $rawBody = file_get_contents('php://input');
                $params = json_decode($rawBody, true);
                if (JSON_ERROR_NONE !== json_last_error() || !isset($params['id'])) {
                    exit('Invalid JSON body');
                }

                $paymentId = $params['id'];

                try {
                    $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId);
                } catch (Exception $e) {
                    $this->logError('Payment '.$paymentId.' - Callback could not retrieve the payment: '.$e->getMessage());
                    header('Content-Type: application/json');

                    // ok:false makes Voucherly send the callback again.
                    exit(
                        wp_json_encode(
                            [
                                'ok' => false,
                                'error' => 'Could not retrieve the payment from Voucherly',
                            ]
                        )
                    );
                }

                if (!self::isPaidOrConfirmed($payment)) {
                    header('Content-Type: application/json');

                    exit(
                        wp_json_encode(
                            [
                                'ok' => false,
                                'error' => 'Payment is not paid or captured',
                            ]
                        )
                    );
                }

                if (PaymentMode::PAYMENT !== $payment->mode) {
                    header('Content-Type: application/json');

                    exit(
                        wp_json_encode(
                            [
                                'ok' => true,
                            ]
                        )
                    );
                }

                $orderId = $payment->metadata['orderId'];

                header('Content-Type: application/json');

                // Voucherly retries the callback when the response is not the expected one, so the same payment can arrive more than once, even concurrently.
                if (!$this->lockOrder($orderId)) {
                    exit(
                        wp_json_encode(
                            [
                                'ok' => false,
                                'error' => 'WooCommerce order is being processed by another request',
                            ]
                        )
                    );
                }

                $order = new WC_Order($orderId);

                $settled = $order->get_transaction_id() === $paymentId && $order->has_status(array_merge(wc_get_is_paid_statuses(), ['on-hold']));

                if (!$settled && !$order->has_status(wc_get_is_paid_statuses())) {
                    $this->completeOrderPayment($order, $payment);
                    $response = [
                        'ok' => true,
                        'orderId' => $orderId,
                    ];
                } elseif ($settled) {
                    $response = [
                        'ok' => true,
                        'orderId' => $orderId,
                    ];
                } else {
                    $response = [
                        'ok' => false,
                        'stop' => true,
                        'error' => 'WooCommerce order already paid with different payment method',
                    ];
                }

                $this->unlockOrder($orderId);

                exit(wp_json_encode($response));
        }
        // phpcs:enable
    }

    public function admin_options()
    {
        // Hidden fields are still submitted, so the order-pay page, which always uses the hosted checkout, keeps the title, description and logos saved.
        wc_enqueue_js("
            var voucherlyCheckoutMode = $('#woocommerce_voucherly_checkoutMode');
            function voucherlyToggleCheckoutSettings() {
                var hosted = '".self::CHECKOUT_HOSTED."' === voucherlyCheckoutMode.val();
                $('.voucherly-hosted-setting').closest('tr').toggle(hosted);
            }
            voucherlyCheckoutMode.on('change', voucherlyToggleCheckoutSettings);
            voucherlyToggleCheckoutSettings();
        ");

        try {
            $ok = $this->isApiKeyValid($this->getApiKey());
        } catch (Exception $e) {
            $this->logError('Could not verify the API key: '.$e->getMessage());
            echo '<div class="notice-error notice">';
            echo '<p>'.esc_html($this->getUnreachableMessage($e)).'</p>';
            echo '</div>';

            return parent::admin_options();
        }

        if (!$ok) {
            echo '<div class="notice-error notice">';
            // translators: %s is replaced with Voucherly Dashboard link
            echo '<p>'.wp_kses(sprintf(__('Voucherly is not correctly configured, get an API key in developer section on <a href="%s" target="_blank">Voucherly Dashboard</a>.', 'voucherly'), self::DASHBOARD_API_KEY_URL), ['a' => ['href' => [], 'target' => []]]).'</p>';
            echo '</div>';
        }

        return parent::admin_options();
    }

    public function process_admin_options()
    {
        try {
            $liveOk = $this->processApiKey('live');
            if (!$liveOk) {
                $this->addInvalidApiKeyError('API key live');

                return false;
            }

            $sandOk = $this->processApiKey('sand');
            if (!$sandOk) {
                $this->addInvalidApiKeyError('API key sandbox');

                return false;
            }

            $postData = $this->get_post_data();
            $publishableKeyNames = ['live' => 'Publishable key live', 'sand' => 'Publishable key sandbox'];
            foreach ($publishableKeyNames as $environment => $name) {
                $publishableKey = trim((string) ($postData['woocommerce_voucherly_publishableKey_'.$environment] ?? ''));
                // A secret key pasted here would end up in the checkout page.
                if ('' !== $publishableKey && 0 !== strpos($publishableKey, 'pk_'.$environment.'_')) {
                    $this->addInvalidApiKeyError($name);

                    return false;
                }
            }

            $environment = empty($postData['woocommerce_voucherly_sandbox']) ? 'live' : 'sand';
            if (self::CHECKOUT_HOSTED !== ($postData['woocommerce_voucherly_checkoutMode'] ?? self::CHECKOUT_COMPONENTS)
                && '' === trim((string) ($postData['woocommerce_voucherly_publishableKey_'.$environment] ?? ''))) {
                // translators: %s is replaced with form label (Publishable key live or Publishable key sandbox)
                WC_Admin_Settings::add_error(sprintf(__('Voucherly components need the "%s": enter it, or choose the hosted checkout.', 'voucherly'), $publishableKeyNames[$environment]));

                return false;
            }
        } catch (Exception $e) {
            $this->logError('Could not verify the API key: '.$e->getMessage());
            WC_Admin_Settings::add_error($this->getUnreachableMessage($e));

            return false;
        }

        parent::process_admin_options();

        // The saved settings can switch between the sandbox and the live key.
        $this->voucherlyClient = null;

        try {
            $this->getAndUpdatePaymentGateways();
        } catch (Exception $e) {
            $this->logError('Could not update the payment gateways: '.$e->getMessage());
            WC_Admin_Settings::add_error($this->getUnreachableMessage($e));
        }
    }

    public function is_available()
    {
        if ('no' === $this->get_option('enabled')) {
            return false;
        }

        // The component rows take the place of the single Voucherly row, except on the order-pay page, which keeps the hosted checkout (Francesco, 2026-12-22).
        if ([] !== self::getComponentRows() && !is_checkout_pay_page()) {
            return false;
        }

        return true;
    }

    public function payment_scripts()
    {
        wp_register_style('voucherly_styles', plugins_url('/assets/css/voucherly-styles.css', __FILE__), [], (string) filemtime(__DIR__.'/assets/css/voucherly-styles.css'));
        wp_enqueue_style('voucherly_styles');

        if (!is_checkout() || is_checkout_pay_page() || is_order_received_page() || [] === self::getComponentRows()) {
            return;
        }

        $this->registerComponentScript();
        $asset = require __DIR__.'/assets/js/frontend/classic.asset.php';
        wp_enqueue_script('voucherly-classic', plugins_url('/assets/js/frontend/classic.js', __FILE__), array_merge($asset['dependencies'], ['jquery', 'voucherly-js']), $asset['version'], true);
        wp_localize_script('voucherly-classic', 'voucherlyComponent', $this->getComponentSettings());
    }

    /**
     * The checkout rows paid with the Voucherly.js component, each with the `paymentGateways.allowed` it passes to the component: none with the hosted checkout, and then the single row with the hosted checkout stays.
     * Every meal-voucher modality joins one row; every other modality, or gateway without modalities, gets its own.
     */
    public static function getComponentRows(): array
    {
        $settings = (array) get_option('woocommerce_voucherly_settings', []);
        $environment = 'yes' === ($settings['sandbox'] ?? 'no') ? 'sand' : 'live';

        // The settings refuse Voucherly components without the publishable key, which is missing only before the first save.
        if ('no' === ($settings['enabled'] ?? 'yes') || self::CHECKOUT_HOSTED === ($settings['checkoutMode'] ?? self::CHECKOUT_COMPONENTS)
            || '' === trim((string) ($settings['publishableKey_'.$environment] ?? ''))) {
            return [];
        }

        return array_values(self::buildComponentRows(self::getGatewaysJson()));
    }

    /**
     * Whether Voucherly offers the row for the cart, from the checkout of the cart: a method below its minimum, meal vouchers once the food part is paid, the credit or prepaid quota of a customer who has none are left out.
     * Without that answer every row stays and the component is the last filter, except credit and prepaid quota, which only the answer tells from a customer who has none.
     */
    public function isRowOffered(array $allowed, string $rowId): bool
    {
        $checkout = $this->getCartCheckout();
        if (null === $checkout) {
            return [self::WALLET_GATEWAY_ID] !== $allowed && [self::PREPAID_GATEWAY_ID] !== $allowed;
        }

        return in_array($rowId, $checkout['rows'], true);
    }

    public function registerComponentScript()
    {
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Voucherly serves the current version of Voucherly.js from this URL.
        wp_register_script('voucherly-js', $this->getComponentScriptSettings()['scriptUrl'], [], null, true);
    }

    public function getComponentSettings(): array
    {
        return [
            'publicKey' => $this->getPublishableKey(),
            'baseUrl' => $this->getComponentScriptSettings()['baseUrl'],
            'ajaxUrl' => WC_AJAX::get_endpoint('voucherly_payment'),
            'nonce' => wp_create_nonce('voucherly-payment'),
            'returnUrl' => add_query_arg(['action' => 'redirect'], WC()->api_request_url('WC_Gateway_Voucherly')),
            'rows' => self::getComponentRows(),
            // A guest's Payment carries no customer the shop keeps, so a card saved by a guest would never come back.
            'saveOffer' => is_user_logged_in() ? 'auto' : 'never',
            'walletNote' => $this->getWalletNote(),
            'prepaidNote' => $this->getPrepaidNote(),
            'unavailableMessage' => __('This payment method is not available right now. Try again in a moment or choose another method.', 'voucherly'),
            'partialMessage' => __('You already paid part of the order. Choose how to pay the rest.', 'voucherly'),
            'choosePaymentMessage' => __('Choose how to pay.', 'voucherly'),
            // translators: %s is the list of checkout fields still empty
            'requiredMessage' => __('Fill in %s.', 'voucherly'),
            'orderFailedMessage' => __('We could not take your order. Check the details on this page.', 'voucherly'),
            'cancelUrl' => WC_AJAX::get_endpoint('voucherly_cancel_payment'),
            'cancelLabel' => __('Cancel the payment', 'voucherly'),
            'cancelConfirm' => __('Cancel the payment? We refund what you already paid.', 'voucherly'),
            'savedCardUnavailableMessage' => __('You cannot use this saved card right now. Try another card or another method.', 'voucherly'),
            'walletUnavailableMessage' => __('This payment method is not available on this device. Choose another method.', 'voucherly'),
        ];
    }

    // Answers the component with the checkout session's Payment, created on the first selection of a Voucherly row and kept in line with the cart.
    public function ajax_payment()
    {
        check_ajax_referer('voucherly-payment', 'security');

        if ([] === self::getComponentRows() || null === WC()->cart || WC()->cart->is_empty()) {
            wp_send_json_error(['message' => __('This payment method is not available right now. Try again in a moment or choose another method.', 'voucherly')], 400);
        }

        if (!WC()->session->has_session()) {
            WC()->session->set_customer_session_cookie(true);
        }

        WC()->cart->calculate_totals();
        $billing = isset($_POST['billing']) && is_array($_POST['billing']) ? map_deep(wp_unslash($_POST['billing']), 'sanitize_text_field') : [];
        $shipping = isset($_POST['shipping']) && is_array($_POST['shipping']) ? map_deep(wp_unslash($_POST['shipping']), 'sanitize_text_field') : [];
        $details = $this->getCheckoutDetails($billing, $shipping);

        try {
            $payment = $this->prepareSessionPayment(true, $details);
        } catch (Exception $e) {
            $this->logError('Could not prepare the checkout payment: '.$e->getMessage());

            if ($e instanceof ApiException && 'PAYMENT_IN_PROGRESS' === $e->getErrorCode()) {
                wp_send_json_error(['message' => $this->getPaidCartChangedMessage(), 'cancellable' => true], 409);
            }

            wp_send_json_error(['message' => $this->getCustomerMessage($e)], 502);
        }

        $data = ['paymentId' => $payment->id];
        if (0 < (int) $payment->paidAmount) {
            $data['paidMessage'] = sprintf(
                // translators: %1$s is the amount already paid, %2$s the amount still to pay
                __('You already paid %1$s. %2$s is left to pay. Choose how to pay the rest.', 'voucherly'),
                $this->formatAmount((int) $payment->paidAmount),
                $this->formatAmount((int) $payment->finalAmount - (int) $payment->paidAmount)
            );
        }

        wp_send_json_success($data);
    }

    // Voucherly cannot change the lines of a Payment once part of it is paid, so the customer either puts the cart back or cancels the Payment.
    public function ajax_cancel_payment()
    {
        check_ajax_referer('voucherly-payment', 'security');

        $stored = null !== WC()->session ? WC()->session->get(self::SESSION_PAYMENT_KEY) : null;

        try {
            $payment = is_array($stored) ? $this->retrieveOpenPayment((string) $stored['id']) : null;
            if (null !== $payment) {
                $this->getVoucherlyClient()->payments->void($payment->id);
                $this->cancelComponentOrder($payment);
            }
        } catch (Exception $e) {
            $this->logError('Could not cancel the checkout payment: '.$e->getMessage());

            wp_send_json_error(['message' => $this->getCustomerMessage($e)], 502);
        }

        WC()->session->set(self::SESSION_PAYMENT_KEY, null);

        wp_send_json_success(['message' => __('Payment cancelled. We will soon refund what you already paid.', 'voucherly')]);
    }

    // Called by the component rows: the order joins the Payment the customer is paying in the component, and the browser then submits it.
    public function processComponentPayment(WC_Order $order): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before process_payment.
        $wallet = isset($_POST['voucherly_wallet']);

        try {
            $payment = $this->prepareSessionPayment(false, [], !$wallet);
            if (null === $payment) {
                throw new Exception('No open Payment in the checkout session');
            }

            // Every row is a way to pay the same Voucherly Payment, which can end up paid by several methods, so the order names only Voucherly.
            $order->set_payment_method($this);
            $order->set_payment_method_title('Voucherly');
            $order->set_transaction_id($payment->id);
            $order->update_meta_data('voucherly_environment', $payment->tenant);
            $order->update_meta_data('voucherly_checkout', 'component');
            $order->save();

            // As on the hosted page, the Voucherly customer is kept on the user, so the component shows the cards saved with it at the next checkout.
            if (is_user_logged_in() && !empty($payment->customerId)) {
                update_user_meta(get_current_user_id(), $this->getVoucherlyCustomerUserMetaKey(), $payment->customerId);
            }

            $payment = $this->linkPaymentToOrder($payment->id, $order);
        } catch (Exception $e) {
            $this->logError('Order id - '.$order->get_id().' - Could not join the order to the checkout payment: '.$e->getMessage());

            // WooCommerce shows the message of the exception to the customer.
            throw new Exception(esc_html($this->getCustomerMessage($e)));
        }

        // The order stays pending and the next attempt reuses it.
        $invoiceMessage = self::getInvoiceMissingMessage($payment);
        if (null !== $invoiceMessage) {
            throw new Exception(esc_html($invoiceMessage));
        }

        return [
            'result' => 'success',
            'redirect' => '#voucherly-pay',
        ];
    }

    /**
     * Get_icon function.
     *
     * @since 1.0.0
     *
     * @version 4.0.0
     *
     * @return string
     */
    public function get_icon()
    {
        if ('no' === $this->get_option('showIcons')) {
            return '';
        }

        $gateways = self::getCheckoutGateways(self::getGatewaysJson());
        if (empty($gateways)) {
            return '';
        }

        $icon_html = '<div class="voucherly_icons">';
        foreach ($gateways as $i) {
            $icon_html .= $this->getIconHtml($i->src, $i->name);
        }
        $icon_html .= '</div>';

        // $icon_html .= sprintf( '<a href="%1$s" class="about_voucherly" onclick="javascript:window.open(\'%1$s\',\'Voucherly\',\'toolbar=no, location=no, directories=no, status=no, menubar=no, scrollbars=yes, resizable=yes, width=1060, height=700\'); return false;">' . esc_attr__( 'Che cosa è Voucherly?', 'voucherly' ) . '</a>', "https://voucherly.it" );

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
        return apply_filters('woocommerce_gateway_icon', $icon_html, $this->id);
    }

    public static function getGatewaysJson(): ?string
    {
        return self::getCheckoutGatewaySelection()['gateways'];
    }

    public static function getCheckoutGateways(?string $gatewaysJson, array $customGatewayIds = []): array
    {
        $gateways = json_decode($gatewaysJson ?? '');
        if (!is_array($gateways)) {
            return [];
        }

        // Manual payments and merchant-defined methods exist on Voucherly but must not be advertised at checkout.
        return array_values(array_filter($gateways, static function ($gateway) use ($customGatewayIds) {
            if ('Custom' === ($gateway->type ?? '')) {
                return in_array($gateway->id ?? '', $customGatewayIds, true);
            }

            return 'Hidden' !== ($gateway->type ?? '');
        }));
    }

    // The daily allowance left; a policy without a daily cap, or a company that hides its prices, has no amount to show.
    public function getPrepaidNote(): ?string
    {
        $amount = $this->getCartCheckout()['prepaid']['availableAmount'] ?? null;
        if (null === $amount) {
            return null;
        }

        // translators: %s is the amount the customer can spend with this payment method
        return sprintf(__('%s available', 'voucherly'), $this->formatAmount((int) $amount));
    }

    public function getWalletNote(): ?string
    {
        $wallet = $this->getCartCheckout()['wallet'] ?? null;
        // A company that hides its prices hides the balance too.
        if (null === $wallet || null === $wallet['totalAmount']) {
            return null;
        }

        $amount = (int) $wallet['totalAmount'];
        // Credit topped up with meal vouchers pays only food products: the note carries the same tag as the balance in Voucherly's own component.
        $voucherAmount = min((int) $wallet['totalVoucherAmount'], $amount);
        if (0 < $voucherAmount && $voucherAmount === $amount) {
            // translators: %s is the customer's Voucherly credit, all of it topped up with meal vouchers
            return sprintf(__('%s available in meal vouchers, food only', 'voucherly'), $this->formatAmount($amount));
        }

        if (0 < $voucherAmount) {
            // translators: %1$s is the customer's Voucherly credit, %2$s the part of it topped up with meal vouchers
            return sprintf(__('%1$s available, %2$s of it in meal vouchers, food only', 'voucherly'), $this->formatAmount($amount), $this->formatAmount($voucherAmount));
        }

        // translators: %s is the amount the customer can spend with this payment method
        return sprintf(__('%s available', 'voucherly'), $this->formatAmount($amount));
    }

    public function update_payment_gateways()
    {
        if ('yes' === $this->get_option('enabled')) {
            try {
                $this->getAndUpdatePaymentGateways();
            } catch (Exception $e) {
                if (function_exists('wc_get_logger')) {
                    $logger = wc_get_logger();
                    $logger->debug(
                        'An error occured when updating payment gateways. Error: '.$e->getMessage(),
                        ['source' => 'voucherly']
                    );
                }
            }
        }
    }

    /**
     * Plugin url.
     *
     * @return string
     */
    public static function plugin_abspath()
    {
        return trailingslashit(plugin_dir_path(__FILE__));
    }

    /**
     * Plugin url.
     *
     * @return string
     */
    public static function plugin_url()
    {
        return untrailingslashit(plugins_url('/', __FILE__));
    }

    /**
     * Check if method has been added correctly.
     *
     * @param array
     * @param mixed $gateways
     *
     * @return array
     */
    public function check_gateway($gateways)
    {
        if (isset($gateways[$this->id])) {
            return $gateways;
        }
        if ($this->is_available()) {
            $gateways[$this->id] = $this;
        }

        return $gateways;
    }

    // Once part of the checkout session's Payment is paid, only Voucherly can take the rest: another gateway would charge the whole order again.
    public function hasPartialPayment(): bool
    {
        return null !== $this->getPaidSessionPayment();
    }

    // The invoice availability depends on the merchant and the environment only, so the checkout of an empty body tells it.
    public static function refreshInvoiceAvailability()
    {
        $settings = (array) get_option('woocommerce_voucherly_settings', []);
        $environment = 'yes' === ($settings['sandbox'] ?? 'no') ? 'sand' : 'live';
        $apiKey = (string) ($settings['apiKey_'.$environment] ?? '');
        if ('' === $apiKey) {
            return;
        }

        try {
            Voucherly_Invoice_Fields::rememberAvailability(self::createVoucherlyClient($apiKey)->payments->checkout(new PaymentCheckoutRequest())->invoice);
        } catch (Exception $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error('Could not read the invoice availability: '.$e->getMessage(), ['source' => 'voucherly']);
            }
        }
    }

    /**
     * The rows of a list of gateways, keyed by row id: the configuration's catalog gives the rows the checkout registers, the checkout of the cart the ones available now.
     * The customer's credit and company prepaid quota are rows too, as on the hosted page.
     */
    private static function buildComponentRows(?string $gatewaysJson): array
    {
        $rows = [];
        foreach (self::getCheckoutGateways($gatewaysJson, [self::WALLET_GATEWAY_ID, self::PREPAID_GATEWAY_ID]) as $gateway) {
            $methods = $gateway->methods ?? [];
            if ([] === $methods) {
                // A Voucherly that gives no checkout labels for the gateway leaves its name and image.
                $checkoutImages = $gateway->checkoutImages ?? ('' === ($gateway->src ?? '') ? [] : [$gateway->src]);
                $methods = [(object) ['code' => null, 'type' => $gateway->type ?? '', 'checkoutName' => $gateway->checkoutName ?? $gateway->name, 'checkoutImages' => $checkoutImages, 'isExpress' => false]];
            }

            $ownMethods = array_values(array_filter($methods, static function ($method) {
                return self::MEAL_VOUCHER_TYPE !== ($method->type ?? '');
            }));

            // The modality's type decides, not the gateway's: Satispay is Other, its meal vouchers are MealVoucher.
            foreach ($methods as $method) {
                if (self::MEAL_VOUCHER_TYPE !== ($method->type ?? '')) {
                    continue;
                }
                if (!isset($rows[self::MEAL_VOUCHER_TYPE])) {
                    $rows[self::MEAL_VOUCHER_TYPE] = (object) [
                        'id' => self::MEAL_VOUCHER_TYPE,
                        'name' => __('Pay with meal vouchers', 'voucherly'),
                        'allowed' => [self::MEAL_VOUCHER_TYPE],
                        'icons' => [],
                        'express' => false,
                    ];
                }
                array_push($rows[self::MEAL_VOUCHER_TYPE]->icons, ...(array) ($method->checkoutImages ?? []));
            }

            // Name and images come from Voucherly, by the rule its component uses for its own rows: no image means none, never the gateway's.
            foreach ($ownMethods as $method) {
                $id = null === $method->code ? $gateway->id : $gateway->id.'_'.$method->code;
                $rows[$id] = (object) [
                    'id' => $id,
                    'name' => (string) ($method->checkoutName ?? $gateway->name),
                    'allowed' => [null === $method->code ? $gateway->id : $gateway->id.':'.$method->code],
                    'icons' => (array) ($method->checkoutImages ?? []),
                    // Paid with its own button, which opens a sheet or a popup only from the customer's click, so the button takes the place of Place order.
                    'express' => (bool) ($method->isExpress ?? false),
                ];
            }
        }

        return $rows;
    }

    /**
     * What Voucherly offers to pay the cart, read once per request and kept in the session for a minute per cart: the row ids, and the customer's credit and prepaid quota for their notes.
     * Until part of the session Payment is paid the cart decides, since that Payment may still carry an older cart; afterwards the Payment's lines are locked, so its own checkout is exact.
     *
     * @return null|array{rows: string[], wallet: ?array, prepaid: ?array} null without a cart or when Voucherly does not answer
     */
    private function getCartCheckout(): ?array
    {
        if (null !== $this->cartCheckout) {
            return $this->cartCheckout['checkout'];
        }

        $this->cartCheckout = ['checkout' => null];
        if (!function_exists('WC') || null === WC()->session || null === WC()->cart || WC()->cart->is_empty()) {
            return null;
        }

        $payment = $this->getPaidSessionPayment();
        $environment = 'yes' === $this->get_option('sandbox') ? 'sand' : 'live';
        $request = null;
        if (null === $payment) {
            $request = $this->getCartCheckoutRequest();
            $key = md5((string) wp_json_encode([$environment, $request]));
        } else {
            $key = md5($environment.'|'.$payment->id.'|'.$payment->paidAmount);
        }

        $cached = WC()->session->get(self::SESSION_CHECKOUT_KEY);
        if (is_array($cached) && ($cached['key'] ?? '') === $key && (int) ($cached['read'] ?? 0) > time() - self::CHECKOUT_TTL) {
            return $this->cartCheckout['checkout'] = $cached['checkout'];
        }

        try {
            $client = self::createVoucherlyClient($this->getApiKey(), self::CHECKOUT_TIMEOUTS);
            $checkout = null === $payment ? $client->payments->checkout($request) : $client->payments->retrieveCheckout($payment->id);
        } catch (Exception $e) {
            $this->logError('Could not read the checkout of the cart: '.$e->getMessage());

            return null;
        }

        Voucherly_Invoice_Fields::rememberAvailability($checkout->invoice);
        $data = self::formatCartCheckout($checkout);
        WC()->session->set(self::SESSION_CHECKOUT_KEY, ['key' => $key, 'read' => time(), 'checkout' => $data]);

        return $this->cartCheckout['checkout'] = $data;
    }

    // The body of the session Payment without what Voucherly ignores here, and with the configuration of the rows and the day the prepaid quota is counted on, in the shop's timezone.
    private function getCartCheckoutRequest(): PaymentCheckoutRequest
    {
        $request = new PaymentCheckoutRequest();

        $store = $this->getPaymentStore(null);
        if ($store instanceof CreatePaymentRequestStore) {
            $request->store = $store;
        } elseif (null !== $store) {
            $request->storeId = $store;
        }

        $company = $this->getPaymentCompany(null);
        if ($company instanceof CreatePaymentRequestCompany) {
            $request->company = $company;
        } elseif (null !== $company) {
            $request->companyId = $company;
        }

        $customerId = is_user_logged_in() ? (string) get_user_meta(get_current_user_id(), $this->getVoucherlyCustomerUserMetaKey(), true) : '';
        if ('' !== $customerId) {
            $request->customerId = $customerId;
        }

        $configurationId = self::getCheckoutGatewaySelection()['configurationId'];
        if (null !== $configurationId) {
            $request->paymentGatewayConfigurationId = $configurationId;
        }

        $request->referenceDate = new DateTimeImmutable('now', wp_timezone());
        [$request->lines, $request->discounts] = $this->getPaymentLinesAndDiscounts(null);

        return $request;
    }

    // Plain arrays, because the session keeps its data serialized.
    private static function formatCartCheckout(PaymentCheckout $checkout): array
    {
        $data = [
            'rows' => array_keys(self::buildComponentRows((string) wp_json_encode(self::formatPaymentGateways($checkout->paymentGateways ?? [])))),
            'wallet' => null,
            'prepaid' => null,
        ];

        foreach ($checkout->paymentGateways ?? [] as $gateway) {
            if (self::WALLET_GATEWAY_ID === $gateway->id && null !== $gateway->wallet) {
                $data['wallet'] = ['totalAmount' => $gateway->wallet->totalAmount, 'totalVoucherAmount' => $gateway->wallet->totalVoucherAmount];
            } elseif (self::PREPAID_GATEWAY_ID === $gateway->id && null !== $gateway->prepaid) {
                $data['prepaid'] = ['availableAmount' => $gateway->prepaid->availableAmount];
            }
        }

        return $data;
    }

    /**
     * The gateways the checkout lists and the configuration they belong to, which the session Payment is created on, so the customer pays with one of the rows shown even if the merchant switches configuration meanwhile.
     * A store's Payments use the configuration the store resolves to, so the list follows the store of the checkout; configurationId is null when Voucherly did not resolve it for that store.
     *
     * @return array{configurationId: ?string, gateways: ?string}
     */
    private static function getCheckoutGatewaySelection(): array
    {
        $settings = (array) get_option('woocommerce_voucherly_settings', []);
        $environment = 'yes' === ($settings['sandbox'] ?? 'no') ? 'sand' : 'live';
        $apiKey = (string) ($settings['apiKey_'.$environment] ?? '');
        $store = self::getCheckoutStore();
        $storeQuery = self::getStoreQuery($store);
        if (null === $storeQuery || '' === $apiKey) {
            // A store the API cannot look up may have a configuration of its own, which only the Payment's own resolution picks.
            $configurationId = null === $store ? (string) ($settings['gatewaysConfigurationId'] ?? '') : '';

            return ['configurationId' => '' === $configurationId ? null : $configurationId, 'gateways' => $settings['gateways'] ?? null];
        }

        $storeKey = md5((string) wp_json_encode($storeQuery));
        if (isset(self::$storeGatewaySelections[$storeKey])) {
            return self::$storeGatewaySelections[$storeKey];
        }

        // The configuration a store resolves to can change on the dashboard, so its list is read again often.
        $transient = 'voucherly_gateways_'.md5($environment.'|'.$storeKey.'|'.get_option(self::GATEWAYS_GENERATION_OPTION, ''));
        $selection = get_transient($transient);
        if (!is_array($selection) || !array_key_exists('gateways', $selection)) {
            try {
                $catalog = self::fetchCatalog(self::createVoucherlyClient($apiKey), $store);
                $selection = [
                    'configurationId' => self::getPaymentGatewayConfigurationId($catalog),
                    'gateways' => (string) wp_json_encode(self::formatPaymentGateways($catalog->paymentGateways ?? [])),
                ];
                set_transient($transient, $selection, 15 * MINUTE_IN_SECONDS);
            } catch (Exception $e) {
                // The default rows could offer gateways the store's Payment does not have, so without the store's own list the checkout keeps the hosted page, which resolves the store itself.
                if (function_exists('wc_get_logger')) {
                    wc_get_logger()->error('Could not read the payment gateways of store '.wp_json_encode($storeQuery).': '.$e->getMessage(), ['source' => 'voucherly']);
                }
                $selection = ['configurationId' => null, 'gateways' => '[]'];
                set_transient($transient, $selection, 5 * MINUTE_IN_SECONDS);
            }
        }

        return self::$storeGatewaySelections[$storeKey] = $selection;
    }

    // The checkout session's Payment when part of it is paid, read once per request: WooCommerce asks every gateway whether it is available more than once.
    private function getPaidSessionPayment(): ?Payment
    {
        $stored = null !== WC()->session ? WC()->session->get(self::SESSION_PAYMENT_KEY) : null;
        $id = is_array($stored) ? (string) $stored['id'] : '';

        if (null === $this->paidSessionPayment || $this->paidSessionPayment['id'] !== $id) {
            try {
                $payment = '' !== $id ? $this->retrieveOpenPayment($id) : null;
            } catch (Exception $e) {
                $payment = null;
            }

            $this->paidSessionPayment = ['id' => $id, 'payment' => null !== $payment && 0 < (int) $payment->paidAmount ? $payment : null];
        }

        return $this->paidSessionPayment['payment'];
    }

    private function cancelComponentOrder(Payment $payment)
    {
        $orderId = $payment->metadata['orderId'] ?? null;
        $order = null !== $orderId ? wc_get_order((int) $orderId) : false;

        if ($order && $order->get_transaction_id() === $payment->id && $order->has_status(['pending', 'failed', 'on-hold'])) {
            $order->update_status('cancelled', __('The customer cancelled the Voucherly payment at checkout.', 'voucherly'));
        }
    }

    private function getPaidCartChangedMessage(): string
    {
        $stored = WC()->session->get(self::SESSION_PAYMENT_KEY);

        try {
            $payment = is_array($stored) ? $this->retrieveOpenPayment((string) $stored['id']) : null;
        } catch (Exception $e) {
            $payment = null;
        }

        return sprintf(
            // translators: %s is the amount already paid
            __('You already paid %s. To finish paying, put the cart back as it was.', 'voucherly'),
            null !== $payment ? $this->formatAmount((int) $payment->paidAmount) : ''
        );
    }

    private function formatAmount(int $cents): string
    {
        return html_entity_decode(wp_strip_all_tags(wc_price($cents / 100)), ENT_QUOTES, 'UTF-8');
    }

    private function echoCustomPaymentFieldsForCustomerPaymentMethods($customerId)
    {
        $customerPaymentMethods = $this->getCustomerPaymentMethods($customerId);
        if (empty($customerPaymentMethods)) {
            parent::payment_fields();

            return;
        }

        echo '<div class="wc-saved-payment-methods">';
        foreach ($customerPaymentMethods as $customerPaymentMethod) {
            if (!isset($customerPaymentMethod->creditCard)) {
                continue;
            }

            $card = $customerPaymentMethod->creditCard;

            if ((int) $card->expirationYear * 100 + (int) $card->expirationMonth < (int) gmdate('Ym')) {
                continue;
            }

            $brandImagePath = '/assets/images/cards/'.$card->brand.'.png';
            if (!file_exists(__DIR__.$brandImagePath)) {
                $brandImagePath = '/assets/images/cards/default.png';
            }

            echo '<div>';
            echo '<input type="radio" id="wc-'.esc_attr($this->id).'-token-'.esc_attr($customerPaymentMethod->id).'" ';
            echo 'name="wc-'.esc_attr($this->id).'-payment-token" value="'.esc_attr($customerPaymentMethod->id).'" />';
            echo '<label for="wc-'.esc_attr($this->id).'-token-'.esc_attr($customerPaymentMethod->id).'">';
            echo wp_kses_post($this->getIconHtml(plugins_url($brandImagePath, __FILE__), $card->brand));
            // echo esc_html(ucfirst($card->brand)). ' ' . esc_html($card->pan);
            echo esc_html($card->pan);
            echo '</label>';
            echo '</div>';
        }

        echo '<div>';
        echo '<input type="radio" id="wc-'.esc_attr($this->id).'-new" name="wc-'.esc_attr($this->id).'-payment-token" value="new" />';
        echo '<label for="wc-'.esc_attr($this->id).'-new">';
        echo esc_html($this->description);
        echo '</label>';
        echo '</div>';
        echo '</div>';
    }

    private function getIconHtml(string $src, string $alt): string
    {
        return '<img src="'.esc_attr($src).'" alt="'.esc_attr($alt).'" class="voucherly_icon" />';
    }

    private function getApiKey(): string
    {
        return (string) $this->get_option('yes' === $this->get_option('sandbox') ? 'apiKey_sand' : 'apiKey_live');
    }

    private function getPublishableKey(): string
    {
        return trim((string) $this->get_option('yes' === $this->get_option('sandbox') ? 'publishableKey_sand' : 'publishableKey_live'));
    }

    private function getComponentScriptSettings(): array
    {
        $settings = apply_filters('voucherly_component_script', [
            'scriptUrl' => 'https://js.voucherly.it/embed/v1/voucherly.js',
            'baseUrl' => null,
        ]);

        return [
            'scriptUrl' => (string) ($settings['scriptUrl'] ?? 'https://js.voucherly.it/embed/v1/voucherly.js'),
            'baseUrl' => $settings['baseUrl'] ?? null,
        ];
    }

    private function prepareSessionPayment(bool $create, array $details = [], bool $mayUpdate = true): ?Payment
    {
        $update = $this->getCartPaymentUpdate();
        $hash = md5((string) wp_json_encode($update));
        $detailsHash = [] === $details ? '' : md5((string) wp_json_encode($details));
        $store = $this->getPaymentStore(null);
        $storeKey = $this->getStoreKey($store);
        $companyKey = $this->getStoreKey($this->getPaymentCompany(null));
        $configurationId = self::getCheckoutGatewaySelection()['configurationId'];
        $stored = WC()->session->get(self::SESSION_PAYMENT_KEY);
        $payment = is_array($stored) ? $this->retrieveOpenPayment((string) $stored['id']) : null;

        // A customer who logs in during checkout keeps the guest session, whose Payment has a customer matched by email, which shows no saved cards.
        if ($create && null !== $payment && 0 === (int) $payment->paidAmount && is_user_logged_in()) {
            $customerId = (string) get_user_meta(get_current_user_id(), $this->getVoucherlyCustomerUserMetaKey(), true);
            if ('' !== $customerId && $customerId !== $payment->customerId) {
                $payment = null;
            }
        }

        // Voucherly cannot change the company or the payment gateway configuration of a Payment, so a change before anything is paid needs a new Payment.
        if (null !== $payment && 0 === (int) $payment->paidAmount && (($stored['company'] ?? '') !== $companyKey || ($stored['configuration'] ?? '') !== (string) $configurationId)) {
            if (!$create) {
                throw new UnexpectedValueException('The company or the payment gateway configuration changed after the Payment was created');
            }
            $payment = null;
        }

        if (null !== $payment) {
            // Voucherly refuses a new store once part of the Payment is paid, so the Payment keeps the store it was partly paid in.
            $storeChanged = 0 === (int) $payment->paidAmount && ($stored['store'] ?? '') !== $storeKey;

            // Only the component's request sends the customer, billing and shipping details: the order's reach the Payment when the order joins it.
            $detailsChanged = '' !== $detailsHash && ($stored['details'] ?? '') !== $detailsHash && 0 === (int) $payment->paidAmount;
            $storedDetails = $detailsChanged ? $detailsHash : (string) ($stored['details'] ?? '');

            // The amount also catches a Payment changed outside this checkout, for example from the dashboard.
            if (!$storeChanged && $stored['hash'] === $hash && $stored['amount'] === $payment->finalAmount) {
                if ($detailsChanged) {
                    $this->updatePaymentDetails($payment->id, $details);
                    $this->storeSessionPayment($payment, $hash, (string) ($stored['store'] ?? ''), (string) ($stored['company'] ?? ''), $storedDetails, (string) ($stored['configuration'] ?? ''));
                }

                return $payment;
            }

            // The customer approved the Payment's amount in a wallet sheet: a different cart must not change what is charged.
            if (!$mayUpdate) {
                throw new UnexpectedValueException('The cart no longer matches the Payment approved in the wallet');
            }

            if ($storeChanged) {
                if ($store instanceof CreatePaymentRequestStore) {
                    $update->store = $store;
                } else {
                    // A null storeId takes the store off the Payment.
                    $update->storeId = $store;
                }
            }

            if ($detailsChanged) {
                $this->setUpdatePaymentDetails($update, $details);
            }

            try {
                $payment = $this->updatePayment($payment->id, $update);
                $this->storeSessionPayment($payment, $hash, $storeChanged ? $storeKey : (string) ($stored['store'] ?? ''), (string) ($stored['company'] ?? ''), $storedDetails, (string) ($stored['configuration'] ?? ''));

                return $payment;
            } catch (ApiException $e) {
                // A Payment whose lines or store cannot change is replaced; any other refusal, such as a customer already paying it, reaches the customer.
                if (422 !== $e->getStatusCode()) {
                    throw $e;
                }
            }
        }

        if (!$create) {
            return null;
        }

        $request = $this->getPaymentRequest(null, $details);
        if (null !== $configurationId) {
            $request->paymentGatewayConfigurationId = $configurationId;
        }

        try {
            $payment = $this->createPayment($request);
        } catch (ApiException $e) {
            if (!self::isMissingConfiguration($e)) {
                throw $e;
            }

            // The merchant switched off or deleted the configuration the rows came from: the rows are read again and the Payment takes the configuration in force.
            $this->logError('Payment gateway configuration '.$configurationId.' not found, the payment gateways are read again: '.$e->getMessage());
            $this->getAndUpdatePaymentGateways();
            $configurationId = self::getCheckoutGatewaySelection()['configurationId'];
            if (null === $configurationId) {
                $request->paymentGatewayConfigurationId = null;
            } else {
                $request->paymentGatewayConfigurationId = $configurationId;
            }
            $payment = $this->createPayment($request);
        }
        $this->storeSessionPayment($payment, $hash, $storeKey, $companyKey, $detailsHash, (string) $configurationId);

        return $payment;
    }

    private static function isMissingConfiguration(ApiException $e): bool
    {
        return 'RESOURCE_MISSING' === $e->getErrorCode() && 0 === strcasecmp('paymentGatewayConfigurationId', (string) $e->getParameter());
    }

    private function createPayment(CreatePaymentRequest $request): Payment
    {
        try {
            return $this->getVoucherlyClient()->payments->create($request);
        } catch (ApiException $e) {
            // A Voucherly customer kept on the user that Voucherly no longer has would refuse every payment of that user.
            if (empty($request->customerId) || 'RESOURCE_MISSING' !== $e->getErrorCode() || self::isMissingConfiguration($e)) {
                throw $e;
            }

            $this->logError('Voucherly customer '.$request->customerId.' not found, the payment is created without it: '.$e->getMessage());
            delete_user_meta(get_current_user_id(), $this->getVoucherlyCustomerUserMetaKey());
            $request->customerId = null;
            $request->customerPaymentMethodId = null;

            return $this->getVoucherlyClient()->payments->create($request);
        }
    }

    private function retrieveOpenPayment(string $paymentId): ?Payment
    {
        try {
            $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId);
        } catch (ApiException $e) {
            // A Payment of the other environment, after switching sandbox, is not found.
            if (404 === $e->getStatusCode()) {
                return null;
            }

            throw $e;
        }

        return PaymentStatus::REQUESTED === $payment->status ? $payment : null;
    }

    private function storeSessionPayment(Payment $payment, string $hash, string $storeKey, string $companyKey, string $detailsHash, string $configurationId)
    {
        WC()->session->set(self::SESSION_PAYMENT_KEY, [
            'id' => $payment->id,
            'hash' => $hash,
            'amount' => $payment->finalAmount,
            'store' => $storeKey,
            'company' => $companyKey,
            'details' => $detailsHash,
            'configuration' => $configurationId,
        ]);
    }

    // The classic checkout updates WooCommerce's customer only with the address, so the form's values come first.
    private function getCheckoutDetails(array $billing, array $shipping): array
    {
        $wcCustomer = WC()->customer;
        $billing = $this->getAddressFields($wcCustomer, 'billing', $billing);

        if (!WC()->cart->needs_shipping()) {
            $shipping = [];
        } elseif (!WC()->cart->needs_shipping_address()) {
            // The shop ships only to the billing address, which WooCommerce copies to the order's shipping address.
            $shipping = $billing;
        } else {
            $shipping = $this->getAddressFields($wcCustomer, 'shipping', $shipping);
        }

        return $this->getPaymentDetails($billing, $shipping);
    }

    // The invoice data travel only with the order's details: the order is the one place the customer's choice of receipt or invoice is final.
    private function getOrderDetails(WC_Order $order): array
    {
        $billing = $this->getAddressFields($order, 'billing') + Voucherly_Invoice_Fields::getOrderValues($order);

        return $this->getPaymentDetails($billing, $order->has_shipping_address() ? $this->getAddressFields($order, 'shipping') : []);
    }

    private function getPaymentDetails(array $billing, array $shipping): array
    {
        unset($shipping['email']);

        $customer = [];
        foreach (['email' => 'email', 'first_name' => 'firstName', 'last_name' => 'lastName', 'phone' => 'phoneNumber'] as $field => $property) {
            if (isset($billing[$field])) {
                $customer[$property] = $billing[$field];
            }
        }

        return ['customer' => $customer, 'billing' => $billing, 'shipping' => $shipping];
    }

    // $source is a WC_Customer or a WC_Order, whose values fill the fields the form left empty.
    private function getAddressFields($source, string $type, array $posted = []): array
    {
        $fields = [];
        foreach (array_keys(self::CONTACT_FIELDS + self::ADDRESS_FIELDS) as $field) {
            $value = $this->normalizeAddressField($field, (string) ($posted[$field] ?? ''));
            $getter = 'get_'.$type.'_'.$field;
            if ('' === $value && is_callable([$source, $getter])) {
                $value = $this->normalizeAddressField($field, (string) $source->{$getter}());
            }
            if ('' !== $value) {
                $fields[$field] = $value;
            }
        }

        return $fields;
    }

    private function normalizeAddressField(string $field, string $value): string
    {
        if ('email' === $field) {
            return sanitize_email($value);
        }

        if ('phone' === $field) {
            return $this->getPhoneNumber($value);
        }

        return trim($value);
    }

    // Voucherly keeps the number as it comes, up to 50 characters, and the methods that need it, such as Floa, normalise it themselves.
    private function getPhoneNumber(string $phone): string
    {
        return substr(wc_sanitize_phone_number($phone), 0, 50);
    }

    /**
     * @param PaymentBillingDetails|PaymentContactDetails $details
     */
    private function getPaymentContactDetails(array $fields, $details)
    {
        if ([] === $fields) {
            return null;
        }

        foreach (self::CONTACT_FIELDS as $field => [$property, $length]) {
            if (isset($fields[$field])) {
                $details->{$property} = mb_substr($fields[$field], 0, $length);
            }
        }

        $address = new PaymentAddress();
        $hasAddress = false;
        foreach (self::ADDRESS_FIELDS as $field => [$property, $length]) {
            if (isset($fields[$field])) {
                $address->{$property} = mb_substr($fields[$field], 0, $length);
                $hasAddress = true;
            }
        }
        if ($hasAddress) {
            $details->address = $address;
        }

        if ($details instanceof PaymentBillingDetails) {
            foreach (self::INVOICE_FIELDS as $field => $property) {
                if (isset($fields[$field])) {
                    $details->{$property} = $fields[$field];
                }
            }
        }

        return $details;
    }

    private function setCreatePaymentDetails(CreatePaymentRequest $request, array $details)
    {
        if ([] !== $details['customer']) {
            $customer = new CreatePaymentRequestCustomer();
            foreach ($details['customer'] as $property => $value) {
                $customer->{$property} = $value;
            }
            $request->customer = $customer;
        }

        $billingDetails = $this->getPaymentContactDetails($details['billing'], new PaymentBillingDetails());
        if (null !== $billingDetails) {
            $request->billingDetails = $billingDetails;
        }

        $shippingDetails = $this->getPaymentContactDetails($details['shipping'], new PaymentContactDetails());
        if (null !== $shippingDetails) {
            $request->shippingDetails = $shippingDetails;
        }
    }

    // Voucherly replaces billing and shipping details whole, so an empty one is sent as null to take the old one away.
    private function setUpdatePaymentDetails(UpdatePaymentRequest $update, array $details)
    {
        if ([] !== $details['customer']) {
            $customer = new UpdatePaymentRequestCustomer();
            foreach ($details['customer'] as $property => $value) {
                $customer->{$property} = $value;
            }
            $update->customer = $customer;
        }

        $update->billingDetails = $this->getPaymentContactDetails($details['billing'], new PaymentBillingDetails());
        $update->shippingDetails = $this->getPaymentContactDetails($details['shipping'], new PaymentContactDetails());
    }

    // The details help some payment methods, such as Floa, fill their forms: a refusal must not stop the customer from paying.
    private function updatePaymentDetails(string $paymentId, array $details)
    {
        $update = new UpdatePaymentRequest();
        $this->setUpdatePaymentDetails($update, $details);

        try {
            $this->updatePayment($paymentId, $update);
        } catch (ApiException $e) {
            $this->logError('Could not update the customer and the billing and shipping details of payment '.$paymentId.': '.$e->getMessage());
        }
    }

    // The store an order belongs to lives in the data of whatever plugin lets the customer choose it, so the shop's developer gives it through this filter.
    private static function getPaymentStore(?WC_Order $order)
    {
        $store = apply_filters('voucherly_payment_store', null, $order);
        if ($store instanceof CreatePaymentRequestStore) {
            return $store;
        }

        return is_string($store) && '' !== trim($store) ? trim($store) : null;
    }

    private static function getCheckoutStore()
    {
        // Without a cart session, as in cron or the admin, the filter has no store to read.
        if (!function_exists('WC') || null === WC()->session) {
            return null;
        }

        return self::getPaymentStore(null);
    }

    // The references that find the store the Payment is created with, or null when there is no store or the API cannot look it up.
    private static function getStoreQuery($store): ?array
    {
        if (is_string($store)) {
            return ['storeId' => $store];
        }

        if (!$store instanceof CreatePaymentRequestStore) {
            return null;
        }

        $query = [];
        foreach (['externalId1' => 'storeExternalId1', 'externalId2' => 'storeExternalId2'] as $property => $parameter) {
            $value = trim((string) ($store->{$property} ?? ''));
            if ('' !== $value) {
                $query[$parameter] = $value;
            }
        }

        return [] === $query ? null : $query;
    }

    // The customer's company lives in the shop's own data, such as a B2B or corporate-welfare plugin, so the shop's developer gives it through this filter.
    private function getPaymentCompany(?WC_Order $order)
    {
        $company = apply_filters('voucherly_payment_company', null, $order);
        if ($company instanceof CreatePaymentRequestCompany) {
            return $company;
        }

        return is_string($company) && '' !== trim($company) ? trim($company) : null;
    }

    // A stable key of the store or company sent with the Payment, kept in the session to notice when it changes.
    private function getStoreKey($store): string
    {
        if ($store instanceof CreatePaymentRequestStore || $store instanceof CreatePaymentRequestCompany) {
            return (string) wp_json_encode($store);
        }

        return (string) $store;
    }

    private function getCartPaymentUpdate(): UpdatePaymentRequest
    {
        $update = new UpdatePaymentRequest();
        [$update->lines, $update->discounts] = $this->getPaymentLinesAndDiscounts(null);

        return $update;
    }

    private function linkPaymentToOrder(string $paymentId, WC_Order $order): Payment
    {
        // No lines: a change of lines reloads the open component, which would lose what the customer typed in it.
        $update = new UpdatePaymentRequest();
        $update->metadata = ['orderId' => (string) $order->get_id()];
        $this->setUpdatePaymentDetails($update, $this->getOrderDetails($order));

        try {
            return $this->updatePayment($paymentId, $update);
        } catch (ApiException $e) {
            if (409 !== $e->getStatusCode() || 'PAYMENT_IN_PROGRESS' !== $e->getErrorCode()) {
                throw $e;
            }

            // Once part of the Payment is paid only its metadata can change, and the callback needs nothing else.
            $metadataOnly = new UpdatePaymentRequest();
            $metadataOnly->metadata = $update->metadata;

            return $this->updatePayment($paymentId, $metadataOnly);
        }
    }

    private function updatePayment(string $paymentId, UpdatePaymentRequest $update): Payment
    {
        return $this->getVoucherlyClient()->payments->update($paymentId, $update);
    }

    // Voucherly starts no transaction while the invoice lacks data, so the customer completes the billing details before leaving the checkout.
    private static function getInvoiceMissingMessage(Payment $payment): ?string
    {
        return Voucherly_Invoice_Fields::getMissingMessage(null !== $payment->invoice ? (array) ($payment->invoice->missing ?? []) : []);
    }

    private function getCustomerMessage(Exception $e): string
    {
        if ($e instanceof UnexpectedValueException) {
            return __('Your cart has changed. Check it and pay again.', 'voucherly');
        }

        if ($e instanceof ApiException && 'PAYMENT_IN_PROGRESS' === $e->getErrorCode()) {
            return $this->getPaidCartChangedMessage();
        }

        $invoiceMessage = $e instanceof ApiException ? Voucherly_Invoice_Fields::getApiErrorMessage($e) : null;
        if (null !== $invoiceMessage) {
            return $invoiceMessage;
        }

        return __('This payment method is not available right now. Try again in a moment or choose another method.', 'voucherly');
    }

    private function getVoucherlyClient(): VoucherlyClient
    {
        if (null === $this->voucherlyClient) {
            $this->voucherlyClient = $this->createVoucherlyClient($this->getApiKey());
        }

        return $this->voucherlyClient;
    }

    private static function createVoucherlyClient(string $apiKey, array $timeouts = []): VoucherlyClient
    {
        $options = [
            'apiKey' => $apiKey,
            'os' => 'WordPress',
            'osVersion' => get_bloginfo('version'),
            'osFramework' => 'WooCommerce '.WC()->version,
            'app' => 'voucherly-woocommerce',
            'appVersion' => self::getPluginVersion(),
            'appHouse' => 'Voucherly',
            'deviceType' => 'ECOMMERCE-PLUGIN',
        ];

        // Lets a development environment point the plugin at a local Voucherly API, with baseUrl and transport.
        $options = array_merge($options, (array) apply_filters('voucherly_client_options', []));

        // The timeouts apply to the default transport only: VoucherlyClient refuses them next to a transport of its own.
        if (!isset($options['transport'])) {
            $options = array_merge($options, $timeouts);
        }

        return new VoucherlyClient($options);
    }

    private function isApiKeyValid(string $apiKey): bool
    {
        // VoucherlyClient rejects an empty key, which the API would refuse with 401 anyway.
        if ('' === $apiKey) {
            return false;
        }

        try {
            $this->createVoucherlyClient($apiKey)->payments->checkout(new PaymentCheckoutRequest());
        } catch (ApiException $e) {
            return 401 !== $e->getStatusCode();
        }

        return true;
    }

    private function getConfirmingOrderStatuses(): array
    {
        return array_diff_key(wc_get_order_statuses(), array_flip(self::NON_CONFIRMING_ORDER_STATUSES));
    }

    // As Stripe does when it does not capture at once, a payment waiting for its confirmation status leaves the order on hold, where WooCommerce lets the merchant edit it.
    // WooCommerce reduces the stock when the order goes on hold, as when it is paid.
    private function completeOrderPayment(WC_Order $order, Payment $payment)
    {
        $confirmPayment = $this->get_option('confirmPayment');
        if ('' === $confirmPayment || self::CONFIRM_ON_PAYMENT === $confirmPayment || PaymentStatus::CONFIRMED === $payment->status) {
            $order->payment_complete($payment->id);

            return;
        }

        $order->set_transaction_id($payment->id);
        $order->update_status('on-hold', __('Voucherly payment authorized. It is confirmed when the order reaches the status chosen in the Voucherly settings: before then, edit the order to remove the products not delivered.', 'voucherly'));
    }

    // A failed confirmation does not stop the status change: the merchant sees the note and settles the payment on the Voucherly Dashboard.
    private function confirmOrderPayment(WC_Order $order)
    {
        $paymentId = $order->get_transaction_id();
        $request = null;

        try {
            $params = new RetrievePaymentParams();
            $params->include = [PaymentInclude::LINES, PaymentInclude::DISCOUNTS];
            $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId, $params);
            if (PaymentStatus::CONFIRMED === $payment->status) {
                return;
            }

            $request = $this->getDeliveredLinesRequest($order, $payment);
            $payment = $this->getVoucherlyClient()->payments->confirm($paymentId, $request);
            $error = PaymentStatus::CONFIRMED === $payment->status ? null : 'Payment status '.$payment->status;
        } catch (ApiException $e) {
            if ('ALREADY_CONFIRMED' === $e->getErrorCode()) {
                return;
            }
            $error = $e->getMessage();
        } catch (Exception $e) {
            $error = $e->getMessage();
        }

        if (null === $error && null === $request) {
            $order->add_order_note(__('Voucherly payment confirmed.', 'voucherly'));

            return;
        }

        if (null === $error) {
            // A voucher is captured at payment, so a confirmation below it refunds the difference: the confirmed amount still counts it.
            $refundedAmount = (int) $payment->refundedAmount;
            // translators: %s is replaced with the amount charged
            $note = sprintf(__('Voucherly payment confirmed for the products delivered: %s charged.', 'voucherly'), $this->formatAmount((int) $payment->confirmedAmount - $refundedAmount));
            if ($refundedAmount > 0) {
                // translators: %s is replaced with the amount refunded
                $note .= ' '.sprintf(__('%s already charged is refunded.', 'voucherly'), $this->formatAmount($refundedAmount));
            }
            $order->add_order_note($note);

            return;
        }

        $this->logError('Order id - '.$order->get_id().' - Could not confirm the payment: '.$error);
        // translators: %s is replaced with the error returned by Voucherly or with the status of the payment
        $order->add_order_note(sprintf(__('Voucherly could not confirm the payment: %s', 'voucherly'), $error));
    }

    // Voucherly takes back every line of the Payment with the quantity delivered, so a product removed from the order goes with 0.
    // A product line is paired by its externalId, the cart item key kept on the order line; shipping, and orders placed before the key was sent, by product.externalId in order, as Voucherly pairs lines of the same product.
    // Null when the order still matches the Payment, so an unchanged order is confirmed in full as before.
    private function getDeliveredLinesRequest(WC_Order $order, Payment $payment): ?ConfirmPaymentRequest
    {
        $itemsByLineId = [];
        $itemsByProduct = [];
        foreach ($order->get_items() as $item) {
            $lineId = (string) $item->get_meta(self::LINE_ID_META);
            if ('' !== $lineId) {
                $itemsByLineId[$lineId] = $item;
            } else {
                $itemsByProduct[(string) ($item->get_variation_id() ?: $item->get_product_id())][] = $item;
            }
        }
        foreach ($order->get_items('shipping') as $item) {
            $rateId = $item->get_instance_id() ? $item->get_method_id().':'.$item->get_instance_id() : $item->get_method_id();
            $itemsByProduct['shipping_'.$rateId][] = $item;
        }
        $feeLineIds = [];
        foreach ($order->get_items('fee') as $item) {
            // A negative fee is sent as a discount, which the confirmation keeps.
            if (0 < (float) $item->get_total() + (float) $item->get_total_tax()) {
                $feeLineId = self::getFeeLineId($item->get_name());
                $itemsByLineId[$feeLineId] = $item;
                $feeLineIds[] = $feeLineId;
            }
        }

        $quantityOf = static function ($item): int {
            return $item instanceof WC_Order_Item_Product ? (int) $item->get_quantity() : 1;
        };

        $lines = [];
        $changed = false;
        $goodsAmount = 0;
        foreach ($payment->lines ?? [] as $paymentLine) {
            if (LineType::PREAUTHORIZATION_MARGIN === $paymentLine->lineType) {
                continue;
            }

            $quantity = $paymentLine->quantity;
            $key = (string) $paymentLine->productExternalId1;
            if (null !== $paymentLine->externalId) {
                $quantity = isset($itemsByLineId[$paymentLine->externalId]) ? $quantityOf($itemsByLineId[$paymentLine->externalId]) : 0;
                unset($itemsByLineId[$paymentLine->externalId]);
            } elseif ('' !== $key && LineOrigin::STANDARD === ($paymentLine->origin ?? LineOrigin::STANDARD)) {
                $quantity = [] !== ($itemsByProduct[$key] ?? []) ? $quantityOf(array_shift($itemsByProduct[$key])) : 0;
            }
            $changed = $changed || $quantity !== $paymentLine->quantity;
            if (0 !== strpos($key, 'shipping_')) {
                $goodsAmount += self::getDeliveredLineAmount($paymentLine, $quantity);
            }

            $line = new ConfirmPaymentRequestLine();
            $line->quantity = $quantity;
            if (null !== $paymentLine->externalId) {
                $line->externalId = $paymentLine->externalId;
            } elseif (null !== $paymentLine->productId) {
                $line->productId = $paymentLine->productId;
            } else {
                $line->product = new ConfirmPaymentRequestLineProduct();
                if ('' !== $key) {
                    $line->product->externalId = $key;
                } else {
                    $line->product->name = $paymentLine->productName;
                    $line->product->variant = $paymentLine->productVariant;
                }
            }
            $lines[] = $line;
        }

        // A Payment created before its fee lines had an externalId keeps them whole, as before, and a fee added afterwards cannot be charged.
        foreach ($feeLineIds as $feeLineId) {
            unset($itemsByLineId[$feeLineId]);
        }

        $added = [];
        foreach (array_merge(array_values($itemsByLineId), ...array_values($itemsByProduct)) as $item) {
            if (0 < $quantityOf($item)) {
                $added[] = $item->get_name();
            }
        }
        if ([] !== $added) {
            // translators: %s is replaced with the names of the products or shipping methods
            throw new Exception(esc_html(sprintf(__('the order has products the Voucherly payment does not have (%s)', 'voucherly'), implode(', ', $added))));
        }

        $discounts = $this->getDeliveredDiscounts($order, $payment, $goodsAmount);
        foreach ($discounts as $discount) {
            $changed = $changed || $discount->amount !== self::getPaymentDiscountAmount($payment, (string) $discount->promotion->externalId);
        }

        if (!$changed) {
            return null;
        }

        $request = new ConfirmPaymentRequest();
        $request->lines = $lines;
        if ([] !== $discounts) {
            $request->discounts = $discounts;
        }
        $request->refundMode = RefundMode::GATEWAY_OR_CREDIT;

        return $request;
    }

    // As Voucherly prices a line confirmed at a lower quantity: a discount on the whole line follows the quantity, rounded half away from zero.
    private static function getDeliveredLineAmount(PaymentLine $line, int $quantity): int
    {
        $ordered = (int) $line->quantity;
        if ($quantity === $ordered) {
            return (int) $line->finalAmount;
        }

        $lineDiscount = 0 < $ordered ? (int) round((int) $line->discountAmount * $quantity / $ordered) : 0;

        return ((int) $line->unitAmount - (int) $line->unitDiscountAmount) * $quantity - $lineDiscount;
    }

    private static function getPaymentDiscountAmount(Payment $payment, string $externalId): ?int
    {
        foreach ($payment->discounts ?? [] as $discount) {
            if (null !== $discount->externalId1 && 0 === strcasecmp($discount->externalId1, $externalId)) {
                return (int) $discount->amount;
            }
        }

        return null;
    }

    /**
     * Every coupon and negative fee the Payment was created with comes back with what WooCommerce takes off the order as it is now, 0 when it is no longer on the order, because Voucherly cannot price a coupon of the shop again; one added to the order since comes back with its name.
     * As at creation, what they take off is the goods of the Payment less the order's total, shared in proportion to their amounts on the order, so the confirmation charges what the order says; the shipping stays out, because the Payment keeps its shipping line whole.
     *
     * @return ConfirmPaymentRequestDiscount[]
     */
    private function getDeliveredDiscounts(WC_Order $order, Payment $payment, int $goodsAmount): array
    {
        $amounts = [];
        foreach ($payment->discounts ?? [] as $discount) {
            // A Payment created before the discounts had an externalId1 keeps them whole, and they must not come back as new discounts.
            if (null === $discount->externalId1) {
                return [];
            }
            $amounts[$discount->externalId1] = 0.0;
        }

        $promotions = [];
        foreach ($order->get_items('coupon') as $item) {
            $promotion = self::getCouponPromotion($item->get_code());
            $amounts[$promotion->externalId] = (float) $item->get_discount() + (float) $item->get_discount_tax();
            $promotions[$promotion->externalId] = $promotion;
        }
        foreach ($order->get_items('fee') as $item) {
            $feeAmount = (float) $item->get_total() + (float) $item->get_total_tax();
            if ($feeAmount < 0) {
                $promotion = self::getFeePromotion($item->get_name());
                $amounts[$promotion->externalId] = -$feeAmount;
                $promotions[$promotion->externalId] = $promotion;
            }
        }

        if ([] === $amounts) {
            return [];
        }

        $orderAmount = (int) round(((float) $order->get_total() - (float) $order->get_shipping_total() - (float) $order->get_shipping_tax()) * 100);
        $amountsTotal = array_sum($amounts);
        // A cent WooCommerce rounds otherwise than Voucherly may be left, and a negative difference cannot be a discount.
        $discountsAmount = 0.0 < $amountsTotal ? max($goodsAmount - $orderAmount, 0) : 0;
        $shares = self::splitInCents(array_map(static function (float $amount) use ($discountsAmount, $amountsTotal): float {
            return 0.0 < $amountsTotal ? $amount / $amountsTotal * $discountsAmount : 0.0;
        }, $amounts), $discountsAmount);

        $discounts = [];
        foreach ($shares as $id => $share) {
            $isNew = null === self::getPaymentDiscountAmount($payment, (string) $id);
            if ($isNew && 0 === $share) {
                continue;
            }

            // Voucherly ignores name and code of a discount the Payment already has.
            if ($isNew) {
                $promotion = $promotions[$id];
            } else {
                $promotion = new PaymentDiscountPromotion();
                $promotion->externalId = (string) $id;
            }

            $discount = new ConfirmPaymentRequestDiscount();
            $discount->amount = $share;
            $discount->promotion = $promotion;
            $discounts[] = $discount;
        }

        return $discounts;
    }

    // Refund, not void: void takes only a Requested Payment, while refund releases the uncaptured authorizations of a Paid one and gives back what is already captured, such as meal vouchers.
    private function cancelOrderPayment(WC_Order $order)
    {
        $paymentId = $order->get_transaction_id();

        try {
            $payment = $this->getVoucherlyClient()->payments->retrieve($paymentId);
            if (PaymentStatus::PAID !== $payment->status) {
                return;
            }

            $payment = $this->getVoucherlyClient()->payments->refund($paymentId);
            $error = null;
        } catch (Exception $e) {
            $error = $e->getMessage();
        }

        // Voucherly closes the Payment as Refunded even when the refund only released authorizations, so the note follows the refunded amount, not the status.
        if (null === $error && in_array($payment->status, [PaymentStatus::CANCELLED, PaymentStatus::REFUNDED], true)) {
            $refundedAmount = (int) ($payment->refundedAmount ?? 0);
            if (0 === $refundedAmount) {
                $order->add_order_note(__('Voucherly payment cancelled before the confirmation: nothing was charged.', 'voucherly'));
            } else {
                // translators: %s is replaced with the refunded amount
                $order->add_order_note(sprintf(__('Voucherly payment cancelled before the confirmation: %s already charged is refunded.', 'voucherly'), $this->formatAmount($refundedAmount)));
            }

            return;
        }

        $error = $error ?? 'Payment status '.$payment->status;
        $this->logError('Order id - '.$order->get_id().' - Could not cancel the payment: '.$error);
        // translators: %s is replaced with the error returned by Voucherly or with the status of the payment
        $order->add_order_note(sprintf(__('Voucherly could not cancel the payment: %s', 'voucherly'), $error));
    }

    private static function isPaidOrConfirmed(Payment $payment): bool
    {
        return in_array($payment->status, [PaymentStatus::PAID, PaymentStatus::CONFIRMED], true);
    }

    private function processApiKey($environment): bool
    {
        $optionKey = 'apiKey_'.$environment;

        $apiKey = $this->get_option($optionKey);
        $newApiKey = $this->get_post_data()['woocommerce_voucherly_'.$optionKey];

        if (!empty($newApiKey)) {
            $ok = $this->isApiKeyValid($newApiKey);
            if (!$ok) {
                return false;
            }
        }

        $this->update_option($optionKey, $newApiKey);

        // Should I delete user metadata?

        return true;
    }

    private function getUnreachableMessage(Exception $e): string
    {
        // translators: %s is replaced with the error returned by the Voucherly API or by the connection
        return sprintf(__('Voucherly did not respond. %s', 'voucherly'), $e->getMessage());
    }

    private function logError(string $message)
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => 'voucherly']);
        }
    }

    private function addInvalidApiKeyError($name)
    {
        // Settings are saved before the admin page starts its output, so the error goes through WooCommerce instead of being echoed.
        // translators: %s is replaced with form label (API key)
        WC_Admin_Settings::add_error(sprintf(__('The "%s" is invalid', 'voucherly'), $name));
    }

    private function getAndUpdatePaymentGateways()
    {
        $catalog = self::fetchCatalog($this->getVoucherlyClient(), null);
        $this->update_option('gateways', wp_json_encode(self::formatPaymentGateways($catalog->paymentGateways ?? [])));
        $this->update_option('gatewaysConfigurationId', (string) self::getPaymentGatewayConfigurationId($catalog));
        self::$storeGatewaySelections = [];
        // The cached lists of the stores may belong to another key or to a configuration changed since, so they are read again.
        update_option(self::GATEWAYS_GENERATION_OPTION, (string) time());
    }

    /**
     * The checkout without lines: every method of the configuration the store resolves to, with no limit by amount, and the credit and prepaid quota without their figures.
     * The checkout registers its rows from it, so a row left out for one cart can come back for another without reloading the page.
     *
     * @param null|CreatePaymentRequestStore|string $store
     */
    private static function fetchCatalog(VoucherlyClient $client, $store): PaymentCheckout
    {
        $request = new PaymentCheckoutRequest();
        if ($store instanceof CreatePaymentRequestStore) {
            $request->store = $store;
        } elseif (null !== $store) {
            $request->storeId = $store;
        }

        $catalog = $client->payments->checkout($request);
        Voucherly_Invoice_Fields::rememberAvailability($catalog->invoice);

        return $catalog;
    }

    private static function getPaymentGatewayConfigurationId(PaymentCheckout $checkout): ?string
    {
        $configurationId = $checkout->paymentGatewayConfigurationId ?? '';

        return '' === $configurationId ? null : $configurationId;
    }

    private static function formatPaymentGateways(array $paymentGateways): array
    {
        $gateways = [];

        foreach ($paymentGateways as $gateway) {
            // The fallback account is offered only by the component, after a system error.
            if (($gateway->isActive ?? true) && !($gateway->merchantConfiguration->isFallback ?? false)) {
                $formattedGateway['id'] = $gateway->id;
                $formattedGateway['name'] = $gateway->name;
                $formattedGateway['type'] = $gateway->type;
                $formattedGateway['src'] = $gateway->icon ?? $gateway->checkoutImage;
                // The checkout labels of a gateway without modalities, such as the credit, whose own image is internal.
                $formattedGateway['checkoutName'] = $gateway->checkoutName ?? null;
                $formattedGateway['checkoutImages'] = isset($gateway->checkoutImages) ? array_values(array_filter($gateway->checkoutImages, 'is_string')) : null;
                // The modalities the merchant switched on.
                $formattedGateway['methods'] = array_map(static function ($method) {
                    return [
                        'code' => $method->code ?? '',
                        'name' => $method->name ?? '',
                        'type' => $method->type ?? '',
                        'checkoutName' => $method->checkoutName ?? $method->name ?? '',
                        'checkoutImages' => array_values(array_filter($method->checkoutImages ?? [], 'is_string')),
                        'isExpress' => (bool) ($method->isExpress ?? false),
                    ];
                }, $gateway->methods ?? []);

                $gateways[] = $formattedGateway;
            }
        }

        return $gateways;
    }

    private function getCustomerPaymentMethods($customerId)
    {
        $voucherlyCustomerId = get_user_meta($customerId, $this->getVoucherlyCustomerUserMetaKey(), true);
        if (!isset($voucherlyCustomerId) || empty($voucherlyCustomerId)) {
            return [];
        }

        $key = $this->getCustomerPaymentMethodsCacheKey($voucherlyCustomerId);
        $customerPaymentMethods = get_transient($key);
        if (false === $customerPaymentMethods) {
            try {
                $params = new ListCustomerPaymentMethodParams();
                $params->length = 100;
                $customerPaymentMethods = $this->getVoucherlyClient()->paymentMethods->list($voucherlyCustomerId, $params)->items;
            } catch (Exception $e) {
                // The customer can still pay with a new method, so a failed lookup must not break the checkout; it is not cached, so the next page load tries again.
                $this->logError('Could not load the payment methods of customer '.$voucherlyCustomerId.': '.$e->getMessage());

                return [];
            }
            set_transient($key, $customerPaymentMethods, 60);
        }

        return $customerPaymentMethods;
    }

    private function customerPaymentMethodsToWoocommercePaymentTokens($customerId, $customerPaymentMethods)
    {
        $tokens = [];

        $index = 0;

        foreach ($customerPaymentMethods as $customerPaymentMethod) {
            $gatewayId = $this->getSavedCardGatewayId($customerPaymentMethod);
            if (isset($customerPaymentMethod->creditCard) && null !== $gatewayId) {
                $card = $customerPaymentMethod->creditCard;

                $token = new WC_Payment_Token_CC();
                $token->set_id($index);
                $token->set_token($customerPaymentMethod->id);
                $token->set_user_id($customerId);
                $token->set_gateway_id($gatewayId);
                $token->set_last4(substr($card->pan, -4));
                $token->set_expiry_year($card->expirationYear);
                $token->set_expiry_month($card->expirationMonth);
                $token->set_card_type($card->brand);

                $tokens[] = $token;
            }

            ++$index;
        }

        return $tokens;
    }

    // With the component rows a saved card belongs to the card row of its gateway, which pays it on the checkout session's Payment, as the hosted page does.
    private function getSavedCardGatewayId(PaymentMethod $customerPaymentMethod): ?string
    {
        $rows = is_checkout() && !is_checkout_pay_page() ? self::getComponentRows() : [];
        if ([] === $rows) {
            return $this->id;
        }

        foreach ([$customerPaymentMethod->paymentGatewayId.':cards', $customerPaymentMethod->paymentGatewayId] as $entry) {
            foreach ($rows as $row) {
                if (!$row->express && [$entry] === $row->allowed) {
                    return 'voucherly_'.$row->id;
                }
            }
        }

        return null;
    }

    private static function getPluginVersion()
    {
        return get_plugin_data(__DIR__.'/woocommerce-gateway-voucherly.php', false, false)['Version'];
    }

    /**
     * Helper methods to create payment request.
     */
    private function getPaymentRequest(?WC_Order $order, array $details = [])
    {
        $request = new CreatePaymentRequest();
        $request->mode = PaymentMode::PAYMENT;

        // Left unset, the Payment follows the auto-confirm of the Voucherly Dashboard.
        $confirmPayment = $this->get_option('confirmPayment');
        if ('' !== $confirmPayment) {
            $request->isAutoConfirm = self::CONFIRM_ON_PAYMENT === $confirmPayment;
        }

        $store = $this->getPaymentStore($order);
        if ($store instanceof CreatePaymentRequestStore) {
            $request->store = $store;
        } elseif (null !== $store) {
            $request->storeId = $store;
        }

        $company = $this->getPaymentCompany($order);
        if ($company instanceof CreatePaymentRequestCompany) {
            $request->company = $company;
        } elseif (null !== $company) {
            $request->companyId = $company;
        }

        $customerId = get_current_user_id();
        $voucherlyCustomerId = get_user_meta($customerId, $this->getVoucherlyCustomerUserMetaKey(), true);
        if (null === $order) {
            if (!empty($voucherlyCustomerId)) {
                $request->customerId = $voucherlyCustomerId;
            }

            return $this->completeCartPaymentRequest($request, $details);
        }

        if (isset($voucherlyCustomerId) && !empty($voucherlyCustomerId)) {
            $paymentTokenKey = 'wc-'.$this->id.'-payment-token';
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before calling process_payment().
            if (isset($_POST[$paymentTokenKey]) && 'new' !== $_POST[$paymentTokenKey]) {
                $paymentToken = sanitize_text_field(wp_unslash($_POST[$paymentTokenKey]));
                // phpcs:enable
                if (is_numeric($paymentToken)) {
                    $customerPaymentMethods = $this->getCustomerPaymentMethods($customerId);
                    if (count($customerPaymentMethods) > $paymentToken) {
                        $paymentToken = $customerPaymentMethods[$paymentToken]->id;
                    }
                }
                $request->customerPaymentMethodId = $paymentToken;
            }

            $request->customerId = $voucherlyCustomerId;
        }

        $this->setCreatePaymentDetails($request, $this->getOrderDetails($order));
        $this->setReturnUrls($request);

        $request->country = $order->get_billing_country();
        $request->language = explode('_', get_locale())[0];

        $request->metadata = [
            'orderId' => (string) $order->get_id(),
        ];

        [$request->lines, $request->discounts] = $this->getPaymentLinesAndDiscounts($order);

        return $request;
    }

    // The component's Payment exists before the order: the order joins it through its metadata once it is placed.
    private function completeCartPaymentRequest(CreatePaymentRequest $request, array $details): CreatePaymentRequest
    {
        $wcCustomer = WC()->customer;

        if ([] !== $details) {
            $this->setCreatePaymentDetails($request, $details);
        }

        $this->setReturnUrls($request);

        $request->country = $wcCustomer->get_billing_country() ?: WC()->countries->get_base_country();
        $request->language = explode('_', get_locale())[0];
        [$request->lines, $request->discounts] = $this->getPaymentLinesAndDiscounts(null);

        return $request;
    }

    private function setReturnUrls(CreatePaymentRequest $request)
    {
        $apiUrl = WC()->api_request_url('WC_Gateway_Voucherly');

        $redirectUrl = add_query_arg(['action' => 'redirect'], $apiUrl);
        $request->redirectOkUrl = $redirectUrl;
        $request->redirectKoUrl = $redirectUrl;
        $request->callbackUrl = add_query_arg(['action' => 'callback'], $apiUrl);
    }

    /**
     * @return array{0: PaymentLineRequest[], 1: PaymentDiscountRequest[]}
     */
    private function getPaymentLinesAndDiscounts(?WC_Order $order): array
    {
        // The order-pay page pays an order the cart knows nothing about, so an existing order is the source, and the cart only for the component's Payment, created before the order.
        $source = null === $order ? $this->getCartPaymentSource() : $this->getOrderPaymentSource($order);

        $lines = [];
        $productLines = [];

        $items = $source['products'];

        // WooCommerce rounds the tax of each line or only the subtotal (woocommerce_tax_round_at_subtotal), so each line carries its own subtotal, and with rounding at subtotal the cents go where the largest fractions are.
        $lineAmounts = self::splitInCents(
            array_map(static function (array $item): float {
                return $item['subtotal'] * 100;
            }, $items),
            (int) round(array_sum(array_column($items, 'subtotal')) * 100)
        );

        foreach ($items as $index => $item) {
            $product = $item['product'];

            $lineProduct = new PaymentLineRequestProduct();
            $lineProduct->externalId = (string) $item['productExternalId'];
            $lineProduct->name = $product ? $product->get_title() : $item['name'];
            $lineProduct->variant = $item['variant'];
            $lineProduct->image = (string) wp_get_attachment_image_url(get_post_thumbnail_id($item['productId']), 'full');

            $unitPrice = 0.0;
            if ($product) {
                $regularPrice = '' !== $product->get_regular_price() ? $product->get_regular_price() : $product->get_price();

                // The catalogue price includes tax as the line does, otherwise a shop with prices entered excluding tax sends a negative discount, which Voucherly refuses.
                $unitPrice = $product->is_taxable() ? wc_get_price_including_tax($product, ['price' => $regularPrice]) : $regularPrice;
            }

            $line = new PaymentLineRequest();
            if (null !== $item['lineId']) {
                $line->externalId = $item['lineId'];
            }
            $line->quantity = $item['quantity'];
            // The discount is on the whole line, so a line total the quantity does not divide is charged to the cent; Voucherly prorates it when a confirmation lowers the quantity.
            // Voucherly refuses a negative discount, so a price above the catalogue one is charged as it is.
            $line->unitAmount = max((int) round((float) $unitPrice * 100), (int) ceil($lineAmounts[$index] / max($line->quantity, 1)));
            $line->discountAmount = $line->unitAmount * $line->quantity - $lineAmounts[$index];

            $lineProduct->lineType = $this->isFoodProduct($item['productId']) ? LineType::FOOD : LineType::NON_FOOD;

            $lineProduct->taxRate = $this->calculateTaxRate($item['tax'], $item['net']);

            $line->product = $lineProduct;

            // Anything but a PaymentLineRequest returned by the filter is ignored, so a faulty extension cannot break the payment.
            $filteredLine = apply_filters('voucherly_payment_line', $line, $item['item'], $order);
            $line = $filteredLine instanceof PaymentLineRequest ? $filteredLine : $line;
            $lines[] = $line;
            $productLines[] = $line;
        }

        foreach ($source['shipping'] as $shippingItem) {
            $shippingProduct = new PaymentLineRequestProduct();
            $shippingProduct->externalId = 'shipping_'.$shippingItem['rateId'];
            $shippingProduct->name = $shippingItem['name'];
            $shippingProduct->lineType = 'yes' === $this->get_option('shippingAsFood') ? LineType::FOOD : LineType::SHIPPING;
            $shippingProduct->taxRate = $this->calculateTaxRate($shippingItem['tax'], $shippingItem['net']);

            $shipping = new PaymentLineRequest();
            $shipping->unitAmount = round(($shippingItem['tax'] + $shippingItem['net']) * 100);
            $shipping->quantity = 1;
            $shipping->product = $shippingProduct;

            $lines[] = $shipping;
        }

        // A negative fee is a discount, so it goes among the coupons.
        $discountSources = [];
        foreach ($source['fees'] as $fee) {
            $feeAmount = $fee['net'] + $fee['tax'];
            if ($feeAmount < 0) {
                $discountSources[] = ['promotion' => self::getFeePromotion($fee['name']), 'amount' => -$feeAmount];

                continue;
            }
            if (0.0 === $feeAmount) {
                continue;
            }

            $feeProduct = new PaymentLineRequestProduct();
            $feeProduct->name = $fee['name'];
            $feeProduct->lineType = LineType::ADDITIONAL_CHARGE;
            $feeProduct->taxRate = $this->calculateTaxRate($fee['tax'], $fee['net']);

            $feeLine = new PaymentLineRequest();
            $feeLine->externalId = self::getFeeLineId($fee['name']);
            $feeLine->unitAmount = (int) round($feeAmount * 100);
            $feeLine->quantity = 1;
            $feeLine->product = $feeProduct;

            $lines[] = $feeLine;
        }

        // The Payment adds up to the total to the cent, so the customer pays what the order says.
        $total = (int) round($source['total'] * 100);
        $linesAmount = 0;
        foreach ($lines as $line) {
            $linesAmount += (int) $line->unitAmount * (int) $line->quantity - (int) ($line->discountAmount ?? 0);
        }

        foreach ($source['coupons'] as $code => $amount) {
            if ($amount > 0) {
                $discountSources[] = ['promotion' => self::getCouponPromotion((string) $code), 'amount' => $amount];
            }
        }

        // The discounts take what WooCommerce takes off, shared in proportion to their amounts, because each one is rounded on its own.
        $discountsAmount = [] === $discountSources ? 0 : max($linesAmount - $total, 0);
        $sourcesValue = array_sum(array_column($discountSources, 'amount'));
        $shares = self::splitInCents(array_map(static function (array $source) use ($discountsAmount, $sourcesValue): float {
            return $source['amount'] / $sourcesValue * $discountsAmount;
        }, $discountSources), $discountsAmount);

        $discounts = [];
        foreach ($discountSources as $index => $source) {
            if ($shares[$index] > 0) {
                $discount = new PaymentDiscountRequest();
                $discount->amount = $shares[$index];
                $discount->promotion = $source['promotion'];

                $discounts[] = $discount;
            }
        }

        // What the discounts cannot take goes on the last products, as the Mollie module for PrestaShop does.
        $residual = $linesAmount - $discountsAmount - $total;
        for ($i = count($productLines) - 1; $i >= 0 && 0 !== $residual; --$i) {
            $line = $productLines[$i];
            $lineDiscount = (int) ($line->discountAmount ?? 0);
            $taken = min($residual, (int) $line->unitAmount * (int) $line->quantity - $lineDiscount);
            $line->discountAmount = $lineDiscount + $taken;
            if ($line->discountAmount < 0) {
                $raise = (int) ceil(-$line->discountAmount / max((int) $line->quantity, 1));
                $line->unitAmount += $raise;
                $line->discountAmount += $raise * $line->quantity;
            }
            $residual -= $taken;
        }

        return [$lines, $discounts];
    }

    private function getCartPaymentSource(): array
    {
        $products = [];
        foreach (WC()->cart->get_cart() as $key => $item) {
            $product = $item['data'];
            $products[] = [
                'item' => $item,
                'product' => $product,
                'productId' => (int) $item['product_id'],
                'productExternalId' => $product->get_id(),
                'lineId' => (string) $key,
                'name' => $product->get_title(),
                'variant' => wc_get_formatted_cart_item_data($item, true),
                'quantity' => (int) $item['quantity'],
                'subtotal' => (float) $item['line_subtotal'] + (float) $item['line_subtotal_tax'],
                'net' => (float) $item['line_total'],
                'tax' => (float) $item['line_tax'],
            ];
        }

        $shipping = [];
        $chosenMethods = WC()->session->get('chosen_shipping_methods');
        foreach (WC()->shipping()->get_packages() as $packageKey => $package) {
            $rateId = $chosenMethods[$packageKey] ?? '';
            if ('' === $rateId || !isset($package['rates'][$rateId])) {
                continue;
            }

            $rate = $package['rates'][$rateId];
            $shipping[] = [
                'rateId' => $rate->get_id(),
                'name' => $rate->get_label(),
                'net' => (float) $rate->get_cost(),
                'tax' => (float) $rate->get_shipping_tax(),
            ];
        }

        $fees = [];
        foreach (WC()->cart->get_fees() as $fee) {
            $fees[] = ['name' => (string) $fee->name, 'net' => (float) $fee->total, 'tax' => (float) $fee->tax];
        }

        $coupons = [];
        foreach (WC()->cart->get_applied_coupons() as $code) {
            $coupons[$code] = (float) WC()->cart->get_coupon_discount_amount($code, false);
        }

        return [
            'products' => $products,
            'shipping' => $shipping,
            'fees' => $fees,
            'coupons' => $coupons,
            'total' => (float) WC()->cart->get_total('edit'),
        ];
    }

    // An order placed at checkout keeps the cart item key on its lines; one created in the admin has none, and the confirmation pairs its lines by product.
    private function getOrderPaymentSource(WC_Order $order): array
    {
        $products = [];
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $lineId = (string) $item->get_meta(self::LINE_ID_META);
            $variant = [];
            foreach ($item->get_formatted_meta_data() as $meta) {
                $variant[] = $meta->display_key.': '.trim(wp_strip_all_tags($meta->display_value));
            }

            $products[] = [
                'item' => $item,
                'product' => $product ?: null,
                'productId' => $item->get_product_id(),
                'productExternalId' => $item->get_variation_id() ?: $item->get_product_id(),
                'lineId' => '' !== $lineId ? $lineId : null,
                'name' => $item->get_name(),
                'variant' => implode("\n", $variant),
                'quantity' => (int) $item->get_quantity(),
                'subtotal' => (float) $item->get_subtotal() + (float) $item->get_subtotal_tax(),
                'net' => (float) $item->get_total(),
                'tax' => (float) $item->get_total_tax(),
            ];
        }

        $shipping = [];
        foreach ($order->get_items('shipping') as $item) {
            $shipping[] = [
                'rateId' => $item->get_instance_id() ? $item->get_method_id().':'.$item->get_instance_id() : $item->get_method_id(),
                'name' => $item->get_name(),
                'net' => (float) $item->get_total(),
                'tax' => (float) $item->get_total_tax(),
            ];
        }

        $fees = [];
        foreach ($order->get_items('fee') as $item) {
            $fees[] = ['name' => $item->get_name(), 'net' => (float) $item->get_total(), 'tax' => (float) $item->get_total_tax()];
        }

        $coupons = [];
        foreach ($order->get_items('coupon') as $item) {
            $coupons[$item->get_code()] = (float) $item->get_discount() + (float) $item->get_discount_tax();
        }

        return [
            'products' => $products,
            'shipping' => $shipping,
            'fees' => $fees,
            'coupons' => $coupons,
            'total' => (float) $order->get_total(),
        ];
    }

    // WooCommerce keys the cart fees by their sanitized name and refuses two with the same one, and the order keeps only the name.
    private static function getFeeLineId(string $name): string
    {
        return mb_substr('fee_'.sanitize_title($name), 0, 100);
    }

    private static function getFeePromotion(string $name): PaymentDiscountPromotion
    {
        $promotion = new PaymentDiscountPromotion();
        $promotion->externalId = self::getFeeLineId($name);
        $promotion->name = mb_substr($name, 0, 100);

        return $promotion;
    }

    // Creation and confirmation describe a coupon alike, so one added in the admin shows on the Payment as one of the checkout.
    private static function getCouponPromotion(string $code): PaymentDiscountPromotion
    {
        $coupon = new WC_Coupon($code);
        $promotion = new PaymentDiscountPromotion();
        $promotion->externalId = mb_substr('coupon_'.wc_format_coupon_code($code), 0, 100);
        // The Checkout shows the code next to the name, so the name is the description, or a label rather than the code twice.
        $promotion->name = mb_substr('' !== trim($coupon->get_description()) ? $coupon->get_description() : __('Discount code', 'voucherly'), 0, 100);
        $promotion->code = mb_substr(wc_format_coupon_code($code), 0, 100);

        return $promotion;
    }

    /**
     * @param array<int|string, float> $amounts
     *
     * @return array<int|string, int>
     */
    private static function splitInCents(array $amounts, int $total): array
    {
        // Largest remainder: each amount is cut to the cent and the cents left go to the largest fractions, so the parts add up to the total.
        $cents = [];
        $fractions = [];
        foreach ($amounts as $key => $amount) {
            // Rounded first, so that the 802.99999 of 8.03 * 100 stays 803.
            $exact = round($amount, 4);
            $cents[$key] = (int) floor($exact);
            $fractions[$key] = $exact - $cents[$key];
        }

        arsort($fractions);
        $left = $total - array_sum($cents);
        foreach (array_keys($fractions) as $key) {
            if ($left <= 0) {
                break;
            }
            ++$cents[$key];
            --$left;
        }

        return $cents;
    }

    private function calculateTaxRate(float $taxAmount, float $netAmount)
    {
        // I don't need to test the type. NetAmount is probably 0.0
        if (0.0 === $netAmount || 0.0 === $taxAmount) {
            return 0.0;
        }

        return round($taxAmount / $netAmount * 100, 2);
    }

    private function getVoucherlyCustomerUserMetaKey(): string
    {
        return 'voucherly_customer_'.('yes' === $this->get_option('sandbox') ? 'sand' : 'live');
    }

    private function isFoodProduct(int $productId): bool
    {
        // A variation has no categories of its own, so they are read from the parent product.
        $categoryIds = wc_get_product_term_ids($productId, 'product_cat');

        // The options hold strings and the term ids are integers.
        $nonFoodCategoryIds = array_map('intval', (array) $this->get_option('nonFoodCategories', []));
        if (!empty(array_intersect($nonFoodCategoryIds, $categoryIds))) {
            return false;
        }

        $foodCategoryId = (int) $this->get_option('foodCategory');

        return 0 === $foodCategoryId || in_array($foodCategoryId, $categoryIds, true);
    }

    private function getCustomerPaymentMethodsCacheKey(string $voucherlyCustomerId): string
    {
        return 'voucherly_payment_methods:'.$voucherlyCustomerId;
    }

    private function lockOrder($orderId): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->getOrderLockName($orderId), 10));

        // Only a timeout means another request holds the lock; databases without GET_LOCK keep the previous unlocked behaviour instead of rejecting every callback.
        return '0' !== $acquired;
    }

    private function unlockOrder($orderId)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->getOrderLockName($orderId)));
    }

    private function getOrderLockName($orderId): string
    {
        global $wpdb;

        // MySQL named locks are shared by every database on the server and limited to 64 characters.
        return 'voucherly_order_'.md5(DB_NAME.$wpdb->prefix.$orderId);
    }
}
