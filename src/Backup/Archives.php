<?php

namespace DRP\DeviceBackups\Backup;

use ZipArchive;

/**
 * LibreNMS Device Backups Archives Utility.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class Archives {
    /**
     * Verify that the required ZIP capabilities are available.
     *
     * @throws BackupFailure If the required ZIP capabilities are not available.
     *
     * @since 0.0.1
     */
    public static function verifyAvailable(): void {
        if (
            !class_exists(ZipArchive::class) || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)
            || !ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256, false)
        ) {
            throw new BackupFailure('PHP ZIP with AES-256 encryption and decryption is required.');
        }
    }

    /**
     * Check if there is enough free space in the given directory.
     *
     * @param string $root The root directory to check.
     * @param int $reserve The minimum required free space in bytes.
     *
     * @throws BackupFailure If the free space is below the reserve.
     *
     * @since 0.0.1
     */
    public static function checkSpace(string $root, int $reserve): void {
        $free = disk_free_space($root);
        if ($free === false || $free < $reserve) {
            throw new BackupFailure('Backup storage reached its free-space reserve.');
        }
    }

    /**
     * Create an encrypted ZIP for a single member.
     *
     * @param string $target The target ZIP file path.
     * @param string $source The source file path.
     * @param string $member The member name inside the ZIP.
     * @param string $password The encryption password.
     * @return string The path to the created ZIP file.
     *
     * @since 0.0.1
     *
     */
    public static function zip(string $target, string $source, string $member, #[\SensitiveParameter] string $password): string {
        return self::zipFiles($target, [$member => $source], $password);
    }

    /**
     * Generate a fingerprint for a single member before ZIP encryption.
     *
     * @param string $member The member name.
     * @param string $normalized The normalized content.
     * @return string The fingerprint.
     *
     * @since 0.0.1
     */
    public static function switchFingerprint(string $member, #[\SensitiveParameter] string $normalized): string {
        return hash('sha256', pack('N', strlen($member)) . $member . hash('sha256', $normalized, true));
    }

    /**
     * Fingerprint the captured member names and contents before ZIP encryption.
     *
     * @param array $sources The sources to fingerprint.
     * @param string|null $profile The profile for normalization.
     * @return string The fingerprint.
     *
     * @since 0.0.1
     */
    public static function captureFingerprint(array $sources, ?string $profile = null): string {
        if (
            count($sources) === 1 && in_array($profile, Target::SWITCHES, true)
            && array_key_first($sources) === Target::archiveMember($profile)
        ) {
            $member = array_key_first($sources);
            $text = file_get_contents($sources[$member]);
            if ($text === false) {
                throw new BackupFailure('Could not read the capture for change detection.');
            }
            return self::switchFingerprint($member, BackupComparison::normalize($text, $profile));
        }

        ksort($sources, SORT_STRING);
        $capture = hash_init('sha256');
        foreach ($sources as $member => $path) {
            if ($member === Target::CONFIG_EXPORTS['netonix']) {
                hash_update($capture, pack('N', strlen($member)) . $member . NetonixArchive::fingerprint($path));
                continue;
            }
            // A gzip wrapper can change without changing the captured tar archive.
            $stream = str_ends_with($member, '.tar.gz') ? gzopen($path, 'rb') : fopen($path, 'rb');
            if ($stream === false) {
                throw new BackupFailure('Could not read the capture for change detection.');
            }
            try {
                $content = hash_init('sha256');
                if (hash_update_stream($content, $stream) === false || !feof($stream)) {
                    throw new BackupFailure('Could not fingerprint the backup capture.');
                }
                hash_update($capture, pack('N', strlen($member)) . $member . hash_final($content, true));
            } finally {
                fclose($stream);
            }
        }

        return hash_final($capture);
    }

    /**
     * Create an encrypted ZIP and verify every member before publishing it.
     *
     * @param string $target The target ZIP file path.
     * @param array $sources The source files to include.
     * @param string $password The encryption password.
     * @return string The path to the created ZIP file.
     *
     * @since 0.0.1
     */
    public static function zipFiles(string $target, array $sources, #[\SensitiveParameter] string $password): string {
        $partial = $target . '.partial';
        $zip = new ZipArchive();
        $sourceHashes = [];
        $opened = false;

        try {
            if ($sources === [] || $zip->open($partial, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                throw new BackupFailure('Could not open an encrypted backup archive for writing.');
            }
            $opened = true;
            foreach ($sources as $member => $source) {
                $sourceHashes[$member] = hash_file('sha256', $source);
                if (
                    $sourceHashes[$member] === false || !$zip->addFile($source, $member)
                    || !$zip->setEncryptionName($member, ZipArchive::EM_AES_256, $password)
                ) {
                    throw new BackupFailure('Could not add the capture using AES-256 encryption.');
                }
            }
            if (!$zip->close()) {
                throw new BackupFailure('Could not finalize the encrypted backup archive.');
            }
            $opened = false;

            if ($zip->open($partial, ZipArchive::RDONLY) !== true) {
                throw new BackupFailure('Could not reopen the encrypted backup archive.');
            }
            $opened = true;
            $zip->setPassword($password);
            if ($zip->numFiles !== count($sources)) {
                throw new BackupFailure('Encrypted ZIP entry verification failed.');
            }
            foreach ($sourceHashes as $member => $sourceHash) {
                $entry = $zip->statName($member);
                if (($entry['encryption_method'] ?? null) !== ZipArchive::EM_AES_256) {
                    throw new BackupFailure('Encrypted ZIP entry verification failed.');
                }
                $stream = $zip->getStream($member);
                if ($stream === false) {
                    throw new BackupFailure('Could not decrypt the archive for readback verification.');
                }
                try {
                    $hash = hash_init('sha256');
                    hash_update_stream($hash, $stream);
                    if (!hash_equals($sourceHash, hash_final($hash))) {
                        throw new BackupFailure('Encrypted ZIP readback checksum did not match the capture.');
                    }
                } finally {
                    fclose($stream);
                }
            }
            $zip->close();
            $opened = false;

            $checksum = hash_file('sha256', $partial);
            if ($checksum === false || !rename($partial, $target)) {
                throw new BackupFailure('Could not publish the encrypted archive.');
            }
            return $checksum;
        } finally {
            if ($opened) {
                $zip->close();
            }
            if (is_file($partial)) {
                unlink($partial);
            }
        }
    }
}
