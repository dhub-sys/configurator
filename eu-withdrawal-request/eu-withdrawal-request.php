<?php
/**
 * Plugin Name: EU Withdrawal Request – Υπαναχώρηση
 * Description: Λειτουργία υπαναχώρησης για WooCommerce σύμφωνα με την Οδηγία (ΕΕ) 2023/2673 (άρθρο 11α της Οδηγίας 2011/83/ΕΕ). Συνδεδεμένοι πελάτες: έλεγχος ότι η παραγγελία ανήκει στον λογαριασμό. Επισκέπτες: αριθμός παραγγελίας + email + κωδικός OTP. Προστασία με honeypot, χρονική παγίδα, όρια αιτημάτων και Cloudflare Turnstile.
 * Version: 1.2.0
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 7.1
 * Author: Custom
 * Text Domain: eu-withdrawal-request
 */
if (!defined('ABSPATH')) exit;

define('EWR_VERSION', '1.2.0');
define('EWR_FILE', __FILE__);
define('EWR_DIR', plugin_dir_path(__FILE__));
define('EWR_URL', plugin_dir_url(__FILE__));

require_once EWR_DIR . 'includes/class-ewr-settings.php';
require_once EWR_DIR . 'includes/class-ewr-security.php';
require_once EWR_DIR . 'includes/class-ewr-session.php';
require_once EWR_DIR . 'includes/class-ewr-orders.php';
require_once EWR_DIR . 'includes/class-ewr-requests.php';
require_once EWR_DIR . 'includes/class-ewr-emails.php';
require_once EWR_DIR . 'includes/class-ewr-form.php';
require_once EWR_DIR . 'includes/class-ewr-account.php';

/** HPOS (custom order tables) compatibility. */
add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', EWR_FILE, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>' . esc_html__('Το EU Withdrawal Request απαιτεί το WooCommerce.', 'eu-withdrawal-request') . '</p></div>';
        });
        return;
    }
    EWR_Settings::init();
    EWR_Requests::init();
    EWR_Form::init();
    EWR_Account::init();
});

register_activation_hook(__FILE__, function () {
    // Create the withdrawal page once, with the form shortcode.
    $settings = get_option(EWR_Settings::OPTION, []);
    $page_id  = isset($settings['page_id']) ? (int) $settings['page_id'] : 0;
    if ($page_id && get_post_status($page_id)) return;

    $page_id = wp_insert_post([
        'post_type'    => 'page',
        'post_status'  => 'publish',
        'post_title'   => 'Υπαναχώρηση από τη σύμβαση',
        'post_name'    => 'ypanachorisi',
        'post_content' => '<!-- wp:shortcode -->[ewr_withdrawal_form]<!-- /wp:shortcode -->',
    ]);
    if ($page_id && !is_wp_error($page_id)) {
        $settings = is_array($settings) ? $settings : [];
        $settings['page_id'] = (int) $page_id;
        update_option(EWR_Settings::OPTION, $settings);
    }
});
