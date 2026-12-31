<?php
/**
 * Plugin Name: CDE — vencimientos de ensayo y avisos de Stripe en staging
 */

declare(strict_types=1);

namespace EspacioSutil\Staging;

if (!defined('WP_ENV') || WP_ENV !== 'staging' || gethostname() !== 'espacio-sutil-staging') {
    return;
}

final class TestMemberships
{
    private static function isolated(): bool
    {
        return wp_parse_url(home_url(), PHP_URL_HOST) === 'stage.espaciosutil.org'
            && get_option('pmpro_gateway') === 'stripe'
            && get_option('pmpro_gateway_environment') === 'sandbox'
            && has_filter('pre_wp_mail', '__return_false') !== false
            && !apply_filters('espaciosutil_cde_listmonk_sync_enabled', true);
    }

    /** El cron de CDE ya tiene un bloqueo de proceso. Nunca arrancar la cola general. */
    public static function expire(): void
    {
        global $wpdb;
        if (!defined('WP_CLI') || !WP_CLI || !self::isolated() || !has_action('pmpro_expire_memberships')) {
            return;
        }
        $levels = $wpdb->prefix . 'pmpro_memberships_users';
        $subscriptions = $wpdb->prefix . 'pmpro_subscriptions';
        $native = $wpdb->prefix . 'cde_mobile_subscriptions';
        // Solo buzones ficticios. Excluir contratos heredados, activos o ambiguos y niveles superpuestos.
        $query = "SELECT m.id,m.user_id,m.membership_id FROM $levels m
            JOIN $wpdb->users u ON u.ID=m.user_id
            WHERE m.membership_id IN (11,12,13) AND m.status='active'
            AND m.enddate > '1000-01-01 00:00:00' AND m.enddate <= %s
            AND u.user_email LIKE %s
            AND NOT EXISTS (SELECT 1 FROM $subscriptions s WHERE s.user_id=m.user_id
                AND (COALESCE(s.gateway_environment,'') <> 'sandbox'
                OR COALESCE(s.status,'') NOT IN ('cancelled','canceled','expired','inactive')))
            AND NOT EXISTS (SELECT 1 FROM $native n WHERE n.user_id=m.user_id
                AND n.state NOT IN ('expired','revoked','replaced'))
            AND NOT EXISTS (SELECT 1 FROM $levels other WHERE other.user_id=m.user_id
                AND other.id<>m.id AND other.membership_id=m.membership_id AND other.status='active')";
        $params = [current_time('mysql'), '%@example.invalid'];
        $rows = $wpdb->get_results($wpdb->prepare($query . ' ORDER BY m.enddate,m.id LIMIT 50', ...$params));
        if ($wpdb->last_error) {
            error_log('CDE staging: no se pudo consultar la caducidad de pruebas.');
            return;
        }
        foreach ($rows as $row) {
            $user = (int) $row->user_id;
            $level = (int) $row->membership_id;
            // Revalidar la misma fila. PMPro vuelve a comprobar la fecha antes de expirar.
            $stillDue = $wpdb->get_var($wpdb->prepare($query . ' AND m.id=%d AND m.user_id=%d AND m.membership_id=%d',
                $params[0], $params[1], $row->id, $user, $level));
            if (!$stillDue) {
                continue;
            }
            pmpro_clear_level_cache_for_user($user);
            $noGateway = static fn() => false;
            add_filter('pmpro_cancel_previous_subscriptions', $noGateway, PHP_INT_MAX);
            try {
                do_action('pmpro_expire_memberships', $user, $level);
            } finally {
                remove_filter('pmpro_cancel_previous_subscriptions', $noGateway, PHP_INT_MAX);
            }
        }
    }

    /** PMPro ya recuperó el evento desde Stripe. Un fallo antiguo no debe reabrir una factura pagada. */
    public static function paidFailure(object $event): bool
    {
        global $wpdb;
        if (($event->type ?? '') !== 'charge.failed' || ($event->livemode ?? null) !== false || !self::isolated()) {
            return false;
        }
        $charge = $event->data->object ?? null;
        $intent = $charge->payment_intent ?? null;
        if (!is_string($intent) || !preg_match('/^pi_[a-zA-Z0-9]+$/D', $intent)
            || !str_starts_with((string) \Stripe\Stripe::getApiKey(), 'sk_test_')) {
            return false;
        }
        try {
            // Consultar el estado actual. No confiar en el estado histórico del aviso.
            $payments = \Stripe\InvoicePayment::all([
                'payment' => ['type' => 'payment_intent', 'payment_intent' => $intent],
                'expand' => ['data.invoice'],
            ]);
        } catch (\Throwable $e) {
            return false;
        }
        if (count($payments->data ?? []) !== 1 || !empty($payments->has_more)) {
            return false;
        }
        $invoice = $payments->data[0]->invoice ?? null;
        $contract = $invoice->parent->subscription_details->subscription ?? null;
        if (($invoice->livemode ?? null) !== false || ($invoice->status ?? '') !== 'paid'
            || ($invoice->amount_remaining ?? null) !== 0 || !is_string($contract) || $contract === ''
            || empty($invoice->id) || empty($charge->customer) || $charge->customer !== ($invoice->customer ?? null)
            || (!empty($charge->invoice) && $charge->invoice !== $invoice->id)) {
            return false;
        }
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}pmpro_subscriptions WHERE subscription_transaction_id=%s
             AND gateway='stripe' AND gateway_environment='sandbox' AND membership_level_id IN (11,12,13) LIMIT 1",
            $contract
        ));
    }

    public static function receive(object $event): void
    {
        if (wp_doing_ajax() && (doing_action('wp_ajax_nopriv_stripe_webhook') || doing_action('wp_ajax_stripe_webhook'))
            && self::paidFailure($event)) {
            wp_die('', '', ['response' => 200]);
        }
    }
}

add_action('cde_mobile_reconcile_memberships', [TestMemberships::class, 'expire'], 20);
add_action('pmpro_stripe_webhook_event_received', [TestMemberships::class, 'receive'], 1);
