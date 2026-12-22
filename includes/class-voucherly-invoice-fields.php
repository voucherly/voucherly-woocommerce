<?php

defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields;
use Automattic\WooCommerce\Blocks\Package;
use VoucherlyApi\Enum\InvoiceAvailability;
use VoucherlyApi\Enum\InvoiceMissingData;
use VoucherlyApi\Exception\ApiException;
use VoucherlyApi\Model\PaymentGatewayListInvoice;

// The invoice request and the invoice data, collected among the shop's own billing details and sent to Voucherly, which issues the invoice, or the receipt when none is asked.
final class Voucherly_Invoice_Fields
{
    public const PERSON = 'person';

    public const COMPANY = 'company';

    // Blocks keeps them as additional contact fields; the classic checkout saves its own fields under the same meta, so the order reads them one way.
    // An order keeps the document only when the customer asked for the invoice.
    private const INVOICE = 'voucherly/invoice';

    private const DOCUMENT = 'voucherly/document';

    private const TAX_CODE = 'voucherly/tax_code';

    private const VAT_NUMBER = 'voucherly/vat_number';

    private const SDI = 'voucherly/sdi';

    private const PEC = 'voucherly/pec';

    // field id => [key of the details sent to Voucherly, document it belongs to, length Voucherly accepts]
    private const DATA_FIELDS = [
        self::TAX_CODE => ['tax_code', self::PERSON, 16],
        self::VAT_NUMBER => ['vat_number', self::COMPANY, 28],
        self::SDI => ['sdi', self::COMPANY, 7],
        self::PEC => ['pec', self::COMPANY, 256],
    ];

    // Voucherly tells the availability with the payment gateways, so every read of them keeps it per environment, as [environment => [availability, time read]].
    private const AVAILABILITY_OPTION = 'voucherly_invoice_availability';

    // As long as the lists of the stores are cached: a merchant who turns the invoice on sees the fields within this time.
    private const AVAILABILITY_TTL = 15 * MINUTE_IN_SECONDS;

    public static function register()
    {
        add_action('woocommerce_init', [self::class, 'registerBlocksFields']);
        add_filter('woocommerce_get_default_value_for_'.self::DOCUMENT, [self::class, 'getDefaultDocument'], 10, 3);
        add_action('woocommerce_store_api_checkout_update_order_from_request', [self::class, 'clearUnusedBlocksFields'], 20, 2);

        add_filter('woocommerce_checkout_fields', [self::class, 'addClassicFields']);
        add_filter('woocommerce_checkout_get_value', [self::class, 'getClassicValue'], 10, 2);
        add_action('woocommerce_after_checkout_validation', [self::class, 'validateClassicFields'], 10, 2);
        add_action('woocommerce_checkout_create_order', [self::class, 'saveClassicFields'], 10, 2);
        add_action('wp_enqueue_scripts', [self::class, 'addClassicScript'], 20);

        add_filter('option_woocommerce_checkout_company_field', [self::class, 'showCompanyField']);

        // WooCommerce shows the additional fields only on orders of the Store API, so the orders of the classic checkout show them here.
        add_action('woocommerce_admin_order_data_after_billing_address', [self::class, 'renderAdminFields']);
        add_action('woocommerce_order_details_after_customer_details', [self::class, 'renderOrderDetailsFields']);
        add_action('woocommerce_email_customer_details', [self::class, 'renderEmailFields'], 30, 3);
    }

    public static function renderAdminFields($order)
    {
        foreach (self::getClassicOrderDisplay($order) as $label => $value) {
            echo '<p><strong>'.esc_html($label).':</strong> '.esc_html($value).'</p>';
        }
    }

    public static function renderOrderDetailsFields($order)
    {
        $display = self::getClassicOrderDisplay($order);
        if ([] === $display) {
            return;
        }

        echo '<section class="voucherly-invoice-details"><h2 class="woocommerce-column__title">'.esc_html__('Invoice', 'voucherly').'</h2>';
        foreach ($display as $label => $value) {
            echo '<p><strong>'.esc_html($label).':</strong> '.esc_html($value).'</p>';
        }
        echo '</section>';
    }

    public static function renderEmailFields($order, $sentToAdmin = false, $plainText = false)
    {
        $display = self::getClassicOrderDisplay($order);
        if ([] === $display) {
            return;
        }

        if ($plainText) {
            echo "\n".esc_html(wc_strtoupper(__('Invoice', 'voucherly')))."\n\n";
            foreach ($display as $label => $value) {
                echo esc_html($label).': '.esc_html($value)."\n";
            }

            return;
        }

        echo '<h2>'.esc_html__('Invoice', 'voucherly').'</h2><ul style="margin-bottom: 40px;">';
        foreach ($display as $label => $value) {
            echo '<li><strong>'.esc_html($label).'</strong>: '.esc_html($value).'</li>';
        }
        echo '</ul>';
    }

    public static function isShown(): bool
    {
        return InvoiceAvailability::UNAVAILABLE !== self::getAvailability();
    }

    public static function getAvailability(): string
    {
        $environment = self::getEnvironment();
        $kept = self::getKeptAvailability($environment);
        if (null === $kept || $kept['read'] < time() - self::AVAILABILITY_TTL) {
            // Kept as read now before asking, so a Voucherly that does not answer is asked again only after the same time.
            self::keepAvailability($environment, null !== $kept ? $kept['availability'] : InvoiceAvailability::UNAVAILABLE);
            if (class_exists('voucherly')) {
                voucherly::refreshInvoiceAvailability();
            }
            $kept = self::getKeptAvailability($environment);
        }

        return null !== $kept ? $kept['availability'] : InvoiceAvailability::UNAVAILABLE;
    }

    public static function rememberAvailability(?PaymentGatewayListInvoice $invoice)
    {
        if (null !== $invoice && null !== $invoice->availability) {
            self::keepAvailability(self::getEnvironment(), $invoice->availability);
        }
    }

    // The message that stops the order while the invoice lacks data, null when nothing is missing.
    public static function getMissingMessage(array $missing): ?string
    {
        $labels = [
            InvoiceMissingData::NAME => __('the company name, or the first and last name', 'voucherly'),
            InvoiceMissingData::TAX_ID => __('the VAT number or the tax code', 'voucherly'),
            InvoiceMissingData::ADDRESS => __('address, postcode, city and province', 'voucherly'),
            InvoiceMissingData::EMAIL => __('the email address', 'voucherly'),
            InvoiceMissingData::SDI => __('a valid SDI code', 'voucherly'),
            InvoiceMissingData::PEC => __('a valid PEC address', 'voucherly'),
        ];

        $items = [];
        foreach ($missing as $item) {
            $items[] = $labels[$item] ?? __('the billing details', 'voucherly');
        }

        if ([] === $items) {
            return null;
        }

        // translators: %s is the list of the billing details the invoice lacks
        return sprintf(__('To get the invoice, add to the billing details %s.', 'voucherly'), implode(', ', array_unique($items)));
    }

    // The customer's message for a refusal of Voucherly due to the invoice data, null for any other refusal.
    public static function getApiErrorMessage(ApiException $e): ?string
    {
        if ('INVOICE_DATA_REQUIRED' === $e->getErrorCode()) {
            $missing = $e->getExtensions()['missing'] ?? [];

            return self::getMissingMessage(is_array($missing) ? $missing : []) ?? __('Check the billing details to get the invoice.', 'voucherly');
        }

        // Voucherly checks the invoice data when the billing details ask for the invoice, and names the first field to fix, such as BillingDetails.Address.PostalCode.
        $parameter = (string) $e->getParameter();
        if ('VALIDATION_ERROR' !== $e->getErrorCode() || 0 !== stripos($parameter, 'BillingDetails')) {
            return null;
        }

        switch (strtolower((string) substr($parameter, (int) strrpos($parameter, '.') + 1))) {
            case 'taxcode':
                return __('The tax code is not valid.', 'voucherly');

            case 'vatnumber':
                return __('The VAT number is not valid.', 'voucherly');

            case 'sdi':
                return __('The SDI code has 7 letters and digits.', 'voucherly');

            case 'pec':
                return __('The PEC address is not valid.', 'voucherly');

            case 'email':
                return __('Enter a valid email address in the billing details to get the invoice.', 'voucherly');

            case 'company':
            case 'firstname':
            case 'lastname':
                return __('Check the name or the company name in the billing details to get the invoice.', 'voucherly');

            case 'postalcode':
                return __('An Italian postcode has 5 digits.', 'voucherly');

            case 'province':
                return __('Choose the province in the billing details.', 'voucherly');

            default:
                return __('Enter address, postcode, city and province in the billing details to get the invoice.', 'voucherly');
        }
    }

    // The invoice data of the order as the billing details sent to Voucherly carry them: none without an invoice, otherwise only those of its document.
    public static function getOrderValues(WC_Order $order): array
    {
        $fields = self::getCheckoutFields();
        if (null === $fields) {
            return [];
        }

        $document = self::getOrderDocument($fields, $order);
        $values = [];
        foreach (self::DATA_FIELDS as $id => [$key, $fieldDocument, $length]) {
            $value = self::normalize($id, (string) $fields->get_field_from_object($id, $order, 'other'));
            if ($fieldDocument === $document && '' !== $value) {
                $values[$key] = mb_substr($value, 0, $length);
            }
        }

        return $values;
    }

    public static function registerBlocksFields()
    {
        if (!function_exists('woocommerce_register_additional_checkout_field') || !self::isShown()) {
            return;
        }

        if (!self::isInvoiceAlwaysIssued()) {
            woocommerce_register_additional_checkout_field([
                'id' => self::INVOICE,
                'label' => __('I want an invoice', 'voucherly'),
                // A box left unticked is already the receipt, so it needs no "(optional)".
                'optionalLabel' => __('I want an invoice', 'voucherly'),
                'location' => 'contact',
                'type' => 'checkbox',
            ]);
        }

        woocommerce_register_additional_checkout_field([
            'id' => self::DOCUMENT,
            'label' => __('Invoice to', 'voucherly'),
            'location' => 'contact',
            'type' => 'select',
            'required' => self::isInvoiceAlwaysIssued() ? true : self::shownRule(null),
            'hidden' => self::isInvoiceAlwaysIssued() ? false : self::hiddenRule(null),
            'options' => array_map(static function (string $value, string $label): array {
                return ['value' => $value, 'label' => $label];
            }, array_keys(self::getDocumentLabels()), self::getDocumentLabels()),
        ]);

        foreach (self::DATA_FIELDS as $id => [, $document]) {
            $required = self::TAX_CODE === $id || self::VAT_NUMBER === $id;
            woocommerce_register_additional_checkout_field([
                'id' => $id,
                'label' => self::getLabel($id),
                'location' => 'contact',
                'type' => 'text',
                'required' => $required ? self::shownRule($document) : false,
                'hidden' => self::hiddenRule($document),
                'sanitize_callback' => static function ($value) use ($id): string {
                    return self::normalize($id, (string) $value);
                },
            ]);
        }
    }

    // A customer who never chose is a private person; a placed order has a document only when the invoice was asked, so it gets no default.
    public static function getDefaultDocument($value, $group = null, $object = null)
    {
        $isPlacedOrder = $object instanceof WC_Order && !$object->has_status('checkout-draft');

        return null !== $value || $isPlacedOrder ? $value : self::PERSON;
    }

    // Blocks keeps what the customer typed in a field the invoice request later hid, so the order would show a tax code nobody asked an invoice for.
    // Only when the order is placed: Blocks also saves the form on the order while the customer fills it in, and reads it back from there.
    public static function clearUnusedBlocksFields(WC_Order $order, $request = null)
    {
        $fields = self::getCheckoutFields();
        if (null === $fields || !self::isShown() || !$request instanceof WP_REST_Request || 'POST' !== $request->get_method()) {
            return;
        }

        $document = self::isInvoiceAlwaysIssued() || $fields->get_field_from_object(self::INVOICE, $order, 'other') ? self::getValidDocument((string) $order->get_meta('_wc_other/'.self::DOCUMENT)) : null;
        $fields->persist_field_for_order(self::DOCUMENT, $document ?? '', $order, 'other', false);
        foreach (self::DATA_FIELDS as $id => [, $fieldDocument]) {
            if ($fieldDocument !== $document) {
                $fields->persist_field_for_order($id, '', $order, 'other', false);
            }
        }
    }

    public static function addClassicFields(array $fields): array
    {
        if (!self::isShown() || null === self::getCheckoutFields()) {
            return $fields;
        }

        // On the page every field that can be needed shows as required; on submit only those of the posted request are.
        $posted = self::getPostedRequest();
        $priority = 200;
        if (!self::isInvoiceAlwaysIssued()) {
            $fields['billing'][self::getClassicKey(self::INVOICE)] = [
                'type' => 'checkbox',
                'label' => __('I want an invoice', 'voucherly'),
                'class' => ['form-row-wide', 'voucherly-invoice-request'],
                'priority' => $priority,
            ];
        }

        $priority += 10;
        $fields['billing'][self::getClassicKey(self::DOCUMENT)] = [
            'type' => 'select',
            'label' => __('Invoice to', 'voucherly'),
            'options' => self::getDocumentLabels(),
            'required' => null === $posted || null !== $posted['document'],
            'class' => ['form-row-wide', 'voucherly-invoice-document'],
            'priority' => $priority,
        ];

        foreach (self::DATA_FIELDS as $id => [, $fieldDocument]) {
            $isTaxId = self::TAX_CODE === $id || self::VAT_NUMBER === $id;
            $priority += 10;
            $fields['billing'][self::getClassicKey($id)] = [
                'type' => self::PEC === $id ? 'email' : 'text',
                'label' => self::getLabel($id),
                'required' => $isTaxId && (null === $posted || $fieldDocument === $posted['document']),
                'class' => [self::SDI === $id ? 'form-row-first' : (self::PEC === $id ? 'form-row-last' : 'form-row-wide'), 'voucherly-invoice-field'],
                'custom_attributes' => ['data-voucherly-document' => $fieldDocument],
                'priority' => $priority,
            ];
        }

        return $fields;
    }

    public static function getClassicValue($value, $input)
    {
        if (null !== $value || !is_string($input) || 0 !== strpos($input, 'voucherly_')) {
            return $value;
        }

        $id = 'voucherly/'.substr($input, strlen('voucherly_'));
        $fields = self::getCheckoutFields();
        if (null === $fields || (self::INVOICE !== $id && self::DOCUMENT !== $id && !isset(self::DATA_FIELDS[$id])) || null === WC()->customer) {
            return $value;
        }

        if (self::INVOICE === $id) {
            return '1' === WC()->customer->get_meta('_wc_other/'.self::INVOICE) ? 1 : 0;
        }

        // The document's default comes from the woocommerce_get_default_value_for_ filter.
        $stored = (string) $fields->get_field_from_object($id, WC()->customer, 'other');

        return '' === $stored ? $value : $stored;
    }

    public static function validateClassicFields(array $data, WP_Error $errors)
    {
        $documentKey = self::getClassicKey(self::DOCUMENT);
        if (!self::isShown() || !array_key_exists($documentKey, $data) || !self::isInvoiceRequested($data)) {
            return;
        }

        // An empty choice already fails WooCommerce's own check of required fields.
        if ('' !== (string) $data[$documentKey] && null === self::getValidDocument((string) $data[$documentKey])) {
            $errors->add('validation', __('Choose whether the invoice is to a private person or to a business.', 'voucherly'), ['id' => $documentKey]);
        }
    }

    public static function saveClassicFields(WC_Order $order, array $data)
    {
        $fields = self::getCheckoutFields();
        $documentKey = self::getClassicKey(self::DOCUMENT);
        if (null === $fields || !self::isShown() || !array_key_exists($documentKey, $data)) {
            return;
        }

        $requested = self::isInvoiceRequested($data);
        $chosen = self::getValidDocument((string) $data[$documentKey]);
        $document = $requested ? $chosen : null;
        $values = [self::DOCUMENT => $document ?? ''];
        foreach (self::DATA_FIELDS as $id => [, $fieldDocument]) {
            $values[$id] = $fieldDocument === $document ? self::normalize($id, (string) ($data[self::getClassicKey($id)] ?? '')) : '';
        }

        foreach ($values as $id => $value) {
            $fields->persist_field_for_order($id, $value, $order, 'other', false);
        }

        // WooCommerce saved the customer before the order is created, so what the next checkout fills in is saved here, the choice of document included.
        if (!$order->get_customer_id()) {
            return;
        }

        $customer = new WC_Customer($order->get_customer_id());
        if (!self::isInvoiceAlwaysIssued()) {
            $fields->persist_field_for_customer(self::INVOICE, $requested ? '1' : '', $customer, 'other');
        }
        if (null !== $chosen) {
            $fields->persist_field_for_customer(self::DOCUMENT, $chosen, $customer, 'other');
        }
        if ($requested) {
            foreach (self::DATA_FIELDS as $id => $field) {
                $fields->persist_field_for_customer($id, $values[$id], $customer, 'other');
            }
        }
        $customer->save();
    }

    public static function addClassicScript()
    {
        if (!function_exists('is_checkout') || !is_checkout() || has_block('woocommerce/checkout') || !self::isShown() || !wp_script_is('wc-checkout', 'enqueued')) {
            return;
        }

        wp_add_inline_script(
            'wc-checkout',
            'jQuery(function ($) {'
            .'var $request = $("#'.esc_js(self::getClassicKey(self::INVOICE)).'");'
            .'function voucherlyShowInvoiceFields() {'
            .'var requested = !$request.length || $request.is(":checked");'
            .'var chosen = requested ? $("#'.esc_js(self::getClassicKey(self::DOCUMENT)).'").val() : null;'
            .'$(".voucherly-invoice-document").toggle(requested);'
            .'$(".voucherly-invoice-field").each(function () {'
            .'var $row = $(this);'
            .'$row.toggle($row.find("[data-voucherly-document]").data("voucherly-document") === chosen);'
            .'});'
            .'}'
            .'$(document.body).on("change", "#'.esc_js(self::getClassicKey(self::INVOICE)).', #'.esc_js(self::getClassicKey(self::DOCUMENT)).'", voucherlyShowInvoiceFields);'
            .'voucherlyShowInvoiceFields();'
            .'});'
        );
    }

    // A business needs its company name on the invoice, so a shop that hides the company field shows it while invoices can be asked.
    public static function showCompanyField($value)
    {
        return 'hidden' === $value && self::isShown() ? 'optional' : $value;
    }

    /**
     * @param mixed $order
     *
     * @return array<string, string> label => value
     */
    private static function getClassicOrderDisplay($order): array
    {
        $fields = self::getCheckoutFields();
        if (!$order instanceof WC_Order || null === $fields || 'store-api' === $order->get_created_via()) {
            return [];
        }

        $document = self::getOrderDocument($fields, $order);
        if (null === $document) {
            return [];
        }

        $display = [__('Invoice to', 'voucherly') => self::getDocumentLabels()[$document]];
        foreach (self::DATA_FIELDS as $id => [, $fieldDocument]) {
            $value = (string) $fields->get_field_from_object($id, $order, 'other');
            if ($fieldDocument === $document && '' !== $value) {
                $display[self::getLabel($id)] = $value;
            }
        }

        return $display;
    }

    private static function getOrderDocument(CheckoutFields $fields, WC_Order $order): ?string
    {
        return self::getValidDocument((string) $fields->get_field_from_object(self::DOCUMENT, $order, 'other'));
    }

    private static function getValidDocument(string $document): ?string
    {
        return isset(self::getDocumentLabels()[$document]) ? $document : null;
    }

    private static function isInvoiceAlwaysIssued(): bool
    {
        return InvoiceAvailability::REQUIRED === self::getAvailability();
    }

    private static function isInvoiceRequested(array $data): bool
    {
        return self::isInvoiceAlwaysIssued() || !empty($data[self::getClassicKey(self::INVOICE)]);
    }

    /**
     * @return null|array{document: ?string} null outside the processing of a posted checkout
     */
    private static function getPostedRequest(): ?array
    {
        if (!did_action('woocommerce_before_checkout_process')) {
            return null;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies the checkout nonce before it validates the posted fields.
        $data = [
            self::getClassicKey(self::INVOICE) => isset($_POST[self::getClassicKey(self::INVOICE)]),
        ];
        $document = isset($_POST[self::getClassicKey(self::DOCUMENT)]) ? sanitize_text_field(wp_unslash($_POST[self::getClassicKey(self::DOCUMENT)])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        return ['document' => self::isInvoiceRequested($data) ? (self::getValidDocument($document) ?? '') : null];
    }

    private static function getDocumentLabels(): array
    {
        return [
            self::PERSON => __('Private person', 'voucherly'),
            self::COMPANY => __('Business', 'voucherly'),
        ];
    }

    private static function getLabel(string $id): string
    {
        switch ($id) {
            case self::TAX_CODE:
                return __('Tax code (codice fiscale)', 'voucherly');

            case self::VAT_NUMBER:
                return __('VAT number (partita IVA)', 'voucherly');

            case self::SDI:
                return __('SDI code', 'voucherly');

            default:
                return __('PEC', 'voucherly');
        }
    }

    // The schema the additional fields match when a field of that document, or with null the choice of document, shows.
    private static function shownRule(?string $document): array
    {
        $required = [];
        $properties = [];
        if (!self::isInvoiceAlwaysIssued()) {
            $required[] = self::INVOICE;
            $properties[self::INVOICE] = ['const' => true];
        }
        if (null !== $document) {
            $required[] = self::DOCUMENT;
            $properties[self::DOCUMENT] = ['const' => $document];
        }

        return self::additionalFieldsRule(['required' => $required, 'properties' => $properties]);
    }

    private static function hiddenRule(?string $document): array
    {
        return self::additionalFieldsRule(['not' => self::shownRule($document)['customer']['properties']['additional_fields']]);
    }

    private static function additionalFieldsRule(array $schema): array
    {
        return ['customer' => ['properties' => ['additional_fields' => $schema]]];
    }

    private static function normalize(string $id, string $value): string
    {
        $value = trim($value);

        return self::PEC === $id ? $value : strtoupper((string) preg_replace('/\s+/', '', $value));
    }

    private static function getClassicKey(string $id): string
    {
        return str_replace('/', '_', $id);
    }

    private static function getEnvironment(): string
    {
        $settings = get_option('woocommerce_voucherly_settings', []);

        return 'yes' === ($settings['sandbox'] ?? 'no') ? 'sand' : 'live';
    }

    /**
     * @return null|array{availability: string, read: int}
     */
    private static function getKeptAvailability(string $environment): ?array
    {
        $kept = get_option(self::AVAILABILITY_OPTION, []);
        $kept = is_array($kept) ? ($kept[$environment] ?? null) : null;

        return is_array($kept) && isset($kept['availability'], $kept['read']) ? ['availability' => (string) $kept['availability'], 'read' => (int) $kept['read']] : null;
    }

    private static function keepAvailability(string $environment, string $availability)
    {
        $kept = get_option(self::AVAILABILITY_OPTION, []);
        $kept = is_array($kept) ? $kept : [];
        $kept[$environment] = ['availability' => $availability, 'read' => time()];
        update_option(self::AVAILABILITY_OPTION, $kept, false);
    }

    private static function getCheckoutFields(): ?CheckoutFields
    {
        if (!class_exists(Package::class) || !class_exists(CheckoutFields::class)) {
            return null;
        }

        try {
            return Package::container()->get(CheckoutFields::class);
        } catch (Throwable $e) {
            return null;
        }
    }
}
