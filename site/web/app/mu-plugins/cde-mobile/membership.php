<?php

namespace EspacioSutil\Mobile;

require_once __DIR__ . '/installation.php';

require_once __DIR__ . '/shared-trial.php';

/** Derechos de tienda separados de facturación PMPro/Stripe. */
final class Membership
{
    private static array $userLocks = [];
    private static array $synchronizing = [];
    public static function error(string $code, string $message, int $status = 422): \WP_Error
    {
        return new \WP_Error($code, $message, ['status' => $status]);
    }
    public static function environment(): string
    {
        return defined('WP_ENV') && WP_ENV === 'production' ? 'production' : 'sandbox';
    }
    public static function webEnvironment(): string
    {
        return self::environment() === 'production' ? 'live' : 'sandbox';
    }
    public static function ready(): bool
    {
        return get_option('cde_mobile_billing_schema') === '1';
    }
    public static function config(): array
    {
        $path = getenv('CDE_BILLING_CONFIG_FILE');
        if (!$path || !is_readable($path)) {
            return [];
        }
        $real = realpath($path);
        $web = realpath(ABSPATH . '/..');
        if (!$real || ($web && str_starts_with($real, $web . '/'))) {
            return [];
        }
        $data = json_decode(file_get_contents($real), true);
        return is_array($data) ? $data : [];
    }
    public static function enabled(string $provider): bool
    {
        return self::configured($provider, false);
    }

    public static function salesOpen(string $provider, ?int $user = null): bool
    {
        // Verification, notifications and restoration must survive a sales stop.
        if (!self::enabled($provider)) {
            return false;
        }
        $config = self::config();
        if (defined('WP_ENV') && WP_ENV === 'staging' && ($config['rehearsal_registration'] ?? false) === true) {
            if (($config[$provider]['rehearsal_enabled'] ?? false) !== true) {
                return false;
            }
            if ($user === null) {
                return false;
            }
            $address = get_user_meta($user, 'cde_rehearsal_address', true);
            return is_string($address) && preg_match('/^cde-[a-f0-9]{12}@example\.invalid$/D', $address) === 1
                && (get_userdata($user)->user_email ?? '') === $address;
        }
        // Never infer sales permission from verification or notification credentials.
        return in_array($provider, ['google', 'apple'], true)
            && ($config[$provider]['sales_enabled'] ?? false) === true;
    }
    private static function configured(string $provider, bool $notification): bool
    {
        $cfg = self::config()[$provider] ?? [];
        $noticesOnly = $provider === 'google' && $notification && ($cfg['notifications_enabled'] ?? false) === true
            && !empty($cfg['notification_service_account']) && !empty($cfg['notification_audience']);
        if (($cfg['enabled'] ?? false) !== true && !$noticesOnly) {
            return false;
        }
        if (!function_exists('proc_open') || !function_exists('sodium_crypto_secretbox')) {
            return false;
        }
        if ($provider === 'apple') {
            foreach (['bundle_id','subscription_group_id','issuer_id','key_id','private_key_file'] as $key) {
                if (empty($cfg[$key]) || !is_string($cfg[$key])) {
                    return false;
                }
            }
            if (!is_readable($cfg['private_key_file']) || empty($cfg['root_certificates']) || !is_array($cfg['root_certificates'])) {
                return false;
            }
            foreach ($cfg['root_certificates'] as $root) {
                if (!is_string($root) || !is_readable($root)) {
                    return false;
                }
            }
            if (self::environment() === 'production' && (!is_int($cfg['app_apple_id'] ?? null) || $cfg['app_apple_id'] <= 0)) {
                return false;
            }
        } elseif ($provider === 'google') {
            if (empty($cfg['package_id']) || !is_readable($cfg['service_account_file'] ?? '')) {
                return false;
            }
        } else {
            return false;
        }
        return self::ready() && ($cfg['environment'] ?? '') === self::environment()
            && is_executable(getenv('CDE_BILLING_PYTHON') ?: '') && is_readable(getenv('CDE_BILLING_VERIFIER') ?: '');
    }
    public static function install(): void
    {
        Installation::assertAllowed();
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = Schema::table('subscriptions');
        $collate = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE $table (
            id char(36) NOT NULL,
            user_id bigint unsigned NOT NULL,
            provider varchar(10) NOT NULL,
            environment varchar(12) NOT NULL,
            reference_hash char(64) NOT NULL,
            reference_cipher longtext NOT NULL,
            account_token char(36) NOT NULL,
            product_id varchar(200) NOT NULL,
            level_id int NOT NULL,
            state varchar(20) NOT NULL,
            expires_at bigint NOT NULL,
            auto_renew tinyint NOT NULL,
            checked_at bigint NOT NULL,
            last_attempt bigint NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY reference_hash (reference_hash),
            KEY user_id (user_id),
            KEY last_attempt (last_attempt)
        ) ENGINE=InnoDB $collate;");
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
            throw new \RuntimeException('Migración incompleta');
        }
        update_option('cde_mobile_billing_schema', '1', false);
        if (!wp_next_scheduled('cde_mobile_reconcile_memberships')) {
            wp_schedule_event(time() + 300, 'cde_five_minutes', 'cde_mobile_reconcile_memberships');
        }
    }
    public static function locked(string $key, callable $action): mixed
    {
        global $wpdb;
        $lock = str_starts_with($key, 'user:') ? 'cde-mobile-user-' . substr($key, 5) : (str_starts_with($key, 'email:') ? 'cde-email-' . substr(hash('sha256', strtolower(substr($key, 6))), 0, 48) : 'cde-billing-' . substr(hash('sha256', $key), 0, 48));
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)', $lock)) !== 1) {
            return self::error('storage_busy', 'Inténtalo de nuevo en unos segundos.', 503);
        }
        $held = self::$userLocks[$key] ?? false;
        if (str_starts_with($key, 'user:')) {
            self::$userLocks[$key] = true;
        }
        try {
            return $action();
        } finally {
            if (!$held) {
                unset(self::$userLocks[$key]);
            }
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
    public static function accountToken(int $user): string
    {
        if (!get_userdata($user)) {
            throw new \RuntimeException('Cuenta no disponible');
        }
        $token = get_user_meta($user, 'cde_billing_account_token', true);
        if (is_string($token) && preg_match('/^[a-f0-9-]{36}$/D', $token)) {
            return $token;
        }
        $token = wp_generate_uuid4();
        update_user_meta($user, 'cde_billing_account_token', $token);
        if (get_user_meta($user, 'cde_billing_account_token', true) !== $token) {
            throw new \RuntimeException('No se pudo guardar identidad');
        }
        return $token;
    }
    public static function grants(array $row, int $now): bool
    {
        return in_array($row['state'] ?? '', ['active','grace','cancelled'], true) && ($row['expires_at'] ?? 0) > $now;
    }
    public static function rows(int $user): array
    {
        if (!self::ready()) {
            return [];
        }
        global $wpdb;
        $table = Schema::table('subscriptions');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE user_id=%d AND environment=%s ORDER BY expires_at DESC", $user, self::environment()), ARRAY_A);
        if ($wpdb->last_error) {
            throw new \RuntimeException('Membresías no disponibles');
        }return $rows ?: [];
    }
    // Never infer access from the reservation. It only identifies a receipt
    // already verified by Google that is changing product at this boundary.
    private static function transitionEnd(int $user, array &$rows, int $now): ?int
    {
        foreach ($rows as $row) {
            $end = (int) $row['expires_at'];
            if ($row['provider'] !== 'google' || $row['state'] !== 'active' || $row['auto_renew']
                || $end > $now || $end <= $now - 300) {
                continue;
            }
            $intent = SharedTrial::reservation($user);
            if (($intent['provider'] ?? '') === 'google' && !empty($intent['previous_hash']) && empty($intent['awaiting_link'])
                && ($intent['pending_hash'] ?? '') === $row['reference_hash']
                && $intent['product_id'] !== $row['product_id']) {
                return $end;
            }
            // A concurrent commit can remove the reservation between the two reads.
            if (!isset(self::$userLocks['user:' . $user])) {
                $rows = self::rows($user);
            }
        }
        return null;
    }
    public static function synchronizing(int $user): bool
    {
        return isset(self::$synchronizing[$user]);
    }
    public static function renewalPending(int $user): bool
    {
        return (self::$synchronizing[$user] ?? null) === 'renewal_sync';
    }
    public static function levels($levels, int $user): array
    {
        $levels = is_array($levels) ? $levels : [];
        unset(self::$synchronizing[$user]);
        $rows = self::rows($user);
        $now = time();
        $deadline = microtime(true) + 12;
        while (($end = self::transitionEnd($user, $rows, $now)) !== null) {
            // A notification must be able to acquire the account lock and commit.
            if (isset(self::$userLocks['user:' . $user]) || microtime(true) >= min($deadline, $end + 12)) {
                self::$synchronizing[$user] = 'plan_change_sync';
                break;
            }
            usleep(500000);
            $rows = self::rows($user);
            $now = time();
        }
        foreach ($rows as $row) {
            // A renewal notice can arrive after the verified period. Signal uncertainty
            // without granting time, holding a worker or extending the reconciliation window.
            $end = (int) $row['expires_at'];
            if ($row['state'] === 'active' && (int) $row['auto_renew'] === 1
                && in_array($row['provider'], ['google', 'apple'], true)
                && $end > 0 && $end <= $now && $now - $end < 300) {
                self::$synchronizing[$user] ??= 'renewal_sync';
            }
            if (self::grants($row, $now) && !in_array((int) $row['level_id'], array_map('intval', array_column($levels, 'id')), true)) {
                $level = pmpro_getLevel((int) $row['level_id']);
                if (!$level) {
                    continue;
                }$level = clone $level;
                $level->ID = $level->id;
                $level->subscription_id = null;
                $level->code_id = null;
                $level->startdate = (int) $row['checked_at'];
                $level->enddate = (int) $row['expires_at'];
                $level->initial_payment = 0;
                $level->billing_amount = 0;
                $level->billing_limit = 0;
                $level->cycle_number = 0;
                $level->cycle_period = '';
                $level->trial_amount = 0;
                $level->trial_limit = 0;
                $levels[] = $level;
            }
        }
        return $levels;
    }
    public static function webSubscriptions(int $user): array
    {
        if (!class_exists('PMPro_Subscription')) {
            return [];
        }
        global $wpdb;
        $all = \PMPro_Subscription::get_subscriptions(['user_id' => $user,'membership_level_id' => [11,12,13],'limit' => 100]);
        if ($wpdb->last_error || !is_array($all) || count($all) >= 100) {
            throw new \RuntimeException('No se pudo comprobar el historial web');
        }
        return array_values(array_filter($all, static function ($s) {
            $env = $s->get_gateway_environment();
            return !in_array($env, ['live','sandbox'], true) || $env === self::webEnvironment();
        }));
    }
    public static function blocksPurchase(array $row): bool
    {
        // A missed renewal is not evidence that an active, recoverable payment ended.
        return self::grants($row, time()) || !in_array($row['state'], ['expired','cancelled','revoked','replaced'], true);
    }
    private static function webLevel(int $user): bool
    {
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}pmpro_memberships_users WHERE user_id=%d AND membership_id IN (11,12,13) AND status='active' LIMIT 1", $user));
        if ($wpdb->last_error) {
            throw new \RuntimeException('No se pudo comprobar el nivel web');
        }
        return (bool) $id;
    }
    private static function webBlocks(string $status): bool
    {
        return !in_array($status, ['cancelled','canceled','expired','inactive','incomplete_expired'], true);
    }
    private static function products(int $user, bool $changing = false): array
    {
        $out = [];
        foreach (['apple','google'] as $provider) {
            if (self::enabled($provider)) {
                foreach (self::config()[$provider]['products'] ?? [] as $id => $value) {
                    if (!in_array((int) ($value['level_id'] ?? 0), [11,12,13], true)) {
                        continue;
                    }
                    $level = pmpro_getLevel((int) $value['level_id']);
                    if (!$level) {
                        continue;
                    }
                    $trial = SharedTrial::offer($user, $value, $changing);
                    $entry = ['trial' => $trial,'billing_period' => $value['billing_period'] ?? '','provider' => $provider,'product_id' => (string) $id,'base_plan_id' => $value['base_plan_id'] ?? '','level_id' => (int) $level->id,'title' => wp_strip_all_tags($level->name)];
                    if ($provider === 'apple') {
                        $entry['subscription_group_id'] = self::config()['apple']['subscription_group_id'];
                    }
                    $out[] = $entry;
                }
            }
        }return $out;
    }
    public static function read(int $user): array|\WP_Error
    {
        if (!self::ready()) {
            return self::error('membership_unavailable', 'No se puede consultar la membresía ahora.', 503);
        }
        $result = self::readSnapshot($user);
        if (is_wp_error($result) && $result->get_error_code() === 'plan_change_sync'
            && !isset(self::$userLocks['user:' . $user])) {
            // Wait outside the lock and then rebuild the entire snapshot.
            $permission = Access::member($user);
            if (is_wp_error($permission) && $permission->get_error_code() === 'plan_change_sync') {
                return $permission;
            }
            return self::readSnapshot($user);
        }
        return $result;
    }
    // Informational only. The new product cannot grant access before verification.
    public static function scheduledChange(?array $intent, array $blocking, array $products, int $now): ?array
    {
        if (count($blocking) !== 1 || ($intent['provider'] ?? '') !== 'google'
            || empty($intent['previous_hash']) || empty($intent['pending_hash']) || !empty($intent['awaiting_link'])
            || $intent['previous_hash'] === $intent['pending_hash'] || ($intent['expires'] ?? 0) <= $now
            || ($intent['offer_id'] ?? null) !== '' || empty($intent['product_id']) || empty($intent['base_plan_id'])) {
            return null;
        }
        $row = $blocking[0];
        if ($row['provider'] !== 'google' || $row['state'] !== 'active' || $row['auto_renew']
            || $row['expires_at'] <= $now || $intent['pending_hash'] !== $row['reference_hash']
            || $row['product_id'] === $intent['product_id']) {
            return null;
        }
        foreach ($products as $product) {
            if ($product['provider'] === 'google' && $product['product_id'] === $intent['product_id']
                && $product['base_plan_id'] === $intent['base_plan_id']) {
                return ['subscription_id' => $row['id'], 'product_id' => $product['product_id']];
            }
        }
        return null;
    }
    private static function readSnapshot(int $user): array|\WP_Error
    {
        return self::locked('user:' . $user, function () use ($user) {
            $subs = [];
            $native = self::rows($user);
            foreach ($native as $row) {
                $level = pmpro_getLevel((int) $row['level_id']);
                $subs[] = ['id' => $row['id'],'provider' => $row['provider'],'product_id' => $row['product_id'],'plan' => $level ? wp_strip_all_tags($level->name) : 'Membresía CDE','status' => $row['state'],'expires_at' => (int) $row['expires_at'] > 0 ? gmdate('c', (int) $row['expires_at']) : null,'auto_renew' => (bool) $row['auto_renew'],'manage' => 'store'];
            }
            $web = self::webLevel($user) || !class_exists('PMPro_Subscription');
            $webContracts = 0;
            foreach (self::webSubscriptions($user) as $s) {
                $recurring = self::webBlocks((string) $s->get_status());
                $level = pmpro_getLevel((int) $s->get_membership_level_id());
                $item = ['id' => 'web:' . $s->get_id(),'provider' => $s->get_gateway() === 'stripe' ? 'stripe' : 'web','product_id' => null,'plan' => $level ? wp_strip_all_tags($level->name) : 'Membresía web','status' => $s->get_status(),'expires_at' => null,'auto_renew' => null,'manage' => 'support'];
                if ($s->get_gateway() === 'stripe' && $s->get_gateway_environment() === self::webEnvironment() && StripeMembership::enabled()) {
                    $live = StripeMembership::snapshot($s->get_subscription_transaction_id());
                    $web = $web || is_wp_error($live);
                    $recurring = $recurring || (!is_wp_error($live) && self::webBlocks((string) ($live['status'] ?? '')));
                    if (!is_wp_error($live)) {
                        $item = array_merge($item, $live, ['manage' => 'stripe']);
                    }
                }
                if ($recurring) {
                    $webContracts++;
                    $web = true;
                }
                $subs[] = $item;
            }
            $permission = Access::member($user);
            if (is_wp_error($permission) && ($permission->get_error_data()['status'] ?? 0) === 503) {
                return $permission;
            }
            $granted = $permission === true;
            $sales = ['apple' => self::salesOpen('apple', $user),'google' => self::salesOpen('google', $user)];
            $intent = SharedTrial::reservation($user);
            $busy = $intent !== null || (in_array(true, $sales, true) && SharedTrial::pendingWebOrder($user));
            $blocking = array_values(array_filter($native, [self::class,'blocksPurchase']));
            $review = $webContracts + count($blocking) > 1 || SharedTrial::needsReview($user);
            $canSell = !$review && !$web && !$busy && in_array(true, $sales, true);
            $change = null;
            if ($canSell && $granted && count($blocking) === 1) {
                $current = $blocking[0];
                if ($current['provider'] === 'google' && $sales['google'] && $current['state'] === 'active'
                    && $current['auto_renew'] && self::grants($current, time())) {
                    $change = $current['id'];
                }
            }
            $products = self::products($user, $granted);
            return [
                'access' => $granted,'review_required' => $review,'purchase_available' => $canSell && !$granted && !$blocking,
                'scheduled_change' => $granted && !$web && !$review ? self::scheduledChange($intent, $blocking, $products, time()) : null,
                'purchase_in_progress' => $busy || in_array('pending', array_column($blocking, 'state'), true),
                'change_subscription_id' => $change,'sales_open' => $sales,
                'store_ready' => ['apple' => self::enabled('apple'),'google' => self::enabled('google')],
                'products' => $products,'subscriptions' => $subs,'account_token' => self::accountToken($user),
            ];
        });
    }
    public static function intent(int $user, array $body): array|\WP_Error
    {
        if (!Sessions::limit('purchase-intent:' . $user, 30)) {
            return self::error('rate_limited', 'Espera unos minutos.', 429);
        }
        return self::locked('user:' . $user, function () use ($user, $body) {
            if (!self::salesOpen($body['provider'], $user)) {
                return self::error('store_unavailable', 'La contratación no está disponible todavía.', 503);
            }
            if (($body['protocol'] ?? null) !== 2) {
                return self::error('update_required', 'Actualiza la app antes de contratar.', 409);
            }
            $state = self::read($user);
            if (is_wp_error($state)) {
                return $state;
            }
            if ($state['review_required']) {
                return self::error('membership_review', 'Contacta con soporte para revisar tus suscripciones antes de contratar.', 409);
            }
            if ($state['purchase_in_progress']) {
                return self::error('purchase_in_progress', 'Comprueba la operación pendiente antes de volver a contratar.', 409);
            }
            $previous = '';
            if (isset($body['subscription_id']) || isset($body['previous_reference'])) {
                if (!$state['change_subscription_id'] || $state['change_subscription_id'] !== ($body['subscription_id'] ?? null)
                    || empty($body['previous_reference'])) {
                    return self::error('subscription_unavailable', 'Restaura la suscripción que quieres cambiar.', 409);
                }
                $previous = self::referenceHash($body['provider'], $body['previous_reference']);
                $owned = array_filter(self::rows($user), static fn($row) => $row['id'] === $body['subscription_id']
                    && $row['provider'] === $body['provider'] && hash_equals($row['reference_hash'], $previous)
                    && $row['product_id'] !== $body['product_id']);
                if (count($owned) !== 1) {
                    return self::error('subscription_unavailable', 'Revisa la cuenta de la tienda y restaura la compra anterior.', 409);
                }
            } elseif (!$state['purchase_available']) {
                return self::error('already_subscribed', 'Revisa tu membresía antes de contratar otro plan.', 409);
            }
            $found = null;
            foreach ($state['products'] as $p) {
                if ($p['provider'] === $body['provider'] && $p['product_id'] === $body['product_id'] && $p['base_plan_id'] === ($body['base_plan_id'] ?? '')) {
                    $found = $p;
                }
            }
            if (!$found) {
                return self::error('product_unavailable', 'Este plan no está disponible.');
            }
            if ($found['trial'] === null) {
                return self::error('trial_unavailable', 'No se pueden comprobar las condiciones de la prueba. Inténtalo más tarde.', 503);
            }
            if (!array_key_exists('offer_id', $body) || $body['offer_id'] !== $found['trial']['offer_id']) {
                return self::error('trial_changed', 'Las condiciones de la prueba han cambiado. Actualiza los planes y revísalos antes de continuar.', 409);
            }
            $authorization = [];
            if ($body['provider'] === 'apple') {
                $installation = $body['app_transaction_id'] ?? '';
                if (!preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $installation) || ($body['base_plan_id'] ?? null) !== '') {
                    return self::error('update_required', 'Apple no ha podido confirmar esta instalación. Actualiza la aplicación y vuelve a intentarlo.', 409);
                }
                if (!$found['trial']['eligible']) {
                    $signed = self::verify('apple', $installation, 'exclude_intro', ['product_id' => $found['product_id']]);
                    if (is_wp_error($signed) || empty($signed['introductory_offer_jws'])) {
                        return self::error('trial_unavailable', 'No se pudieron confirmar las condiciones de Apple.', 503);
                    }
                    $authorization['introductory_offer_jws'] = $signed['introductory_offer_jws'];
                }
            }
            $reserved = SharedTrial::reserve($user, $body['provider'], $body['product_id'], $body['base_plan_id'] ?? '', $body['offer_id'], $previous);
            if (is_wp_error($reserved)) {
                return $reserved;
            }
            return $authorization + ['intent_id' => $reserved['intent_id'],'account_token' => $state['account_token'],
                'offer_id' => $found['trial']['offer_id'],'trial_days' => $found['trial']['eligible'] ? 7 : 0];
        });
    }
    private static function crypt(string $value, bool $decrypt = false): string
    {
        $key = hash('sha256', wp_salt('secure_auth') . ':billing', true);
        if ($decrypt) {
            $raw = base64_decode($value, true);
            $plain = $raw ? sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), $key) : false;
            if ($plain === false) {
                throw new \RuntimeException('Referencia inválida');
            }return $plain;
        }
        $nonce = random_bytes(24);
        return base64_encode($nonce . sodium_crypto_secretbox($value, $nonce, $key));
    }
    public static function referenceHash(string $provider, string $reference): string
    {
        return hash('sha256', $provider . ':' . self::environment() . ':' . $reference);
    }
    public static function verify(string $provider, string $reference, string $action = 'verify', array $extra = []): array|\WP_Error
    {
        if (!self::configured($provider, in_array($action, ['notification','notification_lookup'], true))) {
            return self::error('store_unavailable', 'La verificación de compras no está disponible todavía.', 503);
        }
        $command = [getenv('CDE_BILLING_PYTHON'),getenv('CDE_BILLING_VERIFIER'),getenv('CDE_BILLING_CONFIG_FILE')];
        // Capturar también stderr en memoria: open_basedir puede impedir abrir /dev/null. Nunca se devuelve la salida cruda.
        $proc = proc_open($command, [0 => ['pipe','r'],1 => ['pipe','w'],2 => ['redirect',1]], $pipes);
        if (!is_resource($proc)) {
            return self::error('verification_unavailable', 'No se pudo comprobar la compra. Inténtalo de nuevo.', 503);
        }
        fwrite($pipes[0], wp_json_encode(array_merge($extra, ['provider' => $provider,'reference' => $reference,'environment' => self::environment(),'action' => $action])));
        fclose($pipes[0]);
        stream_set_timeout($pipes[1], 28);
        $output = stream_get_contents($pipes[1], 32769);
        $meta = stream_get_meta_data($pipes[1]);
        fclose($pipes[1]);
        if ($meta['timed_out']) {
            proc_terminate($proc);
        }$exit = proc_close($proc);
        $data = json_decode($output, true);
        if ($exit !== 0 || !is_array($data) || isset($data['error']) || strlen($output) > 32768) {
            return self::error('verification_unavailable', 'No se pudo comprobar la compra. Puedes restaurarla más tarde.', 503);
        }
        return $data;
    }
    public static function validate(array $data, string $provider, string $token, array $products): bool
    {
        return ($data['provider'] ?? '') === $provider && ($data['environment'] ?? '') === self::environment()
            && is_string($data['account_token'] ?? null) && hash_equals(strtolower($token), strtolower($data['account_token']))
            && is_string($data['reference'] ?? null) && strlen($data['reference']) > 0 && strlen($data['reference']) <= 4096
            && isset($products[$data['product_id'] ?? '']) && in_array((int) $products[$data['product_id']]['level_id'], [11,12,13], true)
            && in_array($data['status'] ?? '', ['active','grace','cancelled','expired','hold','paused','pending','revoked','replaced'], true)
            && ($data['base_plan_id'] ?? '') === ($products[$data['product_id']]['base_plan_id'] ?? '')
            && SharedTrial::validSnapshot($data, $products[$data['product_id']])
            && is_int($data['expires_at'] ?? null) && $data['expires_at'] >= 0 && is_bool($data['auto_renew'] ?? null)
            && is_int($data['checked_at'] ?? null) && abs(time() - $data['checked_at']) < 120;
    }
    public static function purchase(int $user, array $body): array|\WP_Error
    {
        if (!Sessions::limit('verify:' . $user, 60)) {
            return self::error('rate_limited', 'Espera unos minutos antes de restaurar otra vez.', 429);
        }
        return self::locked('user:' . $user, function () use ($user, $body) {
            $token = self::accountToken($user);
            $provider = $body['provider'];
            $data = self::verify($provider, $body['reference']);
            if (is_wp_error($data)) {
                return $data;
            }
            if (!self::validate($data, $provider, $token, self::config()[$provider]['products'] ?? [])) {
                return self::error('purchase_account_mismatch', 'No se puede vincular esta compra a tu cuenta. Contacta con soporte.', 403);
            }
            $result = self::persist($user, $data);
            if (!is_wp_error($result) && $provider === 'google' && in_array($data['status'], ['active','grace','cancelled'], true)) {
                self::verify($provider, $body['reference'], 'acknowledge');
            }
            return $result;
        });
    }
    public static function persist(int $user, array $data): array|\WP_Error
    {
        global $wpdb;
        $table = Schema::table('subscriptions');
        $hash = self::referenceHash($data['provider'], $data['reference']);
        return self::locked('user:' . $user, function () use ($user, $data, $table, $hash, $wpdb) {
            return self::locked('reference:' . $hash, function () use ($user, $data, $table, $hash, $wpdb) {
                Schema::query('START TRANSACTION');
                try {
                    $previous = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference_hash=%s FOR UPDATE", $hash), ARRAY_A);
                    if ($wpdb->last_error) {
                        throw new \RuntimeException('No se pudo consultar la compra');
                    }
                    if ($previous && ((int) $previous['user_id'] !== $user || $previous['state'] === 'replaced')) {
                        Schema::query('ROLLBACK');
                        return self::error('purchase_owned', 'Esta compra ya está vinculada o ha sido sustituida. Contacta con soporte.', 409);
                    }
                    if (!empty($data['linked_reference']) && $data['linked_reference'] !== $data['reference']) {
                        $linked = self::referenceHash($data['provider'], $data['linked_reference']);
                        $old = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference_hash=%s FOR UPDATE", $linked), ARRAY_A);
                        if ($wpdb->last_error) {
                            throw new \RuntimeException('No se pudo comprobar el cambio de plan');
                        }
                        if ($old && (int) $old['user_id'] !== $user) {
                            Schema::query('ROLLBACK');
                            return self::error('purchase_owned', 'No se puede vincular esta compra.', 409);
                        }
                        if ($old) {
                            // A late snapshot of the old product must not undo an
                            // already verified switch on the replacement token.
                            if ($previous && $data['provider'] === 'google' && $old['product_id'] === $data['product_id']
                                && $previous['product_id'] !== $data['product_id'] && $old['state'] === 'replaced') {
                                Schema::query('ROLLBACK');
                                return self::error('stale_purchase', 'Actualiza el estado de tu membresía.', 409);
                            }
                            Schema::query($wpdb->prepare("UPDATE $table SET state='replaced',auto_renew=0,expires_at=0 WHERE reference_hash=%s", $linked));
                        } elseif ($wpdb->insert($table, ['id' => wp_generate_uuid4(),'user_id' => $user,'provider' => $data['provider'],'environment' => self::environment(),'reference_hash' => $linked,'reference_cipher' => self::crypt($data['linked_reference']),'account_token' => strtolower($data['account_token']),'product_id' => $data['product_id'],'level_id' => (int) self::config()[$data['provider']]['products'][$data['product_id']]['level_id'],'state' => 'replaced','expires_at' => 0,'auto_renew' => 0,'checked_at' => time(),'last_attempt' => time()]) === false) {
                            throw new \RuntimeException('Persistencia de sustitución');
                        }
                    }
                    $row = ['id' => $previous['id'] ?? wp_generate_uuid4(),'user_id' => $user,'provider' => $data['provider'],'environment' => self::environment(),'reference_hash' => $hash,'reference_cipher' => self::crypt($data['reference']),'account_token' => strtolower($data['account_token']),'product_id' => $data['product_id'],'level_id' => (int) self::config()[$data['provider']]['products'][$data['product_id']]['level_id'],'state' => $data['status'],'expires_at' => $data['expires_at'],'auto_renew' => (int) $data['auto_renew'],'checked_at' => time(),'last_attempt' => time()];
                    $ok = $previous ? $wpdb->update($table, $row, ['id' => $previous['id']]) : $wpdb->insert($table, $row);
                    if ($ok === false) {
                        throw new \RuntimeException('Persistencia');
                    }
                    if (($data['trial_used'] ?? false) === true) {
                        $origin = !$previous || $previous['state'] === 'pending' ? ($old ?? null) : null;
                        $consumed = SharedTrial::consume($user, $hash, $data, $origin);
                        if (is_wp_error($consumed)) {
                            Schema::query('ROLLBACK');
                            wp_cache_delete($user, 'user_meta');
                            SharedTrial::flagConflict($user, $hash, $consumed->get_error_code());
                            return $consumed;
                        }
                    }
                    SharedTrial::settle($user, $data, $hash, !$previous, $old['product_id'] ?? null, $previous);
                    if (!in_array($data['status'], ['pending','hold','paused'], true)) {
                        SharedTrial::resolveConflict($user, $hash);
                    }
                    Schema::query('COMMIT');
                    wp_cache_delete('user_' . $user . '_levels_active', 'pmpro');
                    wp_cache_delete('user_' . $user . '_levels_all', 'pmpro');
                } catch (\Throwable $e) {
                    $wpdb->query('ROLLBACK');
                    wp_cache_delete($user, 'user_meta');
                    throw $e;
                }
                return ['verified' => true,'finishable' => !in_array($data['status'], ['pending','hold','paused'], true)];
            });
        });
    }
    public static function refreshRow(array $row): array|\WP_Error
    {
        return self::locked('user:' . $row['user_id'], function () use ($row) {
            global $wpdb;
            $table = Schema::table('subscriptions');
            $wpdb->update($table, ['last_attempt' => time()], ['id' => $row['id']]);
            $data = self::verify($row['provider'], self::crypt($row['reference_cipher'], true));
            if (is_wp_error($data)) {
                return $data;
            }
            if (!self::validate($data, $row['provider'], $row['account_token'], self::config()[$row['provider']]['products'] ?? [])) {
                return self::error('verification_failed', 'No se pudo validar la compra.', 503);
            }
            $result = self::persist((int) $row['user_id'], $data);
            if (!is_wp_error($result) && $row['provider'] === 'google' && in_array($data['status'], ['active','grace','cancelled'], true)) {
                self::verify('google', $data['reference'], 'acknowledge');
            }
            return $result;
        });
    }
    public static function reconcile(): void
    {
        if (!self::ready()) {
            return;
        }global $wpdb;
        $table = Schema::table('subscriptions');
        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE user_id>0 AND environment=%s AND state NOT IN ('replaced') AND last_attempt<%d ORDER BY last_attempt ASC LIMIT 20", self::environment(), time() - 300), ARRAY_A);
        foreach ($rows as $row) {
            if (self::enabled($row['provider'])) {
                try {
                    self::refreshRow($row);
                } catch (\Throwable $e) {/* Reintentar cada fila sin registrar recibos ni identidades. */
                }
            }
        }
    }
    public static function notification(string $provider, array $body, string $authorization): array|\WP_Error
    {
        if (!Sessions::limit('store-notification:' . ($_SERVER['REMOTE_ADDR'] ?? ''), 1000)) {
            return self::error('rate_limited', 'Inténtalo más tarde.', 429);
        }
        // Un aviso sólo despierta la consulta autenticada del estado actual. Nunca concede acceso por su contenido.
        $notice = self::verify($provider, '', 'notification', ['notification' => $body,'authorization' => $authorization]);
        if (is_wp_error($notice)) {
            return $notice;
        }
        if (!is_string($notice['reference'] ?? null) || strlen($notice['reference']) > 4096) {
            return self::error('invalid_notification', 'Notificación no válida.', 403);
        }
        if ($notice['reference'] === '') {
            return ['status' => 'received'];
        }
        if (!self::enabled($provider)) {
            // Solo avisos. Descartar tráfico de pruebas confirmado por Google. No consumir un evento real sin procesarlo.
            $lookup = self::verify($provider, $notice['reference'], 'notification_lookup');
            if (is_wp_error($lookup)) {
                return $lookup;
            }
            if (($lookup['other_environment'] ?? false) === true) {
                self::traceNotice($provider, $body, 'other_environment');
                return ['status' => 'received'];
            }
            return self::error('store_unavailable', 'La tienda aún no está activa.', 503);
        }
        global $wpdb;
        $table = Schema::table('subscriptions');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE reference_hash=%s", self::referenceHash($provider, $notice['reference'])), ARRAY_A);
        if (!$row) {
            // Sólo tras autenticar el aviso. La compra directa siempre exige el entorno propio.
            $fresh = self::verify($provider, $notice['reference'], $provider === 'google' ? 'notification_lookup' : 'verify');
            if (is_wp_error($fresh)) {
                return $fresh;
            }
            if ($provider === 'google' && ($fresh['other_environment'] ?? false) === true) {
                self::traceNotice($provider, $body, 'other_environment');
                return ['status' => 'received'];
            }
            if (!is_string($fresh['account_token'] ?? null)) {
                return ['status' => 'received'];
            }
            $users = get_users(['meta_key' => 'cde_billing_account_token','meta_value' => strtolower($fresh['account_token']),'fields' => 'ID','number' => 2]);
            if (count($users) !== 1) {
                return ['status' => 'received'];
            }
            $result = self::purchase((int) $users[0], ['provider' => $provider,'reference' => $notice['reference']]);
            if (!is_wp_error($result) && ($result['verified'] ?? false) === true) {
                self::traceNotice($provider, $body, 'persisted');
            }
            return $result;
        }
        if ($row && (int) $row['user_id'] > 0 && $row['state'] !== 'replaced') {
            $result = self::refreshRow($row);
            if (is_wp_error($result)) {
                return $result;
            }
            if (($result['verified'] ?? false) === true) {
                self::traceNotice($provider, $body, 'persisted');
            }
        }
        return ['status' => 'received'];
    }
    // Optional evidence only after authentication and a definitive provider lookup.
    // A trace must never affect delivery, retries, or the user's entitlement.
    private static function traceNotice(string $provider, array $body, string $result): void
    {
        if ($provider !== 'google' || !getenv('CDE_GOOGLE_TRACE_START')) {
            return;
        }
        try {
            require_once __DIR__ . '/google-notice-trace.php';
            GoogleNoticeTrace::record($body['message'] ?? [], self::environment(), $result);
        } catch (\Throwable $ignored) {
            // Do not log exceptions or provider data.
        }
    }
}
add_filter('pmpro_get_membership_levels_for_user', [Membership::class,'levels'], 20, 2);
add_filter('cron_schedules', static function ($s) {
    $s['cde_five_minutes'] = ['interval' => 300,'display' => 'CDE: cada cinco minutos'];
    return $s;
});
add_action('cde_mobile_reconcile_memberships', [Membership::class,'reconcile']);

// PMPro's first hook takes one argument; the later hook runs after account creation.
add_filter('pmpro_checkout_checks', static fn($continue) => SharedTrial::webCheck($continue), 20, 1);
add_filter('pmpro_checkout_order_creation_checks', static fn($continue, $level) => SharedTrial::webCheck($continue, $level, true), 20, 2);
add_action('pmpro_after_checkout', [SharedTrial::class,'webCompleted'], 30, 2);
