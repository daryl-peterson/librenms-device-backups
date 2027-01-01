<?php

namespace DRP\DeviceBackups\Backup;

use FilesystemIterator;
use Phar;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Handle Netonix native backup archives.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class NetonixArchive {

    /**
     * Validate a native archive and hash its files independently of tar headers and ordering.
     *
     * @param string $path The path to the Netonix native backup archive.
     *
     * @return string The fingerprint of the archive.
     *
     * @throws BackupFailure If the archive is invalid or cannot be read.
     *
     * @since 0.0.1
     */
    public static function fingerprint(string $path): string {
        $path = realpath($path);
        $bytes = $path === false ? false : file_get_contents($path, length: SshCapture::CONFIG_LIMIT + 1);
        if ($bytes === false || strlen($bytes) > SshCapture::CONFIG_LIMIT) {
            throw new BackupFailure('Could not read a Netonix native backup within the size limit.');
        }
        $tar = str_starts_with($bytes, "\x1f\x8b") ? @gzdecode($bytes, SshCapture::CONFIG_LIMIT) : $bytes;
        if ($tar === false || !str_ends_with($tar, str_repeat("\0", 1024))) {
            throw new BackupFailure('The Netonix native backup is incomplete or invalid.');
        }
        unset($tar, $bytes);

        try {
            $archive = new PharData($path, FilesystemIterator::SKIP_DOTS, null, Phar::TAR);
            $config = $archive['www/config.json'] ?? $archive['config.json'] ?? null;
            if (!$archive->isFileFormat(Phar::TAR) || $config === null || !$config->isFile() || $config->isLink()) {
                throw new BackupFailure('The Netonix native backup is missing config.json.');
            }
            $json = $config->getContent();
            if (!preg_match('/\A\s*\{\s*"/', $json) || !json_validate($json)) {
                throw new BackupFailure('The Netonix native backup contains invalid configuration JSON.');
            }

            $prefix = strlen('phar://' . $path . '/');
            $files = [];
            foreach (new RecursiveIteratorIterator($archive) as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    throw new BackupFailure('The Netonix native backup contains an unsupported archive member.');
                }
                $files[substr($file->getPathname(), $prefix)] = hash('sha256', $file->getContent(), true);
            }
        } catch (BackupFailure $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new BackupFailure('Could not validate the Netonix native backup.', previous: $e);
        }

        ksort($files, SORT_STRING);
        $hash = hash_init('sha256');
        foreach ($files as $name => $digest) {
            hash_update($hash, pack('N', strlen($name)) . $name . $digest);
        }
        return hash_final($hash, true);
    }
}
