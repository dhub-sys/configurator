<?php
if (!defined('ABSPATH')) exit;

/**
 * Emails sent through the WooCommerce mailer, so they use the shop's email template.
 */
final class EWR_Emails {

    private static function send($to, $subject, $heading, $html, $reply_to = '') {
        if (!function_exists('WC') || !WC()) return false;
        $mailer  = WC()->mailer();
        $message = $mailer->wrap_message($heading, $html);
        $headers = "Content-Type: text/html; charset=UTF-8\r\n";
        if ($reply_to && is_email($reply_to)) $headers .= 'Reply-To: ' . $reply_to . "\r\n";
        return $mailer->send($to, $subject, $message, $headers);
    }

    private static function shop() {
        return wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
    }

    public static function otp($email, $code, $order_number) {
        $minutes = (int) EWR_Settings::get('otp_ttl');
        $html  = '<p>Λάβαμε αίτημα υπαναχώρησης για την παραγγελία <strong>#' . esc_html($order_number) . '</strong>.</p>';
        $html .= '<p>Ο κωδικός επαλήθευσης είναι:</p>';
        $html .= '<p style="font-size:28px;font-weight:bold;letter-spacing:6px;margin:16px 0">' . esc_html($code) . '</p>';
        /* translators: %d: minutes */
        $html .= '<p>' . esc_html(sprintf(__('Ο κωδικός ισχύει για %d λεπτά. Μην τον κοινοποιήσετε σε κανέναν.', 'eu-withdrawal-request'), $minutes)) . '</p>';
        $html .= '<p>Αν δεν κάνατε εσείς αυτό το αίτημα, αγνοήστε το μήνυμα· δεν θα υποβληθεί καμία δήλωση χωρίς τον κωδικό.</p>';
        /* translators: 1: code, 2: shop name */
        $subject = sprintf(__('%1$s – κωδικός επαλήθευσης υπαναχώρησης (%2$s)', 'eu-withdrawal-request'), $code, self::shop());
        return self::send($email, $subject, __('Κωδικός επαλήθευσης', 'eu-withdrawal-request'), $html);
    }

    private static function record_html(array $r) {
        $rows = [
            'Αριθμός αιτήματος'           => $r['reference'],
            'Αριθμός παραγγελίας'         => '#' . $r['order_number'] . ($r['order_date'] ? ' (' . wp_date('d/m/Y', (int) $r['order_date']) . ')' : ''),
            'Ονοματεπώνυμο'               => $r['name'],
            'Email'                       => $r['email'],
            'Ημερομηνία και ώρα υποβολής' => EWR_Requests::format_time($r['submitted_gmt']),
        ];
        $html = '<table cellspacing="0" cellpadding="6" border="1" style="border-collapse:collapse;width:100%;border-color:#e5e5e5;margin-bottom:16px">';
        foreach ($rows as $k => $v) {
            $html .= '<tr><th style="text-align:left;width:40%">' . esc_html($k) . '</th><td>' . esc_html($v) . '</td></tr>';
        }
        $html .= '</table>';
        $html .= '<h3>Προϊόντα</h3><ul>';
        foreach ($r['items'] as $l) {
            $html .= '<li>' . esc_html($l['name']) . (!empty($l['meta']) ? ' <small>(' . esc_html($l['meta']) . ')</small>' : '') . ' × ' . (int) $l['qty'] . '</li>';
        }
        $html .= '</ul>';
        return $html;
    }

    /** Acknowledgement of receipt on a durable medium (art. 11a(3)): content + date and time of submission. */
    public static function customer_ack($request_id) {
        $r = EWR_Requests::get($request_id);
        $html  = '<p>Αγαπητέ/ή ' . esc_html($r['name']) . ',</p>';
        $html .= '<p>Επιβεβαιώνουμε ότι λάβαμε τη δήλωση υπαναχώρησής σας. Παρακάτω θα βρείτε το περιεχόμενό της καθώς και την ημερομηνία και ώρα υποβολής.</p>';
        $html .= self::record_html($r);
        $html .= '<h3>Κείμενο δήλωσης</h3><p style="white-space:pre-line">' . esc_html($r['statement']) . '</p>';
        $html .= '<p>Θα επικοινωνήσουμε μαζί σας σχετικά με την επιστροφή των προϊόντων. Η επιστροφή των χρημάτων γίνεται σύμφωνα με την πολιτική επιστροφών του καταστήματος και την ισχύουσα νομοθεσία.</p>';
        $html  = (string) apply_filters('ewr_customer_email_html', $html, $r);
        /* translators: 1: reference, 2: order number */
        $subject = sprintf(__('Επιβεβαίωση παραλαβής δήλωσης υπαναχώρησης %1$s – παραγγελία #%2$s', 'eu-withdrawal-request'), $r['reference'], $r['order_number']);
        $sent = self::send($r['email'], $subject, __('Λάβαμε τη δήλωση υπαναχώρησής σας', 'eu-withdrawal-request'), $html, EWR_Settings::admin_email());
        update_post_meta($request_id, '_ewr_ack_sent', $sent ? time() : 0);
        return $sent;
    }

    public static function admin_notice($request_id) {
        $r = EWR_Requests::get($request_id);
        $html  = '<p>Νέα δήλωση υπαναχώρησης (' . esc_html(EWR_Requests::method_label($r['method'])) . ').</p>';
        $html .= self::record_html($r);
        if ($r['reason'] !== '') $html .= '<p><strong>Σχόλιο πελάτη:</strong><br>' . nl2br(esc_html($r['reason'])) . '</p>';
        $html .= '<p><a href="' . esc_url(admin_url('post.php?post=' . (int) $request_id . '&action=edit')) . '">Προβολή αιτήματος</a></p>';
        /* translators: 1: shop name, 2: reference, 3: order number */
        $subject = sprintf(__('[%1$s] Νέα υπαναχώρηση %2$s – παραγγελία #%3$s', 'eu-withdrawal-request'), self::shop(), $r['reference'], $r['order_number']);
        return self::send(EWR_Settings::admin_email(), $subject, __('Νέα δήλωση υπαναχώρησης', 'eu-withdrawal-request'), $html, $r['email']);
    }
}
