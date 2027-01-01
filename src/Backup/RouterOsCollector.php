<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Net\SSH2;

/**
 * Collect RouterOS configuration exports over SSH.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class RouterOsCollector {

    /**
     * Capture a RouterOS configuration export over SSH and store it at the specified path.
     *
     * @param SSH2 $ssh The SSH connection to the RouterOS device.
     * @param string $path The local path to store the captured export.
     *
     * @throws BackupFailure If the export cannot be captured or validated.
     *
     * @since 0.0.1
     */
    public static function capture(SSH2 $ssh, string $path): void {
        SshCapture::export($ssh, ':put [/system resource get version]', $path, 1024);
        $version = file_get_contents($path);
        if ($version === false || !preg_match('/\A([67])\.\d+[^\r\n]*\z/', trim($version), $match)) {
            throw new BackupFailure('Could not identify a supported RouterOS version.');
        }

        // RouterOS 6 needs the explicit flag. Some RouterOS 7 releases only accept the default.
        $command = $match[1] === '6' ? '/export hide-sensitive' : '/export';
        SshCapture::export($ssh, $command, $path, SshCapture::CONFIG_LIMIT);
        $output = file_get_contents($path);
        if ($output === false) {
            throw new BackupFailure('Could not read the RouterOS configuration export.');
        }

        $text = str_replace("\r\n", "\n", ltrim($output, "\r\n"));
        if (
            preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $text)
            || preg_match('/^\h*(?:#\h*error exporting\b|failure:|syntax error\b|bad command name\b|expected end of command\b|not enough permissions\b)/im', $text)
            || preg_match(SshCapture::CLI_ERRORS, $text)
        ) {
            throw new BackupFailure('RouterOS reported an error or returned an incomplete export.');
        }

        // Keep the version and device metadata, but remove the timestamp so repeats compare equal.
        $text = preg_replace(
            '~\A#\h+(?:\d{4}-\d{2}-\d{2}|[a-z]{3}/\d{1,2}/\d{4})\h+\d{1,2}:\d{2}:\d{2}\h+by (RouterOS\h+[^\n]+)~i',
            '# Exported by $1',
            $text,
            1,
            $headers,
        );
        if ($headers !== 1 || $text === null || !str_ends_with($text, "\n")) {
            throw new BackupFailure('The device did not return a complete RouterOS configuration export.');
        }
        if (file_put_contents($path, $text, LOCK_EX) !== strlen($text)) {
            throw new BackupFailure('Could not stage the RouterOS configuration.');
        }
    }
}
