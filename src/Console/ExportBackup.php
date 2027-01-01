<?php

namespace DRP\DeviceBackups\Console;

use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\PluginDb;
use Illuminate\Console\Command;
use Throwable;

/**
 * LibreNMS Device Backups Export Backup Command
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class ExportBackup extends Command {
    protected $signature = 'device-backups:export {result : Successful backup result ID} {path : New ZIP filename}';

    protected $description = 'Export and verify an encrypted backup stored in the backup database';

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

        $id = filter_var($this->argument('result'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$id) {
            $this->error('Enter a valid backup result ID.');
            return self::FAILURE;
        }

        $previousUmask = umask(0077);
        try {
            (new BackupStore())->export($id, $this->argument('path'));
        } catch (BackupFailure $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Could not export the backup from the database.');
            return self::FAILURE;
        } finally {
            umask($previousUmask);
        }

        $this->info('Encrypted backup exported and checksum verified.');
        return self::SUCCESS;
    }
}
