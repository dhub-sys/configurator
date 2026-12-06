<?php
if (!defined('ABSPATH')) exit;

/**
 * Settings: WooCommerce > Υπαναχώρηση – Ρυθμίσεις. One option array.
 */
final class EWR_Settings {
    const OPTION = 'ewr_settings';
    const GROUP  = 'ewr_settings_group';
    const SLUG   = 'ewr-settings';

    public static function defaults() {
        return [
            'page_id'            => 0,
            'withdrawal_days'    => 14,
            'grace_days'         => 7,
            'statuses'           => ['processing', 'completed', 'on-hold'],
            'excluded_cats'      => [],
            'guest_any_order'    => 1,
            'turnstile_site_key' => '',
            'turnstile_secret'   => '',
            'admin_email'        => '',
            'otp_ttl'            => 10,
            'min_seconds'        => 3,
            'myaccount_button'   => 1,
            'style_mode'         => 'uikit',
            'link_label'         => 'Υπαναχώρηση από τη σύμβαση εδώ',
            'link_class'         => '',
            'heading_text'       => '',
            'heading_class'      => 'uk-h2 uk-heading-line uk-font-tertiary',
            'container_class'    => 'uk-container uk-container-xsmall',
            'hide_theme_title'   => 1,
            'intro_text'         => 'Έχετε δικαίωμα να υπαναχωρήσετε από την αγορά σας εντός 14 ημερών από την παραλαβή των προϊόντων, χωρίς να αναφέρετε λόγο. Συμπληρώστε τα στοιχεία της παραγγελίας σας για να υποβάλετε τη δήλωση υπαναχώρησης.',
        ];
    }

    /** @return mixed */
    public static function get($key = null) {
        $opts = get_option(self::OPTION, []);
        $opts = wp_parse_args(is_array($opts) ? $opts : [], self::defaults());
        if ($key === null) return $opts;
        return $opts[$key] ?? null;
    }

    public static function admin_email() {
        $email = self::get('admin_email');
        return is_email($email) ? $email : get_option('admin_email');
    }

    public static function page_url() {
        $id = (int) self::get('page_id');
        return ($id && get_post_status($id) === 'publish') ? get_permalink($id) : '';
    }

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu'], 60);
        add_action('admin_init', [__CLASS__, 'register']);
        add_action('admin_notices', [__CLASS__, 'notices']);
        // Shop managers may save these settings too.
        add_filter('option_page_capability_' . self::GROUP, function () { return 'manage_woocommerce'; });
        add_filter('plugin_action_links_' . plugin_basename(EWR_FILE), function ($links) {
            array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::SLUG)) . '">' . esc_html__('Ρυθμίσεις', 'eu-withdrawal-request') . '</a>');
            return $links;
        });
    }

    public static function menu() {
        add_submenu_page('woocommerce', 'Υπαναχώρηση – Ρυθμίσεις', 'Υπαναχώρηση – Ρυθμίσεις', 'manage_woocommerce', self::SLUG, [__CLASS__, 'render']);
    }

    public static function register() {
        register_setting(self::GROUP, self::OPTION, ['type' => 'array', 'sanitize_callback' => [__CLASS__, 'sanitize']]);
    }

    public static function sanitize($in) {
        $in  = is_array($in) ? $in : [];
        $old = self::get();
        $d   = self::defaults();
        $out = [];

        $out['page_id']         = absint($in['page_id'] ?? 0);
        $out['withdrawal_days'] = min(365, absint($in['withdrawal_days'] ?? $d['withdrawal_days']));
        $out['grace_days']      = min(90, absint($in['grace_days'] ?? $d['grace_days']));
        $out['otp_ttl']         = max(3, min(60, absint($in['otp_ttl'] ?? $d['otp_ttl'])));
        $out['min_seconds']     = min(30, absint($in['min_seconds'] ?? $d['min_seconds']));

        $valid_statuses  = array_map([__CLASS__, 'strip_wc'], array_keys(wc_get_order_statuses()));
        $statuses        = array_map('sanitize_key', (array) ($in['statuses'] ?? []));
        $out['statuses'] = array_values(array_intersect($statuses, $valid_statuses));

        $out['excluded_cats'] = array_values(array_filter(array_map('absint', (array) ($in['excluded_cats'] ?? []))));

        $out['guest_any_order']  = empty($in['guest_any_order']) ? 0 : 1;
        $out['myaccount_button'] = empty($in['myaccount_button']) ? 0 : 1;

        $out['turnstile_site_key'] = sanitize_text_field($in['turnstile_site_key'] ?? '');
        // Keep the stored secret when the field is left blank.
        $secret = trim((string) ($in['turnstile_secret'] ?? ''));
        $out['turnstile_secret'] = $secret === '' ? $old['turnstile_secret'] : sanitize_text_field($secret);
        if (!empty($in['turnstile_secret_clear'])) $out['turnstile_secret'] = '';

        $email = sanitize_email($in['admin_email'] ?? '');
        $out['admin_email'] = is_email($email) ? $email : '';

        $out['intro_text'] = sanitize_textarea_field($in['intro_text'] ?? '');
        $out['heading_text']     = mb_substr(sanitize_text_field($in['heading_text'] ?? ''), 0, 200);
        $out['heading_class']    = self::classes($in['heading_class'] ?? '');
        $out['container_class']  = self::classes($in['container_class'] ?? '');
        $out['hide_theme_title'] = empty($in['hide_theme_title']) ? 0 : 1;
        $out['style_mode'] = ($in['style_mode'] ?? '') === 'plugin' ? 'plugin' : 'uikit';
        $label = sanitize_text_field($in['link_label'] ?? '');
        $out['link_label'] = $label !== '' ? mb_substr($label, 0, 120) : $d['link_label'];
        $out['link_class'] = implode(' ', array_filter(array_map('sanitize_html_class', preg_split('/\s+/', (string) ($in['link_class'] ?? '')))));
        return $out;
    }

    private static function classes($value) {
        return implode(' ', array_filter(array_map('sanitize_html_class', preg_split('/\s+/', (string) $value))));
    }

    public static function strip_wc($status) {
        return strpos($status, 'wc-') === 0 ? substr($status, 3) : $status;
    }

    public static function notices() {
        if (!current_user_can('manage_woocommerce')) return;
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || strpos((string) $screen->id, self::SLUG) === false) return;
        if (!EWR_Security::turnstile_enabled()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Το Cloudflare Turnstile δεν έχει ρυθμιστεί: η φόρμα προστατεύεται μόνο με honeypot, χρονική παγίδα και όρια αιτημάτων. Συμπληρώστε Site key και Secret key.', 'eu-withdrawal-request') . '</p></div>';
        }
        if (!self::page_url()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Δεν έχει οριστεί δημοσιευμένη σελίδα υπαναχώρησης. Δημιουργήστε μια σελίδα με το shortcode [ewr_withdrawal_form] και επιλέξτε την παρακάτω.', 'eu-withdrawal-request') . '</p></div>';
        }
    }

    public static function render() {
        if (!current_user_can('manage_woocommerce')) return;
        $o    = self::get();
        $name = self::OPTION;
        $cats = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'orderby' => 'name']);
        ?>
        <div class="wrap">
            <h1>Υπαναχώρηση – Ρυθμίσεις</h1>
            <p>Shortcodes: <code>[ewr_withdrawal_form]</code> (η φόρμα) και <code>[ewr_withdrawal_link]</code> (σύνδεσμος «Υπαναχώρηση από τη σύμβαση εδώ», π.χ. για το footer).</p>
            <form method="post" action="options.php">
                <?php settings_fields(self::GROUP); ?>
                <h2>Γενικά</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ewr-page">Σελίδα φόρμας</label></th>
                        <td>
                            <?php wp_dropdown_pages(['name' => $name . '[page_id]', 'id' => 'ewr-page', 'selected' => (int) $o['page_id'], 'show_option_none' => '— Επιλογή —', 'option_none_value' => 0]); ?>
                            <p class="description">Η σελίδα που περιέχει το shortcode <code>[ewr_withdrawal_form]</code>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-intro">Εισαγωγικό κείμενο</label></th>
                        <td><textarea id="ewr-intro" class="large-text" rows="3" name="<?php echo esc_attr($name); ?>[intro_text]"><?php echo esc_textarea($o['intro_text']); ?></textarea></td>
                    </tr>
                    <tr>
                        <th scope="row">Εμφάνιση φόρμας</th>
                        <td>
                            <label style="display:block"><input type="radio" name="<?php echo esc_attr($name); ?>[style_mode]" value="uikit" <?php checked($o['style_mode'], 'uikit'); ?>> Στυλ του theme (YOOtheme / UIkit)</label>
                            <label style="display:block"><input type="radio" name="<?php echo esc_attr($name); ?>[style_mode]" value="plugin" <?php checked($o['style_mode'], 'plugin'); ?>> Αυτόνομο στυλ του plugin</label>
                            <p class="description">Με το YOOtheme η φόρμα χρησιμοποιεί τις κλάσεις του UIkit (<code>uk-input</code>, <code>uk-button-primary</code>, <code>uk-alert</code>…), οπότε παίρνει χρώματα, γραμματοσειρές και κουμπιά από τον Customizer του theme.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-heading">Τίτλος φόρμας</label></th>
                        <td>
                            <input type="text" id="ewr-heading" class="regular-text" name="<?php echo esc_attr($name); ?>[heading_text]" value="<?php echo esc_attr($o['heading_text']); ?>" placeholder="(τίτλος της σελίδας)">
                            <p class="description">Κενό = ο τίτλος της σελίδας. «-» = χωρίς τίτλο.</p>
                            <p><label for="ewr-heading-class">Κλάσεις τίτλου (&lt;h1&gt;)</label><br>
                            <input type="text" id="ewr-heading-class" class="regular-text" name="<?php echo esc_attr($name); ?>[heading_class]" value="<?php echo esc_attr($o['heading_class']); ?>"></p>
                            <p><label for="ewr-container-class">Κλάσεις container</label><br>
                            <input type="text" id="ewr-container-class" class="regular-text" name="<?php echo esc_attr($name); ?>[container_class]" value="<?php echo esc_attr($o['container_class']); ?>">
                            <span class="description">Κενό = χωρίς container (αν βάλετε το shortcode μέσα σε section του YOOtheme Builder).</span></p>
                            <p><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[hide_theme_title]" value="1" <?php checked($o['hide_theme_title']); ?>> Απόκρυψη του τίτλου του theme στη σελίδα της φόρμας (για να μη φαίνεται δύο φορές)</label></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-link-label">Λεκτικό συνδέσμου</label></th>
                        <td>
                            <input type="text" id="ewr-link-label" class="regular-text" maxlength="120" name="<?php echo esc_attr($name); ?>[link_label]" value="<?php echo esc_attr($o['link_label']); ?>">
                            <p class="description">Το κείμενο του <code>[ewr_withdrawal_link]</code> και του κουμπιού στη σελίδα παραγγελίας του λογαριασμού. Μπορεί να αλλάξει και ανά shortcode: <code>[ewr_withdrawal_link label="Υπαναχώρηση"]</code>. Η Οδηγία ζητά σαφή διατύπωση, π.χ. «Υπαναχώρηση από τη σύμβαση εδώ».</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-link-class">CSS κλάση συνδέσμου</label></th>
                        <td>
                            <input type="text" id="ewr-link-class" class="regular-text" name="<?php echo esc_attr($name); ?>[link_class]" value="<?php echo esc_attr($o['link_class']); ?>" placeholder="π.χ. uk-link-muted ή uk-button uk-button-default">
                            <p class="description">Προαιρετικό. Ανά shortcode: <code>[ewr_withdrawal_link class="uk-link-text"]</code>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-admin-email">Email ειδοποίησης καταστήματος</label></th>
                        <td><input type="email" id="ewr-admin-email" class="regular-text" name="<?php echo esc_attr($name); ?>[admin_email]" value="<?php echo esc_attr($o['admin_email']); ?>" placeholder="<?php echo esc_attr(get_option('admin_email')); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row">Κουμπί στον λογαριασμό</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[myaccount_button]" value="1" <?php checked($o['myaccount_button']); ?>> Εμφάνιση «Υπαναχώρηση» στις παραγγελίες του «Ο λογαριασμός μου»</label></td>
                    </tr>
                </table>

                <h2>Επιλεξιμότητα</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ewr-days">Προθεσμία υπαναχώρησης (ημέρες)</label></th>
                        <td>
                            <input type="number" min="0" max="365" id="ewr-days" class="small-text" name="<?php echo esc_attr($name); ?>[withdrawal_days]" value="<?php echo esc_attr($o['withdrawal_days']); ?>">
                            <p class="description">Μετράει από την ολοκλήρωση της παραγγελίας (ως ένδειξη παράδοσης). Παραγγελίες που δεν έχουν ολοκληρωθεί ακόμη είναι πάντα επιλέξιμες. 0 = χωρίς χρονικό έλεγχο.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-grace">Περιθώριο παράδοσης (ημέρες)</label></th>
                        <td>
                            <input type="number" min="0" max="90" id="ewr-grace" class="small-text" name="<?php echo esc_attr($name); ?>[grace_days]" value="<?php echo esc_attr($o['grace_days']); ?>">
                            <p class="description">Επιπλέον ημέρες, επειδή η «Ολοκλήρωση» συνήθως σημαίνει αποστολή και όχι παραλαβή. Η προθεσμία τρέχει από την παραλαβή· καλύτερα να δέχεστε ένα αίτημα και να το απορρίψετε χειροκίνητα παρά να εμποδίσετε ένα έγκυρο.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Επιτρεπόμενες καταστάσεις παραγγελίας</th>
                        <td>
                            <?php foreach (wc_get_order_statuses() as $key => $label) :
                                $k = self::strip_wc($key); ?>
                                <label style="display:inline-block;min-width:200px"><input type="checkbox" name="<?php echo esc_attr($name); ?>[statuses][]" value="<?php echo esc_attr($k); ?>" <?php checked(in_array($k, (array) $o['statuses'], true)); ?>> <?php echo esc_html($label); ?></label>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Κατηγορίες που εξαιρούνται</th>
                        <td>
                            <div style="max-height:220px;overflow:auto;border:1px solid #dcdcde;padding:8px;background:#fff;max-width:520px">
                                <?php if (!is_wp_error($cats)) foreach ($cats as $cat) : ?>
                                    <label style="display:block"><input type="checkbox" name="<?php echo esc_attr($name); ?>[excluded_cats][]" value="<?php echo esc_attr($cat->term_id); ?>" <?php checked(in_array((int) $cat->term_id, array_map('intval', (array) $o['excluded_cats']), true)); ?>> <?php echo esc_html($cat->name); ?></label>
                                <?php endforeach; ?>
                            </div>
                            <p class="description">Π.χ. προϊόντα κατά παραγγελία / με χάραξη (άρθρο 16 Οδηγίας 2011/83/ΕΕ). Περιλαμβάνονται και οι υποκατηγορίες. Τα προϊόντα εμφανίζονται στον πελάτη ως μη επιλέξιμα.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Επισκέπτες (OTP)</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr($name); ?>[guest_any_order]" value="1" <?php checked($o['guest_any_order']); ?>> Η επαλήθευση με email + OTP επιτρέπεται και για παραγγελίες που έγιναν από λογαριασμό πελάτη</label>
                            <p class="description">Αν είναι απενεργοποιημένο, οι παραγγελίες λογαριασμού απαιτούν σύνδεση.</p></td>
                    </tr>
                </table>

                <h2>Ασφάλεια</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ewr-ts-site">Turnstile Site key</label></th>
                        <td><input type="text" id="ewr-ts-site" class="regular-text" name="<?php echo esc_attr($name); ?>[turnstile_site_key]" value="<?php echo esc_attr($o['turnstile_site_key']); ?>" autocomplete="off"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-ts-secret">Turnstile Secret key</label></th>
                        <td>
                            <input type="password" id="ewr-ts-secret" class="regular-text" name="<?php echo esc_attr($name); ?>[turnstile_secret]" value="" autocomplete="new-password" placeholder="<?php echo $o['turnstile_secret'] ? esc_attr('•••••••• (αποθηκευμένο)') : ''; ?>">
                            <?php if ($o['turnstile_secret']) : ?>
                                <label><input type="checkbox" name="<?php echo esc_attr($name); ?>[turnstile_secret_clear]" value="1"> Διαγραφή</label>
                            <?php endif; ?>
                            <p class="description">Αφήστε κενό για να κρατηθεί το αποθηκευμένο. Τα κλειδιά δημιουργούνται στο Cloudflare dashboard &gt; Turnstile.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-otp-ttl">Διάρκεια κωδικού OTP (λεπτά)</label></th>
                        <td><input type="number" min="3" max="60" id="ewr-otp-ttl" class="small-text" name="<?php echo esc_attr($name); ?>[otp_ttl]" value="<?php echo esc_attr($o['otp_ttl']); ?>"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ewr-min-sec">Ελάχιστος χρόνος συμπλήρωσης (δευτ.)</label></th>
                        <td><input type="number" min="0" max="30" id="ewr-min-sec" class="small-text" name="<?php echo esc_attr($name); ?>[min_seconds]" value="<?php echo esc_attr($o['min_seconds']); ?>">
                            <p class="description">Χρονική παγίδα: υποβολές ταχύτερες από αυτό θεωρούνται αυτοματοποιημένες.</p></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }
}
