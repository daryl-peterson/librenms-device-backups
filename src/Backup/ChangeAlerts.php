<?php

namespace DRP\DeviceBackups\Backup;

use Illuminate\Support\Facades\Route;
use LibreNMS\Util\Mail;
use Throwable;

final class ChangeAlerts {
    public const CONFIGURATION_CHANGED = 'Configuration changed';

    public static function inspect(
        BackupStore $store,
        object $previous,
        object $current,
        #[\SensitiveParameter] string $password,
    ): ?string {
        if ($previous->profile !== $current->profile || !BackupComparison::supports($current, $previous)) {
            return $previous->content_sha256 === null ? null : 'Archive content changed';
        }

        try {
            return BackupComparison::hasChanges($store, $previous, $current, $password)
                ? self::CONFIGURATION_CHANGED : null;
        } catch (Throwable) {
            // A comparison failure must not turn a verified backup into a failed capture.
            return 'Review required (text comparison unavailable)';
        }
    }

    public static function send(string $recipient, int $run, array $changes): string {
        if (!$changes) {
            return 'not_sent';
        }

        try {
            $lines = ["Device Backups run #$run", 'Devices requiring review: ' . count($changes), ''];
            foreach ($changes as $change) {
                $device = $change['device_id'];
                $name = preg_replace('/[\r\n]+/', ' ', $change['hostname']);
                $lines[] = "{$change['change']} · $name (device #$device, archive #{$change['id']})";
                if (Route::has('device-backups.backups.history')) {
                    $lines[] = route('device-backups.backups.history', ['device' => $device]);
                }
            }

            return Mail::send($recipient, "Device Backups configuration alert · run #$run",
                implode("\n", $lines), false, false, false) ? 'sent' : 'failed';
        } catch (Throwable) {
            return 'failed';
        }
    }
}
