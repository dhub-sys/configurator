<?php
if (!defined('ABSPATH')) exit;

/**
 * Entry points to the withdrawal function: My Account buttons and the
 * [ewr_withdrawal_link] shortcode («Υπαναχώρηση από τη σύμβαση εδώ»).
 */
final class EWR_Account {
    const LINK_LABEL = 'Υπαναχώρηση από τη σύμβαση εδώ';

    public static function init() {
        add_shortcode('ewr_withdrawal_link', [__CLASS__, 'link_shortcode']);
        add_filter('woocommerce_my_account_my_orders_actions', [__CLASS__, 'order_action'], 20, 2);
        add_action('woocommerce_order_details_after_order_table', [__CLASS__, 'order_details_button'], 20);
    }

    public static function label() {
        $label = (string) EWR_Settings::get('link_label');
        return (string) apply_filters('ewr_link_label', $label !== '' ? $label : self::LINK_LABEL);
    }

    public static function url(?WC_Order $order = null) {
        $url = EWR_Settings::page_url();
        if ($url && $order) $url = add_query_arg('ewr_order', rawurlencode((string) $order->get_order_number()), $url);
        return $url;
    }

    private static function show_for(WC_Order $order) {
        if (!EWR_Settings::get('myaccount_button') || !EWR_Settings::page_url()) return false;
        $user_id = get_current_user_id();
        if (!EWR_Orders::belongs_to_user($order, $user_id)) return false;
        return EWR_Orders::check($order) === true;
    }

    public static function order_action($actions, $order) {
        if ($order instanceof WC_Order && self::show_for($order)) {
            $actions['ewr_withdraw'] = [
                'url'  => self::url($order),
                'name' => __('Υπαναχώρηση', 'eu-withdrawal-request'),
                'aria-label' => sprintf(__('Υπαναχώρηση από τη σύμβαση για την παραγγελία #%s', 'eu-withdrawal-request'), $order->get_order_number()),
            ];
        }
        return $actions;
    }

    public static function order_details_button($order) {
        if (!$order instanceof WC_Order || !is_account_page() || !self::show_for($order)) return;
        printf(
            '<p class="ewr-order-link"><a class="%s" href="%s">%s</a></p>',
            esc_attr(EWR_Form::uikit() ? 'uk-button uk-button-default' : 'button'),
            esc_url(self::url($order)),
            esc_html(self::label())
        );
    }

    public static function link_shortcode($atts) {
        $atts  = shortcode_atts(['label' => '', 'class' => ''], $atts, 'ewr_withdrawal_link');
        $url   = self::url();
        if (!$url) return '';
        $label = trim((string) $atts['label']) !== '' ? $atts['label'] : self::label();
        $class = trim((string) $atts['class']) !== '' ? $atts['class'] : (string) EWR_Settings::get('link_class');
        $class = implode(' ', array_filter(array_map('sanitize_html_class', preg_split('/\s+/', 'ewr-withdrawal-link ' . $class))));
        return sprintf('<a class="%s" href="%s">%s</a>', esc_attr($class), esc_url($url), esc_html($label));
    }
}
