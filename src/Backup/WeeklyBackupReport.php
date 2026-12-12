<?php

namespace DRP\DeviceBackups\Backup;

use Carbon\CarbonImmutable;

final class WeeklyBackupReport {
    public const LABELS = [
        'changed' => 'Changed',
        'unchanged' => 'No change',
        'first' => 'No earlier backup',
        'review' => 'Needs comparison',
        'unsupported' => 'Text comparison unavailable',
    ];

    public static function start(CarbonImmutable $end): CarbonImmutable {
        return $end->subWeek()->utc();
    }

    public static function status(?object $previous, object $latest): string {
        if ($previous === null) {
            return 'first';
        }
        if (!BackupComparison::supports($latest, $previous)) {
            return 'unsupported';
        }
        if ($previous->content_sha256 === null || $latest->content_sha256 === null) {
            return 'review';
        }
        return hash_equals($previous->content_sha256, $latest->content_sha256) ? 'unchanged' : 'changed';
    }
}
