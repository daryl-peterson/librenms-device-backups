<?php

namespace DRP\DeviceBackups\Backup;

/** Direct device exports only. Never follow a redirect or send credentials to another host. */
final class WebExport {
    public const MEMBERS = ['pmp450' => 'pmp450.cfg', 'swos' => 'backup.swb'];

    public static function validate(#[\SensitiveParameter] array $settings): void {
        $profile = $settings['profile'] ?? '';
        $path = $settings['export_path'] ?? '';
        if (!isset(self::MEMBERS[$profile])
            || !is_scalar($settings['port'] ?? null) || !filter_var($settings['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            || !is_string($settings['web_user'] ?? null) || $settings['web_user'] === ''
            || strpbrk($settings['web_user'], ":\r\n\0") !== false
            || !is_string($settings['web_password'] ?? null) || $settings['web_password'] === ''
            || str_contains($settings['web_password'], "\0")
            || ($profile === 'pmp450' && (!is_string($path) || !preg_match('~^/(?:[a-z0-9_-]+/)*[a-z0-9_-][a-z0-9_.-]*\.cfg$~iD', $path)))) {
            throw new BackupFailure('Check the web credentials, port and device export path. PMP 450 requires a direct .cfg path.');
        }
    }

    public static function capture(string $hostname, #[\SensitiveParameter] array $settings, ?string $path = null): void {
        self::validate($settings);
        if (!function_exists('curl_init')) {
            throw new BackupFailure('The PHP cURL extension is required for web exports.');
        }
        $host = SshConnection::host($hostname);
        $profile = $settings['profile'];
        $resource = $profile === 'swos' ? '/backup.swb' : $settings['export_path'];
        $http = ($settings['http_digest'] ?? false) === true;
        $scheme = $http ? 'http' : 'https';
        $handle = curl_init("$scheme://$host:{$settings['port']}$resource");
        $body = '';
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_TIMEOUT => 45,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPAUTH => $http ? CURLAUTH_DIGEST : (CURLAUTH_BASIC | CURLAUTH_DIGEST),
            CURLOPT_USERPWD => $settings['web_user'] . ':' . $settings['web_password'],
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > SshCapture::CONFIG_LIMIT) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if (!curl_exec($handle) || curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
            throw new BackupFailure('Web export failed. Check the port, certificate, credentials and direct download path.');
        }
        self::validateContents($profile, $body);
        if ($path !== null && file_put_contents($path, $body, LOCK_EX) !== strlen($body)) {
            throw new BackupFailure('Could not stage the web export.');
        }
    }

    public static function validateContents(string $profile, #[\SensitiveParameter] string $body): void {
        if ($profile === 'pmp450') {
            $config = json_decode($body);
            if (!is_object($config->userParameters ?? null) || !(array) $config->userParameters
                || !is_object($config->configFileParameters ?? null)) {
                throw new BackupFailure('Expected a PMP 450 JSON configuration. For browser-only login, upload the .cfg file from Unit Settings in Backup History.');
            }
            return;
        }
        if ($profile !== 'swos' || strlen($body) < 64 || preg_match('/^\s*(?:<|error|unauthorized|forbidden|login)/i', $body)
            || !str_ends_with(rtrim($body), '}')
            || !preg_match('/(?:^|[\r\n{,])\s*[\w.-]+\.b\s*[:=]?\s*\{/i', $body)) {
            throw new BackupFailure('Expected a MikroTik SwOS backup.swb export.');
        }
    }
}
