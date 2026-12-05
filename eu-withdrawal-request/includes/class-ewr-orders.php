<?php
if (!defined('ABSPATH')) exit;

/**
 * Order lookup, eligibility and per-item remaining quantities.
 */
final class EWR_Orders {
    const WITHDRAWN_META = '_ewr_withdrawn';
    const REQUESTS_META  = '_ewr_request_ids';

    /**
     * Finds an order by the number the customer sees. Supports plain IDs and
     * sequential-number plugins storing _order_number / _order_number_formatted.
     * @return WC_Order|null
     */
    public static function find_by_number($number) {
        $number = trim(ltrim(trim((string) $number), '#'));
        if ($number === '' || strlen($number) > 64) return null;

        $order = apply_filters('ewr_find_order_by_number', null, $number);
        if ($order instanceof WC_Order) return $order;

        if (ctype_digit($number)) {
            $order = wc_get_order((int) $number);
            if ($order instanceof WC_Order && (string) $order->get_order_number() === $number) return $order;
        }

        $found = wc_get_orders([
            'type'       => 'shop_order',
            'limit'      => 5,
            'return'     => 'objects',
            'meta_query' => [
                'relation' => 'OR',
                ['key' => '_order_number', 'value' => $number],
                ['key' => '_order_number_formatted', 'value' => $number],
            ],
        ]);
        foreach ((array) $found as $o) {
            if ($o instanceof WC_Order && (string) $o->get_order_number() === $number) return $o;
        }
        return null;
    }

    public static function belongs_to_user(WC_Order $order, $user_id) {
        return $user_id > 0 && (int) $order->get_customer_id() === (int) $user_id;
    }

    public static function email_matches(WC_Order $order, $email) {
        $billing = strtolower(trim((string) $order->get_billing_email()));
        return $billing !== '' && hash_equals($billing, strtolower(trim((string) $email)));
    }

    /** Excluded category IDs, including all their sub-categories. */
    private static function excluded_cat_ids() {
        static $ids = null;
        if ($ids !== null) return $ids;
        $ids = [];
        foreach ((array) EWR_Settings::get('excluded_cats') as $id) {
            $id = (int) $id;
            if (!$id) continue;
            $ids[] = $id;
            $children = get_term_children($id, 'product_cat');
            if (!is_wp_error($children)) $ids = array_merge($ids, array_map('intval', $children));
        }
        return $ids = array_values(array_unique($ids));
    }

    public static function item_withdrawable(WC_Order_Item_Product $item, WC_Order $order) {
        $ok       = true;
        $excluded = self::excluded_cat_ids();
        if ($excluded && $item->get_product_id()) {
            $cats = wc_get_product_term_ids($item->get_product_id(), 'product_cat');
            if (array_intersect($cats, $excluded)) $ok = false;
        }
        return (bool) apply_filters('ewr_item_is_withdrawable', $ok, $item, $order);
    }

    /** @return array<int,int> item_id => quantity already covered by withdrawal requests */
    public static function withdrawn(WC_Order $order) {
        $w = $order->get_meta(self::WITHDRAWN_META, true);
        return is_array($w) ? array_map('intval', $w) : [];
    }

    public static function add_withdrawn(WC_Order $order, array $items, $sign = 1) {
        $w = self::withdrawn($order);
        foreach ($items as $item_id => $qty) {
            $w[$item_id] = max(0, ($w[$item_id] ?? 0) + $sign * (int) $qty);
            if (!$w[$item_id]) unset($w[$item_id]);
        }
        $order->update_meta_data(self::WITHDRAWN_META, $w);
    }

    /**
     * @return array<int,array{id:int,name:string,meta:string,qty:int,remaining:int,withdrawable:bool}>
     */
    public static function items(WC_Order $order) {
        $withdrawn = self::withdrawn($order);
        $rows = [];
        foreach ($order->get_items('line_item') as $id => $item) {
            if (!$item instanceof WC_Order_Item_Product) continue;
            $qty      = (int) $item->get_quantity();
            $refunded = abs((int) $order->get_qty_refunded_for_item($id));
            $meta     = wc_display_item_meta($item, ['echo' => false, 'before' => '', 'after' => '', 'separator' => ', ', 'autop' => false, 'label_before' => '', 'label_after' => ': ']);
            $rows[(int) $id] = [
                'id'           => (int) $id,
                'name'         => $item->get_name(),
                'meta'         => trim(wp_strip_all_tags((string) $meta)),
                'qty'          => $qty,
                'remaining'    => max(0, $qty - $refunded - ($withdrawn[$id] ?? 0)),
                'withdrawable' => self::item_withdrawable($item, $order),
            ];
        }
        return $rows;
    }

    public static function has_remaining(WC_Order $order) {
        foreach (self::items($order) as $row) {
            if ($row['withdrawable'] && $row['remaining'] > 0) return true;
        }
        return false;
    }

    /** End of the withdrawal period as a timestamp, or null when it has not started (not delivered). */
    public static function deadline(WC_Order $order) {
        $days = (int) EWR_Settings::get('withdrawal_days');
        if ($days <= 0) return null;
        $completed = $order->get_date_completed();
        $delivered = apply_filters('ewr_delivery_timestamp', $completed ? $completed->getTimestamp() : null, $order);
        if (!$delivered) return null;
        $total = $days + (int) EWR_Settings::get('grace_days');
        // Until the end of the last day, in the shop's timezone.
        $end = (new DateTimeImmutable('@' . (int) $delivered))->setTimezone(wp_timezone())
            ->modify('+' . $total . ' days')->setTime(23, 59, 59);
        return (int) apply_filters('ewr_withdrawal_deadline', $end->getTimestamp(), $order);
    }

    /** @return true|WP_Error */
    public static function check(WC_Order $order) {
        if (!in_array($order->get_status(), (array) EWR_Settings::get('statuses'), true)) {
            return new WP_Error('ewr_status', __('Για την παραγγελία αυτή δεν μπορεί να υποβληθεί ηλεκτρονικά δήλωση υπαναχώρησης στην τρέχουσα κατάστασή της. Επικοινωνήστε μαζί μας.', 'eu-withdrawal-request'));
        }
        $deadline = self::deadline($order);
        if ($deadline && time() > $deadline) {
            /* translators: %s: date */
            return new WP_Error('ewr_expired', sprintf(__('Η προθεσμία υπαναχώρησης για την παραγγελία αυτή έληξε στις %s. Αν πιστεύετε ότι πρόκειται για λάθος, επικοινωνήστε μαζί μας.', 'eu-withdrawal-request'), wp_date('d/m/Y', $deadline)));
        }
        if (!self::has_remaining($order)) {
            return self::withdrawn($order)
                ? new WP_Error('ewr_done', __('Έχει ήδη υποβληθεί δήλωση υπαναχώρησης για όλα τα προϊόντα της παραγγελίας. Θα λάβατε επιβεβαίωση στο email σας.', 'eu-withdrawal-request'))
                : new WP_Error('ewr_none', __('Τα προϊόντα αυτής της παραγγελίας δεν υπόκεινται σε δικαίωμα υπαναχώρησης. Επικοινωνήστε μαζί μας για οποιαδήποτε απορία.', 'eu-withdrawal-request'));
        }
        $result = apply_filters('ewr_order_eligibility', true, $order);
        return $result instanceof WP_Error ? $result : true;
    }
}
