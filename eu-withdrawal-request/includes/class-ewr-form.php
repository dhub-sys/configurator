<?php
if (!defined('ABSPATH')) exit;

/**
 * Front-end form ([ewr_withdrawal_form]) and its AJAX steps:
 *   ewr_lookup  – identify the order (account owner, or order number + email → OTP)
 *   ewr_resend  – send a new OTP (guests)
 *   ewr_verify  – check the OTP (guests)
 *   ewr_confirm – "Επιβεβαίωση υπαναχώρησης εδώ": store the statement and send the acknowledgement
 */
final class EWR_Form {
    const NONCE = 'ewr_form';
    const CONFIRM_LABEL = 'Επιβεβαίωση υπαναχώρησης εδώ';

    public static function init() {
        add_shortcode('ewr_withdrawal_form', [__CLASS__, 'shortcode']);
        add_filter('the_title', [__CLASS__, 'hide_theme_title'], 20, 2);
        // Registered on init: block themes render shortcodes before wp_enqueue_scripts.
        add_action('init', [__CLASS__, 'register_assets']);
        foreach (['lookup', 'resend', 'verify', 'confirm'] as $step) {
            add_action('wp_ajax_ewr_' . $step, [__CLASS__, 'ajax_' . $step]);
            add_action('wp_ajax_nopriv_ewr_' . $step, [__CLASS__, 'ajax_' . $step]);
        }
    }

    public static function register_assets() {
        wp_register_style('ewr-form', EWR_URL . 'assets/css/ewr-form.css', [], EWR_VERSION);
        wp_register_script('ewr-form', EWR_URL . 'assets/js/ewr-form.js', [], EWR_VERSION, ['in_footer' => true, 'strategy' => 'defer']);
        wp_register_script('ewr-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', [], null, ['in_footer' => true, 'strategy' => 'defer']);
    }

    /**
     * The form prints its own <h1> inside the xsmall section, so the theme's page
     * title is emptied on the form page (main loop only: menus, lists and <title> keep it).
     */
    public static function hide_theme_title($title, $post_id = 0) {
        if (is_admin() || !EWR_Settings::get('hide_theme_title') || !in_the_loop() || !is_main_query()) return $title;
        $page_id = (int) EWR_Settings::get('page_id');
        if (!$page_id || (int) $post_id !== $page_id || !is_page($page_id)) return $title;
        if (!has_shortcode((string) get_post_field('post_content', $page_id), 'ewr_withdrawal_form')) return $title;
        return '';
    }

    /** Section in YOOtheme's own markup: container > grid > column > heading + form. */
    private static function section($form) {
        $container = (string) EWR_Settings::get('container_class');
        $heading   = (string) EWR_Settings::get('heading_text');
        if ($heading === '') {
            $page_id = (int) EWR_Settings::get('page_id');
            $heading = $page_id ? get_post_field('post_title', $page_id) : '';
        }
        $h = '';
        if ($heading !== '' && $heading !== '-') {
            $h = sprintf('<h1 class="%s"><span>%s</span></h1>', esc_attr(trim('ewr-heading ' . EWR_Settings::get('heading_class'))), esc_html($heading));
        }
        if ($container === '') return $h . $form;
        return '<div class="' . esc_attr($container) . ' ewr-section">'
            . '<div class="uk-grid tm-grid-expand uk-child-width-1-1 uk-grid-margin">'
            . '<div class="uk-width-1-1">' . $h . $form . '</div>'
            . '</div></div>';
    }

    public static function shortcode() {
        if (!function_exists('WC')) return '';
        wp_enqueue_style('ewr-form');
        wp_enqueue_script('ewr-form');
        if (EWR_Security::turnstile_enabled()) wp_enqueue_script('ewr-turnstile');
        wp_localize_script('ewr-form', 'EWR', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => is_user_logged_in() ? wp_create_nonce(self::NONCE) : '',
            'classes' => [
                'error'   => self::cls('alert_error', 'ewr-notice ewr-notice-error'),
                'success' => self::cls('alert_success', 'ewr-notice ewr-notice-success'),
            ],
            'i18n'    => [
                'error'   => __('Παρουσιάστηκε σφάλμα. Δοκιμάστε ξανά.', 'eu-withdrawal-request'),
                'noItems' => __('Επιλέξτε τουλάχιστον ένα προϊόν.', 'eu-withdrawal-request'),
                'sent'    => __('Στάλθηκε νέος κωδικός.', 'eu-withdrawal-request'),
                /* translators: 1: masked email (in bold), 2: minutes */
                'otpSent' => __('Στείλαμε έναν 6ψήφιο κωδικό στο %1$s. Ισχύει για %2$s λεπτά.', 'eu-withdrawal-request'),
                'otpCode' => __('Συμπληρώστε τον 6ψήφιο κωδικό.', 'eu-withdrawal-request'),
                'expired' => __('Ο κωδικός έληξε', 'eu-withdrawal-request'),
            ],
        ]);

        $user      = wp_get_current_user();
        $logged_in = $user && $user->ID;
        $prefill   = isset($_GET['ewr_order']) ? sanitize_text_field(wp_unslash($_GET['ewr_order'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        $name      = $logged_in ? trim(($user->billing_first_name ?: $user->first_name) . ' ' . ($user->billing_last_name ?: $user->last_name)) : '';
        $email     = $logged_in ? ($user->billing_email ?: $user->user_email) : '';
        $uid       = 'ewr-' . wp_rand(1000, 9999);

        ob_start();
        ?>
        <div class="<?php echo esc_attr(self::root_class()); ?>" id="<?php echo esc_attr($uid); ?>">
            <?php if (self::uikit()) : // YOOtheme / UIkit modal component ?>
                <div class="ewr-modal uk-flex-top" id="<?php echo esc_attr($uid); ?>-modal" uk-modal="stack: true">
                    <div class="uk-modal-dialog uk-modal-body uk-margin-auto-vertical" role="alertdialog" aria-modal="true" aria-describedby="<?php echo esc_attr($uid); ?>-modal-content">
                        <button class="uk-modal-close-default" type="button" uk-close aria-label="<?php esc_attr_e('Κλείσιμο', 'eu-withdrawal-request'); ?>"></button>
                        <div class="ewr-modal-content" id="<?php echo esc_attr($uid); ?>-modal-content"></div>
                        <p class="uk-margin-top uk-margin-remove-bottom uk-text-right">
                            <button type="button" class="uk-button uk-button-primary uk-modal-close ewr-modal-ok"><?php esc_html_e('Εντάξει', 'eu-withdrawal-request'); ?></button>
                        </p>
                    </div>
                </div>
            <?php else : // themes without UIkit: native dialog ?>
                <dialog class="ewr-modal" aria-describedby="<?php echo esc_attr($uid); ?>-modal-content">
                    <div class="ewr-modal-dialog">
                        <div class="ewr-modal-content" id="<?php echo esc_attr($uid); ?>-modal-content" role="alert"></div>
                        <div class="ewr-modal-actions">
                            <button type="button" class="<?php echo esc_attr(self::cls('button', 'ewr-button ewr-modal-ok')); ?>" data-ewr="close"><?php esc_html_e('Εντάξει', 'eu-withdrawal-request'); ?></button>
                        </div>
                    </div>
                </dialog>
            <?php endif; ?>

            <form class="<?php echo esc_attr(self::cls('form', 'ewr-step')); ?>" data-step="lookup" novalidate>
                <?php if (EWR_Settings::get('intro_text') !== '') : ?>
                    <p class="<?php echo esc_attr(self::cls('intro', 'ewr-intro')); ?>"><?php echo nl2br(esc_html(EWR_Settings::get('intro_text'))); ?></p>
                <?php endif; ?>
                <?php if ($logged_in) : ?>
                    <p class="<?php echo esc_attr(self::cls('hint', 'ewr-hint')); ?>"><?php
                        /* translators: %s: display name */
                        echo esc_html(sprintf(__('Είστε συνδεδεμένος/η ως %s. Μπορείτε να υποβάλετε δήλωση για παραγγελίες του λογαριασμού σας.', 'eu-withdrawal-request'), $user->display_name)); ?></p>
                <?php else : ?>
                    <p class="<?php echo esc_attr(self::cls('hint', 'ewr-hint')); ?>"><?php esc_html_e('Θα σας στείλουμε κωδικό επαλήθευσης στο email της παραγγελίας. Αν έχετε λογαριασμό, μπορείτε και να συνδεθείτε.', 'eu-withdrawal-request'); ?></p>
                <?php endif; ?>

                <?php
                self::field($uid . '-name', __('Ονοματεπώνυμο', 'eu-withdrawal-request'), true,
                    '<input type="text" id="' . esc_attr($uid) . '-name" name="name" required maxlength="120" autocomplete="name" class="' . esc_attr(self::cls('input')) . '" value="' . esc_attr($name) . '">');
                self::field($uid . '-order', __('Αριθμός παραγγελίας', 'eu-withdrawal-request'), true,
                    '<input type="text" id="' . esc_attr($uid) . '-order" name="order" required maxlength="64" autocomplete="off" class="' . esc_attr(self::cls('input')) . '" value="' . esc_attr($prefill) . '">');
                self::field($uid . '-email', $logged_in ? __('Email για την επιβεβαίωση', 'eu-withdrawal-request') : __('Email παραγγελίας', 'eu-withdrawal-request'), true,
                    '<input type="email" id="' . esc_attr($uid) . '-email" name="email" required maxlength="190" autocomplete="email" class="' . esc_attr(self::cls('input')) . '" value="' . esc_attr($email) . '">');
                ?>

                <div class="ewr-hp" aria-hidden="true">
                    <label for="<?php echo esc_attr($uid); ?>-hp">Website</label>
                    <input type="text" id="<?php echo esc_attr($uid); ?>-hp" name="<?php echo esc_attr(EWR_Security::HONEYPOT_FIELD); ?>" value="" tabindex="-1" autocomplete="off">
                </div>
                <input type="hidden" name="<?php echo esc_attr(EWR_Security::TIME_FIELD); ?>" value="<?php echo esc_attr(EWR_Security::time_token()); ?>">

                <?php if (EWR_Security::turnstile_enabled()) : ?>
                    <div class="<?php echo esc_attr(self::cls('field', 'ewr-turnstile cf-turnstile')); ?>" data-sitekey="<?php echo esc_attr(EWR_Settings::get('turnstile_site_key')); ?>" data-action="<?php echo esc_attr(EWR_Security::TURNSTILE_ACTION); ?>" data-language="auto"></div>
                <?php endif; ?>

                <div class="<?php echo esc_attr(self::cls('actions', 'ewr-actions')); ?>"><button type="submit" class="<?php echo esc_attr(self::cls('button', 'ewr-button')); ?>"><?php esc_html_e('Συνέχεια', 'eu-withdrawal-request'); ?></button></div>
            </form>

            <form class="<?php echo esc_attr(self::cls('form', 'ewr-step')); ?>" data-step="otp" novalidate hidden>
                <div class="<?php echo esc_attr(self::cls('otp_card', 'ewr-otp-card')); ?>">
                    <h3 class="<?php echo esc_attr(self::cls('otp_title', 'ewr-otp-title')); ?>"><?php esc_html_e('Ελέγξτε το email σας', 'eu-withdrawal-request'); ?></h3>
                    <p class="ewr-otp-text"></p>

                    <div class="ewr-otp-boxes" role="group" aria-label="<?php esc_attr_e('Κωδικός επαλήθευσης 6 ψηφίων', 'eu-withdrawal-request'); ?>">
                        <?php for ($i = 1; $i <= 6; $i++) : ?>
                            <input type="text" class="<?php echo esc_attr(self::cls('input', 'ewr-otp-digit')); ?>" inputmode="numeric" pattern="[0-9]*" maxlength="6"
                                   autocomplete="<?php echo $i === 1 ? 'one-time-code' : 'off'; ?>"
                                   aria-label="<?php echo esc_attr(sprintf(__('Ψηφίο %1$d από 6', 'eu-withdrawal-request'), $i)); ?>"<?php echo $i === 1 ? ' id="' . esc_attr($uid) . '-code"' : ''; ?>>
                        <?php endfor; ?>
                    </div>
                    <input type="hidden" name="code" value="">

                    <div class="ewr-otp-timer">
                        <progress class="<?php echo esc_attr(self::cls('progress', 'ewr-otp-progress')); ?>" value="0" max="100"></progress>
                        <div class="ewr-otp-timer-row">
                            <span class="ewr-otp-timer-label"><?php esc_html_e('Ο κωδικός λήγει σε', 'eu-withdrawal-request'); ?></span>
                            <strong class="ewr-otp-left" aria-live="off">0:00</strong>
                        </div>
                    </div>

                    <button type="submit" class="<?php echo esc_attr(self::cls('button_block', 'ewr-button ewr-otp-submit')); ?>"><?php esc_html_e('Επιβεβαίωση', 'eu-withdrawal-request'); ?></button>
                    <button type="button" class="<?php echo esc_attr(self::cls('link_block', 'ewr-link ewr-otp-resend')); ?>" data-ewr="resend" disabled>
                        <?php esc_html_e('Αποστολή νέου κωδικού', 'eu-withdrawal-request'); ?><span class="ewr-otp-wait"></span>
                    </button>

                    <p class="<?php echo esc_attr(self::cls('meta', 'ewr-otp-note')); ?>">
                        <?php
                        /* translators: %d: attempts per code */
                        echo esc_html(sprintf(__('Για λόγους ασφαλείας επιτρέπονται έως %d προσπάθειες ανά κωδικό. Δεν βρίσκετε το email; Ελέγξτε και τα ανεπιθύμητα.', 'eu-withdrawal-request'), EWR_Session::MAX_OTP_ATTEMPTS)); ?>
                        <br><button type="button" class="<?php echo esc_attr(self::cls('link', 'ewr-link')); ?>" data-ewr="restart"><?php esc_html_e('Αλλαγή στοιχείων', 'eu-withdrawal-request'); ?></button>
                    </p>
                </div>
            </form>

            <form class="<?php echo esc_attr(self::cls('form', 'ewr-step')); ?>" data-step="confirm" novalidate hidden>
                <div class="ewr-confirm-body"></div>
                <?php
                self::field($uid . '-reason', __('Σχόλιο (προαιρετικό – δεν απαιτείται αιτιολόγηση)', 'eu-withdrawal-request'), false,
                    '<textarea id="' . esc_attr($uid) . '-reason" name="reason" rows="3" maxlength="1000" class="' . esc_attr(self::cls('textarea')) . '"></textarea>');
                ?>
                <div class="<?php echo esc_attr(self::cls('actions', 'ewr-actions')); ?>">
                    <button type="submit" class="<?php echo esc_attr(self::cls('button', 'ewr-button ewr-button-confirm')); ?>"><?php echo esc_html(apply_filters('ewr_confirm_label', self::CONFIRM_LABEL)); ?></button>
                    <button type="button" class="<?php echo esc_attr(self::cls('link', 'ewr-link')); ?>" data-ewr="restart"><?php esc_html_e('Ακύρωση', 'eu-withdrawal-request'); ?></button>
                </div>
            </form>

            <div class="<?php echo esc_attr(self::cls('done', 'ewr-step ewr-done')); ?>" data-step="done" hidden tabindex="-1"></div>
        </div>
        <?php
        return self::section((string) ob_get_clean());
    }

    /* ------------------------------------------------------------------ styling */

    /**
     * UIkit classes, so YOOtheme (and any UIkit theme) styles the form with its own
     * inputs, buttons, alerts and cards. «plugin» mode uses the plugin's own CSS instead.
     */
    const UIKIT = [
        'form'          => 'uk-form-stacked',
        'field'         => 'uk-margin',
        'label'         => 'uk-form-label',
        'controls'      => 'uk-form-controls',
        'input'         => 'uk-input',
        'textarea'      => 'uk-textarea',
        'select'        => 'uk-select uk-form-width-xsmall',
        'checkbox'      => 'uk-checkbox',
        'code'          => 'uk-input uk-form-width-small',
        'button'        => 'uk-button uk-button-primary',
        'link'          => 'uk-button uk-button-link',
        'actions'       => 'uk-margin-medium-top',
        'intro'         => 'uk-margin',
        'hint'          => 'uk-text-meta',
        'meta'          => 'uk-text-meta',
        'title'         => 'uk-h4',
        'list'          => 'uk-list uk-list-divider',
        'statement'     => 'uk-card uk-card-default uk-card-small uk-card-body uk-margin',
        'done'          => 'uk-alert uk-alert-success',
        'alert_error'   => 'uk-alert uk-alert-danger',
        'alert_success' => 'uk-alert uk-alert-success',
        'otp_card'      => 'uk-card uk-card-default uk-card-body',
        'otp_title'     => 'uk-card-title',
        'progress'      => 'uk-progress',
        'button_block'  => 'uk-button uk-button-primary uk-width-1-1',
        'link_block'    => 'uk-button uk-button-link uk-width-1-1',
    ];
    const PLUGIN = [
        'button'       => 'button',
        'button_block' => 'button',
    ];

    public static function uikit() {
        return EWR_Settings::get('style_mode') !== 'plugin';
    }

    public static function cls($key, $base = '') {
        $map   = self::uikit() ? self::UIKIT : self::PLUGIN;
        $extra = (string) apply_filters('ewr_css_class', $map[$key] ?? '', $key, self::uikit());
        return trim($base . ' ' . $extra);
    }

    private static function root_class() {
        return 'ewr ' . (self::uikit() ? 'ewr--uikit' : 'ewr--plugin');
    }

    /** Label + control, in the markup UIkit's stacked form expects. $control is already escaped. */
    private static function field($id, $label, $required, $control) {
        printf(
            '<div class="%1$s"><label class="%2$s" for="%3$s">%4$s%5$s</label><div class="%6$s">%7$s</div></div>',
            esc_attr(self::cls('field', 'ewr-field')),
            esc_attr(self::cls('label', 'ewr-label')),
            esc_attr($id),
            esc_html($label),
            $required ? ' <span aria-hidden="true">*</span>' : '',
            esc_attr(self::cls('controls', 'ewr-controls')),
            $control // phpcs:ignore WordPress.Security.EscapeOutput -- built from escaped parts
        );
    }

    /* ------------------------------------------------------------------ AJAX helpers */

    private static function fail($message, $extra = []) {
        wp_send_json_error(array_merge(['message' => $message], $extra));
    }

    private static function guard() {
        if (is_user_logged_in() && !check_ajax_referer(self::NONCE, 'nonce', false)) {
            self::fail(__('Η σελίδα έληξε. Ανανεώστε τη σελίδα και δοκιμάστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);
        }
        nocache_headers();
    }

    private static function post($key, $max = 200) {
        $v = isset($_POST[$key]) ? sanitize_text_field(wp_unslash($_POST[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        return mb_substr(trim($v), 0, $max);
    }

    private static function session_or_fail(&$token) {
        $token = self::post('token', 64);
        $data  = EWR_Session::get($token);
        if (!$data) self::fail(__('Η συνεδρία έληξε. Ξεκινήστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);
        return $data;
    }

    /** What the OTP card needs: masked email and the two countdowns (seconds). */
    private static function otp_state(array $data) {
        $ttl = 60 * (int) EWR_Settings::get('otp_ttl');
        return [
            'email'      => self::mask_email((string) $data['email']),
            'ttl'        => $ttl,
            'expires_in' => max(0, (int) ($data['otp_expires'] ?? 0) - time()),
            'resend_in'  => max(0, EWR_Session::RESEND_COOLDOWN - (time() - (int) ($data['otp_sent_at'] ?? 0))),
        ];
    }

    private static function mask_email($email) {
        [$user, $domain] = array_pad(explode('@', $email, 2), 2, '');
        return mb_substr($user, 0, 1) . str_repeat('•', max(2, min(6, mb_strlen($user) - 1))) . '@' . $domain;
    }

    /* ------------------------------------------------------------------ steps */

    public static function ajax_lookup() {
        self::guard();
        $generic = __('Τα στοιχεία δεν αντιστοιχούν σε παραγγελία. Ελέγξτε τον αριθμό παραγγελίας και το email.', 'eu-withdrawal-request');

        if (!EWR_Security::honeypot_ok()) self::fail($generic);
        if (!EWR_Security::time_ok(self::post(EWR_Security::TIME_FIELD, 80))) {
            self::fail(__('Η φόρμα υποβλήθηκε πολύ γρήγορα. Περιμένετε λίγα δευτερόλεπτα και δοκιμάστε ξανά.', 'eu-withdrawal-request'));
        }
        $ip = EWR_Security::client_ip();
        if (!EWR_Security::rate_ok('lookup|' . $ip, (int) apply_filters('ewr_lookup_limit', 10), HOUR_IN_SECONDS)) {
            self::fail(__('Πάρα πολλές προσπάθειες. Δοκιμάστε ξανά αργότερα.', 'eu-withdrawal-request'));
        }
        $ts = EWR_Security::verify_turnstile(self::post('cf-turnstile-response', 2048));
        if (is_wp_error($ts)) self::fail($ts->get_error_message());

        $name   = self::post('name', 120);
        $number = self::post('order', 64);
        $email  = sanitize_email(self::post('email', 190));
        if ($name === '' || $number === '' || !is_email($email)) {
            self::fail(__('Συμπληρώστε ονοματεπώνυμο, αριθμό παραγγελίας και έγκυρο email.', 'eu-withdrawal-request'));
        }

        $user_id = get_current_user_id();
        $order   = EWR_Orders::find_by_number($number);

        if ($user_id) {
            if (!$order || !EWR_Orders::belongs_to_user($order, $user_id)) {
                self::fail(__('Δεν βρέθηκε παραγγελία με αυτόν τον αριθμό στον λογαριασμό σας. Αν η αγορά έγινε ως επισκέπτης, αποσυνδεθείτε και χρησιμοποιήστε το email της παραγγελίας.', 'eu-withdrawal-request'));
            }
        } else {
            if (!$order || !EWR_Orders::email_matches($order, $email)) self::fail($generic);
            if (!EWR_Settings::get('guest_any_order') && $order->get_customer_id()) {
                self::fail(__('Η παραγγελία έγινε από λογαριασμό πελάτη. Συνδεθείτε στον λογαριασμό σας για να υποβάλετε τη δήλωση.', 'eu-withdrawal-request'));
            }
        }

        $ok = EWR_Orders::check($order);
        if (is_wp_error($ok)) self::fail($ok->get_error_message());

        $data = [
            'order_id' => $order->get_id(),
            'user_id'  => $user_id,
            'name'     => $name,
            'email'    => $email,
            'method'   => $user_id ? 'account' : 'email_otp',
            'verified' => (bool) $user_id,
        ];

        if ($user_id) {
            $token = EWR_Session::create($data);
            wp_send_json_success(['step' => 'confirm', 'token' => $token, 'html' => self::confirm_html($order, $data)]);
        }

        if (!EWR_Security::rate_ok('otp|' . $order->get_id(), (int) apply_filters('ewr_otp_order_limit', 6), HOUR_IN_SECONDS)) {
            self::fail(__('Έχουν σταλεί πολλοί κωδικοί για αυτή την παραγγελία. Δοκιμάστε ξανά αργότερα.', 'eu-withdrawal-request'));
        }
        $token = EWR_Session::create($data);
        $code  = EWR_Session::issue_otp($token, $data);
        if (!EWR_Emails::otp($email, $code, $order->get_order_number())) {
            EWR_Session::delete($token);
            self::fail(__('Δεν ήταν δυνατή η αποστολή του email. Δοκιμάστε ξανά ή επικοινωνήστε μαζί μας.', 'eu-withdrawal-request'));
        }
        wp_send_json_success(['step' => 'otp', 'token' => $token] + self::otp_state($data));
    }

    public static function ajax_resend() {
        self::guard();
        $data = self::session_or_fail($token);
        if (!empty($data['verified'])) self::fail(__('Η επαλήθευση έχει ήδη ολοκληρωθεί.', 'eu-withdrawal-request'));
        $wait = EWR_Session::RESEND_COOLDOWN - (time() - (int) ($data['otp_sent_at'] ?? 0));
        if ($wait > 0) {
            /* translators: %d: seconds */
            self::fail(sprintf(__('Περιμένετε %d δευτερόλεπτα πριν ζητήσετε νέο κωδικό.', 'eu-withdrawal-request'), $wait), ['resend_in' => $wait]);
        }
        if ((int) ($data['otp_sends'] ?? 0) >= EWR_Session::MAX_OTP_SENDS
            || !EWR_Security::rate_ok('otp|' . (int) $data['order_id'], (int) apply_filters('ewr_otp_order_limit', 6), HOUR_IN_SECONDS)) {
            self::fail(__('Έχουν σταλεί πολλοί κωδικοί. Δοκιμάστε ξανά αργότερα.', 'eu-withdrawal-request'));
        }
        $order = wc_get_order((int) $data['order_id']);
        if (!$order) self::fail(__('Η συνεδρία έληξε. Ξεκινήστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);
        $code = EWR_Session::issue_otp($token, $data);
        if (!EWR_Emails::otp($data['email'], $code, $order->get_order_number())) {
            self::fail(__('Δεν ήταν δυνατή η αποστολή του email. Δοκιμάστε ξανά.', 'eu-withdrawal-request'));
        }
        wp_send_json_success(['message' => __('Στάλθηκε νέος κωδικός.', 'eu-withdrawal-request')] + self::otp_state($data));
    }

    public static function ajax_verify() {
        self::guard();
        $data = self::session_or_fail($token);
        if (empty($data['verified'])) {
            $res = EWR_Session::check_otp($token, $data, self::post('code', 20));
            if (is_wp_error($res)) self::fail($res->get_error_message(), (array) $res->get_error_data());
        }
        $order = wc_get_order((int) $data['order_id']);
        if (!$order) self::fail(__('Η συνεδρία έληξε. Ξεκινήστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);
        $ok = EWR_Orders::check($order);
        if (is_wp_error($ok)) { EWR_Session::delete($token); self::fail($ok->get_error_message(), ['restart' => true]); }
        wp_send_json_success(['step' => 'confirm', 'html' => self::confirm_html($order, $data)]);
    }

    public static function ajax_confirm() {
        self::guard();
        $data = self::session_or_fail($token);
        if (empty($data['verified'])) self::fail(__('Απαιτείται επαλήθευση.', 'eu-withdrawal-request'), ['restart' => true]);

        $order = wc_get_order((int) $data['order_id']);
        if (!$order) self::fail(__('Η συνεδρία έληξε. Ξεκινήστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);

        // One confirmation at a time per order (double clicks, parallel tabs).
        $lock = 'ewr_lock_' . $order->get_id();
        if (!add_option($lock, time(), '', 'no')) {
            if (time() - (int) get_option($lock) < 30) self::fail(__('Η δήλωσή σας υποβάλλεται ήδη. Περιμένετε λίγο.', 'eu-withdrawal-request'));
            update_option($lock, time(), false);
        }

        $result = self::confirm_locked($order->get_id(), $token, $data);
        delete_option($lock);

        if (is_wp_error($result)) self::fail($result->get_error_message(), (array) $result->get_error_data());
        $request_id = $result;
        wp_send_json_success(['step' => 'done', 'html' => self::done_html($request_id)]);
    }

    /** @return int|WP_Error  Runs while the order lock is held; never exits. */
    private static function confirm_locked($order_id, $token, array $data) {
        $order = wc_get_order($order_id); // fresh meta after acquiring the lock
        $ok = $order ? EWR_Orders::check($order) : new WP_Error('ewr', __('Η συνεδρία έληξε. Ξεκινήστε ξανά.', 'eu-withdrawal-request'));
        if (is_wp_error($ok)) {
            EWR_Session::delete($token);
            return new WP_Error('ewr', $ok->get_error_message(), ['restart' => true]);
        }

        $rows     = EWR_Orders::items($order);
        $selected = isset($_POST['items']) ? array_map('absint', (array) wp_unslash($_POST['items'])) : []; // phpcs:ignore WordPress.Security
        $qtys     = isset($_POST['qty']) ? (array) wp_unslash($_POST['qty']) : []; // phpcs:ignore WordPress.Security
        $items    = [];
        foreach (array_unique($selected) as $item_id) {
            if (!isset($rows[$item_id]) || !$rows[$item_id]['withdrawable'] || $rows[$item_id]['remaining'] < 1) continue;
            $qty = isset($qtys[$item_id]) && !is_array($qtys[$item_id]) ? absint($qtys[$item_id]) : $rows[$item_id]['remaining'];
            $items[$item_id] = max(1, min($qty, $rows[$item_id]['remaining']));
        }
        if (!$items) return new WP_Error('ewr', __('Επιλέξτε τουλάχιστον ένα προϊόν.', 'eu-withdrawal-request'));

        $reason = isset($_POST['reason']) ? mb_substr(sanitize_textarea_field(wp_unslash($_POST['reason'])), 0, 1000) : ''; // phpcs:ignore WordPress.Security

        EWR_Session::delete($token); // single use
        $request_id = EWR_Requests::create($order, [
            'name'    => $data['name'],
            'email'   => $data['email'],
            'method'  => $data['method'],
            'user_id' => (int) $data['user_id'],
            'reason'  => trim($reason),
        ], $items);
        if (is_wp_error($request_id)) {
            return new WP_Error('ewr', __('Δεν ήταν δυνατή η καταχώριση. Δοκιμάστε ξανά ή επικοινωνήστε μαζί μας.', 'eu-withdrawal-request'), ['restart' => true]);
        }
        return (int) $request_id;
    }

    /* ------------------------------------------------------------------ fragments */

    private static function confirm_html(WC_Order $order, array $data) {
        $rows = EWR_Orders::items($order);
        $date = $order->get_date_created();
        ob_start();
        ?>
        <h3 class="<?php echo esc_attr(self::cls('title', 'ewr-title')); ?>"><?php
            /* translators: %s: order number */
            echo esc_html(sprintf(__('Δήλωση υπαναχώρησης – παραγγελία #%s', 'eu-withdrawal-request'), $order->get_order_number())); ?></h3>
        <p><?php esc_html_e('Επιλέξτε τα προϊόντα για τα οποία υπαναχωρείτε από τη σύμβαση. Από προεπιλογή έχουν επιλεγεί όλα.', 'eu-withdrawal-request'); ?></p>
        <ul class="<?php echo esc_attr(self::cls('list', 'ewr-items')); ?>">
            <?php foreach ($rows as $row) :
                $available = $row['withdrawable'] && $row['remaining'] > 0; ?>
                <li class="ewr-item<?php echo $available ? '' : ' is-disabled'; ?>">
                    <label>
                        <input type="checkbox" class="<?php echo esc_attr(self::cls('checkbox')); ?>" name="items[]" value="<?php echo (int) $row['id']; ?>" <?php echo $available ? 'checked' : 'disabled'; ?>>
                        <span class="ewr-item-name"><?php echo esc_html($row['name']); ?>
                            <?php if ($row['meta'] !== '') : ?><small class="<?php echo esc_attr(self::cls('meta')); ?>"><?php echo esc_html($row['meta']); ?></small><?php endif; ?>
                        </span>
                    </label>
                    <?php if ($available && $row['remaining'] > 1) : ?>
                        <span class="ewr-qty"><label><?php esc_html_e('Ποσότητα', 'eu-withdrawal-request'); ?>
                            <select class="<?php echo esc_attr(self::cls('select')); ?>" name="qty[<?php echo (int) $row['id']; ?>]">
                                <?php for ($i = $row['remaining']; $i >= 1; $i--) : ?>
                                    <option value="<?php echo (int) $i; ?>"><?php echo (int) $i; ?></option>
                                <?php endfor; ?>
                            </select></label></span>
                    <?php elseif ($available) : ?>
                        <span class="ewr-qty">× 1</span>
                    <?php elseif (!$row['withdrawable']) : ?>
                        <span class="<?php echo esc_attr(self::cls('meta', 'ewr-note')); ?>"><?php esc_html_e('Εξαιρείται από το δικαίωμα υπαναχώρησης (π.χ. κατασκευή κατά παραγγελία).', 'eu-withdrawal-request'); ?></span>
                    <?php else : ?>
                        <span class="<?php echo esc_attr(self::cls('meta', 'ewr-note')); ?>"><?php esc_html_e('Έχει ήδη υποβληθεί δήλωση ή επιστραφεί.', 'eu-withdrawal-request'); ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="<?php echo esc_attr(self::cls('statement', 'ewr-statement')); ?>">
            <p><strong><?php esc_html_e('Δήλωση:', 'eu-withdrawal-request'); ?></strong>
            <?php
            /* translators: 1: order number, 2: order date */
            echo esc_html(sprintf(__('Με την παρούσα δηλώνω ότι υπαναχωρώ από τη σύμβαση πώλησης των επιλεγμένων αγαθών της παραγγελίας #%1$s%2$s.', 'eu-withdrawal-request'), $order->get_order_number(), $date ? ' της ' . wp_date('d/m/Y', $date->getTimestamp()) : '')); ?></p>
            <p><?php echo esc_html__('Ονοματεπώνυμο:', 'eu-withdrawal-request') . ' ' . esc_html($data['name']); ?><br>
               <?php echo esc_html__('Η επιβεβαίωση θα σταλεί στο:', 'eu-withdrawal-request') . ' ' . esc_html($data['email']); ?></p>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private static function done_html($request_id) {
        $r = EWR_Requests::get($request_id);
        ob_start();
        ?>
        <h3 class="<?php echo esc_attr(self::cls('title', 'ewr-title')); ?>"><?php esc_html_e('Η δήλωση υπαναχώρησης υποβλήθηκε', 'eu-withdrawal-request'); ?></h3>
        <p><?php
            /* translators: 1: reference, 2: date-time */
            echo esc_html(sprintf(__('Αριθμός αιτήματος: %1$s – Υποβλήθηκε στις %2$s.', 'eu-withdrawal-request'), $r['reference'], EWR_Requests::format_time($r['submitted_gmt']))); ?></p>
        <p><?php
            /* translators: %s: email */
            echo esc_html(sprintf(__('Στείλαμε επιβεβαίωση παραλαβής με το περιεχόμενο της δήλωσης στο %s. Θα επικοινωνήσουμε μαζί σας για την επιστροφή των προϊόντων.', 'eu-withdrawal-request'), $r['email'])); ?></p>
        <?php
        return (string) ob_get_clean();
    }
}
