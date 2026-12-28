<?php

if (!defined('ABSPATH')) {
    exit;
}

class Herepay_Payment_Form {
    
    public static function init() {
        add_action('wp', [__CLASS__, 'handle_payment_form_request']);
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
    }
    
    public static function handle_payment_form_request() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public payment form display, no state changes
        if (isset($_GET['herepay_payment']) && sanitize_text_field(wp_unslash($_GET['herepay_payment'])) === 'form') {
            self::display_payment_form();
            exit;
        }
    }
    
    public static function enqueue_scripts() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checking for payment form display, no state changes
        // Only on the redirect page: payment-form.css styles <body> and payment-form.js auto-submits,
        // both of which would break the real checkout page.
        if (isset($_GET['herepay_payment']) && sanitize_text_field(wp_unslash($_GET['herepay_payment'])) === 'form') {
            wp_enqueue_script('jquery');
            
            // Enqueue payment form styles
            wp_enqueue_style(
                'herepay-payment-form-style',
                plugin_dir_url(dirname(__FILE__)) . 'assets/payment-form.css',
                [],
                HEREPAY_FOR_WOOCOMMERCE_VERSION
            );
            
            // Enqueue payment form scripts
            wp_enqueue_script(
                'herepay-payment-form-script',
                plugin_dir_url(dirname(__FILE__)) . 'assets/payment-form.js',
                ['jquery'],
                HEREPAY_FOR_WOOCOMMERCE_VERSION,
                true
            );
            
            // Add inline data for the script
            $script_data = [
                'form_action_url' => admin_url('admin-post.php'),
                'auto_submit_delay' => 3000,
                'debug_mode' => defined('WP_DEBUG') && WP_DEBUG
            ];
            wp_localize_script('herepay-payment-form-script', 'herepay_payment_form', $script_data);
        }
    }
    
    public static function display_payment_form() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Payment form display, order_id from payment flow
        if (empty($_GET['order_id']) || empty($_GET['key'])) {
            wp_die('Invalid payment request');
        }
        
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Payment form display, order_id from payment flow
        $payment_code = sanitize_text_field(wp_unslash($_GET['order_id']));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order key authorises access to the order
        $order_key = sanitize_text_field(wp_unslash($_GET['key']));
        
        // Find order by payment code
        $orders = wc_get_orders([
            'meta_key' => '_herepay_payment_code',
            'meta_value' => $payment_code,
            'limit' => 1
        ]);
        
        // Same answer for an unknown code and a wrong key, so neither can be probed
        if (empty($orders) || !$orders[0]->key_is_valid($order_key)) {
            wp_die('Order not found');
        }
        
        $order = $orders[0];
        
        if (!$order->needs_payment()) {
            wp_safe_redirect($order->get_checkout_order_received_url());
            exit;
        }
        
        nocache_headers();
        
        $bank_prefix = $order->get_meta('_herepay_bank_prefix');
        $payment_method = $order->get_meta('_herepay_payment_method');
        
        // Enqueue scripts in the head
        self::enqueue_scripts();
        ?>
        <!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php esc_html_e('Processing Payment...', 'herepay-for-woocommerce'); ?></title>
            <?php wp_head(); ?>
        </head>
        <body <?php body_class('hp-redirect'); ?>>
            <div class="hp-redirect__card">
                <img src="<?php echo esc_url(HEREPAY_FOR_WOOCOMMERCE_PLUGIN_URL . 'assets/images/herepay-logo.png'); ?>" alt="Herepay" class="hp-redirect__logo" width="120" height="30">
                <div class="hp-redirect__spinner" aria-hidden="true"></div>
                <h2 class="hp-redirect__title"><?php esc_html_e('Processing Your Payment', 'herepay-for-woocommerce'); ?></h2>
                <p class="hp-redirect__text"><?php esc_html_e('Please wait while we redirect you to your bank...', 'herepay-for-woocommerce'); ?></p>

                <?php $bank_name = $order->get_meta('_herepay_bank_name'); ?>
                <dl class="hp-redirect__details">
                    <div><dt><?php esc_html_e('Order', 'herepay-for-woocommerce'); ?></dt><dd>#<?php echo esc_html($order->get_order_number()); ?></dd></div>
                    <div><dt><?php esc_html_e('Payment method', 'herepay-for-woocommerce'); ?></dt><dd><?php echo esc_html($payment_method); ?></dd></div>
                    <div><dt><?php esc_html_e('Bank', 'herepay-for-woocommerce'); ?></dt><dd><?php echo esc_html($bank_name ? $bank_name : $bank_prefix); ?></dd></div>
                    <div class="hp-redirect__total"><dt><?php esc_html_e('Amount', 'herepay-for-woocommerce'); ?></dt><dd><?php echo wp_kses_post(wc_price($order->get_total())); ?></dd></div>
                </dl>

                <!-- Form POSTs to WordPress admin-post.php handler -->
                <form id="herepay-payment-form" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" method="POST">
                    <input type="hidden" name="action" value="herepay_process">
                    <?php wp_nonce_field('herepay_process_payment', 'herepay_nonce'); ?>
                    <?php // Identifiers only: the handler reads the amount and customer details from the order. ?>
                    <input type="hidden" name="order_id" value="<?php echo esc_attr($order->get_id()); ?>">
                    <input type="hidden" name="order_key" value="<?php echo esc_attr($order->get_order_key()); ?>">
                    <input type="hidden" name="payment_code" value="<?php echo esc_attr($payment_code); ?>">
                </form>
                
                <button type="button" onclick="herepay_submit_payment_form();" class="hp-redirect__btn">
                    <?php esc_html_e('Continue to Payment', 'herepay-for-woocommerce'); ?>
                </button>
                <p class="hp-redirect__hint">
                    <?php esc_html_e('Not redirected automatically? Tap the button above.', 'herepay-for-woocommerce'); ?>
                </p>
            </div>
            <?php wp_footer(); ?>
        </body>
        </html>
        <?php
    }
}
