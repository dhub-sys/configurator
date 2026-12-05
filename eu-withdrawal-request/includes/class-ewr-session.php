<?php
if (!defined('ABSPATH')) exit;

/**
 * Short-lived server-side state of one withdrawal flow, keyed by a random token
 * the browser holds. Nothing about the order is trusted from the browser.
 */
final class EWR_Session {
    const TTL = 1800; // 30 minutes
    const MAX_OTP_ATTEMPTS = 5;
    const MAX_OTP_SENDS = 4;
    const RESEND_COOLDOWN = 60;

    public static function create(array $data) {
        $token = wp_generate_password(32, false, false);
        $data['created'] = time();
        set_transient('ewr_s_' . $token, $data, self::TTL);
        return $token;
    }

    /** @return array|null */
    public static function get($token) {
        if (!is_string($token) || !preg_match('/^[A-Za-z0-9]{32}$/', $token)) return null;
        $data = get_transient('ewr_s_' . $token);
        if (!is_array($data)) return null;
        // A flow never crosses login/logout.
        if ((int) ($data['user_id'] ?? 0) !== get_current_user_id()) return null;
        return $data;
    }

    public static function save($token, array $data) {
        $left = self::TTL - (time() - (int) ($data['created'] ?? time()));
        if ($left <= 0) { self::delete($token); return; }
        set_transient('ewr_s_' . $token, $data, $left);
    }

    public static function delete($token) {
        delete_transient('ewr_s_' . $token);
    }

    /** Creates a new OTP in the session and returns the plain code (only ever sent by email). */
    public static function issue_otp($token, array &$data) {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $data['otp_hash']     = self::otp_hash($token, $code);
        $data['otp_expires']  = time() + 60 * (int) EWR_Settings::get('otp_ttl');
        $data['otp_attempts'] = 0;
        $data['otp_sent_at']  = time();
        $data['otp_sends']    = (int) ($data['otp_sends'] ?? 0) + 1;
        self::save($token, $data);
        return $code;
    }

    /** @return true|WP_Error  On error, 'restart' in error data means the session was dropped. */
    public static function check_otp($token, array &$data, $code) {
        $code = preg_replace('/\D/', '', (string) $code);
        if (empty($data['otp_hash'])) {
            return new WP_Error('ewr_otp', __('Ζητήστε νέο κωδικό.', 'eu-withdrawal-request'));
        }
        if ((int) $data['otp_attempts'] >= self::MAX_OTP_ATTEMPTS) {
            self::delete($token);
            return new WP_Error('ewr_otp', __('Πάρα πολλές λανθασμένες προσπάθειες. Ξεκινήστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);
        }
        if (time() > (int) $data['otp_expires']) {
            return new WP_Error('ewr_otp', __('Ο κωδικός έληξε. Ζητήστε νέο κωδικό.', 'eu-withdrawal-request'));
        }
        $data['otp_attempts']++;
        if (strlen($code) !== 6 || !hash_equals($data['otp_hash'], self::otp_hash($token, $code))) {
            self::save($token, $data);
            $left = self::MAX_OTP_ATTEMPTS - (int) $data['otp_attempts'];
            if ($left <= 0) {
                self::delete($token);
                return new WP_Error('ewr_otp', __('Πάρα πολλές λανθασμένες προσπάθειες. Ξεκινήστε ξανά.', 'eu-withdrawal-request'), ['restart' => true]);
            }
            /* translators: %d: attempts left */
            return new WP_Error('ewr_otp', sprintf(_n('Λανθασμένος κωδικός. Απομένει %d προσπάθεια.', 'Λανθασμένος κωδικός. Απομένουν %d προσπάθειες.', $left, 'eu-withdrawal-request'), $left));
        }
        $data['verified'] = true;
        unset($data['otp_hash'], $data['otp_expires']);
        self::save($token, $data);
        return true;
    }

    private static function otp_hash($token, $code) {
        return hash_hmac('sha256', $token . '|' . $code, wp_salt('auth'));
    }
}
