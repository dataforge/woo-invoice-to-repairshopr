<?php
/**
 * Admin alerts for Woo Invoice to RepairShopr
 *
 * Emails the configured address when an automatic sync could not finish, so a held
 * payment or mismatched invoice does not sit unnoticed in an order note.
 */

if (!defined('ABSPATH')) {
    exit;
}

class WIR_Notifier {

    /**
     * Orders already alerted in this request (invoice and payment sync run back to back).
     *
     * @var array
     */
    private static $alerted = array();

    /**
     * Address alerts go to: the plugin setting, else the site admin email.
     *
     * @return string
     */
    public static function get_recipient() {
        $to = trim((string) get_option('woo_inv_to_rs_alert_email', ''));
        return $to !== '' ? $to : (string) get_option('admin_email', '');
    }

    /**
     * Email an alert about an order. Sends at most one email per order per request.
     *
     * @param WC_Order $order
     * @param string $message
     * @return bool Whether an email was sent
     */
    public static function alert($order, $message) {
        $order_id = $order->get_id();
        if (isset(self::$alerted[$order_id])) {
            return false;
        }
        self::$alerted[$order_id] = true;

        $to = self::get_recipient();
        if ($to === '') {
            error_log('woo_inv_to_rs: No alert email configured; alert for order ' . $order_id . ' not sent.');
            return false;
        }

        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $subject = sprintf('[%s] RepairShopr sync needs attention: order #%s', $site, $order->get_order_number());
        $body = $message . "\n\n"
            . 'Order: ' . $order->get_edit_order_url() . "\n"
            . 'Customer: ' . $order->get_formatted_billing_full_name() . "\n"
            . 'Order total: $' . number_format(floatval($order->get_total()), 2, '.', '') . "\n";

        $sent = wp_mail($to, $subject, $body);
        error_log('woo_inv_to_rs: Alert email for order ' . $order_id . ($sent ? ' sent to ' . $to : ' FAILED to send to ' . $to));
        return $sent;
    }
}
