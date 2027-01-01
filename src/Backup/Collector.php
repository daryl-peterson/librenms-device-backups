<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Net\SSH2;

/**
 * LibreNMS Device Backups Collector.
 * Selects a backup collector for the device profile.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class Collector {
    /**
     * Capture the configuration of a device.
     *
     * @param SSH2 $ssh
     * @param string $hostname
     * @param array $settings
     * @param string $path
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    public static function capture(SSH2 $ssh, string $hostname, #[\SensitiveParameter] array $settings, string $path, ?BackupDebugLog $debug = null): void {
        $profile = $settings['profile'];
        if (in_array($profile, Target::SWITCHES, true)) {
            SwitchCliCollector::capture($ssh, $hostname, $profile, $settings['enable'], $path, $debug);
            return;
        }
        if (isset(Target::CONFIG_FILES[$profile])) {
            DeviceFileCollector::capture($ssh, $profile, $path);
            return;
        }
        if (in_array($profile, ['epmp', 'cnwave', 'unifi'], true)) {
            NetworkExport::capture($ssh, $profile, $path);
            return;
        }
        if ($profile === 'routeros') {
            RouterOsCollector::capture($ssh, $path);
            return;
        }
        if ($profile === 'netonix') {
            NetonixCollector::capture($ssh, $path);
            return;
        }
        if (!in_array($profile, Target::SERVERS, true)) {
            throw new BackupFailure('Unsupported backup profile.');
        }

        ServerArchiveCollector::capture($ssh, $profile, $settings, $path);
    }
}
