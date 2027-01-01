<?php

namespace DRP\DeviceBackups\Console;

use App\Models\Device;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\ServerPaths;
use DRP\DeviceBackups\Backup\SshConnection;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Backup\WebExport;
use DRP\DeviceBackups\PluginDb;
use Illuminate\Console\Command;

/**
 * LibreNMS Device Backups Configure Backup Command
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class ConfigureBackup extends Command {
    protected $signature = 'device-backups:configure
        {device : LibreNMS device ID}
        {--profile= : Backup profile, defaults to the detected LibreNMS OS when supported}
        {--server-path=* : Linux server file or directory to back up}
        {--dns-path=* : DNS file or directory to back up}
        {--dhcp-path=* : DHCP file or directory to back up}
        {--modbus-port=502 : WEB600 Modbus TCP port}
        {--byte-order=modbus : WEB600 byte order (modbus, network, or little)}
        {--disable : Remove this device from backup runs}';

    protected $description = 'Enroll a LibreNMS device for configuration backups';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int {
        if (!PluginDb::isReady()) {
            $this->error(PluginDb::SETUP_REQUIRED);
            return self::FAILURE;
        }

        $id = filter_var($this->argument('device'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $device = $id ? Device::find($id) : null;
        if (!$device) {
            $this->error('Enter a valid LibreNMS device ID.');
            return self::FAILURE;
        }

        if ($this->option('disable')) {
            if (!Target::remove($device)) {
                $this->error('Could not remove the backup settings.');
                return self::FAILURE;
            }

            $this->info('Device removed from backup runs.');
            return self::SUCCESS;
        }

        $profiles = Target::profiles();
        $profile = $this->option('profile') ?: Target::profile($device);
        if (!in_array($profile, $profiles, true)) {
            $this->error('Choose a supported --profile: ' . implode(', ', $profiles));
            return self::FAILURE;
        }
        if ($profile === Web600Collector::PROFILE) {
            $settings = ['profile' => $profile, 'port' => $this->option('modbus-port'), 'byte_order' => $this->option('byte-order')];
            try {
                Web600Collector::validate($settings);
            } catch (BackupFailure $e) {
                $this->error($e->getMessage());
                return self::FAILURE;
            }
            if (!Target::save($device, $settings)) {
                $this->error('Could not save the WEB600 backup settings.');
                return self::FAILURE;
            }
            $this->info("Device $id enrolled with the $profile profile.");
            return self::SUCCESS;
        }
        if (!$this->input->isInteractive()) {
            $this->error('Run this command interactively to enter device credentials.');
            return self::FAILURE;
        }

        if (isset(WebExport::MEMBERS[$profile])) {
            $http = $this->confirm('Use unencrypted HTTP with Digest authentication on an isolated management network?', false);
            $settings = [
                'profile' => $profile, 'http_digest' => $http,
                'port' => $this->ask('Web port', $http ? '80' : '443'),
                'export_path' => $profile === 'pmp450' ? $this->ask('Direct download path from Unit Settings, ending in .cfg') : '/backup.swb',
                'web_user' => $this->ask('Web username'), 'web_password' => $this->secret('Web password'),
            ];
            try {
                WebExport::validate($settings);
                WebExport::capture($device->hostname, $settings);
                if (!Target::save($device, $settings)) {
                    throw new BackupFailure('Could not save web backup settings.');
                }
            } catch (BackupFailure $e) {
                $this->error($e->getMessage());
                return self::FAILURE;
            }
            $this->info("Device $id enrolled with the $profile profile.");
            return self::SUCCESS;
        }

        $groups = ServerPaths::groups($profile);
        $saved = [];
        if ($groups !== [] && Target::revision($device) !== null) {
            try {
                $saved = Target::get($device);
            } catch (\Illuminate\Contracts\Encryption\DecryptException | \JsonException) {
                // Re-enrollment can replace settings that can no longer be decrypted.
            }
        }
        $serverPaths = [];
        foreach (ServerPaths::GROUPS as $group) {
            $values = $this->option($group . '-path');
            if (!isset($groups[$group])) {
                if ($values !== []) {
                    $this->error("The $profile profile does not accept --$group-path.");
                    return self::FAILURE;
                }
                continue;
            }
            try {
                $paths = $values !== []
                    ? ServerPaths::parse(implode("\n", $values))
                    : ($profile === ($saved['profile'] ?? null) ? ($saved['server_paths'][$group] ?? []) : []);
            } catch (BackupFailure $e) {
                $this->error($e->getMessage());
                return self::FAILURE;
            }
            if ($paths !== []) {
                $serverPaths[$group] = $paths;
            }
        }
        if ($profile === 'server' && $serverPaths === []) {
            $this->error('Specify at least one --server-path, --dns-path, or --dhcp-path for this server.');
            return self::FAILURE;
        }

        $user = trim((string) $this->ask('SSH username'));
        $port = filter_var($this->ask('SSH port', '22'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $fingerprint = trim((string) $this->ask('Verified SHA256 host key fingerprint'));
        $password = $this->secret('SSH password', false);
        $promptName = '';
        $enable = null;
        if (Target::needsCliHostname($profile)) {
            $promptName = trim((string) $this->ask('Device CLI hostname', Target::promptName($device, [])));
        }
        if (in_array($profile, Target::SWITCHES, true)) {
            $enable = $this->secret('Enable password (press Enter if unused)', false);
        }

        if (
            $user === '' || !$port || !SshConnection::validFingerprint($fingerprint) || !is_string($password) || $password === ''
            || preg_match('/[\r\n]/', $enable ?? '') || (Target::needsCliHostname($profile) && !preg_match('/\A[a-zA-Z0-9_.-]+\z/', $promptName))
        ) {
            $this->error('Check the SSH credentials, port, host key fingerprint, and CLI hostname.');
            return self::FAILURE;
        }

        if (!Target::save($device, [
            'profile' => $profile,
            'user' => $user,
            'port' => $port,
            'fingerprint' => $fingerprint,
            'password' => $password,
            'prompt_name' => $promptName,
            'enable' => $enable,
            'server_paths' => $serverPaths,
        ])) {
            $this->error('Could not save the device backup settings.');
            return self::FAILURE;
        }

        $this->info("Device $id enrolled with the $profile profile.");
        return self::SUCCESS;
    }
}
