<?php

namespace DRP\DeviceBackups\Backup;

/**
 * Debug logging utility for device backup operations.
 *
 * @package     device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 *
 */
final class BackupDebugLog {
    public const SETTINGS_KEY = 'backup_debug';
    private const MAX_BYTES = 262144;

    private array $steps = [];
    private int $started;

    /**
     * Initialize the debug log for a backup operation.
     *
     * @param int|null $runId The ID of the backup run.
     * @param int $deviceId The ID of the device being backed up.
     * @param string $operation The type of operation (default: 'backup').
     * @param int|null $port The port associated with the operation, if any.
     */
    public function __construct(
        private ?int $runId,
        private int $deviceId,
        private string $operation = 'backup',
        private ?int $port = null,
    ) {
        $this->started = hrtime(true);
    }

    /**
     * Record a step in the backup operation.
     *
     * @param string $stage The stage of the operation.
     * @param string|null $reason The reason for the step, if any.
     * @return void
     */
    public function step(string $stage, ?string $reason = null): void {
        $this->steps[] = [
            'stage' => $stage,
            'elapsed_ms' => (int) ((hrtime(true) - $this->started) / 1_000_000),
        ] + ($reason === null ? [] : ['reason' => $reason]);
    }

    /**
     * Write the debug log to the storage.
     *
     * @param string|null $profile The profile associated with the operation.
     * @param string $status The status of the operation.
     * @return void
     */
    public function write(?string $profile, string $status): void {
        $line = json_encode([
            'time_utc' => gmdate('c'),
            'run_id' => $this->runId,
            'device_id' => $this->deviceId,
            'operation' => $this->operation,
            'profile' => $profile,
            'status' => $status,
            'steps' => $this->steps,
        ] + ($this->port === null ? [] : ['port' => $this->port]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

        // Diagnostics must not interrupt backup collection or storage.
        $path = self::path();
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            return;
        }
        $file = @fopen($path, 'c+b');
        if ($file === false) {
            return;
        }
        try {
            if (flock($file, LOCK_EX) && fseek($file, 0, SEEK_END) === 0) {
                if (ftell($file) + strlen($line) > self::MAX_BYTES) {
                    if (!@ftruncate($file, 0) || !rewind($file)) {
                        return;
                    }
                }
                @fwrite($file, $line);
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * Read the debug log from the storage.
     *
     * @return string The contents of the debug log.
     */
    public static function read(): string {
        $file = @fopen(self::path(), 'rb');
        if ($file === false) {
            return '';
        }
        try {
            return flock($file, LOCK_SH) ? (string) fread($file, self::MAX_BYTES) : '';
        } finally {
            fclose($file);
        }
    }

    /**
     * Get the path to the debug log file.
     *
     * @return string The path to the debug log file.
     */
    private static function path(): string {
        return storage_path('app/private/device-backups/debug.log');
    }
}
