<?php
if (!defined('ABSPATH')) exit;

/**
 * Anti-abuse: honeypot, signed time trap, rate limits, Cloudflare Turnstile.
 */
final class EWR_Security {
    const HONEYPOT_FIELD = 'ewr_website';
    const TIME_FIELD     = 'ewr_ts';
    const TURNSTILE_URL  = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    const TURNSTILE_ACTION = 'ewr_withdrawal';

    /**
     * REMOTE_ADDR only: forwarded headers can be forged. Behind Cloudflare or a proxy,
     * either restore the visitor IP at the web server or use the `ewr_client_ip` filter.
     */
    public static function client_ip() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $ip = (string) apply_filters('ewr_client_ip', $ip);
        return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
    }

    public static function honeypot_ok() {
        return empty($_POST[self::HONEYPOT_FIELD]); // phpcs:ignore WordPress.Security.NonceVerification
    }

    /** Signed render time, safe to cache: an old value only makes the check easier to pass. */
    public static function time_token() {
        $t = time();
        return $t . '.' . substr(hash_hmac('sha256', 'ewr-ts|' . $t, wp_salt('nonce')), 0, 24);
    }

    public static function time_ok($token) {
        $parts = explode('.', (string) $token);
        if (count($parts) !== 2 || !ctype_digit($parts[0])) return false;
        $t = (int) $parts[0];
        $expected = substr(hash_hmac('sha256', 'ewr-ts|' . $t, wp_salt('nonce')), 0, 24);
        if (!hash_equals($expected, $parts[1])) return false;
        $elapsed = time() - $t;
        return $elapsed >= (int) EWR_Settings::get('min_seconds') && $elapsed >= -5;
    }

    /**
     * Fixed-window counter. Returns false once $max hits were already recorded in the window.
     */
    public static function rate_ok($key, $max, $window) {
        $tkey = 'ewr_rl_' . md5($key);
        $data = get_transient($tkey);
        $now  = time();
        if (!is_array($data) || empty($data['reset']) || $data['reset'] <= $now) {
            $data = ['count' => 0, 'reset' => $now + $window];
        }
        if ($data['count'] >= $max) return false;
        $data['count']++;
        set_transient($tkey, $data, max(1, $data['reset'] - $now));
        return true;
    }

    public static function turnstile_enabled() {
        return EWR_Settings::get('turnstile_site_key') !== '' && EWR_Settings::get('turnstile_secret') !== '';
    }

    /** @return true|WP_Error */
    public static function verify_turnstile($response) {
        if (!self::turnstile_enabled()) return true;
        $response = is_string($response) ? trim($response) : '';
        if ($response === '' || strlen($response) > 2048) {
            return new WP_Error('ewr_turnstile', __('Ολοκληρώστε τον έλεγχο ασφαλείας και δοκιμάστε ξανά.', 'eu-withdrawal-request'));
        }
        $res = wp_remote_post(self::TURNSTILE_URL, [
            'timeout' => 10,
            'body'    => [
                'secret'   => EWR_Settings::get('turnstile_secret'),
                'response' => $response,
                'remoteip' => self::client_ip(),
            ],
        ]);
        if (is_wp_error($res) || (int) wp_remote_retrieve_response_code($res) !== 200) {
            return new WP_Error('ewr_turnstile', __('Δεν ήταν δυνατή η επαλήθευση ασφαλείας. Δοκιμάστε ξανά σε λίγο.', 'eu-withdrawal-request'));
        }
        $body = json_decode(wp_remote_retrieve_body($res), true);
        $ok   = is_array($body) && !empty($body['success']);
        if ($ok && !empty($body['action']) && $body['action'] !== self::TURNSTILE_ACTION) $ok = false;
        // Optional strict hostname check (off by default: Turnstile test keys report example.com).
        $allowed = (array) apply_filters('ewr_turnstile_hostnames', []);
        if ($ok && $allowed && !in_array($body['hostname'] ?? '', $allowed, true)) $ok = false;
        return $ok ? true : new WP_Error('ewr_turnstile', __('Ο έλεγχος ασφαλείας απέτυχε. Δοκιμάστε ξανά.', 'eu-withdrawal-request'));
    }
}
