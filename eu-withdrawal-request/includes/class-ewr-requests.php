<?php
if (!defined('ABSPATH')) exit;

/**
 * Stored withdrawal statements (custom post type) and their admin screens.
 */
final class EWR_Requests {
    const CPT = 'ewr_request';

    const STATUSES = [
        'received'   => 'Ελήφθη',
        'processing' => 'Σε επεξεργασία',
        'completed'  => 'Ολοκληρώθηκε (επιστροφή χρημάτων)',
        'rejected'   => 'Απορρίφθηκε',
    ];

    public static function init() {
        add_action('init', [__CLASS__, 'register']);
        add_action('add_meta_boxes', [__CLASS__, 'meta_boxes']);
        add_action('save_post_' . self::CPT, [__CLASS__, 'save'], 10, 2);
        add_filter('manage_' . self::CPT . '_posts_columns', [__CLASS__, 'columns']);
        add_action('manage_' . self::CPT . '_posts_custom_column', [__CLASS__, 'column'], 10, 2);
        add_filter('post_row_actions', [__CLASS__, 'row_actions'], 10, 2);
        add_action('before_delete_post', [__CLASS__, 'before_delete'], 10, 2);
        add_action('wp_trash_post', [__CLASS__, 'on_trash']);
        add_action('untrashed_post', [__CLASS__, 'on_untrash']);
    }

    public static function register() {
        $cap = 'manage_woocommerce';
        register_post_type(self::CPT, [
            'labels' => [
                'name'          => 'Αιτήματα υπαναχώρησης',
                'singular_name' => 'Αίτημα υπαναχώρησης',
                'menu_name'     => 'Υπαναχωρήσεις',
                'all_items'     => 'Υπαναχωρήσεις',
                'edit_item'     => 'Αίτημα υπαναχώρησης',
                'search_items'  => 'Αναζήτηση αιτημάτων',
                'not_found'     => 'Δεν υπάρχουν αιτήματα.',
                'not_found_in_trash' => 'Δεν υπάρχουν αιτήματα στον κάδο.',
            ],
            'public'              => false,
            'publicly_queryable'  => false,
            'exclude_from_search' => true,
            'show_ui'             => true,
            'show_in_menu'        => 'woocommerce',
            'show_in_rest'        => false,
            'supports'            => false,
            'rewrite'             => false,
            'query_var'           => false,
            'map_meta_cap'        => false,
            'capabilities'        => [
                'edit_post' => $cap, 'read_post' => $cap, 'delete_post' => $cap,
                'edit_posts' => $cap, 'edit_others_posts' => $cap, 'publish_posts' => $cap,
                'read_private_posts' => $cap, 'delete_posts' => $cap, 'delete_others_posts' => $cap,
                'delete_published_posts' => $cap, 'edit_published_posts' => $cap,
                'create_posts' => 'do_not_allow',
            ],
        ]);
    }

    /* ------------------------------------------------------------------ create */

    /**
     * @param array $items item_id => qty
     * @return int|WP_Error request (post) ID
     */
    public static function create(WC_Order $order, array $data, array $items) {
        $rows  = EWR_Orders::items($order);
        $lines = [];
        foreach ($items as $item_id => $qty) {
            $row = $rows[$item_id];
            $lines[] = ['item_id' => (int) $item_id, 'name' => $row['name'], 'meta' => $row['meta'], 'qty' => (int) $qty, 'ordered' => $row['qty']];
        }
        $submitted = time();

        $post_id = wp_insert_post([
            'post_type'   => self::CPT,
            'post_status' => 'publish',
            'post_title'  => 'Υπαναχώρηση',
        ], true);
        if (is_wp_error($post_id)) return $post_id;

        $reference = 'WD-' . str_pad((string) $post_id, 6, '0', STR_PAD_LEFT);
        $record = [
            'reference'     => $reference,
            'order_id'      => $order->get_id(),
            'order_number'  => (string) $order->get_order_number(),
            'order_date'    => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0,
            'name'          => $data['name'],
            'email'         => $data['email'],
            'method'        => $data['method'],
            'user_id'       => (int) $data['user_id'],
            'items'         => $lines,
            'full_order'    => self::covers_all($rows, $items),
            'reason'        => $data['reason'],
            'submitted_gmt' => $submitted,
            'ip'            => EWR_Security::client_ip(),
            'user_agent'    => isset($_SERVER['HTTP_USER_AGENT']) ? substr(sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])), 0, 255) : '',
        ];
        $record['statement'] = self::statement($record);

        wp_update_post(['ID' => $post_id, 'post_title' => $reference . ' – #' . $record['order_number'] . ' – ' . $record['name']]);
        foreach ($record as $key => $value) update_post_meta($post_id, '_ewr_' . $key, $value);
        update_post_meta($post_id, '_ewr_status', 'received');

        EWR_Orders::add_withdrawn($order, $items, 1);
        $ids   = (array) $order->get_meta(EWR_Orders::REQUESTS_META, true);
        $ids[] = $post_id;
        $order->update_meta_data(EWR_Orders::REQUESTS_META, array_values(array_unique(array_map('intval', array_filter($ids)))));
        $order->save();
        $order->add_order_note(sprintf(
            "Δήλωση υπαναχώρησης %s υποβλήθηκε στις %s (%s).\n%s",
            $reference,
            self::format_time($submitted),
            $data['method'] === 'account' ? 'λογαριασμός πελάτη' : 'επαλήθευση email με OTP',
            self::items_text($lines)
        ));

        EWR_Emails::customer_ack($post_id);
        EWR_Emails::admin_notice($post_id);
        do_action('ewr_request_created', $post_id, $order, $record);
        return $post_id;
    }

    private static function covers_all(array $rows, array $items) {
        foreach ($rows as $id => $row) {
            if ($row['withdrawable'] && $row['remaining'] > (int) ($items[$id] ?? 0)) return false;
        }
        return true;
    }

    public static function statement(array $r) {
        $text  = sprintf(
            "Με την παρούσα δηλώνω ότι υπαναχωρώ από τη σύμβαση πώλησης των παρακάτω αγαθών της παραγγελίας #%s%s:\n%s\n",
            $r['order_number'],
            $r['order_date'] ? ' της ' . wp_date('d/m/Y', $r['order_date']) : '',
            self::items_text($r['items'])
        );
        $text .= "\nΟνοματεπώνυμο καταναλωτή: " . $r['name'];
        $text .= "\nEmail για την επιβεβαίωση: " . $r['email'];
        $text .= "\nΗμερομηνία και ώρα υποβολής: " . self::format_time($r['submitted_gmt']);
        if ($r['reason'] !== '') $text .= "\nΣχόλιο (προαιρετικό): " . $r['reason'];
        return $text;
    }

    public static function items_text(array $lines) {
        $out = [];
        foreach ($lines as $l) {
            $out[] = '- ' . $l['name'] . ($l['meta'] !== '' ? ' (' . $l['meta'] . ')' : '') . ' × ' . (int) $l['qty'];
        }
        return implode("\n", $out);
    }

    public static function format_time($ts) {
        return wp_date('d/m/Y H:i:s T', (int) $ts);
    }

    public static function get($post_id) {
        $keys = ['reference', 'order_id', 'order_number', 'order_date', 'name', 'email', 'method', 'user_id', 'items', 'full_order', 'reason', 'submitted_gmt', 'ip', 'user_agent', 'statement', 'status', 'admin_note'];
        $r = ['id' => (int) $post_id];
        foreach ($keys as $k) $r[$k] = get_post_meta($post_id, '_ewr_' . $k, true);
        $r['items'] = is_array($r['items']) ? $r['items'] : [];
        return $r;
    }

    /* ------------------------------------------------------------------ admin */

    public static function meta_boxes() {
        add_meta_box('ewr_details', 'Δήλωση υπαναχώρησης', [__CLASS__, 'box_details'], self::CPT, 'normal', 'high');
        add_meta_box('ewr_status', 'Διαχείριση', [__CLASS__, 'box_status'], self::CPT, 'side', 'high');
        remove_meta_box('slugdiv', self::CPT, 'normal');

        $screen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';
        add_meta_box('ewr_order_box', 'Υπαναχώρηση', [__CLASS__, 'box_order'], $screen, 'side', 'default');
    }

    public static function box_details($post) {
        $r = self::get($post->ID);
        $order = wc_get_order((int) $r['order_id']);
        ?>
        <table class="widefat striped" style="border:0">
            <tr><th style="width:220px">Αριθμός αιτήματος</th><td><strong><?php echo esc_html($r['reference']); ?></strong></td></tr>
            <tr><th>Παραγγελία</th><td>
                <?php if ($order) : ?><a href="<?php echo esc_url($order->get_edit_order_url()); ?>">#<?php echo esc_html($r['order_number']); ?></a>
                <?php else : ?>#<?php echo esc_html($r['order_number']); ?> (δεν υπάρχει πλέον)<?php endif; ?>
                <?php if ($r['order_date']) echo ' – ' . esc_html(wp_date('d/m/Y', (int) $r['order_date'])); ?>
            </td></tr>
            <tr><th>Ημερομηνία &amp; ώρα υποβολής</th><td><?php echo esc_html(self::format_time($r['submitted_gmt'])); ?></td></tr>
            <tr><th>Ονοματεπώνυμο</th><td><?php echo esc_html($r['name']); ?></td></tr>
            <tr><th>Email επιβεβαίωσης</th><td><a href="mailto:<?php echo esc_attr($r['email']); ?>"><?php echo esc_html($r['email']); ?></a></td></tr>
            <tr><th>Ταυτοποίηση</th><td><?php echo esc_html(self::method_label($r['method'])); ?><?php if ($r['user_id']) echo ' – <a href="' . esc_url(get_edit_user_link((int) $r['user_id'])) . '">χρήστης #' . (int) $r['user_id'] . '</a>'; ?></td></tr>
            <tr><th>Προϊόντα</th><td>
                <?php foreach ($r['items'] as $l) : ?>
                    <div><?php echo esc_html($l['name']); ?><?php if (!empty($l['meta'])) echo ' <small>(' . esc_html($l['meta']) . ')</small>'; ?> × <strong><?php echo (int) $l['qty']; ?></strong> <small>από <?php echo (int) $l['ordered']; ?></small></div>
                <?php endforeach; ?>
                <?php echo $r['full_order'] ? '<p><em>Όλη η παραγγελία (επιλέξιμα προϊόντα).</em></p>' : '<p><em>Μερική υπαναχώρηση.</em></p>'; ?>
            </td></tr>
            <tr><th>Σχόλιο πελάτη</th><td><?php echo $r['reason'] !== '' ? nl2br(esc_html($r['reason'])) : '—'; ?></td></tr>
            <tr><th>IP / Browser</th><td><code><?php echo esc_html($r['ip']); ?></code><br><small><?php echo esc_html($r['user_agent']); ?></small></td></tr>
            <tr><th>Κείμενο δήλωσης (όπως εστάλη)</th><td><pre style="white-space:pre-wrap;margin:0;font-family:inherit"><?php echo esc_html($r['statement']); ?></pre></td></tr>
        </table>
        <?php
    }

    public static function box_status($post) {
        $r = self::get($post->ID);
        wp_nonce_field('ewr_save_' . $post->ID, 'ewr_nonce');
        ?>
        <p><label for="ewr-status"><strong>Κατάσταση</strong></label><br>
            <select id="ewr-status" name="ewr_status" style="width:100%">
                <?php foreach (self::STATUSES as $k => $label) : ?>
                    <option value="<?php echo esc_attr($k); ?>" <?php selected($r['status'] ?: 'received', $k); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select></p>
        <p class="description">Η «Απόρριψη» απελευθερώνει τις ποσότητες ώστε ο πελάτης να μπορεί να υποβάλει ξανά.</p>
        <p><label for="ewr-note"><strong>Εσωτερική σημείωση</strong></label>
            <textarea id="ewr-note" name="ewr_admin_note" rows="4" style="width:100%"><?php echo esc_textarea((string) $r['admin_note']); ?></textarea></p>
        <p class="description">Χρησιμοποιήστε το κουμπί «Ενημέρωση» για αποθήκευση.</p>
        <?php
    }

    public static function box_order($post_or_order) {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID ?? 0);
        if (!$order) return;
        $ids = array_filter(array_map('intval', (array) $order->get_meta(EWR_Orders::REQUESTS_META, true)));
        if (!$ids) { echo '<p>Δεν υπάρχει δήλωση υπαναχώρησης.</p>'; return; }
        echo '<ul style="margin:0">';
        foreach ($ids as $id) {
            if (get_post_type($id) !== self::CPT) continue;
            $r = self::get($id);
            printf('<li><a href="%s">%s</a> – %s<br><small>%s</small></li>',
                esc_url(get_edit_post_link($id)),
                esc_html($r['reference']),
                esc_html(self::STATUSES[$r['status']] ?? $r['status']),
                esc_html(self::format_time($r['submitted_gmt'])));
        }
        echo '</ul>';
    }

    public static function save($post_id, $post) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) return;
        if (!isset($_POST['ewr_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ewr_nonce'])), 'ewr_save_' . $post_id)) return;
        if (!current_user_can('manage_woocommerce')) return;

        update_post_meta($post_id, '_ewr_admin_note', sanitize_textarea_field(wp_unslash($_POST['ewr_admin_note'] ?? '')));

        $new = sanitize_key(wp_unslash($_POST['ewr_status'] ?? ''));
        $old = get_post_meta($post_id, '_ewr_status', true) ?: 'received';
        if (!isset(self::STATUSES[$new]) || $new === $old) return;

        update_post_meta($post_id, '_ewr_status', $new);
        $r = self::get($post_id);
        $order = wc_get_order((int) $r['order_id']);
        if (!$order) return;

        // Rejected requests no longer hold their quantities; un-rejecting takes them back.
        if ($new === 'rejected' || $old === 'rejected') {
            self::shift_quantities($order, $r, $new === 'rejected' ? -1 : 1);
            $order->save();
        }
        $order->add_order_note(sprintf('Υπαναχώρηση %s: η κατάσταση άλλαξε σε «%s».', $r['reference'], self::STATUSES[$new]));
        do_action('ewr_request_status_changed', $post_id, $new, $old, $order);
    }

    private static function shift_quantities(WC_Order $order, array $r, $sign) {
        $items = [];
        foreach ($r['items'] as $l) $items[(int) $l['item_id']] = (int) $l['qty'];
        EWR_Orders::add_withdrawn($order, $items, $sign);
    }

    /** Trashing / deleting a request that still holds quantities releases them. */
    public static function on_trash($post_id) {
        if (get_post_type($post_id) !== self::CPT) return;
        if ((get_post_meta($post_id, '_ewr_status', true) ?: 'received') === 'rejected') return;
        $r = self::get($post_id);
        if ($order = wc_get_order((int) $r['order_id'])) { self::shift_quantities($order, $r, -1); $order->save(); }
    }

    public static function on_untrash($post_id) {
        if (get_post_type($post_id) !== self::CPT) return;
        if ((get_post_meta($post_id, '_ewr_status', true) ?: 'received') === 'rejected') return;
        $r = self::get($post_id);
        if ($order = wc_get_order((int) $r['order_id'])) { self::shift_quantities($order, $r, 1); $order->save(); }
    }

    public static function before_delete($post_id, $post = null) {
        $post = $post ?: get_post($post_id);
        if (!$post || $post->post_type !== self::CPT || $post->post_status === 'trash') return;
        self::on_trash($post_id);
    }

    public static function columns($cols) {
        return [
            'cb'          => $cols['cb'] ?? '<input type="checkbox">',
            'title'       => 'Αίτημα',
            'ewr_order'   => 'Παραγγελία',
            'ewr_email'   => 'Email',
            'ewr_scope'   => 'Εύρος',
            'ewr_method'  => 'Ταυτοποίηση',
            'ewr_date'    => 'Υποβολή',
            'ewr_status'  => 'Κατάσταση',
        ];
    }

    public static function column($col, $post_id) {
        $r = self::get($post_id);
        switch ($col) {
            case 'ewr_order':
                $order = wc_get_order((int) $r['order_id']);
                echo $order ? '<a href="' . esc_url($order->get_edit_order_url()) . '">#' . esc_html($r['order_number']) . '</a>' : '#' . esc_html($r['order_number']);
                break;
            case 'ewr_email':  echo esc_html($r['email']); break;
            case 'ewr_scope':  echo $r['full_order'] ? 'Όλη η παραγγελία' : 'Μερική'; break;
            case 'ewr_method': echo esc_html(self::method_label($r['method'])); break;
            case 'ewr_date':   echo esc_html(self::format_time($r['submitted_gmt'])); break;
            case 'ewr_status': echo esc_html(self::STATUSES[$r['status']] ?? $r['status']); break;
        }
    }

    public static function row_actions($actions, $post) {
        if ($post->post_type === self::CPT) unset($actions['inline hide-if-no-js'], $actions['view']);
        return $actions;
    }

    public static function method_label($method) {
        return $method === 'account' ? 'Λογαριασμός πελάτη' : 'Email + OTP';
    }
}
