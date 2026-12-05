<?php
/**
 * Wedding rings ("Βέρες") configurator.
 *
 * Used for product categories whose type is set to "Βέρες" in
 * WooCommerce > Jewelry Configurator. Per product:
 *   - pair price  = the normal WooCommerce price,
 *   - men's / women's single ring price = optional fields (empty = not sold alone),
 *   - available colours (from a shop-wide list) with an optional photo per colour.
 * The customer picks pair / men's / women's ring, colour, ring size(s) and optional
 * name engraving per ring.
 */
if (!defined('ABSPATH')) exit;

final class JPC_Wedding {
    const MODE = 'wedding';
    const COLORS_OPTION = 'jpc_wedding_colors';
    const MATERIAL_OPTION = 'jpc_wedding_material';
    const ENGRAVE_MAX_OPTION = 'jpc_wedding_engrave_max';
    const ENGRAVE_FEE_OPTION = 'jpc_wedding_engrave_fee';

    const PRICE_KEYS = ['men' => '_jpc_w_price_men', 'women' => '_jpc_w_price_women'];
    /**
     * Extra karats with their own prices. 14K is the base: the normal WooCommerce price for
     * the pair + PRICE_KEYS. Order here = order in the customer's dropdown.
     */
    const EXTRA_KARAT_PRICE_KEYS = [
        '9'  => ['pair' => '_jpc_w9_price_pair', 'men' => '_jpc_w9_price_men', 'women' => '_jpc_w9_price_women'],
        '18' => ['pair' => '_jpc_w18_price_pair', 'men' => '_jpc_w18_price_men', 'women' => '_jpc_w18_price_women'],
    ];
    const KARAT_ORDER = ['9', '14', '18'];
    const MATERIAL_OPTIONS = ['9' => 'jpc_wedding_material_9', '14' => 'jpc_wedding_material', '18' => 'jpc_wedding_material_18'];
    const PRODUCT_COLORS_KEY = '_jpc_w_colors';
    const PRODUCT_COLOR_IMAGES_KEY = '_jpc_w_color_images';
    /** Photos for a men's + women's colour combination: ['men_key|women_key' => attachment id]. */
    const PRODUCT_COMBO_IMAGES_KEY = '_jpc_w_combo_images';
    /** Colours shown in the product's main photo: ['men' => key, 'women' => key], preselected. */
    const PRODUCT_DEFAULT_COLORS_KEY = '_jpc_w_default_colors';

    const OPTION_LABELS = ['pair' => 'Ζευγάρι βερών (ανδρική + γυναικεία)', 'men' => 'Ανδρική βέρα', 'women' => 'Γυναικεία βέρα'];
    const RING_LABELS = ['men' => 'ανδρικής', 'women' => 'γυναικείας'];

    public static function init() {
        add_filter('woocommerce_product_data_tabs', [__CLASS__, 'product_tab']);
        add_action('woocommerce_product_data_panels', [__CLASS__, 'product_panel']);
        add_action('woocommerce_admin_process_product_object', [__CLASS__, 'save_product']);
        add_action('admin_init', [__CLASS__, 'register_settings']);
        add_action('admin_init', [__CLASS__, 'merge_default_colors']);
        // EU Withdrawal Request plugin: engraved (personalised) rings cannot be withdrawn.
        add_filter('ewr_item_is_withdrawable', [__CLASS__, 'withdrawable'], 10, 3);
    }

    /* ------------------------------------------------------------------
     * Settings
     * ------------------------------------------------------------------ */
    public static function register_settings() {
        register_setting('jpc_settings', self::COLORS_OPTION, ['type' => 'array', 'sanitize_callback' => [__CLASS__, 'sanitize_colors'], 'default' => self::default_colors()]);
        register_setting('jpc_settings', self::MATERIAL_OPTION, ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Χρυσός 14K']);
        register_setting('jpc_settings', self::MATERIAL_OPTIONS['18'], ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Χρυσός 18K']);
        register_setting('jpc_settings', self::MATERIAL_OPTIONS['9'], ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field', 'default' => 'Χρυσός 9K']);
        register_setting('jpc_settings', self::ENGRAVE_MAX_OPTION, ['type' => 'integer', 'sanitize_callback' => [__CLASS__, 'sanitize_max'], 'default' => 20]);
        register_setting('jpc_settings', self::ENGRAVE_FEE_OPTION, ['type' => 'string', 'sanitize_callback' => [__CLASS__, 'sanitize_fee'], 'default' => '']);
    }
    public static function default_colors() {
        return [
            ['key' => 'yellow', 'name' => 'Κίτρινο', 'c1' => '#d9bb58', 'c2' => ''],
            ['key' => 'white', 'name' => 'Λευκό', 'c1' => '#e3e3e3', 'c2' => ''],
            ['key' => 'rose', 'name' => 'Ροζ', 'c1' => '#e0a58c', 'c2' => ''],
            ['key' => 'yellow-white', 'name' => 'Κίτρινο - Λευκό', 'c1' => '#d9bb58', 'c2' => '#e3e3e3'],
            ['key' => 'white-yellow', 'name' => 'Λευκό - Κίτρινο', 'c1' => '#e3e3e3', 'c2' => '#d9bb58'],
            ['key' => 'yellow-rose', 'name' => 'Κίτρινο - Ροζ', 'c1' => '#d9bb58', 'c2' => '#e0a58c'],
            ['key' => 'rose-yellow', 'name' => 'Ροζ - Κίτρινο', 'c1' => '#e0a58c', 'c2' => '#d9bb58'],
            ['key' => 'white-rose', 'name' => 'Λευκό - Ροζ', 'c1' => '#e3e3e3', 'c2' => '#e0a58c'],
            ['key' => 'rose-white', 'name' => 'Ροζ - Λευκό', 'c1' => '#e0a58c', 'c2' => '#e3e3e3'],
        ];
    }
    /**
     * One-time (1.4.2): bring a saved colour list to the 9 standard colours in the standard
     * order. Existing colours keep their key (so products keep them and their photos), found
     * by key or by name; missing ones are added; any custom colours go after them.
     */
    public static function merge_default_colors() {
        if (get_option('jpc_wedding_colors_merged') === '1') return;
        $saved = get_option(self::COLORS_OPTION, null);
        if (is_array($saved)) {
            $norm = static function ($name) { return mb_strtolower(preg_replace('/\s*[-–—]\s*/u', '-', trim((string) $name))); };
            $merged = [];
            $used = [];
            foreach (self::default_colors() as $default) {
                $match = null;
                foreach ($saved as $i => $color) {
                    if (isset($used[$i]) || !is_array($color)) continue;
                    if (($color['key'] ?? '') === $default['key'] || $norm($color['name'] ?? '') === $norm($default['name'])) { $match = $i; break; }
                }
                if ($match === null) { $merged[] = $default; continue; }
                $used[$match] = true;
                $merged[] = $saved[$match];
            }
            foreach ($saved as $i => $color) if (!isset($used[$i]) && is_array($color)) $merged[] = $color;
            update_option(self::COLORS_OPTION, $merged);
        }
        update_option('jpc_wedding_colors_merged', '1', false);
    }
    /** Shop-wide colour list: [['key','name','c1','c2'], ...]. */
    public static function colors() {
        $colors = get_option(self::COLORS_OPTION, null);
        if (!is_array($colors)) return self::default_colors();
        return $colors;
    }
    public static function color($key) {
        foreach (self::colors() as $color) if ($color['key'] === $key) return $color;
        return null;
    }
    public static function sanitize_colors($value) {
        $result = [];
        $keys = [];
        if (!is_array($value)) return $result;
        foreach (array_values($value) as $i => $row) {
            if (!is_array($row)) continue;
            $name = sanitize_text_field($row['name'] ?? '');
            if ($name === '') continue;
            $key = sanitize_key($row['key'] ?? '');
            // Keys are referenced by products, so an existing key never changes.
            if ($key === '' || isset($keys[$key])) $key = 'c' . substr(md5($name . '|' . $i . '|' . microtime()), 0, 8);
            $keys[$key] = true;
            $c1 = sanitize_hex_color($row['c1'] ?? '') ?: '#cccccc';
            $c2 = !empty($row['two']) ? (sanitize_hex_color($row['c2'] ?? '') ?: '') : '';
            $result[] = ['key' => $key, 'name' => $name, 'c1' => $c1, 'c2' => $c2];
        }
        return $result;
    }
    public static function sanitize_max($value) {
        $value = absint($value);
        return $value > 0 ? min($value, 100) : 20;
    }
    public static function sanitize_fee($value) {
        $value = trim(str_replace(',', '.', (string) $value));
        return is_numeric($value) && (float) $value > 0 ? wc_format_decimal($value) : '';
    }
    public static function engrave_max() {
        return self::sanitize_max(get_option(self::ENGRAVE_MAX_OPTION, 20));
    }
    public static function engrave_fee() {
        $fee = get_option(self::ENGRAVE_FEE_OPTION, '');
        return is_numeric($fee) && (float) $fee > 0 ? (float) $fee : 0.0;
    }
    /** Material text for a karat ('9', '14' or '18'), shown to the customer and on orders. */
    public static function material($karat = '14') {
        $karat = isset(self::MATERIAL_OPTIONS[$karat]) ? $karat : '14';
        return (string) get_option(self::MATERIAL_OPTIONS[$karat], 'Χρυσός ' . $karat . 'K');
    }
    /** Section printed inside the plugin's settings form. */
    public static function settings_section() {
        $colors = self::colors();
        echo '<h2>Βέρες</h2>';
        echo '<p>Ισχύουν για κατηγορίες με Τύπο «Βέρες» στον πίνακα παραπάνω. Σε κάθε προϊόν, στην καρτέλα «Βέρες», ορίζετε τιμές ανδρικής/γυναικείας και ποια χρώματα διαθέτει.</p>';
        echo '<table class="form-table"><tbody>';
        echo '<tr><th scope="row"><label for="jpc_w_material">Υλικό</label></th><td><input type="text" id="jpc_w_material" class="regular-text" name="' . esc_attr(self::MATERIAL_OPTION) . '" value="' . esc_attr(self::material()) . '"><p class="description">Εμφανίζεται στον πελάτη και στην παραγγελία (π.χ. «Χρυσός 14K»).</p></td></tr>';
        foreach (['9', '18'] as $karat) {
            echo '<tr><th scope="row"><label for="jpc_w_material_' . $karat . '">Υλικό ' . $karat . 'K</label></th><td><input type="text" id="jpc_w_material_' . $karat . '" class="regular-text" name="' . esc_attr(self::MATERIAL_OPTIONS[$karat]) . '" value="' . esc_attr(self::material($karat)) . '"><p class="description">Για προϊόντα που έχουν και τιμές ' . $karat . 'K: ο πελάτης διαλέγει καράτια από dropdown.</p></td></tr>';
        }
        echo '<tr><th scope="row"><label for="jpc_w_max">Χάραξη: μέγιστοι χαρακτήρες</label></th><td><input type="number" min="1" max="100" id="jpc_w_max" name="' . esc_attr(self::ENGRAVE_MAX_OPTION) . '" value="' . esc_attr(self::engrave_max()) . '" style="width:80px"></td></tr>';
        echo '<tr><th scope="row"><label for="jpc_w_fee">Χάραξη: χρέωση ανά βέρα (' . esc_html(get_woocommerce_currency_symbol()) . ')</label></th><td><input type="text" id="jpc_w_fee" name="' . esc_attr(self::ENGRAVE_FEE_OPTION) . '" value="' . esc_attr(get_option(self::ENGRAVE_FEE_OPTION, '')) . '" placeholder="Δωρεάν" style="width:100px"><p class="description">Κενό = δωρεάν χάραξη.</p></td></tr>';
        echo '</tbody></table>';
        echo '<h3>Χρώματα βερών</h3><p class="description">Τα χρώματα που μπορείτε να ενεργοποιήσετε σε κάθε προϊόν, με τη σειρά που εμφανίζονται (↑ ↓ για αλλαγή σειράς). Για δίχρωμα σχέδια τσεκάρετε «Δίχρωμο» και διαλέξτε το 2ο χρώμα του δείγματος.</p>';
        echo '<table class="widefat striped" id="jpc_w_colors" style="max-width:720px"><thead><tr><th>Όνομα</th><th>Χρώμα</th><th>Δίχρωμο</th><th>2ο χρώμα</th><th></th></tr></thead><tbody>';
        $base = esc_attr(self::COLORS_OPTION);
        $row = static function ($i, $c) use ($base) {
            $two = !empty($c['c2']);
            return '<tr class="jpc-w-color">'
                . '<td><input type="hidden" name="' . $base . '[' . $i . '][key]" value="' . esc_attr($c['key']) . '"><input type="text" name="' . $base . '[' . $i . '][name]" value="' . esc_attr($c['name']) . '" placeholder="π.χ. Ροζ - Λευκό"></td>'
                . '<td><input type="color" name="' . $base . '[' . $i . '][c1]" value="' . esc_attr($c['c1'] ?: '#cccccc') . '"></td>'
                . '<td><input type="checkbox" name="' . $base . '[' . $i . '][two]" value="1" ' . checked($two, true, false) . '></td>'
                . '<td><input type="color" name="' . $base . '[' . $i . '][c2]" value="' . esc_attr($c['c2'] ?: '#e3e3e3') . '"></td>'
                . '<td style="white-space:nowrap"><button type="button" class="button-link jpc-w-up" aria-label="Μετακίνηση πάνω" title="Πάνω">↑</button> <button type="button" class="button-link jpc-w-down" aria-label="Μετακίνηση κάτω" title="Κάτω">↓</button> &nbsp; <button type="button" class="button-link jpc-w-remove" aria-label="Διαγραφή" title="Διαγραφή">✕</button></td></tr>';
        };
        foreach ($colors as $i => $c) echo $row($i, $c); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        echo '</tbody></table>';
        echo '<p><button type="button" class="button" id="jpc_w_add_color">+ Προσθήκη χρώματος</button></p>';
        // Keeps an empty list saveable.
        echo '<input type="hidden" name="' . $base . '[__empty]" value="">';
        $template = $row('__i__', ['key' => '', 'name' => '', 'c1' => '#cccccc', 'c2' => '']);
        ?>
        <script>
        (function () {
          var table = document.querySelector('#jpc_w_colors tbody');
          var template = <?php echo wp_json_encode($template); ?>;
          var next = <?php echo (int) count($colors); ?> + 1000;
          document.getElementById('jpc_w_add_color').addEventListener('click', function () {
            table.insertAdjacentHTML('beforeend', template.replace(/__i__/g, String(next++)));
          });
          table.addEventListener('click', function (e) {
            var tr = e.target.closest('tr');
            // The saved order is the row order (the form posts rows in document order).
            if (e.target.classList.contains('jpc-w-up') && tr.previousElementSibling) tr.parentNode.insertBefore(tr, tr.previousElementSibling);
            if (e.target.classList.contains('jpc-w-down') && tr.nextElementSibling) tr.parentNode.insertBefore(tr.nextElementSibling, tr);
            if (e.target.classList.contains('jpc-w-remove')) {
              if (window.confirm('Διαγραφή χρώματος; Θα αφαιρεθεί και από τα προϊόντα που το έχουν.')) e.target.closest('tr').remove();
            }
          });
        })();
        </script>
        <?php
    }

    /* ------------------------------------------------------------------
     * Product admin: "Βέρες" tab
     * ------------------------------------------------------------------ */
    public static function product_tab($tabs) {
        $tabs['jpc_wedding'] = ['label' => 'Βέρες', 'target' => 'jpc_wedding_data', 'class' => ['show_if_simple'], 'priority' => 25];
        return $tabs;
    }
    public static function product_panel() {
        global $product_object;
        $product = $product_object;
        echo '<div id="jpc_wedding_data" class="panel woocommerce_options_panel hidden">';
        echo '<div class="options_group"><p class="form-field"><span class="description" style="margin-left:0">Ισχύει μόνο για προϊόντα σε κατηγορία με Τύπο «Βέρες». <strong>Η κανονική τιμή του προϊόντος (καρτέλα Γενικά) είναι η τιμή του ζευγαριού.</strong></span></p>';
        foreach (self::PRICE_KEYS as $ring => $key) {
            woocommerce_wp_text_input([
                'id' => $key,
                'label' => 'Τιμή μόνο ' . self::RING_LABELS[$ring] . ' (' . get_woocommerce_currency_symbol() . ')',
                'placeholder' => 'Δεν πωλείται μόνη',
                'desc_tip' => true,
                'description' => 'Κενό = η ' . ($ring === 'men' ? 'ανδρική' : 'γυναικεία') . ' βέρα δεν πωλείται μόνη της, μόνο στο ζευγάρι.',
                'data_type' => 'price',
                'value' => $product ? $product->get_meta($key, true, 'edit') : '',
            ]);
        }
        foreach (self::EXTRA_KARAT_PRICE_KEYS as $karat => $keys) {
            echo '</div><div class="options_group"><p class="form-field"><span class="description" style="margin-left:0"><strong>Τιμές ' . $karat . 'K</strong> (προαιρετικά): αν συμπληρωθούν, ο πελάτης μπορεί να διαλέξει ' . $karat . 'K. Κενή τιμή = δεν διατίθεται σε ' . $karat . 'K (για μεμονωμένες: μόνο σε ζευγάρι).</span></p>';
            foreach ($keys as $what => $key) {
                woocommerce_wp_text_input([
                    'id' => $key,
                    'label' => ($what === 'pair' ? 'Τιμή ζευγαριού ' . $karat . 'K' : 'Τιμή μόνο ' . self::RING_LABELS[$what] . ' ' . $karat . 'K') . ' (' . get_woocommerce_currency_symbol() . ')',
                    'placeholder' => $what === 'pair' ? 'Δεν διατίθεται σε ' . $karat . 'K' : 'Δεν πωλείται μόνη',
                    'data_type' => 'price',
                    'value' => $product ? $product->get_meta($key, true, 'edit') : '',
                ]);
            }
        }
        echo '</div><div class="options_group"><p class="form-field"><label>Διαθέσιμα χρώματα</label><span class="description" style="display:block">Τσεκάρετε τα χρώματα του σχεδίου. Προαιρετικά, φωτογραφία ανά χρώμα: εμφανίζεται στη θέση της βασικής φωτογραφίας όταν ο πελάτης το επιλέγει. Κανένα χρώμα = δεν εμφανίζεται επιλογή χρώματος. Νέα χρώματα και σειρά: <a href="' . esc_url(admin_url('admin.php?page=jpc-settings#jpc_w_colors')) . '" target="_blank">WooCommerce → Jewelry Configurator → Χρώματα βερών</a>.</span></p>';
        $selected = $product ? (array) $product->get_meta(self::PRODUCT_COLORS_KEY, true, 'edit') : [];
        $images = $product ? (array) $product->get_meta(self::PRODUCT_COLOR_IMAGES_KEY, true, 'edit') : [];
        foreach (self::colors() as $color) {
            $key = $color['key'];
            $image_id = isset($images[$key]) ? (int) $images[$key] : 0;
            $preview = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '';
            $field_id = 'jpc_w_img_' . $key;
            echo '<p class="form-field"><label><input type="checkbox" name="jpc_w_colors[]" value="' . esc_attr($key) . '" ' . checked(in_array($key, $selected, true), true, false) . '> '
                . '<span style="display:inline-block;width:14px;height:14px;border-radius:3px;vertical-align:middle;background:' . esc_attr(self::swatch_css($color)) . '"></span> ' . esc_html($color['name']) . '</label>';
            echo '<input type="hidden" id="' . esc_attr($field_id) . '" name="jpc_w_images[' . esc_attr($key) . ']" value="' . esc_attr($image_id ?: '') . '">';
            echo '<button type="button" class="button jpc-media-select" data-target="#' . esc_attr($field_id) . '">Φωτογραφία</button> ';
            echo '<button type="button" class="button jpc-media-clear" data-target="#' . esc_attr($field_id) . '"' . ($image_id ? '' : ' style="display:none;"') . '>Καθαρισμός</button>';
            echo '<span class="jpc-media-preview" style="display:inline-block;margin-left:8px;vertical-align:middle">' . ($preview ? '<img src="' . esc_url($preview) . '" alt="" style="max-width:40px;height:auto;border:1px solid #ddd">' : '') . '</span></p>';
        }
        echo '</div>';
        self::default_colors_panel($product);
        self::combo_images_panel($product);
        echo '</div>';
    }
    /** Stored starting colours, ['men' => key|'', 'women' => key|'']. */
    public static function start_colors($product) {
        $stored = $product ? $product->get_meta(self::PRODUCT_DEFAULT_COLORS_KEY, true) : [];
        $stored = is_array($stored) ? $stored : [];
        return ['men' => (string) ($stored['men'] ?? ''), 'women' => (string) ($stored['women'] ?? '')];
    }
    /** "Αρχικά χρώματα": the colours the main product photo shows, preselected on the page. */
    private static function default_colors_panel($product) {
        $defaults = self::start_colors($product);
        $options = static function ($selected) {
            $html = '<option value="">— κανένα —</option>';
            foreach (self::colors() as $c) $html .= '<option value="' . esc_attr($c['key']) . '"' . selected($selected, $c['key'], false) . '>' . esc_html($c['name']) . '</option>';
            return $html;
        };
        echo '<div class="options_group jpc-w-combos"><p class="form-field jpc-w-combo-row"><label>Αρχικά χρώματα</label>'
            . '<span class="jpc-w-combo-part">Ανδρική <select name="jpc_w_default[men]" aria-label="Αρχικό χρώμα ανδρικής">' . $options($defaults['men']) . '</select></span>'
            . '<span class="jpc-w-combo-part">+ Γυναικεία <select name="jpc_w_default[women]" aria-label="Αρχικό χρώμα γυναικείας">' . $options($defaults['women']) . '</select></span></p>'
            . '<p class="form-field"><span class="description" style="margin-left:0">Τα χρώματα που φαίνονται στη <strong>βασική φωτογραφία</strong> του προϊόντος: η σελίδα ανοίγει με αυτά επιλεγμένα και, όσο μένουν αυτά, δείχνει τη βασική φωτογραφία. Πρέπει να είναι από τα διαθέσιμα χρώματα του προϊόντος.</span></p></div>';
    }
    /** "Φωτογραφίες συνδυασμών": men's colour + women's colour → photo. */
    private static function combo_images_panel($product) {
        $colors = self::colors();
        $combos = $product ? $product->get_meta(self::PRODUCT_COMBO_IMAGES_KEY, true, 'edit') : [];
        if (!is_array($combos)) $combos = []; // never saved yet: get_meta() returns ''
        echo '<style>'
            . '.jpc-w-combos .jpc-w-combo-row{display:flex;flex-wrap:wrap;align-items:center;gap:6px 14px}'
            . '.jpc-w-combos .jpc-w-combo-part{display:inline-flex;align-items:center;gap:6px;white-space:nowrap}'
            . '.woocommerce_options_panel .jpc-w-combos .jpc-w-combo-row select{float:none;width:auto;min-width:150px;margin:0}'
            . '.jpc-w-combos .jpc-media-preview img{display:block;max-width:40px!important;padding:0!important}'
            . '.jpc-w-combos .jpc-w-combo-remove{color:#b32d2e;text-decoration:none;font-size:16px}'
            . '</style>';
        echo '<div class="options_group jpc-w-combos"><p class="form-field"><label>Φωτογραφίες συνδυασμών</label><span class="description" style="display:block">Προαιρετικά: φωτογραφία για όταν ο πελάτης διαλέγει <em>διαφορετικό</em> χρώμα στην ανδρική και στη γυναικεία (π.χ. ανδρική Κίτρινο + γυναικεία Ροζ - Λευκό). Για συνδυασμούς χωρίς δική τους φωτογραφία δείχνεται η φωτογραφία του χρώματος που επιλέχθηκε τελευταίο.</span></p>';
        $row = static function ($i, $men, $women, $image_id) use ($colors) {
            $options = static function ($selected) use ($colors) {
                $html = '<option value="">—</option>';
                foreach ($colors as $c) $html .= '<option value="' . esc_attr($c['key']) . '"' . selected($selected, $c['key'], false) . '>' . esc_html($c['name']) . '</option>';
                return $html;
            };
            $field_id = 'jpc_w_combo_img_' . $i;
            $preview = $image_id ? wp_get_attachment_image_url($image_id, 'thumbnail') : '';
            // One line per combination. WooCommerce floats every <label> in this panel into the
            // left column, so only the row title is a label; the rest are inline spans.
            return '<p class="form-field jpc-w-combo-row"><label>Συνδυασμός</label>'
                . '<span class="jpc-w-combo-part">Ανδρική <select name="jpc_w_combo[' . $i . '][men]" aria-label="Χρώμα ανδρικής">' . $options($men) . '</select></span>'
                . '<span class="jpc-w-combo-part">+ Γυναικεία <select name="jpc_w_combo[' . $i . '][women]" aria-label="Χρώμα γυναικείας">' . $options($women) . '</select></span>'
                . '<span class="jpc-w-combo-part">→ '
                . '<input type="hidden" id="' . esc_attr($field_id) . '" name="jpc_w_combo[' . $i . '][image]" value="' . esc_attr($image_id ?: '') . '">'
                . '<button type="button" class="button jpc-media-select" data-target="#' . esc_attr($field_id) . '">Φωτογραφία</button> '
                . '<button type="button" class="button jpc-media-clear" data-target="#' . esc_attr($field_id) . '"' . ($image_id ? '' : ' style="display:none;"') . '>Καθαρισμός</button> '
                . '<span class="jpc-media-preview">' . ($preview ? '<img src="' . esc_url($preview) . '" alt="" style="max-width:40px;height:auto;border:1px solid #ddd">' : '') . '</span>'
                . '<button type="button" class="button-link jpc-w-combo-remove" aria-label="Διαγραφή συνδυασμού">✕</button></span></p>';
        };
        echo '<div class="jpc-w-combo-list">';
        $i = 0;
        foreach ($combos as $pair => $image_id) {
            [$men, $women] = array_pad(explode('|', (string) $pair, 2), 2, '');
            echo $row($i++, $men, $women, (int) $image_id); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
        echo '</div><p class="form-field"><button type="button" class="button" id="jpc_w_combo_add">+ Προσθήκη συνδυασμού</button></p>';
        echo '<input type="hidden" name="jpc_w_combo[__present]" value="1">';
        ?>
        <script>
        (function () {
          var list = document.querySelector('.jpc-w-combo-list');
          var template = <?php echo wp_json_encode($row('__i__', '', '', 0)); ?>;
          var next = <?php echo (int) $i; ?> + 1000;
          document.getElementById('jpc_w_combo_add').addEventListener('click', function () {
            list.insertAdjacentHTML('beforeend', template.replace(/__i__/g, String(next++)));
          });
          list.addEventListener('click', function (e) {
            if (e.target.classList.contains('jpc-w-combo-remove')) e.target.closest('.jpc-w-combo-row').remove();
          });
        })();
        </script>
        <?php
        echo '</div>';
    }
    public static function save_product($product) {
        if (!$product || !$product->is_type('simple')) return;
        $keys = array_values(self::PRICE_KEYS);
        foreach (self::EXTRA_KARAT_PRICE_KEYS as $karat_keys) $keys = array_merge($keys, array_values($karat_keys));
        foreach ($keys as $key) {
            if (!array_key_exists($key, $_POST) || !is_scalar($_POST[$key])) continue;
            $raw = trim((string) wc_clean(wp_unslash($_POST[$key])));
            $decimal = $raw === '' ? '' : wc_format_decimal($raw);
            $product->delete_meta_data($key);
            if ($decimal !== '' && is_numeric($decimal) && (float) $decimal > 0) $product->add_meta_data($key, $decimal, true);
        }
        // Only touch colours when the tab was on the page (it always is on the edit screen).
        if (!isset($_POST['jpc_w_images']) && !isset($_POST['jpc_w_colors'])) return;
        $valid = array_column(self::colors(), 'key');
        $chosen = isset($_POST['jpc_w_colors']) && is_array($_POST['jpc_w_colors'])
            ? array_values(array_intersect($valid, array_map('sanitize_key', wp_unslash($_POST['jpc_w_colors'])))) : [];
        $images = [];
        if (isset($_POST['jpc_w_images']) && is_array($_POST['jpc_w_images'])) {
            foreach (wp_unslash($_POST['jpc_w_images']) as $key => $id) {
                $key = sanitize_key($key);
                if (in_array($key, $valid, true) && absint($id)) $images[$key] = absint($id);
            }
        }
        $product->update_meta_data(self::PRODUCT_COLORS_KEY, $chosen);
        $product->update_meta_data(self::PRODUCT_COLOR_IMAGES_KEY, $images);
        if (isset($_POST['jpc_w_default']) && is_array($_POST['jpc_w_default'])) {
            $default = [];
            foreach (['men', 'women'] as $ring) {
                $key = sanitize_key(wp_unslash($_POST['jpc_w_default'][$ring] ?? ''));
                // Only a colour the product offers can be preselected.
                $default[$ring] = in_array($key, $chosen, true) ? $key : '';
            }
            $product->update_meta_data(self::PRODUCT_DEFAULT_COLORS_KEY, $default);
        }
        if (isset($_POST['jpc_w_combo']) && is_array($_POST['jpc_w_combo'])) {
            $combos = [];
            foreach (wp_unslash($_POST['jpc_w_combo']) as $row) {
                if (!is_array($row)) continue;
                $men = sanitize_key($row['men'] ?? '');
                $women = sanitize_key($row['women'] ?? '');
                $image_id = absint($row['image'] ?? 0);
                // Same colour on both rings uses that colour's own photo.
                if ($image_id && $men !== $women && in_array($men, $valid, true) && in_array($women, $valid, true)) $combos[$men . '|' . $women] = $image_id;
            }
            $product->update_meta_data(self::PRODUCT_COMBO_IMAGES_KEY, $combos);
        }
    }

    /* ------------------------------------------------------------------
     * Product data
     * ------------------------------------------------------------------ */
    public static function is_wedding($product_id) {
        if (!$product_id || !JPC_Product_Configurator::matches($product_id)) return false;
        $fields = JPC_Product_Configurator::resolve_category_fields($product_id);
        return ($fields['mode'] ?? '') === self::MODE;
    }
    /** Raw (not display) prices: ['pair' => 1500.0, 'men' => 800.0, ...]; unavailable options absent. */
    public static function prices($product, $karat = '14') {
        $prices = [];
        if (!$product || !$product->is_type('simple')) return $prices;
        if (isset(self::EXTRA_KARAT_PRICE_KEYS[$karat])) {
            foreach (self::EXTRA_KARAT_PRICE_KEYS[$karat] as $what => $key) {
                $value = $product->get_meta($key, true, 'edit');
                if (is_numeric($value) && (float) $value > 0) $prices[$what] = (float) $value;
            }
            return $prices;
        }
        $pair = $product->get_price('edit');
        if ($pair !== '' && is_numeric($pair) && (float) $pair > 0) $prices['pair'] = (float) $pair;
        foreach (self::PRICE_KEYS as $ring => $key) {
            $value = $product->get_meta($key, true, 'edit');
            if (is_numeric($value) && (float) $value > 0) $prices[$ring] = (float) $value;
        }
        return $prices;
    }
    /** Colours this product offers, in the shop-wide order. */
    public static function product_colors($product) {
        if (!$product) return [];
        $chosen = (array) $product->get_meta(self::PRODUCT_COLORS_KEY, true);
        return array_values(array_filter(self::colors(), static function ($c) use ($chosen) { return in_array($c['key'], $chosen, true); }));
    }
    public static function swatch_css($color) {
        return !empty($color['c2'])
            ? 'linear-gradient(135deg, ' . $color['c1'] . ' 0 50%, ' . $color['c2'] . ' 50% 100%)'
            : $color['c1'];
    }
    /** Rings an option consists of. */
    public static function rings($option) {
        return $option === 'pair' ? ['men', 'women'] : [$option];
    }
    /** Karats the product is sold in, in dropdown order: always 14K, plus 9K/18K with prices. */
    public static function karats($product) {
        return array_values(array_filter(self::KARAT_ORDER, static function ($karat) use ($product) {
            return $karat === '14' || self::prices($product, $karat);
        }));
    }
    /** Lowest display price (for "Από X €" in listings), or null. */
    public static function lowest_display_price($product) {
        $prices = self::prices($product) + [];
        foreach (array_keys(self::EXTRA_KARAT_PRICE_KEYS) as $karat) {
            foreach (self::prices($product, $karat) as $price) $prices[] = $price;
        }
        return $prices ? (float) wc_get_price_to_display($product, ['price' => min($prices)]) : null;
    }

    /* ------------------------------------------------------------------
     * Front end
     * ------------------------------------------------------------------ */
    public static function render($product) {
        $prices = self::prices($product);
        $karats = self::karats($product);
        $other_prices = [];
        foreach ($karats as $karat) if ($karat !== '14') $other_prices += self::prices($product, $karat);
        $colors = self::product_colors($product);
        $fields = JPC_Product_Configurator::category_fields($product->get_id());
        $sizes = [];
        foreach ($fields['sizes'] as $system => $values) {
            $sizes[$system] = array_map(static function ($v) { return ['v' => $v, 'l' => JPC_Product_Configurator::size_label($v)]; }, $values);
        }
        $fee = self::engrave_fee();
        $max = self::engrave_max();
        $box = 'jc-box uk-card uk-card-conf uk-card-small uk-card-body uk-border-rounded';
        $price_html = static function ($amount) use ($product) { return wp_kses_post(wc_price(wc_get_price_to_display($product, ['price' => $amount]))); };
        // Both rings ticked = the pair; a ring can be ticked alone only if it has its own price.
        $default = isset($prices['pair']) ? ['men', 'women'] : array_values(array_intersect(['men', 'women'], array_keys($prices)));
        $single_color = count($colors) === 1 ? $colors[0] : null;
        // Preselected colour per ring: the product's "Αρχικά χρώματα", or the only colour.
        $offered = array_column($colors, null, 'key');
        $preselect = [];
        foreach (self::start_colors($product) as $ring => $key) {
            $preselect[$ring] = isset($offered[$key]) ? $offered[$key] : $single_color;
        }
        ob_start(); ?>
        <div class="jpc-wedding jcw-compact" data-jc-wedding="1" data-jc-source="plugin-<?php echo esc_attr(JPC_Product_Configurator::VERSION); ?>" data-jc-sizes="<?php echo esc_attr(wp_json_encode($sizes)); ?>">
          <div class="jc-grid">
            <div id="jcw_option_box" class="<?php echo esc_attr($box); ?> jc-box-full">
              <div class="jcw-row">
                <span class="jcw-label">Βέρα</span>
                <div class="jcw-choices">
                  <?php foreach (['men' => 'Ανδρική', 'women' => 'Γυναικεία'] as $ring => $label) :
                    $alone = isset($prices[$ring]);
                    if (!$alone && !isset($prices['pair']) && !isset($other_prices[$ring]) && !isset($other_prices['pair'])) continue; ?>
                    <label class="jc-radio-option"><input type="checkbox" name="jcw_ring_ui" value="<?php echo esc_attr($ring); ?>"<?php checked(in_array($ring, $default, true)); ?>><span class="jcw-ring-name"><?php echo esc_html($label); ?>:</span><span class="jc-metal-price"><?php echo $alone ? $price_html($prices[$ring]) : 'μόνο σε ζευγάρι'; ?></span></label>
                  <?php endforeach; ?>
                  <?php if (isset($prices['pair'])) : ?><span class="jcw-pair-note">Ζευγάρι: <strong><?php echo $price_html($prices['pair']); ?></strong></span><?php endif; ?>
                </div>
              </div>
              <p class="jcw-option-msg" hidden></p>
              <div class="jcw-row" id="jcw_system_row">
                <span class="jcw-label">Μέγεθος</span>
                <div class="jcw-segmented" role="radiogroup" aria-label="Τύπος μεγέθους">
                  <label><input type="radio" name="jcw_system_ui" value="eu"><span>Ευρωπαϊκά</span></label><label><input type="radio" name="jcw_system_ui" value="us"><span>Αμερικάνικα</span></label>
                </div>
                <?php if (count($karats) > 1) : ?>
                  <label class="jcw-combo jcw-karat"><span class="jcw-combo-label">Χρυσός</span><select id="jcw_karat" class="jc-control uk-select" aria-label="Καράτια χρυσού">
                    <?php foreach ($karats as $karat) : // only karats the product has prices for ?><option value="<?php echo esc_attr($karat); ?>"<?php selected($karat, '14'); ?>><?php echo esc_html($karat . 'K'); ?></option><?php endforeach; ?>
                  </select></label>
                <?php elseif (self::material() !== '') : ?><span class="jcw-material"><?php echo esc_html(self::material()); ?></span><?php endif; ?>
              </div>
            </div>
            <?php foreach (['men' => 'Ανδρική βέρα', 'women' => 'Γυναικεία βέρα'] as $ring => $title) : ?>
            <div id="jcw_ring_<?php echo esc_attr($ring); ?>" class="<?php echo esc_attr($box); ?> jc-box-half jcw-ring" data-ring="<?php echo esc_attr($ring); ?>">
              <h4 class="jc-box-title"><?php echo esc_html($title); ?></h4>
              <?php if ($colors) : ?>
              <div class="jcw-row jcw-color-row">
                <span class="jcw-label">Χρώμα</span>
                <div class="jcw-swatches" role="radiogroup" aria-label="Χρώμα <?php echo esc_attr(self::RING_LABELS[$ring]); ?>">
                  <?php foreach ($colors as $color) : ?>
                    <label class="jcw-swatch" title="<?php echo esc_attr($color['name']); ?>"><input type="radio" name="jcw_color_<?php echo esc_attr($ring); ?>_ui" value="<?php echo esc_attr($color['key']); ?>" data-name="<?php echo esc_attr($color['name']); ?>"<?php checked($preselect[$ring] && $preselect[$ring]['key'] === $color['key']); ?> aria-label="<?php echo esc_attr($color['name']); ?>"><span class="jcw-swatch-tile" aria-hidden="true" style="background:<?php echo esc_attr(self::swatch_css($color)); ?>"></span></label>
                  <?php endforeach; ?>
                </div>
                <span class="jcw-color-name"><?php echo $preselect[$ring] ? esc_html($preselect[$ring]['name']) : ''; ?></span>
              </div>
              <?php endif; ?>
              <div class="jcw-row jcw-size-row">
                <label class="jcw-combo" for="jcw_size_<?php echo esc_attr($ring); ?>"><span class="jcw-combo-label">Νούμερο</span><select id="jcw_size_<?php echo esc_attr($ring); ?>" class="jc-control uk-select"><option value="">Επιλέξτε τύπο μεγέθους</option></select></label>
              </div>
              <div class="jcw-row">
                <label class="jc-radio-option jcw-engrave-toggle"><input type="checkbox" id="jcw_engrave_<?php echo esc_attr($ring); ?>"><span>Χάραξη ονόματος<?php if ($fee > 0) echo ' <small>(+' . $price_html($fee) . ')</small>'; ?></span></label>
              </div>
              <div class="jcw-name" hidden>
                <input type="text" id="jcw_name_<?php echo esc_attr($ring); ?>" class="jc-control uk-input" maxlength="<?php echo (int) $max; ?>" autocomplete="off" placeholder="Κείμενο χάραξης (π.χ. όνομα, ημερομηνία)" aria-label="Κείμενο χάραξης <?php echo esc_attr(self::RING_LABELS[$ring]); ?>"><small class="jcw-counter">0/<?php echo (int) $max; ?></small>
              </div>
              <p class="jcw-engrave-note" hidden>Με τη χάραξη η βέρα εξατομικεύεται για εσάς και δεν ισχύει γι’ αυτήν το δικαίωμα υπαναχώρησης.</p>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php foreach (['jcw_enabled' => '1', 'jcw_karat' => '14', 'jcw_option' => '', 'jcw_color_men' => '', 'jcw_color_women' => '', 'jcw_size_system' => '', 'jcw_size_men' => '', 'jcw_size_women' => '', 'jcw_engrave_men' => '', 'jcw_engrave_women' => '', 'jcw_name_men' => '', 'jcw_name_women' => ''] as $name => $value) : ?>
        <input type="hidden" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>">
        <?php endforeach;
        return ob_get_clean();
    }
    /** Photos per men's|women's colour combination, for colours the product offers. */
    private static function combo_image_data($product) {
        $offered = array_column(self::product_colors($product), 'key');
        $result = [];
        $combos = $product->get_meta(self::PRODUCT_COMBO_IMAGES_KEY, true);
        foreach (is_array($combos) ? $combos : [] as $pair => $image_id) {
            [$men, $women] = array_pad(explode('|', (string) $pair, 2), 2, '');
            if (!in_array($men, $offered, true) || !in_array($women, $offered, true)) continue;
            $data = JPC_Product_Configurator::attachment_image_data((int) $image_id);
            if ($data) $result[$men . '|' . $women] = $data;
        }
        return $result;
    }
    private static function display_prices_by_karat($product) {
        $result = [];
        foreach (self::karats($product) as $karat) {
            $result[$karat] = [];
            foreach (self::prices($product, $karat) as $option => $price) $result[$karat][$option] = (float) wc_get_price_to_display($product, ['price' => $price]);
        }
        return $result;
    }
    /** Data for wedding.js. */
    public static function script_data($product) {
        $display = [];
        foreach (self::prices($product) as $option => $price) $display[$option] = (float) wc_get_price_to_display($product, ['price' => $price]);
        $images = (array) $product->get_meta(self::PRODUCT_COLOR_IMAGES_KEY, true);
        $color_images = [];
        foreach (self::product_colors($product) as $color) {
            if (!empty($images[$color['key']])) {
                $data = JPC_Product_Configurator::attachment_image_data((int) $images[$color['key']]);
                if ($data) $color_images[$color['key']] = $data;
            }
        }
        return [
            'prices' => $display,
            // Display prices per karat: ['14' => [...], '18' => [...]] (only offered karats).
            'pricesByKarat' => self::display_prices_by_karat($product),
            'engraveFee' => self::engrave_fee() > 0 ? (float) wc_get_price_to_display($product, ['price' => self::engrave_fee()]) : 0,
            'engraveMax' => self::engrave_max(),
            'hasColors' => (bool) self::product_colors($product),
            'colorImages' => $color_images,
            'comboImages' => self::combo_image_data($product),
            // The colours the main photo shows: while selected, the main photo stays.
            'defaultColors' => self::start_colors($product),
            'mainImage' => JPC_Product_Configurator::attachment_image_data((int) $product->get_image_id(), true),
            'priceSelector' => '.jpc-live-price',
            'format' => [
                'decimals' => wc_get_price_decimals(),
                'decimalSep' => wc_get_price_decimal_separator(),
                'thousandSep' => wc_get_price_thousand_separator(),
                'symbol' => html_entity_decode(get_woocommerce_currency_symbol()),
                'pattern' => html_entity_decode(get_woocommerce_price_format()),
            ],
        ];
    }

    /* ------------------------------------------------------------------
     * Validation, cart, order
     * ------------------------------------------------------------------ */
    private static function posted($key) {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : '';
    }
    public static function selection() {
        $karat = self::posted('jcw_karat');
        return ['karat' => in_array($karat, self::KARAT_ORDER, true) ? $karat : '14', 'option' => self::posted('jcw_option'), 'color_men' => sanitize_key(self::posted('jcw_color_men')), 'color_women' => sanitize_key(self::posted('jcw_color_women')), 'size_system' => self::posted('jcw_size_system'),
            'size_men' => self::posted('jcw_size_men'), 'size_women' => self::posted('jcw_size_women'),
            'engrave_men' => self::posted('jcw_engrave_men') === '1', 'engrave_women' => self::posted('jcw_engrave_women') === '1',
            'name_men' => self::posted('jcw_name_men'), 'name_women' => self::posted('jcw_name_women')];
    }
    /** Engraving wanted on a ring (also reads carts saved by 1.3.0, which had one "engrave" flag). */
    private static function engraves($cfg, $ring) {
        return array_key_exists('engrave_' . $ring, $cfg) ? !empty($cfg['engrave_' . $ring]) : !empty($cfg['engrave']);
    }
    /** A ring's colour (carts saved before 1.3.9 had one colour for both rings). */
    private static function color_of($cfg, $ring) {
        return array_key_exists('color_' . $ring, $cfg) ? (string) $cfg['color_' . $ring] : (string) ($cfg['color'] ?? '');
    }
    /** Returns '' when valid, otherwise a message for the customer. */
    public static function error($cfg, $product) {
        $karat = $cfg['karat'] ?? '14';
        if (!in_array($karat, self::karats($product), true)) return 'Η επιλογή «' . self::material($karat) . '» δεν διατίθεται για αυτή τη βέρα.';
        $prices = self::prices($product, $karat);
        if (!in_array($cfg['option'], ['pair', 'men', 'women'], true)) return 'Επιλέξτε ανδρική, γυναικεία ή και τις δύο βέρες.';
        if (!isset($prices[$cfg['option']])) {
            return $cfg['option'] === 'pair' ? 'Το ζευγάρι δεν διατίθεται.' : 'Η ' . ($cfg['option'] === 'men' ? 'ανδρική' : 'γυναικεία') . ' βέρα πωλείται μόνο σε ζευγάρι.';
        }
        $colors = array_column(self::product_colors($product), 'key');
        foreach (self::rings($cfg['option']) as $ring) {
            if ($colors && !in_array(self::color_of($cfg, $ring), $colors, true)) return 'Επιλέξτε χρώμα ' . self::RING_LABELS[$ring] . '.';
        }
        $sizes = JPC_Product_Configurator::category_fields($product->get_id())['sizes'];
        if (!isset($sizes[$cfg['size_system']])) return 'Επιλέξτε τύπο μεγέθους.';
        foreach (self::rings($cfg['option']) as $ring) {
            if (!in_array($cfg['size_' . $ring], $sizes[$cfg['size_system']], true)) return 'Επιλέξτε νούμερο ' . self::RING_LABELS[$ring] . '.';
            if (!self::engraves($cfg, $ring)) continue;
            $name = $cfg['name_' . $ring];
            if ($name === '') return 'Γράψτε το κείμενο της χάραξης ' . self::RING_LABELS[$ring] . ' ή ξετσεκάρετε τη χάραξη.';
            if (mb_strlen($name) > self::engrave_max()) return 'Η χάραξη μπορεί να έχει έως ' . self::engrave_max() . ' χαρακτήρες.';
        }
        return '';
    }
    /** Keep only what the chosen rings use. */
    public static function normalize($cfg) {
        $rings = self::rings($cfg['option']);
        foreach (['men', 'women'] as $ring) {
            $used = in_array($ring, $rings, true);
            $cfg['engrave_' . $ring] = $used && self::engraves($cfg, $ring) && $cfg['name_' . $ring] !== '';
            if (!$used) { $cfg['size_' . $ring] = ''; $cfg['color_' . $ring] = ''; }
            if (!$cfg['engrave_' . $ring]) $cfg['name_' . $ring] = '';
        }
        unset($cfg['engrave'], $cfg['color']);
        return $cfg;
    }
    public static function engraved_count($cfg) {
        $count = 0;
        foreach (['men', 'women'] as $ring) if (self::engraves($cfg, $ring) && ($cfg['name_' . $ring] ?? '') !== '') $count++;
        return $count;
    }
    /** Final unit price for a cart line, or null if the option is no longer sold. */
    public static function cart_price($product_id, $cfg) {
        $product = wc_get_product($product_id); // fresh object: the cart's copy has its price changed
        $prices = self::prices($product, $cfg['karat'] ?? '14'); // carts before 1.4.8: 14K
        if (!isset($prices[$cfg['option']])) return null;
        return $prices[$cfg['option']] + self::engrave_fee() * self::engraved_count($cfg);
    }
    public static function labels($cfg) {
        $rows = ['Επιλογή' => self::OPTION_LABELS[$cfg['option']] ?? ''];
        $material = self::material($cfg['karat'] ?? '14');
        if ($material !== '') $rows['Υλικό'] = $material;
        if (!array_key_exists('color_men', $cfg) && !empty($cfg['color']) && ($color = self::color($cfg['color']))) {
            $rows['Χρώμα'] = $color['name']; // carts from before 1.3.9
        }
        foreach (['men', 'women'] as $ring) {
            $key = $cfg['color_' . $ring] ?? '';
            if ($key !== '' && ($color = self::color($key))) $rows['Χρώμα ' . self::RING_LABELS[$ring]] = $color['name'];
        }
        if ($cfg['size_system'] !== '') $rows['Τύπος Μεγέθους'] = $cfg['size_system'] === 'eu' ? 'Ευρωπαϊκά' : 'Αμερικάνικα';
        foreach (['men', 'women'] as $ring) {
            if ($cfg['size_' . $ring] !== '') $rows['Νούμερο ' . self::RING_LABELS[$ring]] = JPC_Product_Configurator::size_label($cfg['size_' . $ring]);
        }
        foreach (['men', 'women'] as $ring) {
            if (self::engraves($cfg, $ring) && $cfg['name_' . $ring] !== '') $rows['Χάραξη ' . self::RING_LABELS[$ring]] = '«' . $cfg['name_' . $ring] . '»';
        }
        // The customer sees this in the cart, at checkout, on the order and in its emails.
        if (self::is_personalized($cfg)) $rows['Υπαναχώρηση'] = self::NO_WITHDRAWAL_TEXT;
        return $rows;
    }

    /* ------------------------------------------------------------------
     * Right of withdrawal: personalised (engraved) rings
     * ------------------------------------------------------------------ */
    /** Order item meta that marks a line as personalised (hidden from the customer: leading "_"). */
    const PERSONALIZED_META = '_jpc_personalized';
    const NO_WITHDRAWAL_TEXT = 'Δεν ισχύει – εξατομικευμένο κόσμημα (χάραξη)';

    /** Engraved on at least one ring: made to the customer's specification. */
    public static function is_personalized($cfg) {
        return self::engraved_count($cfg) > 0;
    }
    /** Called when the order is created: mark personalised lines for other plugins. */
    public static function mark_order_item($item, $cfg) {
        if (self::is_personalized($cfg)) $item->add_meta_data(self::PERSONALIZED_META, 'yes', true);
    }
    /**
     * Filter "ewr_item_is_withdrawable" of the EU Withdrawal Request plugin. A line is not
     * withdrawable when it is marked personalised, or (orders from before 1.5.6) when it
     * carries an engraving row. Other lines keep the plugin's own answer.
     */
    public static function withdrawable($ok, $item, $order = null) {
        if (!$ok || !is_object($item) || !method_exists($item, 'get_meta')) return $ok;
        if ($item->get_meta(self::PERSONALIZED_META, true) === 'yes') return false;
        foreach (self::RING_LABELS as $ring_label) {
            if (trim((string) $item->get_meta('Χάραξη ' . $ring_label, true)) !== '') return false;
        }
        return (bool) apply_filters('jpc_item_is_withdrawable', $ok, $item, $order);
    }
}
