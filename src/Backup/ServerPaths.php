<?php

namespace DRP\DeviceBackups\Backup;

final class ServerPaths {
    public const MAX_LIST_BYTES = 3000;
    public const GROUPS = ['server', 'dns', 'dhcp'];

    /** Map each configurable backup group to the profile used to capture it. */
    public static function groups(string $profile): array {
        return match ($profile) {
            'server' => ['server' => 'server', 'dns' => 'dns', 'dhcp' => 'dhcp'],
            'dns', 'dns-old' => ['dns' => $profile],
            'dhcp', 'kea' => ['dhcp' => $profile],
            'dhcp-dns', 'dhcp-dns-old' => ['dns' => 'dns', 'dhcp' => 'dhcp'],
            default => [],
        };
    }

    /** Parse a list of literal, absolute paths to files or directories on the remote server. */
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

        return array_values(array_unique($paths));
    }
}
