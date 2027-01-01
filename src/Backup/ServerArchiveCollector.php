<?php

namespace DRP\DeviceBackups\Backup;

use PharData;
use phpseclib4\Net\SSH2;

/**
 * Collect server archives over SSH.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class ServerArchiveCollector {
    private const EXPORT_LIMIT = 64 * 1024 ** 2;
    private const TAR_LIMIT = 256 * 1024 ** 2;

    /**
     * Capture a server archive over SSH and store it at the specified path.
     *
     * @param SSH2 $ssh The SSH connection to the server.
     * @param string $profile The backup profile to use.
     * @param array $settings The backup settings, including paths and legacy_tar flag.
     * @param string $path The local path to store the captured archive.
     *
     * @throws BackupFailure If the archive cannot be captured or validated.
     *
     * @since 0.0.1
     */
    public static function capture(SSH2 $ssh, string $profile, #[\SensitiveParameter] array $settings, string $path): void {
        $paths = $settings['paths'] ?? [];
        if ($profile === 'server' && $paths === []) {
            throw new BackupFailure('Select at least one path to back up on this server.');
        }
        $legacyTar = $settings['legacy_tar'] ?? str_ends_with($profile, '-old');
        SshCapture::export($ssh, self::archiveCommand($profile, $paths, $legacyTar), $path, self::EXPORT_LIMIT);
        self::validateArchive($path, $profile, $paths);
    }

    /**
     * Generate the archive command for the given profile.
     *
     * @param string $profile
     * @param array $customPaths Absolute paths selected for this capture.
     * @param bool $legacyTar Use flags supported by older versions of tar.
     * @return string
     *
     * @since 0.0.1
     */
    private static function archiveCommand(string $profile, array $customPaths, bool $legacyTar): string {
        if (str_ends_with($profile, '-helper')) {
            $helper = $profile === 'kea-helper' ? 'kea' : 'dhcp';
            return "sudo -n -- /usr/local/sbin/netmonitor-$helper-backup";
        }

        $paths = [];
        $optional = [];
        if (str_contains($profile, 'dhcp')) {
            $paths = ['etc/dhcp', 'var/lib/dhcpd'];
            $optional = ['etc/sysconfig/dhcpd', 'etc/systemd/system/dhcpd.service', 'etc/systemd/system/dhcpd.service.d', 'usr/lib/systemd/system/dhcpd.service'];
        }
        if (str_contains($profile, 'dns')) {
            array_push($paths, 'etc/named.conf', 'var/named');
            array_push(
                $optional,
                'etc/named*',
                'etc/rndc.conf',
                'etc/rndc.key',
                'etc/sysconfig/named',
                'etc/logrotate.d/named',
                'etc/systemd/system/named.service',
                'etc/systemd/system/named.service.d',
                'usr/lib/systemd/system/named.service'
            );
        }
        if ($profile === 'dns-old') {
            array_push($optional, 'etc/init.d/named', 'usr/local/sbin/named', 'usr/local/sbin/rndc', 'usr/local/sbin/named-checkconf', 'usr/local/sbin/named-checkzone');
        }
        if ($profile === 'kea') {
            $paths = ['etc/kea', 'var/lib/kea'];
        }

        if ($customPaths !== []) {
            $paths = array_map(static fn(string $path): string => self::shellArgument(substr($path, 1)), $customPaths);
            $optional = [];
        }

        $script = "set -eu\ncd /\nset -- " . implode(' ', $paths) . "\n";
        if ($optional) {
            $script .= 'for p in ' . implode(' ', $optional) . "; do\n"
                . 'if [ -e "$p" ] || [ -L "$p" ]; then set -- "$@" "$p"; fi' . "\ndone\n";
        }

        $flags = $legacyTar ? '--numeric-owner' : '--acls --xattrs --selinux --numeric-owner';
        $exclude = $customPaths === [] && str_contains($profile, 'dns') ? " --exclude='var/named/data/named.run' --exclude='var/named/data/named.run-*'" : '';
        if ($customPaths !== []) {
            $flags .= ' --no-unquote';
        }
        $script .= "/usr/bin/env -i PATH=/usr/sbin:/usr/bin:/sbin:/bin /bin/tar $flags$exclude -czf - -- " . '"$@"';

        return '/bin/sh -c ' . self::shellArgument($script);
    }

    /**
     * Escape a string for safe use as a shell argument.
     *
     * @param string $value The value to escape.
     * @return string The escaped shell argument.
     *
     * @since 0.0.1
     */
    private static function shellArgument(string $value): string {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /**
     * Validate the integrity and contents of the archive.
     *
     * @param string $path
     * @param string $profile
     * @param array $paths Absolute paths selected for this capture.
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    private static function validateArchive(string $path, string $profile, array $paths): void {
        $stream = fopen($path, 'rb');
        $gzip = inflate_init(ZLIB_ENCODING_GZIP);
        if (!$stream || !$gzip) {
            throw new BackupFailure('Could not read the gzip export.');
        }

        $size = 0;
        try {
            while (!feof($stream)) {
                $input = fread($stream, 4096);
                if ($input === false) {
                    throw new BackupFailure('Could not read the gzip export.');
                }
                if ($input === '') {
                    break;
                }
                $output = @inflate_add($gzip, $input);
                if ($output === false || ($size += strlen($output)) > self::TAR_LIMIT) {
                    throw new BackupFailure('Server export failed gzip integrity or size validation.');
                }
            }
            if (inflate_get_status($gzip) !== ZLIB_STREAM_END || inflate_get_read_len($gzip) !== filesize($path)) {
                throw new BackupFailure('Server export had an incomplete or invalid gzip trailer.');
            }
        } finally {
            fclose($stream);
        }

        $tar = new PharData($path);
        if ($paths !== []) {
            foreach ($paths as $selected) {
                if (!isset($tar[substr($selected, 1)])) {
                    throw new BackupFailure("Server archive is missing the selected path $selected.");
                }
            }
            return;
        }

        $required = [];
        if (str_contains($profile, 'dhcp')) {
            array_push($required, 'etc/dhcp/dhcpd.conf', 'var/lib/dhcpd/dhcpd.leases');
        }
        if (str_contains($profile, 'dns')) {
            array_push($required, 'etc/named.conf', 'var/named');
        }
        if (str_starts_with($profile, 'kea')) {
            array_push($required, 'etc/kea/kea-dhcp4.conf', 'var/lib/kea/kea-leases4.csv');
        }

        foreach ($required as $member) {
            if (!isset($tar[$member])) {
                throw new BackupFailure('Server archive is missing required configuration or lease files.');
            }
        }
    }
}
