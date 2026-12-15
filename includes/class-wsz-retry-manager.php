<?php

defined('ABSPATH') || exit;

class WSZ_Retry_Manager
{
    private const ATTEMPT_META_KEY = '_wsz_retry_attempt';

    private const RECORDS_META_KEY = '_wsz_retry_records';

    private WSZ_Subscription_Manager $subscription_manager;

    private WSZ_Payment_Handler $payment_handler;

    public function __construct(WSZ_Subscription_Manager $subscription_manager, WSZ_Payment_Handler $payment_handler)
    {
        $this->subscription_manager = $subscription_manager;
        $this->payment_handler = $payment_handler;
    }

    public function init(): void
    {
        add_filter('woocommerce_order_actions', array($this, 'card_actions'), 10, 2);
        add_action('woocommerce_order_actions_start', array($this, 'card_fields'));
        add_action('woocommerce_order_action_wsz_retry_expired_card', array($this, 'retry_expired_card'));
        add_action('wsz_subs_process_retry', array($this, 'process_retry'), 10, 3);
    }

    /** Only recover the first orphaned retry. Never compete with a queued worker. */
    private function orphaned_card(WC_Order $order): ?WC_Order
    {
        $sid = (int) $order->get_meta('_wsz_subscription_id', true);
        $args = array('subscription_id' => $sid, 'order_id' => $order->get_id(), 'attempt' => 1);
        if (!$sid || !current_user_can('manage_woocommerce') || !current_user_can('edit_shop_order', $order->get_id())
            || 'shop_order' !== $order->get_type() || !$order->needs_payment() || $order->is_paid()
            || '' !== (string) $order->get_transaction_id() || (float) $order->get_total() <= 0
            || 1 !== (int) $order->get_meta(self::ATTEMPT_META_KEY, true)
            || 'pending' !== ($this->get_retry_records($order)[1]['status'] ?? '')
            || $order->get_meta('_wsz_card_retry_consumed', true) || $order->get_meta('_wsz_paynl_card_review', true)
            || $order->get_meta('_wsz_cycle_completed', true) === 'yes' || 'yes' === $order->get_meta('_wsz_async_payment_pending', true)
            || !function_exists('as_has_scheduled_action') || as_has_scheduled_action('wsz_subs_process_retry', $args, WSZ_Subscription_Manager::ACTION_GROUP)
            || !WSZ_PayNL_Gateway_Integration::is_supported_gateway_id($order->get_payment_method())) {
            return null;
        }
        $sub = $this->subscription_manager->get_subscription($sid);
        if (!$sub instanceof WC_Order || 'on-hold' !== $sub->get_status() || !$order->get_customer_id()
            || $order->get_customer_id() !== $sub->get_customer_id() || $order->get_payment_method() !== $sub->get_payment_method()
            || $sub->get_currency() !== $order->get_currency() || (float) $sub->get_total() !== (float) $order->get_total()
            || $this->subscription_manager->has_completed_all_payments($sub) || $this->subscription_manager->is_manual_renewal($sub)
            || !WSZ_PayNL_Gateway_Integration::has_valid_recurring_payment_token($sub, (int) $sub->get_meta('_payment_token_id', true))) {
            return null;
        }
        $related = $this->subscription_manager->get_related_orders($sub, 'renewal');
        return end($related) === $order->get_id() ? $sub : null;
    }

    private function card_nonce(WC_Order $order): string
    {
        return implode('|', array('wsz_expired', $order->get_id(), $order->get_customer_id(), $order->get_currency(),
            $order->get_total(), $order->get_payment_method(), $order->get_meta('_wsz_subscription_id', true)));
    }

    public function card_actions(array $actions, $order = null): array
    {
        if ($order instanceof WC_Order && $this->orphaned_card($order)) {
            $actions['wsz_retry_expired_card'] = sprintf(__('Retry saved card once (%1$s %2$s)', 'woo-subzero'), $order->get_currency(), $order->get_total());
        }
        return $actions;
    }

    public function card_fields($id): void
    {
        $order = wc_get_order($id);
        if ($order instanceof WC_Order && $this->orphaned_card($order)) {
            echo '<li><label>' . esc_html__('Expired PAY.nl order ID for a one-time retry. First check there are no other open or paid attempts.', 'woo-subzero')
                . '<input type="text" name="wsz_expired_id" autocomplete="off"></label>';
            wp_nonce_field($this->card_nonce($order), 'wsz_expired_nonce', false);
            echo '</li>';
        }
    }

    public function retry_expired_card(WC_Order $order): void
    {
        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '') || !is_string($_POST['wsz_expired_nonce'] ?? null)
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wsz_expired_nonce'])), $this->card_nonce($order))
            || !is_string($_POST['wsz_expired_id'] ?? null) || !$this->orphaned_card($order)) {
            return;
        }
        $id = sanitize_text_field(wp_unslash($_POST['wsz_expired_id']));
        $this->run_retry((int) $order->get_meta('_wsz_subscription_id', true), $order->get_id(), 1, $id);
    }

    public function get_retry_rules(): array
    {
        $rules = array(
            array('interval' => 12 * HOUR_IN_SECONDS),
            array('interval' => 12 * HOUR_IN_SECONDS),
            array('interval' => 24 * HOUR_IN_SECONDS),
            array('interval' => 48 * HOUR_IN_SECONDS),
            array('interval' => 72 * HOUR_IN_SECONDS),
        );

        $filtered = apply_filters('wsz_subs_retry_rules', $rules);

        if (!is_array($filtered) || empty($filtered)) {
            return $rules;
        }

        $normalized = array();

        foreach ($filtered as $rule) {
            if (!is_array($rule) || !isset($rule['interval'])) {
                continue;
            }

            $interval = max(1, (int) $rule['interval']);
            $normalized[] = array('interval' => $interval);
        }

        $rules = !empty($normalized) ? $normalized : $rules;
        $test_interval = $this->get_test_retry_interval();

        if ($test_interval > 0) {
            foreach ($rules as $index => $rule) {
                $rules[$index]['interval'] = $test_interval;
            }
        }

        return $rules;
    }

    /**
     * @param WC_Order $subscription
     * @param WC_Order $renewal_order
     */
    public function queue_retry($subscription, $renewal_order, string $reason = ''): bool
    {
        if (!($subscription instanceof WC_Order) || !($renewal_order instanceof WC_Order)) {
            return false;
        }

        if ($this->subscription_manager->has_completed_all_payments($subscription)
            || 'yes' === $renewal_order->get_meta('_wsz_card_retry_consumed', true)
            || 'PAY-1001' === $renewal_order->get_meta('_wsz_paynl_card_review', true)
            || 'yes' === $renewal_order->get_meta('_wsz_async_payment_pending', true) || '' !== $renewal_order->get_meta('_wsz_paynl_sepa_state', true)) {
            return false; // Never retry settled plans or unresolved provider requests.
        }

        $settings = (array) get_option('wsz_subs_options', array());
        $retries_enabled = $settings['enable_retries'] ?? 'yes';

        if ('yes' !== $retries_enabled) {
            return false;
        }

        if (!$renewal_order->needs_payment()) {
            return false;
        }

        $rules = $this->get_retry_rules();
        $next_attempt = ((int) $renewal_order->get_meta(self::ATTEMPT_META_KEY, true)) + 1;

        if ($next_attempt > count($rules)) {
            $this->update_retry_record($renewal_order, $next_attempt - 1, 'failed', 0, 'retry_rules_exhausted');
            $this->safe_update_order_status(
                $subscription,
                $renewal_order,
                $next_attempt - 1,
                'failed',
                __('Retry rules exhausted.', 'woo-subzero')
            );
            $this->log_retry_event(
                'warning',
                __('Retry rules exhausted.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $next_attempt - 1,
                array('reason' => 'retry_rules_exhausted')
            );

            $this->maybe_send_retry_email(
                $subscription,
                $renewal_order,
                $next_attempt - 1,
                'exhausted'
            );

            do_action('wsz_subs_retry_exhausted', $subscription, $renewal_order);
            return false;
        }

        $scheduled_at = time() + (int) $rules[$next_attempt - 1]['interval'];

        $this->update_retry_record($renewal_order, $next_attempt, 'pending', $scheduled_at, $reason);
        $renewal_order->update_meta_data(self::ATTEMPT_META_KEY, $next_attempt);
        $renewal_order->save();

        if ($renewal_order->has_status(array('failed'))) {
            $this->safe_update_order_status(
                $subscription,
                $renewal_order,
                $next_attempt,
                'pending',
                $this->format_retry_note('queued', $next_attempt)
            );
        }

        $this->safe_transition_subscription_status($subscription, $renewal_order, $next_attempt);

        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                $scheduled_at,
                'wsz_subs_process_retry',
                array(
                    'subscription_id' => $subscription->get_id(),
                    'order_id' => $renewal_order->get_id(),
                    'attempt' => $next_attempt,
                ),
                WSZ_Subscription_Manager::ACTION_GROUP,
                true
            );
        }

        $this->log_retry_event(
            'info',
            __('Retry payment queued.', 'woo-subzero'),
            $subscription,
            $renewal_order,
            $next_attempt,
            array(
                'scheduled_at' => $scheduled_at,
                'interval' => (int) $rules[$next_attempt - 1]['interval'],
                'reason' => $reason,
                'test_mode' => $this->get_test_retry_interval() > 0 ? 'yes' : 'no',
            )
        );

        $this->safe_do_retry_queued($subscription, $renewal_order, $next_attempt, $scheduled_at);

        $this->safe_send_retry_email($subscription, $renewal_order, $next_attempt, 'queued');

        return true;
    }

    public function process_retry(int $subscription_id, int $order_id, int $attempt): void
    {
        $this->run_retry($subscription_id, $order_id, $attempt, null);
    }

    private function run_retry(int $subscription_id, int $order_id, int $attempt, ?string $expired_id): void
    {
        if (!$this->subscription_manager->acquire_lock('retry_' . $order_id, $attempt, 300)) {
            return;
        }

        try {
            // Load after locking so another process cannot leave this worker with stale state.
            $subscription = $this->subscription_manager->get_subscription($subscription_id);
            $renewal_order = wc_get_order($order_id);
            if (!($subscription instanceof WC_Order) || !($renewal_order instanceof WC_Order)) return;
            if ($this->subscription_manager->has_completed_all_payments($subscription)
                || 'yes' === $renewal_order->get_meta('_wsz_card_retry_consumed', true)
                || 'PAY-1001' === $renewal_order->get_meta('_wsz_paynl_card_review', true)
                || 'yes' === $renewal_order->get_meta('_wsz_async_payment_pending', true) || '' !== $renewal_order->get_meta('_wsz_paynl_sepa_state', true)) {
                $this->cancel_pending_retries($renewal_order);
                return;
            }
            if (!$this->is_retry_eligible($subscription, $renewal_order, $attempt)) {
                $this->update_retry_record($renewal_order, $attempt, 'cancelled', 0, 'not_eligible');
                $this->log_retry_event(
                    'notice',
                    __('Retry payment cancelled as ineligible.', 'woo-subzero'),
                    $subscription,
                    $renewal_order,
                    $attempt,
                    array('reason' => 'not_eligible')
                );
                return;
            }

            if (null !== $expired_id) {
                $gateway = new WSZ_PayNL_Gateway_Integration($this->subscription_manager);
                if (!$this->orphaned_card($renewal_order)
                    || 'expired' !== WSZ_PayNL_Exchange_Recovery::renewal_status($renewal_order, $expired_id,
                        $gateway->get_recurring_credentials($renewal_order, $subscription))) {
                    $renewal_order->add_order_note(__('Card retry skipped. Could not verify the matching expired PAY.nl order.', 'woo-subzero'));
                    return;
                }
                $renewal_order = wc_get_order($order_id);
                if (!$renewal_order instanceof WC_Order || !$this->orphaned_card($renewal_order)
                    || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['wsz_expired_nonce'])), $this->card_nonce($renewal_order))) {
                    return;
                }
                $renewal_order->update_meta_data('_wsz_card_retry_consumed', 'yes');
                $renewal_order->save_meta_data();
            }

            $this->update_retry_record($renewal_order, $attempt, 'processing', 0, 'processing');
            $this->log_retry_event(
                'info',
                __('Retry payment processing started.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array('amount' => (float) $renewal_order->get_total())
            );

            $amount = (float) $renewal_order->get_total();
            $this->payment_handler->dispatch_scheduled_payment($subscription, $renewal_order, $amount);

            if ($renewal_order->is_paid()) {
                $this->update_retry_record($renewal_order, $attempt, 'complete', 0, 'paid');
                $this->log_retry_event(
                    'info',
                    __('Retry payment succeeded.', 'woo-subzero'),
                    $subscription,
                    $renewal_order,
                    $attempt,
                    array('reason' => 'paid')
                );

                $this->maybe_send_retry_email($subscription, $renewal_order, $attempt, 'paid');

                if ('active' !== $subscription->get_status()) {
                    $this->subscription_manager->transition_status(
                        $subscription,
                        'active',
                        __('Retry payment succeeded.', 'woo-subzero')
                    );
                }

                do_action('wsz_subs_retry_payment_complete', $subscription, $renewal_order, $attempt);

                return;
            }

            if ($this->subscription_manager->is_manual_renewal($subscription)) {
                $this->update_retry_record($renewal_order, $attempt, 'cancelled', 0, 'manual_renewal_required');
                $this->cancel_pending_retries($renewal_order);
                $this->safe_transition_subscription_status($subscription, $renewal_order, $attempt);
                do_action('wsz_subs_manual_renewal_pending_payment', $subscription, $renewal_order);
                return;
            }

            $this->update_retry_record($renewal_order, $attempt, 'failed', 0, 'payment_not_completed');
            $this->safe_update_order_status(
                $subscription,
                $renewal_order,
                $attempt,
                'failed',
                $this->format_retry_note('failed', $attempt)
            );
            $this->log_retry_event(
                'warning',
                __('Retry payment failed.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array('reason' => 'payment_not_completed')
            );
            if (null === $expired_id) {
                $this->queue_retry($subscription, $renewal_order, sprintf('retry_%d_failed', $attempt));
            }
        } catch (Throwable $throwable) {
            $this->update_retry_record($renewal_order, $attempt, 'failed', 0, $throwable->getMessage());
            $this->log_retry_event(
                'error',
                __('Retry payment processing failed.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array('reason' => $throwable->getMessage())
            );
            wc_get_logger()->error(
                sprintf('Retry processing failed for renewal order %d: %s', $order_id, $throwable->getMessage()),
                array('source' => 'woo-subzero')
            );
        } finally {
            $this->subscription_manager->release_lock('retry_' . $order_id, $attempt);
        }
    }

    private function safe_update_order_status(
        WC_Order $subscription,
        WC_Order $renewal_order,
        int $attempt,
        string $status,
        string $note
    ): void {
        try {
            $renewal_order->update_status($status, $note);
        } catch (Throwable $throwable) {
            $this->log_retry_event(
                'warning',
                __('Retry order status update failed.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array(
                    'target_status' => sanitize_key($status),
                    'reason' => $throwable->getMessage(),
                    'exception_class' => get_class($throwable),
                )
            );
        }
    }

    private function format_retry_note(string $event, int $attempt): string
    {
        $template = 'queued' === $event
            ? __('Retry {attempt} queued.', 'woo-subzero')
            : __('Retry {attempt} failed.', 'woo-subzero');

        return strtr($template, array('{attempt}' => (string) $attempt));
    }

    /**
     * @param WC_Order $renewal_order
     */
    public function cancel_pending_retries($renewal_order): void
    {
        if (!($renewal_order instanceof WC_Order)) {
            return;
        }

        $records = $this->get_retry_records($renewal_order);

        foreach ($records as $attempt => $record) {
            if (!isset($record['status']) || 'pending' !== $record['status']) {
                continue;
            }

            $records[$attempt]['status'] = 'cancelled';
            $records[$attempt]['updated_at'] = time();
            $records[$attempt]['reason'] = 'order_paid_or_closed';
        }

        $renewal_order->update_meta_data(self::RECORDS_META_KEY, wp_json_encode($records));
        $renewal_order->save();
    }

    /**
     * @param WC_Order $subscription
     * @param WC_Order $renewal_order
     */
    private function is_retry_eligible($subscription, $renewal_order, int $attempt): bool
    {
        if (!$renewal_order->needs_payment()) {
            return false;
        }

        $status = $renewal_order->get_status();
        if (!in_array($status, array('pending', 'failed', 'on-hold'), true)) {
            return false;
        }

        $subscription_status = $subscription->get_status();
        if (!in_array($subscription_status, array('on-hold', 'active'), true)) {
            return false;
        }

        $records = $this->get_retry_records($renewal_order);
        if (!isset($records[$attempt])) {
            return false;
        }

        return in_array($records[$attempt]['status'] ?? '', array('pending', 'processing'), true);
    }

    private function update_retry_record(
        WC_Order $renewal_order,
        int $attempt,
        string $status,
        int $scheduled_at,
        string $reason
    ): void {
        $records = $this->get_retry_records($renewal_order);

        $records[$attempt] = array(
            'attempt' => $attempt,
            'status' => sanitize_key($status),
            'scheduled_at' => $scheduled_at,
            'updated_at' => time(),
            'reason' => sanitize_text_field($reason),
        );

        $renewal_order->update_meta_data(self::RECORDS_META_KEY, wp_json_encode($records));
        $renewal_order->save();
    }

    private function maybe_send_retry_email(
        WC_Order $subscription,
        WC_Order $renewal_order,
        int $attempt,
        string $event
    ): void {
        if (!function_exists('wp_mail')) {
            return;
        }

        $options = $this->get_options();

        $subject = strtr(
            __('Subscription retry update (attempt {attempt}, event: {event})', 'woo-subzero'),
            array(
                '{attempt}' => (string) $attempt,
                '{event}' => sanitize_key($event),
            )
        );

        $message = strtr(
            __('Subscription #{subscription_id}, renewal order #{renewal_order_id}, retry attempt {attempt} has event "{event}".', 'woo-subzero'),
            array(
                '{subscription_id}' => (string) $subscription->get_id(),
                '{renewal_order_id}' => (string) $renewal_order->get_id(),
                '{attempt}' => (string) $attempt,
                '{event}' => sanitize_key($event),
            )
        );

        if ('yes' === $options['enable_retry_emails_customer']) {
            $customer_email = $subscription->get_billing_email();

            if (is_email($customer_email)) {
                wp_mail($customer_email, $subject, $message);
            }
        }

        if ('yes' === $options['enable_retry_emails_admin']) {
            $admin_email = get_option('admin_email');

            if (is_email($admin_email)) {
                wp_mail($admin_email, $subject, $message);
            }
        }
    }

    private function get_options(): array
    {
        $defaults = array(
            'enable_retry_emails_customer' => 'no',
            'enable_retry_emails_admin' => 'no',
            'enable_test_mode' => 'no',
            'test_cycle_minutes' => 1,
        );

        return wp_parse_args((array) get_option('wsz_subs_options', array()), $defaults);
    }

    private function get_test_retry_interval(): int
    {
        $options = $this->get_options();

        if ('yes' !== $options['enable_test_mode']) {
            return 0;
        }

        return max(1, (int) $options['test_cycle_minutes']) * 60;
    }

    private function log_retry_event(
        string $level,
        string $message,
        WC_Order $subscription,
        WC_Order $renewal_order,
        int $attempt,
        array $context = array()
    ): void {
        $context = array_merge(
            array(
                'source' => 'woo-subzero',
                'subscription_id' => $subscription->get_id(),
                'renewal_order_id' => $renewal_order->get_id(),
                'attempt' => $attempt,
            ),
            $context
        );

        try {
            if (class_exists('WSZ_Admin_Settings')) {
                WSZ_Admin_Settings::log_diagnostic($level, $message, $context);
            }
        } catch (Throwable $throwable) {
            // Diagnostic logging must not break renewal retries.
        }

        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            $logger = wc_get_logger();
            $level = sanitize_key($level);

            if (is_object($logger) && is_callable(array($logger, $level))) {
                $logger->{$level}($message, $context);
            }
        } catch (Throwable $throwable) {
            // WooCommerce logger failures are non-critical for retry state.
        }
    }

    private function safe_transition_subscription_status(WC_Order $subscription, WC_Order $renewal_order, int $attempt): void
    {
        try {
            if ('active' !== $subscription->get_status()) {
                return;
            }

            $this->subscription_manager->transition_status(
                $subscription,
                'on-hold',
                __('Renewal payment failed. Retry queued.', 'woo-subzero')
            );
        } catch (Throwable $throwable) {
            $this->log_retry_event(
                'warning',
                __('Retry subscription status update failed.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array(
                    'target_status' => 'on-hold',
                    'reason' => $throwable->getMessage(),
                    'exception_class' => get_class($throwable),
                )
            );
        }
    }

    private function safe_do_retry_queued(WC_Order $subscription, WC_Order $renewal_order, int $attempt, int $scheduled_at): void
    {
        try {
            do_action('wsz_subs_retry_queued', $subscription, $renewal_order, $attempt, $scheduled_at);
        } catch (Throwable $throwable) {
            $this->log_retry_event(
                'warning',
                __('Retry queued hook failed.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array(
                    'reason' => $throwable->getMessage(),
                    'exception_class' => get_class($throwable),
                )
            );
        }
    }

    private function safe_send_retry_email(WC_Order $subscription, WC_Order $renewal_order, int $attempt, string $event): void
    {
        try {
            $this->maybe_send_retry_email($subscription, $renewal_order, $attempt, $event);
        } catch (Throwable $throwable) {
            $this->log_retry_event(
                'warning',
                __('Retry notification failed.', 'woo-subzero'),
                $subscription,
                $renewal_order,
                $attempt,
                array(
                    'event' => sanitize_key($event),
                    'reason' => $throwable->getMessage(),
                    'exception_class' => get_class($throwable),
                )
            );
        }
    }

    private function get_retry_records(WC_Order $renewal_order): array
    {
        $stored = $renewal_order->get_meta(self::RECORDS_META_KEY, true);
        $records = is_string($stored) ? json_decode($stored, true) : array();

        if (!is_array($records)) {
            return array();
        }

        return $records;
    }
}
