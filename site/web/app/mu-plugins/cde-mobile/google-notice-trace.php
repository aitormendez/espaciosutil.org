<?php

namespace EspacioSutil\Mobile;

/** Short-lived private comparison of two push deliveries from the same Pub/Sub topic. */
final class GoogleNoticeTrace
{
    public static function record(array $message, string $environment, string $result): void
    {
        $start = filter_var(getenv('CDE_GOOGLE_TRACE_START'), FILTER_VALIDATE_INT);
        $now = time();
        if (!$start || $start > $now || $start <= $now - 3600
            || !in_array($environment, ['sandbox','production'], true)
            || !in_array($result, ['other_environment','persisted'], true)) {
            return;
        }
        $id = $message['messageId'] ?? $message['message_id'] ?? null;
        $data = $message['data'] ?? null;
        if (!is_string($id) || !preg_match('/^[a-zA-Z0-9._-]{1,128}$/D', $id)
            || (array_key_exists('messageId', $message) && $message['messageId'] !== $id)
            || (array_key_exists('message_id', $message) && $message['message_id'] !== $id)
            || !is_string($data) || $data === '' || strlen($data) > 16000) {
            return;
        }
        $path = getenv('CDE_BILLING_CONFIG_FILE');
        $config = $path ? realpath($path) : false;
        $web = realpath(ABSPATH . '/..');
        if (!$config || !is_file($config) || !$web || str_starts_with($config, $web . '/')) {
            return;
        }
        // Never create a file or follow a link. The operator must prepare a private destination.
        $path = dirname($config) . '/google-notices.jsonl';
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0177777) !== 0100600 || $stat['nlink'] !== 1) {
            return;
        }
        $out = @fopen($path, 'r+b');
        if (!$out) {
            return;
        }
        try {
            if (!@flock($out, LOCK_EX | LOCK_NB)) {
                return;
            }
            $opened = fstat($out);
            if (!$opened || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']
                || $opened['mode'] !== $stat['mode'] || $opened['nlink'] !== 1
                || $opened['size'] > 1024 * 1024 - 256 || fseek($out, 0, SEEK_END) !== 0) {
                return;
            }
            $entry = ['utc' => $now, 'environment' => $environment,
                'fingerprint' => hash('sha256', "cde-google-v1\0" . $id . "\0" . $data), 'result' => $result];
            @fwrite($out, json_encode($entry, JSON_THROW_ON_ERROR) . "\n");
        } finally {
            fclose($out);
        }
    }
}
