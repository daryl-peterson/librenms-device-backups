<?php

namespace DRP\DeviceBackups\Backup;

use DRP\DeviceBackups\Log;

/**
 * Server Paths Utility for LibreNMS Device Backups.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class ServerPaths {
    public const MAX_LIST_BYTES = 3000;
    public const GROUPS = ['server', 'dns', 'dhcp'];

    /**
     * Get the backup groups associated with a given profile.
     *
     * @param string $profile
     * @return array
     * @since 0.0.1
     */
    public static function groups(string $profile): array {
        $result = match ($profile) {
            'server' => ['server' => 'server', 'dns' => 'dns', 'dhcp' => 'dhcp'],
            'dns', 'dns-old' => ['dns' => $profile],
            'dhcp', 'kea' => ['dhcp' => $profile],
            'dhcp-dns', 'dhcp-dns-old' => ['dns' => 'dns', 'dhcp' => 'dhcp'],
            default => [],
        };
        Log::debug('Backup groups for profile: ', ['profile' => $profile, 'groups' => $result]);
        return $result;
    }

    /**
     * Parse a list of literal, absolute paths to files or directories on the remote server.
     *
     * @param string $input
     * @return array
     * @since 0.0.1
     */
    public static function parse(string $input): array {
        if (strlen($input) > self::MAX_LIST_BYTES) {
            throw new BackupFailure('The backup path list is too long.');
        }
        $paths = [];
        foreach (preg_split('/\r\n|\n|\r/', $input) as $line) {
            $line = trim($line, " \t");
            if ($line === '') {
                continue;
            }
            $path = rtrim($line, '/');
            if (!str_starts_with($path, '/') || preg_match('~[\x00-\x1f\x7f]|//|/\.{1,2}(?:/|$)~', $path)) {
                throw new BackupFailure('Enter absolute file or directory paths, one per line. Use a specific path below / and omit . and .. segments.');
            }
            $paths[] = $path;
        }
        Log::debug('Parsed server paths: ', ['paths' => $paths]);

        return array_values(array_unique($paths));
    }
}
