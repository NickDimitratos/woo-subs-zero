<?php

defined('ABSPATH') || exit;

/** Verify legacy GET notifications against authenticated PAY.nl data. */
final class WSZ_PayNL_Exchange_Recovery
{
    private const CHECK = 'wsz_subs_check_paynl_parent_order_token';

    public static function eligible(WC_Order $order): bool
    {
        return WSZ_PayNL_Gateway_Integration::are_card_tokens_enabled()
            && WSZ_PayNL_Gateway_Integration::is_supported_gateway_id((string) $order->get_payment_method())
            && $order->get_customer_id() > 0
            && !empty($order->get_meta('_wsz_subscription_ids', true))
            && ($order->is_paid() || ('active' === $order->get_status() && $order->get_date_paid()))
            && '' !== (string) $order->get_transaction_id();
    }

    /** The notification is only a wake-up signal. Never persist its query string or card token. */
    public static function acknowledge_if_queued(WC_Order $order, string $raw, array $hint): void
    {
        if ('GET' !== ($_SERVER['REQUEST_METHOD'] ?? '') || '' !== $raw
            || !self::eligible($order) || ($hint['order_id'] ?? '') !== $order->get_transaction_id()) {
            return;
        }
        $saved = WSZ_PayNL_Gateway_Integration::has_valid_recurring_payment_token($order, (int) $order->get_meta('_payment_token_id', true));
        $accepted = $saved || self::schedule((int) $order->get_id(), 0, 60);
        if (!headers_sent()) {
            status_header($accepted ? 200 : 503);
            header('Content-Type: text/plain; charset=utf-8');
        }
        // PAY.nl expects the legacy text protocol for GET exchanges.
        echo $accepted ? ($saved ? 'TRUE| Already saved' : 'TRUE| Verification queued') : 'FALSE| Queue unavailable';
        exit;
    }

    public static function schedule(int $order_id, int $attempt, int $delay): bool
    {
        if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_single_action')) {
            return false;
        }
        $args = array('order_id' => $order_id);
        if ($attempt > 0) {
            $args['attempt'] = $attempt;
        }
        if (as_has_scheduled_action(self::CHECK, $args, WSZ_Subscription_Manager::ACTION_GROUP)) {
            return true;
        }
        // Some Action Scheduler stores deduplicate by hook and group regardless of arguments.
        $group = WSZ_Subscription_Manager::ACTION_GROUP . '-card-' . $order_id . '-' . $attempt;
        return as_has_scheduled_action(self::CHECK, $args, $group)
            || as_schedule_single_action(time() + $delay, self::CHECK, $args, $group, true) > 0;
    }

    /** Return only provider-confirmed fields needed by the existing token storage path. */
    public static function lookup(WC_Order $order, array $credentials): array
    {
        $transaction = (string) $order->get_transaction_id();
        if (!self::eligible($order) || empty($credentials['username']) || empty($credentials['password']) || empty($credentials['service_id'])) {
            return array();
        }
        $query = http_build_query(array('orderId' => array('eq' => $transaction), 'action' => array('eq' => 'token')));
        $list = self::get('exchanges?' . $query, $credentials);
        foreach (array_slice((array) ($list['exchanges'] ?? array()), 0, 5) as $row) {
            $code = $row['code'] ?? '';
            if (($row['orderId'] ?? '') !== $transaction || ($row['action'] ?? '') !== 'token'
                || !is_string($code) || !preg_match('/^UL-[0-9]{4}-[0-9]{4}-[0-9]{4}$/D', $code)) {
                continue;
            }
            $detail = self::get('exchanges/info/' . $code, $credentials);
            $body = $detail['requestBody'] ?? null;
            if (($detail['code'] ?? '') !== $code || ($detail['action'] ?? '') !== 'token'
                || ($detail['service']['code'] ?? '') !== $credentials['service_id']
                || ($detail['orderId'] ?? '') !== $transaction || !is_array($body)
                || ($body['order_id'] ?? '') !== $transaction) {
                continue;
            }
            $token = WSZ_PayNL_Token_Support::extract_recurring_id($body);
            if ('' !== $token) {
                return array('action' => 'token', 'order_id' => $transaction, 'recurring_id' => $token);
            }
        }
        return array();
    }

    /** A GET callback supplies only the lookup key, never the result. */
    public static function renewal_status(WC_Order $order, string $id, array $credentials): ?string
    {
        if (!preg_match('/^[0-9]{10,12}X[A-Za-z0-9]{4,5}$/D', $id)
            || empty($credentials['username']) || empty($credentials['password']) || empty($credentials['service_id'])) {
            return null;
        }
        $data = self::get('orders/' . $id . '/status', $credentials, true);
        $cents = (int) round((float) $order->get_total() * 100);
        $currency = $order->get_currency();
        if ($cents <= 0 || ($data['orderId'] ?? null) !== $id || ($data['serviceId'] ?? null) !== $credentials['service_id']
            || ($data['reference'] ?? null) !== 'WSZ-R' . $order->get_id()
            || ($data['integration']['test'] ?? false) !== false || ($data['amount']['currency'] ?? null) !== $currency
            || !in_array($data['amount']['value'] ?? null, array($cents, (string) $cents), true)
            || !in_array($data['amountRefunded']['value'] ?? 0, array(0, '0'), true)) {
            return null;
        }
        $code = $data['status']['code'] ?? null;
        if (!is_int($code) && !is_string($code)) {
            return null;
        }
        $paid = '100' === (string) $code;
        $expected = $paid ? $cents : 0;
        if (isset($data['amountPaid']) && (!in_array($data['amountPaid']['value'] ?? null, array($expected, (string) $expected), true)
            || ($data['amountPaid']['currency'] ?? null) !== $currency)) {
            return null;
        }
        return match ((string) $code) {
            '100' => 'paid',
            '-80' => 'expired',
            '-90', '-64', '-63', '-61', '-60' => 'failed',
            '20', '50', '80', '85', '90', '95', '97', '98' => 'pending',
            default => null,
        };
    }

    private static function get(string $path, array $credentials, bool $connect = false): array
    {
        $base = $connect ? 'https://connect.pay.nl/v1/' : 'https://rest.pay.nl/v2/';
        $response = wp_remote_get($base . $path, array(
            'headers' => array('Accept' => 'application/json', 'Authorization' => 'Basic ' . base64_encode($credentials['username'] . ':' . $credentials['password'])),
            'timeout' => 6, 'redirection' => 0, 'limit_response_size' => 262144,
        ));
        if (!is_array($response) || 200 !== wp_remote_retrieve_response_code($response)) {
            return array();
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($data) ? $data : array();
    }
}
