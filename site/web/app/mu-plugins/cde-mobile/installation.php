<?php

namespace EspacioSutil\Mobile;

/** Autoriza únicamente una migración CLI dirigida a un entorno conocido. */
final class Installation
{
    public static function assertAllowed(): void
    {
        self::validate(
            defined('WP_CLI') && WP_CLI,
            defined('WP_ENV') ? WP_ENV : '',
            gethostname(),
            getenv('CDE_MOBILE_INSTALL_TARGET') ?: '',
            function_exists('home_url') ? home_url('/') : ''
        );
        if (defined('WP_ENV') && WP_ENV === 'production') {
            self::validateBackup(getenv('CDE_MOBILE_BACKUP_FILE') ?: '', getenv('CDE_MOBILE_BACKUP_SHA256') ?: '', ABSPATH . '..');
        }
    }

    public static function validateBackup(string $path, string $digest, string $webPath): void
    {
        $backup = realpath($path);
        $web = realpath($webPath);
        if (!$backup || !$web || !is_file($backup) || !is_readable($backup)
            || filesize($backup) < 1024 || (fileperms($backup) & 0077) !== 0
            || str_starts_with($backup, $web . '/')
            || !preg_match('/^[a-f0-9]{64}$/', $digest)
            || !hash_equals($digest, hash_file('sha256', $backup))) {
            throw new \RuntimeException('Respaldo privado externo ausente o huella incorrecta.');
        }
    }

    public static function validate(bool $cli, string $environment, string $host, string $target, string $url): void
    {
        if (!$cli) {
            throw new \RuntimeException('La migración requiere WP-CLI.');
        }
        if ($environment === 'staging' && $host === 'espacio-sutil-staging') {
            return;
        }
        if ($environment !== 'production' || $host !== 'ubuntu-s-1vcpu-1gb-lon1-01'
            || $target !== 'production:espaciosutil.org' || $url !== 'https://espaciosutil.org/') {
            throw new \RuntimeException('Destino de migración no autorizado.');
        }
    }
}
