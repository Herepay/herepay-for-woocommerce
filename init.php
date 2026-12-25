<?php

if (!defined('ABSPATH')) {
    exit;
}

class Herepay_WC_Payment_Gateway extends WC_Payment_Gateway {
    public $api_key;
    public $secret_key;
    public $private_key;
    public $environment;
    public $redirect_url;
    public $callback_url;

    public function __construct() {
        $this->id = 'herepay_payment_gateway';
        $this->icon = plugin_dir_url(__FILE__) . 'assets/images/herepay-logo.png';
        $this->method_title = __('Herepay Payment Gateway', 'herepay-for-woocommerce');
        $this->method_description = __('Herepay Payment Gateway integration for secure online payments.', 'herepay-for-woocommerce');
        $this->supports = ['products'];
        $this->has_fields = true;

        // Load settings
        $this->init_form_fields();
        $this->init_settings();

        // Assign settings values
        $this->enabled = $this->get_option('enabled');
        $this->title = $this->get_option('title') ?: __('Herepay Payment Gateway', 'herepay-for-woocommerce');
        $this->description = $this->get_option('description') ?: __('Pay securely using Herepay Payment Gateway.', 'herepay-for-woocommerce');
        $this->api_key = $this->get_option('api_key');
        $this->secret_key = $this->get_option('secret_key');
        $this->private_key = $this->get_option('private_key');
        $this->environment = $this->get_option('environment');
        $this->redirect_url = $this->get_option('redirect_url');
        $this->callback_url = $this->get_option('callback_url');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        // Fixed names, not get_class(): renaming the class in 1.0.1 silently broke the documented URL.
        // wc_herepay_payment_gateway is the documented one; herepay_wc_payment_gateway answered in 1.0.1 - 1.0.5.
        foreach (['wc_herepay_payment_gateway', 'herepay_wc_payment_gateway'] as $endpoint) {
            add_action('woocommerce_api_' . $endpoint, [$this, 'handle_callback']);
        }
    }

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'herepay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable Herepay Payment Gateway', 'herepay-for-woocommerce'),
                'default' => 'yes'
            ],
            'title' => [
                'title' => __('Title', 'herepay-for-woocommerce'),
                'type' => 'text',
                'description' => __('Payment method title shown at checkout.', 'herepay-for-woocommerce'),
                'default' => __('Herepay Payment Gateway', 'herepay-for-woocommerce')
            ],
            'description' => [
                'title' => __('Description', 'herepay-for-woocommerce'),
                'type' => 'textarea',
                'description' => __('Description shown to customers at checkout.', 'herepay-for-woocommerce'),
                'default' => __('Pay securely using Herepay Payment Gateway.', 'herepay-for-woocommerce')
            ],
            'environment' => [
                'title' => __('Environment', 'herepay-for-woocommerce'),
                'type' => 'select',
                'description' => __('Select the environment for your Herepay account.', 'herepay-for-woocommerce'),
                'default' => 'sandbox',
                'options' => [
                    'sandbox' => __('Sandbox', 'herepay-for-woocommerce'),
                    'production' => __('Production', 'herepay-for-woocommerce')
                ]
            ],
            'api_key' => [
                'title' => __('API Key', 'herepay-for-woocommerce'),
                'type' => 'text',
                'description' => __('Enter your Herepay API key.', 'herepay-for-woocommerce'),
                'default' => ''
            ],
            'secret_key' => [
                'title' => __('Secret Key', 'herepay-for-woocommerce'),
                'type' => 'password',
                'description' => __('Enter your Herepay Secret Key.', 'herepay-for-woocommerce'),
                'default' => ''
            ],
            'private_key' => [
                'title' => __('Private Key', 'herepay-for-woocommerce'),
                'type' => 'password',
                'description' => __('Enter your Herepay Private Key (used for checksum generation).', 'herepay-for-woocommerce'),
                'default' => ''
            ],
            'redirect_url' => [
                'title' => __('Redirect URL', 'herepay-for-woocommerce'),
                'type' => 'text',
                // translators: %s is the redirect URL
                'description' => sprintf(__('URL to redirect customers after payment completion. Use: %s', 'herepay-for-woocommerce'), home_url('/herepay-redirect'))
                    . $this->get_live_server_note(),
                'default' => home_url('/herepay-redirect'),
                'custom_attributes' => ['readonly' => 'readonly']
            ],
            'callback_url' => [
                'title' => __('Callback URL', 'herepay-for-woocommerce'),
                'type' => 'text',
                // translators: %s is the callback URL
                'description' => sprintf(__('Webhook URL for payment notifications. Use: %s', 'herepay-for-woocommerce'), home_url('/wc-api/wc_herepay_payment_gateway'))
                    . $this->get_live_server_note(),
                'default' => home_url('/wc-api/wc_herepay_payment_gateway'),
                'custom_attributes' => ['readonly' => 'readonly']
            ]
        ];
    }

    /**
     * True when the store runs on a local/private address Herepay cannot reach
     * (localhost, 127.x, 10.x, 192.168.x, 172.16-31.x, *.local, *.test, *.localhost ...).
     */
    public static function is_local_site() {
        $host = strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST));
        if ($host === '' || $host === 'localhost' || $host === '::1' || $host === '[::1]') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }
        return (bool) preg_match('/\.(localhost|local|test|example|invalid|lan|internal|home\.arpa)$/', $host);
    }

    /**
     * Note under the Redirect/Callback URL fields: Herepay must reach these URLs over the internet.
     */
    private function get_live_server_note() {
        $note = '<br><em>' . esc_html__('Note: this URL must be on a live server with HTTPS (https://) that is reachable from the internet. Herepay cannot send redirects or callbacks to a local server (localhost, 127.0.0.1, 192.168.x.x, .local, .test).', 'herepay-for-woocommerce') . '</em>';

        if (strtolower((string) wp_parse_url(home_url(), PHP_URL_SCHEME)) !== 'https') {
            $note .= '<br><span style="display:inline-block;margin-top:6px;padding:6px 10px;background:#fcf0f1;border-left:4px solid #d63638;color:#8a2424;">'
                . '<strong>' . esc_html__('This URL does not use HTTPS.', 'herepay-for-woocommerce') . '</strong> '
                . esc_html__('Herepay rejects payments whose redirect URL does not start with https://. Install an SSL certificate and set the WordPress Address and Site Address to https://.', 'herepay-for-woocommerce')
                . '</span>';
        }

        if (self::is_local_site()) {
            $note .= '<br><span style="display:inline-block;margin-top:6px;padding:6px 10px;background:#fcf0f1;border-left:4px solid #d63638;color:#8a2424;">'
                . '<strong>' . esc_html__('This store is running on a local address.', 'herepay-for-woocommerce') . '</strong> '
                . esc_html__('Herepay will not be able to reach this URL, so orders will not be updated automatically after payment. Test the full payment flow on a live server (or expose this site with a public tunnel URL).', 'herepay-for-woocommerce')
                . '</span>';
        }

        return $note;
    }

    /**
     * Check if the gateway is available for use
     */
    public function is_available() {
        $is_available = ('yes' === $this->enabled);
        
        if (!$is_available) {
            return false;
        }
        
        // Check if WooCommerce is active
        if (!class_exists('WooCommerce')) {
            return false;
        }
        
        return $is_available;
    }

    /**
     * Admin Panel Options
     */
    public function admin_options() {
        echo '<div style="display:flex;align-items:center;gap:14px;margin:12px 0 4px;">'
            . '<img src="' . esc_url($this->icon) . '" alt="Herepay" style="height:28px;width:auto;display:block;">'
            . '<h3 style="margin:0;">' . esc_html__('Payment Gateway', 'herepay-for-woocommerce') . '</h3></div>';
        echo '<p>' . esc_html__('Configure your Herepay payment gateway settings below.', 'herepay-for-woocommerce') . '</p>';
        echo '<table class="form-table">';
        $this->generate_settings_html();
        echo '</table>';
    }

    public function getEnvironment() {
        if ($this->environment === 'sandbox') {
            return 'https://uat.herepay.org';
        } else {
            return 'https://app.herepay.org';
        }
    }

    /**
     * Generate checksum for Herepay API (matching Node.js implementation)
     */
    public function generateChecksum($data, $privateKey) {
        // Sort the data keys
        ksort($data);
        
        // Convert arrays/objects to JSON strings
        $processedData = [];
        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $processedData[$key] = json_encode($value);
            } else {
                $processedData[$key] = $value;
            }
        }
        
        // Concatenate all values with commas (matching Node.js implementation)
        $concatenatedData = implode(',', array_values($processedData));
        
        // Generate HMAC-SHA256
        return hash_hmac('sha256', $concatenatedData, $privateKey);
    }

    /**
     * Get payment channels from Herepay API
     */
    public function getPaymentChannels() {
        $url = $this->getEnvironment() . '/api/v1/herepay/payment/channels';
        
        $headers = [
            'Content-Type: application/json',
            'XApiKey: ' . $this->api_key,
            'SecretKey: ' . $this->secret_key
        ];

        $response = wp_remote_get($url, [
            'headers' => [
                'Content-Type' => 'application/json',
                'XApiKey' => $this->api_key,
                'SecretKey' => $this->secret_key
            ],
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        return json_decode($body, true);
    }

    /**
     * Get payment channels with specific credentials
     */
    public function getPaymentChannelsWithCredentials($api_key, $secret_key) {
        $url = $this->getEnvironment() . '/api/v1/herepay/payment/channels';
        
        $response = wp_remote_get($url, [
            'headers' => [
                'Content-Type' => 'application/json',
                'XApiKey' => $api_key,
                'SecretKey' => $secret_key
            ],
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        return json_decode($body, true);
    }

    /**
     * Logo shown next to the payment method radio (classic checkout).
     */
    public function get_icon() {
        $icon = '<img src="' . esc_url($this->icon) . '" alt="Herepay" class="hp-method-logo" width="88" height="22" />';
        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    /**
     * Subtitle shown under each payment method group.
     */
    public static function get_method_subtitle($payment_method) {
        $key = strtolower(trim((string) $payment_method));
        if ($key === 'online banking') {
            return __('Personal bank accounts', 'herepay-for-woocommerce');
        }
        if ($key === 'corporate banking') {
            return __('Business bank accounts', 'herepay-for-woocommerce');
        }
        return '';
    }

    /**
     * Active banks grouped by payment method (Online Banking, Corporate Banking, ...).
     * Shared by the classic and block checkout.
     *
     * @return array|false False when the API call fails, [] when no bank is active.
     */
    public function get_bank_groups() {
        if (empty($this->api_key) || empty($this->secret_key)) {
            return false;
        }

        $channels = $this->getPaymentChannelsWithCredentials($this->api_key, $this->secret_key);
        if (!$channels || empty($channels['data']) || !is_array($channels['data'])) {
            return false;
        }

        $groups = [];
        foreach ($channels['data'] as $method_group) {
            if (empty($method_group['channels']) || !is_array($method_group['channels'])) {
                continue;
            }
            $payment_method = !empty($method_group['payment_method']) ? $method_group['payment_method'] : 'Online Banking';

            $banks = [];
            foreach ($method_group['channels'] as $channel) {
                if (empty($channel['prefix']) || (isset($channel['active']) && $channel['active'] !== 'Active')) {
                    continue;
                }
                $banks[] = [
                    'prefix' => (string) $channel['prefix'],
                    'name'   => !empty($channel['name']) ? (string) $channel['name'] : (string) $channel['prefix'],
                    'logo'   => !empty($channel['img_url']) ? esc_url_raw($channel['img_url']) : '',
                ];
            }

            if ($banks) {
                $groups[] = [
                    'method'   => (string) $payment_method,
                    'subtitle' => self::get_method_subtitle($payment_method),
                    'banks'    => $banks,
                ];
            }
        }

        return $groups;
    }

    /**
     * Display payment form on checkout (classic checkout)
     */
    public function payment_fields() {
        if ($this->description) {
            echo '<p>' . wp_kses_post($this->description) . '</p>';
        }

        if (empty($this->api_key) || empty($this->secret_key)) {
            echo '<div class="hp-notice hp-notice--warn"><strong>' . esc_html__('Payment gateway is not fully configured.', 'herepay-for-woocommerce') . '</strong>'
                . esc_html__('Please contact the store administrator to configure Herepay payment settings.', 'herepay-for-woocommerce') . '</div>';
            return;
        }

        $groups = $this->get_bank_groups();

        if (empty($groups)) {
            echo '<div class="hp-notice hp-notice--error"><strong>' . esc_html__('Unable to load payment channels.', 'herepay-for-woocommerce') . '</strong>'
                . esc_html__('Please try again later or contact support if the problem persists.', 'herepay-for-woocommerce') . '</div>';
            return;
        }

        $chevron = '<svg class="hp-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
        $search  = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>';
        $check   = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m7 12.5 3 3 7-7"/></svg>';
        $logo    = HEREPAY_FOR_WOOCOMMERCE_PLUGIN_URL . 'assets/images/herepay-logo.png';

        echo '<div id="herepay-payment-form" class="hp-picker">';

        echo '<div class="hp-head"><span class="hp-head__title">' . esc_html__('Choose your bank', 'herepay-for-woocommerce') . '</span>'
            . '<span class="hp-secured">' . esc_html__('Secured by', 'herepay-for-woocommerce')
            . ' <img class="hp-secured__logo" src="' . esc_url($logo) . '" alt="Herepay" width="48" height="12"></span></div>';

        echo '<div class="hp-groups" role="radiogroup" aria-label="' . esc_attr__('Payment method', 'herepay-for-woocommerce') . '">';

        foreach ($groups as $i => $group) {
            $open     = ($i === 0);
            $group_id = 'hp-group-' . $i;
            $count    = count($group['banks']);

            echo '<div class="hp-group' . ($open ? ' is-open is-active' : '') . '" data-method="' . esc_attr($group['method']) . '">';

            echo '<div class="hp-group__head" role="radio" tabindex="0" aria-checked="' . ($open ? 'true' : 'false') . '" aria-expanded="' . ($open ? 'true' : 'false') . '" aria-controls="' . esc_attr($group_id) . '">'
                . '<span class="hp-radio" aria-hidden="true"></span>'
                . '<span class="hp-group__text"><span class="hp-group__title">' . esc_html($group['method']) . '</span>'
                . ($group['subtitle'] ? '<span class="hp-group__sub">' . esc_html($group['subtitle']) . '</span>' : '')
                . '<span class="hp-group__chosen"></span>'
                . '</span>'
                . '<span class="hp-group__change">' . esc_html__('Change', 'herepay-for-woocommerce') . '</span>'
                . $chevron . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup

            echo '<div class="hp-group__body" id="' . esc_attr($group_id) . '">';

            echo '<label class="hp-search">' . $search // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup
                . '<input type="search" class="hp-search__input" autocomplete="off" '
                . 'placeholder="' . esc_attr(sprintf(
                    /* translators: %d: number of banks */
                    _n('Search %d bank', 'Search %d banks', $count, 'herepay-for-woocommerce'),
                    $count
                )) . '" aria-label="' . esc_attr__('Search banks', 'herepay-for-woocommerce') . '"></label>';

            echo '<div class="hp-tiles" role="radiogroup" aria-label="' . esc_attr($group['method']) . '">';
            foreach ($group['banks'] as $bank) {
                $initial = function_exists('mb_substr') ? mb_strtoupper(mb_substr($bank['name'], 0, 1)) : strtoupper(substr($bank['name'], 0, 1));
                echo '<div class="hp-tile" role="radio" tabindex="0" aria-checked="false" '
                    . 'data-prefix="' . esc_attr($bank['prefix']) . '" data-name="' . esc_attr($bank['name']) . '" data-logo="' . esc_url($bank['logo']) . '" title="' . esc_attr($bank['name']) . '">'
                    . '<span class="hp-tile__logo' . ($bank['logo'] ? ' has-img' : '') . '" aria-hidden="true">' . esc_html($initial)
                    . ($bank['logo'] ? '<img class="hp-tile__img" src="' . esc_url($bank['logo']) . '" alt="" loading="lazy">' : '')
                    . '</span>'
                    . '<span class="hp-tile__name">' . esc_html($bank['name']) . '</span>'
                    . '<span class="hp-tile__check" aria-hidden="true">' . $check . '</span>' // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG markup
                    . '</div>';
            }
            echo '</div>';

            echo '<div class="hp-empty" hidden>' . esc_html__('No bank matches your search.', 'herepay-for-woocommerce') . '</div>';
            echo '</div></div>';
        }

        echo '</div>';

        echo '<div class="hp-error" hidden role="alert"></div>';

        echo '<input type="hidden" id="herepay_bank_prefix" name="herepay_bank_prefix" value="" />';
        echo '<input type="hidden" id="herepay_payment_method" name="herepay_payment_method" value="" />';
        echo '<input type="hidden" id="herepay_bank_name" name="herepay_bank_name" value="" />';
        wp_nonce_field('herepay_checkout_nonce', 'herepay_checkout_nonce_field');

        echo '</div>';
    }

    /**
     * Validate payment form fields
     * Handles both classic and block checkout validation
     */
    public function validate_fields() {
        // For checkout forms, we verify the checkout nonce if available
        // WooCommerce handles main security through its own nonce system
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce field check, sanitized below
        if (isset($_POST['herepay_checkout_nonce_field'])) {
            $nonce_field = sanitize_text_field(wp_unslash($_POST['herepay_checkout_nonce_field']));
            if (!wp_verify_nonce($nonce_field, 'herepay_checkout_nonce')) {
                wc_add_notice(__('Security verification failed. Please try again.', 'herepay-for-woocommerce'), 'error');
                return false;
            }
        }
        
        // Get bank prefix from either classic form or block checkout
        $bank_prefix = $this->get_payment_post_data('herepay_bank_prefix');
        $payment_method = $this->get_payment_post_data('herepay_payment_method');
        
        if (empty($bank_prefix)) {
            wc_add_notice(__('Please select a bank for payment.', 'herepay-for-woocommerce'), 'error');
            return false;
        }
        
        if (empty($payment_method)) {
            wc_add_notice(__('Payment method not selected.', 'herepay-for-woocommerce'), 'error');
            return false;
        }
        
        return true;
    }

    /**
     * Get payment POST data with fallback for block checkout
     * Block checkout sends data differently than classic checkout
     * Note: $_POST access is safe here as this is called within WooCommerce's secure checkout context
     */
    public function get_payment_post_data($key) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called within WooCommerce checkout context
        if (isset($_POST[$key]) && !empty($_POST[$key])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return sanitize_text_field(wp_unslash($_POST[$key]));
        }
        
        // Access payment_data directly by index instead of looping
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called within WooCommerce checkout context
        if (isset($_POST['payment_data'][$key]) && !empty($_POST['payment_data'][$key])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return sanitize_text_field(wp_unslash($_POST['payment_data'][$key]));
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (isset($_POST['payment_method_data']) && isset($_POST['payment_method_data'][$key])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            return sanitize_text_field(wp_unslash($_POST['payment_method_data'][$key]));
        }
        
        return '';
    }

    public function process_payment($order_id) {
        $order = wc_get_order($order_id);
        
        if (!$order) {
            wc_add_notice(__('Order not found.', 'herepay-for-woocommerce'), 'error');
            return ['result' => 'fail'];
        }

        // Herepay always charges in MYR: an order in another currency would be collected as the same number of RM.
        if ($order->get_currency() !== 'MYR') {
            wc_add_notice(__('Herepay only accepts payments in Malaysian Ringgit (MYR).', 'herepay-for-woocommerce'), 'error');
            return ['result' => 'fail'];
        }

        // Get form data (works for both classic and block checkout)
        $bank_prefix = $this->get_payment_post_data('herepay_bank_prefix');
        $payment_method = $this->get_payment_post_data('herepay_payment_method');

        if (empty($bank_prefix) || empty($payment_method)) {
            wc_add_notice(__('Please select a bank for payment.', 'herepay-for-woocommerce'), 'error');
            return ['result' => 'fail'];
        }

        // The random part keeps payment codes from being guessed.
        $payment_code = 'PAY' . current_time('YmdHis') . $order_id . strtoupper(wp_generate_password(8, false));

        // Store payment reference in order meta
        $order->update_meta_data('_herepay_payment_code', $payment_code);
        $order->update_meta_data('_herepay_payment_started', time());
        $order->update_meta_data('_herepay_bank_prefix', $bank_prefix);
        $order->update_meta_data('_herepay_payment_method', $payment_method);
        $bank_name = $this->get_payment_post_data('herepay_bank_name');
        if ($bank_name !== '') {
            $order->update_meta_data('_herepay_bank_name', $bank_name);
        }
        $order->save();

        // Update order status
        $order->update_status('pending', __('Awaiting Herepay payment confirmation.', 'herepay-for-woocommerce'));

        // Instead of calling API directly, redirect to payment form
        $payment_form_url = add_query_arg([
            'herepay_payment' => 'form',
            'order_id' => $payment_code,
            'key' => $order->get_order_key()
        ], home_url());

        return [
            'result' => 'success',
            'redirect' => $payment_form_url
        ];
    }

    /**
     * Payment details sent to Herepay. Always built from the order, never from the request,
     * so the customer cannot change the amount or any other signed value.
     */
    public static function get_payment_data(WC_Order $order) {
        return [
            'payment_code' => $order->get_meta('_herepay_payment_code'),
            'created_at' => current_time('Y-m-d H:i:s'),
            'amount' => (string) $order->get_total(),
            'name' => sanitize_text_field($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'email' => sanitize_email($order->get_billing_email()),
            'phone' => sanitize_text_field($order->get_billing_phone() ?: '0123456789'),
            'description' => sanitize_text_field('Order #' . $order->get_id() . ' from ' . wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)),
            'bank_prefix' => $order->get_meta('_herepay_bank_prefix'),
            'payment_method' => $order->get_meta('_herepay_payment_method'),
            'redirect_url' => esc_url_raw(home_url('/herepay-redirect'))
        ];
    }

    /**
     * True only when the message was signed with this store's private key.
     * Without a private key nothing can be verified, so everything is refused.
     */
    private function is_checksum_valid(array $data) {
        if (empty($this->private_key) || empty($data['checksum'])) {
            return false;
        }
        $received = $data['checksum'];
        unset($data['checksum']);

        return hash_equals($this->generateChecksum($data, $this->private_key), $received);
    }

    /**
     * True when the current payment attempt was already recorded, even if the order has since been
     * refunded, cancelled or moved to a custom status. Herepay messages can be sent again at any time.
     */
    private function is_payment_recorded(WC_Order $order) {
        if ($order->is_paid() || $order->has_status('refunded')) {
            return true;
        }
        // A paid date from before this attempt belongs to an earlier payment.
        $date_paid = $order->get_date_paid();
        return $date_paid && $date_paid->getTimestamp() >= (int) $order->get_meta('_herepay_payment_started');
    }

    /**
     * Check a successful payment against the order. If the amount or currency differs,
     * put the order on hold for the merchant to review.
     *
     * @return bool True when the order may be completed.
     */
    private function confirm_amount(WC_Order $order, array $data) {
        $currency = $data['currency'] !== '' ? strtoupper($data['currency']) : 'MYR'; // Herepay only charges in MYR

        if (is_numeric($data['amount'])
            && round((float) $data['amount'], 2) === round((float) $order->get_total(), 2)
            && $currency === $order->get_currency()) {
            return true;
        }

        $note = sprintf(
            // translators: %1$s is the expected amount, %2$s is the received amount, %3$s is the transaction ID
            __('Herepay payment does not match the order. Expected: %1$s, Received: %2$s, Transaction ID: %3$s. Check the payment in Herepay before fulfilling this order.', 'herepay-for-woocommerce'),
            $order->get_currency() . ' ' . $order->get_total(),
            $currency . ' ' . ($data['amount'] !== '' ? $data['amount'] : '-'),
            $data['transaction_id'] !== '' ? $data['transaction_id'] : '-'
        );

        if ($order->has_status(['pending', 'failed'])) {
            if ($data['transaction_id']) {
                $order->set_transaction_id($data['transaction_id']);
            }
            $order->update_status('on-hold', $note);
        } else {
            $order->add_order_note($note);
        }
        return false;
    }

    /**
     * Handle webhook/callback from Herepay
     * Based on https://docs.herepay.org (Callback)
     * Note: Webhooks from external services cannot use nonces - we verify using checksum instead
     */
    public function handle_callback() {
        // Sanitize immediately - only process expected fields
        $callback_data = array();
        $expected_fields = array('checksum', 'status', 'status_code', 'amount', 'reference_code', 'payment_code', 'bank_name', 'transaction_id', 'fpx_type', 'message', 'currency', 'payment_method');
        
        foreach ($expected_fields as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- External webhook verified via checksum
            $callback_data[$field] = isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
        }
        

        // Validate required fields
        if (empty($callback_data['payment_code']) || !$callback_data || !isset($callback_data['payment_code'])) {
            wp_die('Invalid callback data - missing payment_code', 'Herepay Callback', ['response' => 400]);
        }

        $payment_code = $callback_data['payment_code'];
        
        // Find order by payment code - HPOS compatible
        $orders = wc_get_orders([
            'meta_key' => '_herepay_payment_code',
            'meta_value' => $payment_code,
            'limit' => 1,
            'status' => 'any'
        ]);

        if (empty($orders)) {
            wp_die('Order not found', 'Herepay Callback', ['response' => 404]);
        }

        $order = $orders[0];
        
        // Verify callback authenticity
        if (!$this->is_checksum_valid($callback_data)) {
            $order->add_order_note(__('Herepay callback refused: the checksum is missing or invalid, or the Private Key is not set.', 'herepay-for-woocommerce'));
            wp_die('Invalid checksum', 'Herepay Callback', ['response' => 403]);
        }
        
        $payment_status = $callback_data['status'];
        $status_code = $callback_data['status_code'];
        $transaction_id = $callback_data['transaction_id'];
        $amount = $callback_data['amount'];
        $message = $callback_data['message'];

        // Handle both status and status_code for comprehensive coverage
        $is_success = (
            $status_code === '00' || 
            strtolower($payment_status) === 'success' || 
            strtolower($payment_status) === 'completed' ||
            strtolower($message) === 'approved'
        );
        
        // The redirect (or an earlier callback) already recorded this payment: do not move the order back.
        if ($this->is_payment_recorded($order)) {
            $order->add_order_note(__('Herepay callback received. The order was already paid, so nothing changed.', 'herepay-for-woocommerce'));
            status_header(200);
            echo 'OK';
            exit;
        }

        if ($is_success) {
            if (!$this->confirm_amount($order, $callback_data)) {
                status_header(200);
                echo 'OK';
                exit;
            }
            
            // Mark payment as complete
            if ($transaction_id) {
                $order->set_transaction_id($transaction_id);
            }
            
            $order->set_date_paid(time());
            
            // Update to processing status first, then complete payment
            $order->update_status('processing', __('Payment received via Herepay - processing order.', 'herepay-for-woocommerce'));
            $order->payment_complete();
            $order->add_order_note(__('Payment completed successfully via Herepay callback.', 'herepay-for-woocommerce'));
            
            // Reduce stock
            wc_reduce_stock_levels($order->get_id());
        } else {
            // Update order based on other Herepay status codes
            switch (strtolower($payment_status)) { // Herepay sends 'Failed', 'Pending', 'Unauthorized'
                case '30': // Failed
            case 'failed':
            case 'cancelled':
                $order->update_status('failed', __('Payment failed via Herepay.', 'herepay-for-woocommerce'));
                
                // Restore stock if it was reduced
                if ($order->get_data_store()->get_stock_reduced($order->get_id())) {
                    wc_increase_stock_levels($order);
                }
                break;
                
            case '29': // Pending
            case 'pending':
            case 'processing':
                $order->update_status('pending', __('Payment is pending confirmation via Herepay.', 'herepay-for-woocommerce'));
                break;
                
            case '41': // Unauthorized
            case 'unauthorized':
                $order->update_status('failed', __('Payment authorization failed via Herepay.', 'herepay-for-woocommerce'));
                break;
                
            default:
                // Unknown status - log but don't change order status
                $order->add_order_note(sprintf(
                    // translators: %s is the unknown payment status
                    __('Herepay callback received with unknown status: %s', 'herepay-for-woocommerce'),
                    $payment_status
                ));
                break;
        }
        }

        // Add comprehensive order note with all callback data
        $note_data = [
            'payment_code' => $payment_code,
            'status' => $payment_status,
            'transaction_id' => $transaction_id,
            'amount' => $amount,
            'timestamp' => current_time('Y-m-d H:i:s')
        ];
        
        $order->add_order_note('Herepay callback: ' . wp_json_encode($note_data));
        
        // Save order
        $order->save();
        
        // Return success response to Herepay
        http_response_code(200);
        echo 'OK';
        exit;
    }

    /**
     * Add custom rewrite rules for Herepay redirect
     */
    public function add_herepay_rewrite_rules() {
        add_rewrite_rule('^herepay-redirect/?', 'index.php?herepay_redirect=1', 'top');
        
        // Flush rewrite rules if they haven't been flushed yet
        if (get_option('herepay_rewrite_rules_flushed') !== '1') {
            flush_rewrite_rules();
            update_option('herepay_rewrite_rules_flushed', '1');
        }
    }

    /**
     * Add custom query vars
     */
    public function add_herepay_query_vars($vars) {
        $vars[] = 'herepay_redirect';
        return $vars;
    }

    /**
     * Handle Herepay redirect URL - /herepay-redirect
     * Processes payment completion data similar to callback
     * Note: This handles redirects from external payment gateway - cannot use nonces
     */
    public function handle_herepay_redirect() {
        // Check if this is a Herepay redirect request
        if (!get_query_var('herepay_redirect')) {
            return;
        }

        // Sanitize immediately - only process expected fields
        $redirect_data = array();
        $expected_fields = array('checksum', 'status', 'status_code', 'amount', 'reference_code', 'payment_code', 'bank_name', 'transaction_id', 'fpx_type', 'message', 'currency', 'payment_method');
        
        foreach ($expected_fields as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- External redirect verified via checksum
            $redirect_data[$field] = isset($_POST[$field]) ? sanitize_text_field(wp_unslash($_POST[$field])) : '';
        }

        // Validate required fields
        if (!isset($redirect_data['payment_code']) || empty($redirect_data['payment_code'])) {
            // Redirect to cart with error if no payment code
            wc_add_notice(__('Invalid payment data received.', 'herepay-for-woocommerce'), 'error');
            wp_redirect(wc_get_cart_url());
            exit;
        }
        
        $payment_code = $redirect_data['payment_code'];
        
        // Find order by payment code
        $orders = wc_get_orders([
            'meta_key' => '_herepay_payment_code',
            'meta_value' => $payment_code,
            'limit' => 1,
            'status' => 'any'
        ]);
        
        if (empty($orders)) {
            // Redirect to cart with error if order not found
            wc_add_notice(__('Order not found.', 'herepay-for-woocommerce'), 'error');
            wp_redirect(wc_get_cart_url());
            exit;
        }
        
        $order = $orders[0];
        
        $payment_status = $redirect_data['status'];
        $status_code = $redirect_data['status_code'];
        $transaction_id = $redirect_data['transaction_id'];
        $amount = $redirect_data['amount'];
        $message = $redirect_data['message'];
        
        // Verify redirect authenticity
        if (!$this->is_checksum_valid($redirect_data)) {
            $order->add_order_note(__('Herepay redirect refused: the checksum is missing or invalid, or the Private Key is not set.', 'herepay-for-woocommerce'));
            
            // The sender is not verified: never send them to the order's own URLs, which contain the order key.
            wc_add_notice(__('Payment verification failed. Please contact the store if you have completed the payment.', 'herepay-for-woocommerce'), 'error');
            wp_redirect(wc_get_cart_url());
            exit;
        }
        
        // Add redirect note to order
        $redirect_note_data = [
            'payment_code' => $payment_code,
            'status' => $payment_status,
            'transaction_id' => $transaction_id,
            'amount' => $amount,
            'timestamp' => current_time('Y-m-d H:i:s'),
            'source' => 'redirect'
        ];
        $order->add_order_note('Herepay redirect: ' . wp_json_encode($redirect_note_data));
        
        // Process payment status and redirect accordingly
        // Handle both status and status_code for comprehensive coverage
        $is_success = (
            $status_code === '00' || 
            $payment_status === '00' || 
            strtolower($payment_status) === 'success' || 
            strtolower($payment_status) === 'completed' ||
            strtolower($message) === 'approved'
        );
        
        if ($is_success) {
            // If not already completed, mark as complete
            if (!$this->is_payment_recorded($order)) {
                if (!$this->confirm_amount($order, $redirect_data)) {
                    WC()->cart->empty_cart();
                    wc_add_notice(__('We received your payment, but the store needs to check it before your order is confirmed.', 'herepay-for-woocommerce'), 'notice');
                    wp_redirect($order->get_checkout_order_received_url());
                    exit;
                }
                
                if ($transaction_id) {
                    $order->set_transaction_id($transaction_id);
                }
                
                $order->set_date_paid(time());
                
                // For successful payments, update to processing status first, then complete
                $order->update_status('processing', __('Payment received via Herepay - processing order.', 'herepay-for-woocommerce'));
                
                // Then mark payment as complete (this will change status to completed for virtual/downloadable products)
                $order->payment_complete();
                $order->add_order_note(__('Payment completed successfully via Herepay redirect.', 'herepay-for-woocommerce'));
                
                // Reduce stock
                wc_reduce_stock_levels($order->get_id());
            }
            
            // Clear cart
            WC()->cart->empty_cart();
            
            // Redirect to thank you page
            wp_redirect($order->get_checkout_order_received_url());
            exit;
        }

        // Already paid (the callback came first): a late failed or pending redirect must not undo it.
        if ($this->is_payment_recorded($order)) {
            wp_redirect($order->get_checkout_order_received_url());
            exit;
        }
        
        switch (strtolower($payment_status)) { // Herepay sends 'Failed', 'Pending', 'Unauthorized'
            case '30': // Failed
            case 'failed':
            case 'cancelled':
                $order->update_status('failed', __('Payment failed via Herepay redirect.', 'herepay-for-woocommerce'));
                
                // Add error notice and redirect to checkout
                wc_add_notice(__('Payment was not successful. Please try again.', 'herepay-for-woocommerce'), 'error');
                wp_redirect($order->get_checkout_payment_url());
                exit;
                
            case '29': // Pending
            case 'pending':
            case 'processing':
                $order->update_status('pending', __('Payment is pending confirmation via Herepay redirect.', 'herepay-for-woocommerce'));
                
                // Redirect to order received page with pending message
                wc_add_notice(__('Your payment is being processed. You will receive confirmation once completed.', 'herepay-for-woocommerce'), 'notice');
                wp_redirect($order->get_checkout_order_received_url());
                exit;
                
            case '41': // Unauthorized
            case 'unauthorized':
                $order->update_status('failed', __('Payment authorization failed via Herepay redirect.', 'herepay-for-woocommerce'));
                
                // Add error notice and redirect to checkout
                wc_add_notice(__('Payment authorization failed. Please try again.', 'herepay-for-woocommerce'), 'error');
                wp_redirect($order->get_checkout_payment_url());
                exit;
                
            default:
                // Unknown status - redirect to order details with notice
                $order->add_order_note(sprintf(
                    // translators: %s is the unknown payment status
                    __('Herepay redirect received with unknown status: %s', 'herepay-for-woocommerce'),
                    $payment_status
                ));
                
                wc_add_notice(__('Payment status is unclear. Please contact support if you have completed the payment.', 'herepay-for-woocommerce'), 'notice');
                wp_redirect($order->get_view_order_url());
                exit;
        }
    }

    /**
     * Check transaction status
     */
    public function checkTransactionStatus($payment_code) {
        $url = $this->getEnvironment() . '/api/v1/herepay/transactions/' . $payment_code;
        
        $response = wp_remote_get($url, [
            'headers' => [
                'Content-Type' => 'application/json',
                'XApiKey' => $this->api_key,
                'SecretKey' => $this->secret_key
            ],
            'timeout' => 30
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $body = wp_remote_retrieve_body($response);
        return json_decode($body, true);
    }
}
?>
