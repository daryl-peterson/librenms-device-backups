<?php

namespace DRP\DeviceBackups\Backup;

use App\Models\Device;
use Symfony\Component\Process\Exception\RuntimeException;
use Symfony\Component\Process\Process;

final class Web600Collector {
    public const PROFILE = 'sensaphone-web600';
    public const PROGRAMMING_PROFILE = 'web600-programming';
    public const CONFIGURATION = 'configuration.txt';
    public const PROGRAMMING = 'programming.bin';
    public const DEFAULT_PORT = 502;
    public const BYTE_ORDERS = ['modbus', 'network', 'little'];

    public static function validate(array $settings): void {
        if (!filter_var($settings['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            || !in_array($settings['byte_order'] ?? 'modbus', self::BYTE_ORDERS, true)
        ) {
            throw new BackupFailure('Check the WEB600 Modbus port and byte order.');
        }
    }

    public static function run(Device $device, array $settings, ?string $path = null): void {
        self::validate($settings);
        $hostname = trim(SshConnection::host($device->hostname), '[]');
        $command = [
            'python3',
            dirname(__DIR__, 2) . '/scripts/web600-dump.py',
            '--port', (string) $settings['port'],
            '--byte-order', $settings['byte_order'] ?? 'modbus',
            '--stable',
            ...($path === null ? ['--probe'] : ['--output', $path]),
            '--', $hostname,
        ];
        $process = new Process($command, timeout: $path === null ? 12 : 120);
        try {
            $successful = $process->run() === 0;
        } catch (RuntimeException) {
            $successful = false;
        }

        if (!$successful || ($path !== null && (!is_file($path) || filesize($path) === 0))) {
            throw new BackupFailure('Could not read the WEB600 configuration over Modbus TCP. Check Python 3, the device address, port, and Modbus settings.');
        }
    }
}
