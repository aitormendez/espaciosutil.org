<?php

namespace EspacioSutil\Mobile;

/** Policy shared with the existing PMPro trial flag. Mutations require the account lock. */
final class SharedTrial
{
    public static function used(int $user): bool
    {
        wp_cache_delete($user, 'user_meta');
        global $wpdb;
        $used = (bool) get_user_meta($user, 'espaciosutil_pmpro_trial_used', true);
        if ($wpdb->last_error) {
            throw new \RuntimeException('No se puede comprobar la prueba');
        }
        return $used;
    }
    public static function offer(int $user, array $product, bool $changing = false): ?array
    {
        if (!function_exists('espaciosutil_pmpro_get_trial_config')) {
            return null;
        }
        $web = espaciosutil_pmpro_get_trial_config((int) ($product['level_id'] ?? 0));
        if (($web['delay_days'] ?? 0) !== 7 || !preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $product['trial_offer_id'] ?? '') || !in_array($product['billing_period'] ?? '', ['P1M','P6M','P1Y'], true)) {
            return null;
        }
        $eligible = !$changing && !self::used($user);
        return ['eligible' => $eligible,'days' => 7,'offer_id' => $eligible ? $product['trial_offer_id'] : ''];
    }
    public static function validSnapshot(array $data, array $product): bool
    {
        if (!is_string($data['offer_id'] ?? null) || !is_bool($data['trial_used'] ?? null)) {
            return false;
        }
        $offer = $data['offer_id'];
        if ($offer !== '' && ($offer !== ($product['trial_offer_id'] ?? null))) {
            return false;
        }
        if ($offer !== '' && in_array($data['status'] ?? '', ['active','grace','cancelled','hold','paused'], true) && !$data['trial_used']) {
            return false;
        }
        return !$data['trial_used'] || ($offer !== '' && !in_array($data['status'] ?? '', ['pending'], true));
    }
    public static function pendingWebOrder(int $user): bool
    {
        global $wpdb;
        if (empty($wpdb->pmpro_membership_orders)) {
            throw new \RuntimeException('No se puede comprobar el checkout web');
        }
        $orders = $wpdb->get_results($wpdb->prepare(
            "SELECT id,user_id,membership_id,status,gateway,gateway_environment,payment_transaction_id,subscription_transaction_id
             FROM {$wpdb->pmpro_membership_orders} WHERE user_id=%d AND membership_id IN (11,12,13)
             AND status IN ('token','review','pending')", $user
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($orders)) {
            throw new \RuntimeException('No se puede comprobar el checkout web');
        }
        foreach ($orders as $order) {
            $environment = $order['gateway_environment'];
            if (in_array($environment, ['sandbox','live'], true) && $environment !== Membership::webEnvironment()) {
                continue;
            }
            if (!StripeMembership::expiredOrder($order)) {
                return true;
            }
        }
        return false;
    }
    public static function reservation(int $user): ?array
    {
        global $wpdb;
        wp_cache_delete($user, 'user_meta');
        $old = get_user_meta($user, 'cde_purchase_intent', true);
        if ($wpdb->last_error || ($old !== '' && (!is_array($old) || !isset($old['expires'], $old['provider'])))) {
            throw new \RuntimeException('Reserva no disponible');
        }
        return is_array($old) && $old['expires'] > time() ? $old : null;
    }
    public static function reserve(int $user, string $provider, string $product, string $base, string $offer, string $previous = ''): array|\WP_Error
    {
        if (self::reservation($user)) {
            return Membership::error('purchase_in_progress', 'Ya hay una contratación iniciada. Comprueba su resultado antes de repetirla.', 409);
        }
        $choice = ['intent_id' => wp_generate_uuid4(),'provider' => $provider,'product_id' => $product,
            'base_plan_id' => $base,'offer_id' => $offer,'previous_hash' => $previous,'expires' => time() + 86400];
        update_user_meta($user, 'cde_purchase_intent', $choice);
        if (self::reservation($user) !== $choice) {
            return Membership::error('storage_unavailable', 'No se pudo reservar la contratación. Inténtalo más tarde.', 503);
        }
        return $choice;
    }
    private static function clear(int $user, array $intent): void
    {
        if (!delete_user_meta($user, 'cde_purchase_intent', $intent)) {
            throw new \RuntimeException('No se pudo liberar la reserva');
        }
    }
    public static function cancel(int $user, array $body): array|\WP_Error
    {
        return Membership::locked('user:' . $user, function () use ($user, $body) {
            $intent = self::reservation($user);
            $reason = $body['reason'] ?? '';
            $failedGoogleSignup = in_array($reason, ['payment_declined','billing_unavailable'], true)
                && ($intent['provider'] ?? '') === 'google'
                && ($intent['previous_hash'] ?? null) === '';
            if (!$intent || !in_array($intent['provider'], ['apple','google'], true)
                || empty($intent['intent_id']) || $intent['intent_id'] !== ($body['intent_id'] ?? null)
                || (!$failedGoogleSignup && !in_array($reason, ['not_started','user_cancelled'], true))
                || !empty($intent['pending_hash']) || !empty($intent['awaiting_link'])) {
                return Membership::error('intent_unavailable', 'Actualiza tu membresía antes de volver a intentarlo.', 409);
            }
            self::clear($user, $intent);
            return ['released' => true];
        });
    }
    /** Called under the same lock and transaction as persistence. Old restores cannot release a new attempt. */
    public static function settle(int $user, array $data, string $hash, bool $new, ?string $linkedProduct = null, ?array $previous = null): void
    {
        $intent = self::reservation($user);
        if (!$intent || $intent['provider'] !== $data['provider'] || ($intent['pending_hash'] ?? $hash) !== $hash) {
            return;
        }
        $bound = isset($intent['pending_hash']);
        $target = $intent['product_id'] === $data['product_id'];
        if (!empty($intent['previous_hash'])) {
            // Google can return the old plan and later the new one on the same token.
            $linked = $data['linked_reference'] ?? '';
            if ($data['provider'] !== 'google' || $intent['previous_hash'] === $hash
                || ($target && ($data['base_plan_id'] ?? '') !== $intent['base_plan_id'])) {
                return;
            }
            // Google omits the origin while a payment is pending. Bind the attempt
            // for cancellation, but never treat it as proof of a replacement.
            if ($linked !== '') {
                if ($intent['previous_hash'] !== Membership::referenceHash('google', $linked)) {
                    return;
                }
                unset($intent['awaiting_link']);
            } elseif (!$bound || !empty($intent['awaiting_link'])) {
                if ($target && $bound && $data['status'] === 'expired' && ($previous['state'] ?? '') === 'pending') {
                    self::clear($user, $intent);
                    return;
                }
                if (!$target || !$new || $data['status'] !== 'pending') {
                    return;
                }
                $intent['awaiting_link'] = true;
            }
            // Before binding was introduced, the target could already be stored.
            if (!$new && !$bound && (!$linkedProduct || $linkedProduct === $intent['product_id'])) {
                return;
            }
            $fromPending = $bound && ($previous['state'] ?? '') === 'pending' && $linked !== '';
            if (!$target && ((!$new && !$fromPending) || $linkedProduct !== $data['product_id'] || $data['status'] !== 'active'
                || $data['auto_renew'] || $data['expires_at'] <= time())) {
                return;
            }
        } elseif (!$target) {
            return;
        } elseif (!$new && !$bound) {
            // Apple may keep the original trial on a paid resubscription. Older
            // verifiers only have offer_id, so keep the stricter check for them.
            $currentOffer = array_key_exists('current_offer_id', $data) ? $data['current_offer_id'] : ($data['offer_id'] ?? null);
            if ($data['provider'] !== 'apple' || !$previous || $previous['state'] !== 'expired'
                || (int) $previous['expires_at'] > time() || $data['status'] !== 'active' || $data['expires_at'] <= time()
                || $intent['offer_id'] !== '' || $currentOffer !== ''
                || $previous['account_token'] !== strtolower($data['account_token'])
                || $previous['environment'] !== $data['environment']) {
                return;
            }
        }
        if (!$target || in_array($data['status'], ['pending','hold','paused'], true)) {
            $intent['pending_hash'] = $hash;
            if (!$target) {
                // Only a verified replacement can outlive the 24-hour checkout window.
                $intent['expires'] = max($intent['expires'], $data['expires_at'] + 300);
            }
            update_user_meta($user, 'cde_purchase_intent', $intent);
            if (self::reservation($user) !== $intent) {
                throw new \RuntimeException('No se pudo guardar la operación pendiente');
            }
        } elseif (in_array($data['status'], ['active','grace','cancelled'], true) || isset($intent['pending_hash'])) {
            self::clear($user, $intent);
        }
    }
    public static function webCompleted(int $user, $order): void
    {
        if (!$user || (int) ($order->user_id ?? 0) !== $user || ($order->status ?? '') !== 'success') {
            return;
        }
        Membership::locked('user:' . $user, static function () use ($user, $order) {
            $intent = self::reservation($user);
            if (($intent['provider'] ?? '') === 'web' && $intent['product_id'] === (string) $order->membership_id
                && ($order->gateway_environment ?? '') === Membership::webEnvironment()
                && (int) ($order->timestamp ?? 0) >= $intent['expires'] - 86400) {
                self::clear($user, $intent);
            }
        });
    }
    /** A verified external trial may collide with a web checkout. Never log the receipt. */
    public static function needsReview(int $user): bool
    {
        return !empty(get_user_meta($user, 'cde_billing_review', true));
    }
    public static function flagConflict(int $user, string $hash, string $reason): void
    {
        $issues = get_user_meta($user, 'cde_billing_review', true) ?: [];
        if (!isset($issues[$hash])) {
            $issues[$hash] = ['reason' => $reason,'created' => time()];
            if (!update_user_meta($user, 'cde_billing_review', $issues)) {
                throw new \RuntimeException('No se pudo guardar la incidencia');
            }
        }
    }
    public static function resolveConflict(int $user, string $hash): void
    {
        $issues = get_user_meta($user, 'cde_billing_review', true);
        if (isset($issues[$hash])) {
            unset($issues[$hash]);
            update_user_meta($user, 'cde_billing_review', $issues);
        }
    }
    // Only the remaining time on the original Google plan may follow a replacement token.
    private static function continuesTrial(int $user, string $hash, string $owner, array $data, ?array $origin): bool
    {
        if (!$origin || $data['provider'] !== 'google' || $origin['provider'] !== 'google'
            || $owner === '' || $owner !== $origin['reference_hash'] || $origin['state'] !== 'active'
            || $origin['environment'] !== $data['environment'] || $origin['account_token'] !== strtolower($data['account_token'])
            || $origin['product_id'] !== $data['product_id'] || $data['status'] !== 'active' || $data['auto_renew']
            || $data['expires_at'] <= time() || $data['expires_at'] > (int) $origin['expires_at']) {
            return false;
        }
        $intent = self::reservation($user);
        return ($intent['provider'] ?? '') === 'google' && $intent['previous_hash'] === $owner
            && ($intent['pending_hash'] ?? $hash) === $hash && $intent['offer_id'] === ''
            && $intent['product_id'] !== $data['product_id'];
    }
    public static function consume(int $user, string $referenceHash, array $data = [], ?array $origin = null): bool|\WP_Error
    {
        $used = self::used($user);
        $owner = get_user_meta($user, 'cde_trial_reference', true);
        if ($used && $owner !== $referenceHash && !self::continuesTrial($user, $referenceHash, $owner, $data, $origin)) {
            return Membership::error('trial_already_used', 'La prueba de esta cuenta ya se utilizó. Contacta con soporte para revisar esta compra.', 409);
        }
        if (!$used) {
            if ((self::reservation($user)['provider'] ?? '') === 'web') {
                return Membership::error('purchase_in_progress', 'Hay una contratación web pendiente. Contacta con soporte para revisar su resultado.', 409);
            }
            if (self::pendingWebOrder($user)) {
                return Membership::error('purchase_in_progress', 'Hay una contratación web pendiente. Contacta con soporte para revisar su resultado.', 409);
            }
        }
        update_user_meta($user, 'cde_trial_reference', $referenceHash);
        update_user_meta($user, 'espaciosutil_pmpro_trial_used', 1);
        if (get_user_meta($user, 'cde_trial_reference', true) !== $referenceHash || !get_user_meta($user, 'espaciosutil_pmpro_trial_used', true)) {
            throw new \RuntimeException('No se pudo registrar la prueba');
        }
        return true;
    }
    public static function webCheck($continue, $level = null, bool $reserve = false): bool
    {
        if (!$continue) {
            return false;
        }
        $level = $level ?? ($GLOBALS['pmpro_level'] ?? null);
        $user = get_current_user_id();
        if (!$user || !in_array((int) ($level->id ?? 0), [11,12,13], true)) {
            return (bool) $continue;
        }
        try {
            $result = Membership::locked('user:' . $user, function () use ($user, $level, $reserve) {
                foreach (Membership::rows($user) as $row) {
                    if (Membership::blocksPurchase($row)) {
                        return Membership::error('already_subscribed', 'Gestiona tu suscripción en Apple o Google Play para evitar otra contratación.', 409);
                    }
                }
                if (self::needsReview($user)) {
                    return Membership::error('membership_review', 'Contacta con soporte para revisar tu membresía antes de contratar.', 409);
                }
                if (self::reservation($user)) {
                    return Membership::error('purchase_in_progress', 'Hay una contratación iniciada. Comprueba su resultado antes de contratar de nuevo.', 409);
                }
                if (!Membership::salesOpen('google', $user) && !Membership::salesOpen('apple', $user)) {
                    return true;
                }
                foreach (Membership::webSubscriptions($user) as $subscription) {
                    if ((int) $subscription->get_membership_level_id() === (int) $level->id
                        && !in_array($subscription->get_status(), ['cancelled','canceled','expired','inactive','incomplete_expired'], true)) {
                        return Membership::error('already_subscribed', 'Revisa tu suscripción web antes de repetir la contratación.', 409);
                    }
                }
                if (self::pendingWebOrder($user)) {
                    return Membership::error('purchase_in_progress', 'Hay una contratación web pendiente. Comprueba su resultado antes de contratar de nuevo.', 409);
                }
                if (!$reserve) {
                    return true;
                }
                $reserved = self::reserve($user, 'web', (string) $level->id, '', '');
                return is_wp_error($reserved) ? $reserved : true;
            });
            if (!is_wp_error($result)) {
                return $result === true;
            }
            pmpro_setMessage($result->get_error_message(), 'pmpro_error');
        } catch (\Throwable $e) {
            pmpro_setMessage('No se puede comprobar la membresía ahora. Inténtalo más tarde.', 'pmpro_error');
        }
        return false;
    }
}
