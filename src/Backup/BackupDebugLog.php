<?php

namespace DRP\DeviceBackups\Backup;

final class BackupDebugLog {
    public const SETTINGS_KEY = 'backup_debug';
    private const MAX_BYTES = 262144;

    private array $steps = [];
    private int $started;

    public function __construct(
        private ?int $runId,
        private int $deviceId,
        private string $operation = 'backup',
        private ?int $port = null,
    ) {
        $this->started = hrtime(true);
    }

    public function step(string $stage, ?string $reason = null): void {
        $this->steps[] = [
            'stage' => $stage,
            'elapsed_ms' => (int) ((hrtime(true) - $this->started) / 1_000_000),
        ] + ($reason === null ? [] : ['reason' => $reason]);
    }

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

    private static function path(): string {
        return storage_path('app/private/device-backups/debug.log');
    }
}
