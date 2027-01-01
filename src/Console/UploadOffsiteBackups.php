<?php

namespace DRP\DeviceBackups\Console;

use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\OffsiteSftp;
use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginDb;
use DRP\DeviceBackups\PluginSettings;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;

/**
 * LibreNMS Device Backups Upload Offsite Backups Command
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class UploadOffsiteBackups extends Command {
    protected $signature = 'device-backups:upload-offsite';
    protected $description = 'Send queued encrypted backup ZIPs to the off-site SFTP destination';

    /**
     * Execute the console command.
     *
     * @param OffsiteSftp $transport
     * @return int
     */
    public function handle(OffsiteSftp $transport): int {
        if (!PluginDb::isReady()) {
            $this->error(PluginDb::SETUP_REQUIRED);
            return self::FAILURE;
        }
        $settings = PluginData::getSettings();
        $destination = $settings[OffsiteSftp::SETTINGS_KEY] ?? [];
        if (empty($destination['enabled'])) {
            return self::SUCCESS;
        }

        try {
            $password = PluginSettings::offsitePassword($destination, $destination);
        } catch (DecryptException) {
            $password = null;
        }
        if ($password === null) {
            $this->error('Re-enter the SFTP password in Device Backups Settings.');
            return self::FAILURE;
        }
        unset($destination['encrypted_password']);

        $lock = Cache::lock('device-backups:upload-offsite', 900);
        if (!$lock->get()) {
            return self::SUCCESS;
        }

        try {
            $store = new BackupStore();
            $failed = false;
            foreach ($store->dueSftpUploads(3) as $archive) {
                $uploaded = false;
                $stream = tmpfile();
                try {
                    if ($stream === false) {
                        throw new BackupFailure('Could not stage the encrypted ZIP.');
                    }
                    $store->copyVerifiedArchive($archive, $stream);
                    rewind($stream);
                    $transport->upload($destination, $password, $archive, $stream);
                    $uploaded = true;
                } catch (BackupFailure $error) {
                    $this->error("Off-site upload for archive #{$archive->id} will retry. " . $error->getMessage());
                    $failed = true;
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
                $store->finishSftpUpload($archive, $uploaded, (int) ($settings['backups_per_device'] ?? 0));
            }
            return $failed ? self::FAILURE : self::SUCCESS;
        } catch (QueryException) {
            $this->error('Could not read or update the off-site queue in the backup database.');
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
