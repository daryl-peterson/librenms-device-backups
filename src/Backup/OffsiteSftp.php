<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Exception\BaseException as SshException;
use phpseclib4\Net\SFTP;

/**
 * Handle off-site SFTP operations for device backups.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
class OffsiteSftp {
    public const SETTINGS_KEY = 'offsite_sftp';

    public function test(#[\SensitiveParameter] array $destination, #[\SensitiveParameter] string $password): void {
        $this->withConnection($destination, $password, static function (SFTP $sftp, string $directory): void {
            $probe = $directory . '/.device-backups-test-' . bin2hex(random_bytes(12));
            try {
                $sftp->put($probe, 'LibreNMS Device Backups SFTP connection test');
                $sftp->rename($probe, $probe . '.complete');
                $sftp->delete($probe . '.complete', false);
            } finally {
                self::removePartial($sftp, $probe);
                self::removePartial($sftp, $probe . '.complete');
            }
        });
    }

    /** @param resource $stream */
    public function upload(
        #[\SensitiveParameter] array $destination,
        #[\SensitiveParameter] string $password,
        object $archive,
        $stream,
    ): void {
        $this->withConnection($destination, $password, static function (SFTP $sftp, string $directory) use ($archive, $stream): void {
            $target = $directory . "/device-{$archive->device_id}-backup-{$archive->id}-{$archive->sha256}.zip";
            if ($sftp->is_file($target)) {
                // A previous upload may have completed before its queue update committed.
                if ($sftp->filesize($target) !== (int) $archive->archive_bytes) {
                    throw new BackupFailure('An off-site file already exists with a different size.');
                }
                $hash = hash_init('sha256');
                $sftp->get($target, static fn(string $chunk) => hash_update($hash, $chunk));
                if (!hash_equals($archive->sha256, hash_final($hash))) {
                    throw new BackupFailure('An off-site file already exists with different content.');
                }
                return;
            }

            $partial = $target . '.' . bin2hex(random_bytes(12)) . '.partial';
            try {
                $sftp->put($partial, $stream);
                if ($sftp->filesize($partial) !== (int) $archive->archive_bytes) {
                    throw new BackupFailure('The off-site upload size did not match the ZIP archive.');
                }
                $sftp->rename($partial, $target);
            } finally {
                self::removePartial($sftp, $partial);
            }
        });
    }

    /**
     * Establish an SFTP connection and perform the specified operation.
     *
     * @param array $destination The SFTP destination details.
     * @param string $password The password for the SFTP connection.
     * @param \Closure $operation The operation to perform with the SFTP connection.
     *
     * @throws BackupFailure If the connection or operation fails.
     *
     * @since 0.0.1
     */
    private function withConnection(
        #[\SensitiveParameter] array $destination,
        #[\SensitiveParameter] string $password,
        \Closure $operation,
    ): void {
        $sftp = new SFTP(SshConnection::host($destination['host']), $destination['port'], 15);
        try {
            SshConnection::login($sftp, $destination['fingerprint'], $destination['username'], $password);
            $directory = rtrim($destination['directory'], '/');
            if (!$sftp->is_dir($directory === '' ? '/' : $directory)) {
                throw new BackupFailure('The SFTP destination directory is unavailable.');
            }
            $operation($sftp, $directory);
        } catch (SshException) {
            throw new BackupFailure('SFTP could not complete the operation. Check the server, directory and permissions.');
        } finally {
            $sftp->disconnect();
        }
    }

    /**
     * Remove a partial file from the SFTP server.
     *
     * @param SFTP $sftp The SFTP connection.
     * @param string $path The path to the partial file.
     *
     * @since 0.0.1
     */
    private static function removePartial(SFTP $sftp, string $path): void {
        try {
            if ($sftp->is_file($path)) {
                $sftp->delete($path, false);
            }
        } catch (SshException) {
            // Cleanup is best effort if the remote connection failed mid-transfer.
        }
    }
}
