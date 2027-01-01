<?php

namespace DRP\DeviceBackups\Console;

use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginDb;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * LibreNMS Device Backups Verify Backups Command
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class VerifyBackups extends Command {
    protected $signature = 'device-backups:verify {--device= : Only check archives for this device ID} {--scheduled : Process up to ten queued or due checks}';
    protected $description = 'Verify stored encrypted backup sizes and SHA-256 checksums';

    /**
     * Execute the console command.
     *
     * @return int
     * @since 0.0.1
     */
    public function handle(): int {
        if (!PluginDb::isReady()) {
            $this->error(PluginDb::SETUP_REQUIRED);
            return self::FAILURE;
        }
        $device = $this->option('device');
        if ($device !== null && !filter_var($device, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
            $this->error('Enter a positive device ID.');
            return self::FAILURE;
        }

        $scheduled = (bool) $this->option('scheduled');
        $weekly = (bool) (PluginData::getSettings()['weekly_integrity'] ?? false);
        $checked = $failed = 0;
        try {
            $store = new BackupStore();
            foreach ($store->integrityCandidates($device, $scheduled, $weekly) as $archive) {
                $passed = $store->verifyStoredArchive($archive);
                if ($passed === null) {
                    continue;
                }
                $checked++;
                if (!$passed) {
                    $failed++;
                    $this->error("Integrity check failed for device #{$archive->device_id}, archive #{$archive->id}.");
                }
            }
        } catch (QueryException) {
            $this->error('The backup database could not complete the checks. Check connectivity and migrations.');
            return self::FAILURE;
        }
        if (!$scheduled || $checked) {
            $this->info("Checked $checked archives. Failed: $failed.");
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
