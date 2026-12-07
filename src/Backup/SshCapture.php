<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Net\SSH2;

/**
 * SSH Capture Utility for LibreNMS Device Backups.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class SshCapture {
    public const CONFIG_LIMIT = 16 * 1024 ** 2;
    public const CLI_ERRORS = '/^\h*(?:%\h*)?(?:invalid (?:input|command)|incomplete command|ambiguous command|unrecognized command|authorization failed|permission denied|ERROR:|MINOR:|MAJOR:|CRITICAL:)|--more--/im';

    /**
     * Read the device CLI prompt until it matches the given pattern or times out.
     *
     * @param SSH2 $ssh
     * @param string $pattern
     * @param int $seconds
     * @return string
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    public static function readPrompt(SSH2 $ssh, string $pattern, int $seconds = 30): string {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $output = '';
        while (hrtime(true) < $deadline) {
            $ssh->setTimeout(max(1, (int) ceil(($deadline - hrtime(true)) / 1_000_000_000)));
            $chunk = $ssh->read('', SSH2::READ_NEXT);
            if ($ssh->isTimeout()) {
                break;
            }
            if (!is_string($chunk) || $chunk === '') {
                throw new BackupFailure('Device closed the SSH shell before the expected prompt.');
            }

            $output .= str_replace("\r", '', $chunk);
            if (strlen($output) > self::CONFIG_LIMIT) {
                throw new BackupFailure('Device configuration exceeded the output limit.');
            }
            if (preg_match($pattern, substr($output, -2048))) {
                return $output;
            }
        }

        throw new BackupFailure('Timed out waiting for the device CLI prompt.');
    }

    /**
     * Get the output of a shell command on the device.
     *
     * @param SSH2 $ssh
     * @param string $command
     * @param string $prompt
     * @return string
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    public static function shellOutput(SSH2 $ssh, string $command, string $prompt): string {
        $ssh->write($command . "\n");
        $text = trim(preg_replace($prompt, '', self::readPrompt($ssh, $prompt, 180)));

        return str_starts_with($text, $command . "\n") ? ltrim(substr($text, strlen($command))) : $text;
    }

    /**
     * Execute the remote export command and save the output to a local file.
     *
     * @param SSH2 $ssh
     * @param string $command
     * @param string $path
     * @param int $limit
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    public static function export(SSH2 $ssh, string $command, string $path, int $limit): void {
        $file = fopen($path, 'wb');
        if (!$file) {
            throw new BackupFailure('Could not stage the remote export.');
        }

        $bytes = 0;
        $deadline = hrtime(true) + 240_000_000_000;
        try {
            $ssh->enableQuietMode();
            $ssh->setTimeout(20);
            $ssh->exec($command, static function (string $chunk) use ($file, &$bytes, $deadline, $limit): void {
                $bytes += strlen($chunk);
                if ($bytes > $limit || hrtime(true) > $deadline) {
                    throw new BackupFailure('Remote export exceeded its size or time limit.');
                }
                if (fwrite($file, $chunk) !== strlen($chunk)) {
                    throw new BackupFailure('Could not write the remote export.');
                }
            });

            if (!$bytes || $ssh->isTimeout() || $ssh->getExitStatus() !== 0) {
                throw new BackupFailure('Remote export failed, was empty, or timed out.');
            }
        } finally {
            fclose($file);
        }
    }
}
