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

    public static function inspect(
        BackupStore $store,
        ?object $previous,
        object $latest,
        #[\SensitiveParameter] mixed $password,
        bool $includeDiff = false,
    ): array {
        if ($previous === null) {
            return ['status' => 'first'];
        }
        if (!BackupComparison::supports($latest, $previous)) {
            return ['status' => 'unsupported'];
        }
        if ($previous->content_sha256 !== null && $latest->content_sha256 !== null
            && hash_equals($previous->content_sha256, $latest->content_sha256)
        ) {
            return ['status' => 'unchanged'];
        }

        try {
            $before = $store->weeklyArchive($previous);
            $after = $store->weeklyArchive($latest);
            if ($before === null || $after === null) {
                throw new BackupFailure('At least one configuration archive is no longer retained. Backup dates are still available.');
            }
            if (!is_string($password) || $password === '') {
                throw new BackupFailure('The backup archive password is unavailable.');
            }
            if ($includeDiff) {
                $diff = BackupComparison::compare($store, $before, $after, $password);
                return [
                    'status' => $diff === '' ? 'unchanged' : 'changed',
                    'diff' => $diff,
                    'comparison' => BackupComparison::sideBySide($diff),
                ];
            }
            return ['status' => BackupComparison::hasChanges($store, $before, $after, $password) ? 'changed' : 'unchanged'];
        } catch (BackupFailure $error) {
            return ['status' => 'review', 'error' => $error->getMessage()];
        }
    }
}
