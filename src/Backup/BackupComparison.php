<?php

namespace DRP\DeviceBackups\Backup;

use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

final class BackupComparison {
    private const MAX_CONFIG_BYTES = 1024 * 1024;
    private const MAX_ARCHIVE_BYTES = 2 * self::MAX_CONFIG_BYTES;

    public static function supports(?object $latest, ?object $previous): bool {
        $profile = $latest->profile ?? null;

        return $profile !== null && $profile === ($previous->profile ?? null)
            && (in_array($profile, Target::SWITCHES, true)
                || isset(Target::CONFIG_FILES[$profile])
                || in_array($profile, ['routeros', Web600Collector::PROFILE], true));
    }

    public static function compare(
        BackupStore $store,
        object $previous,
        object $latest,
        #[\SensitiveParameter] string $password,
    ): string {
        $redactor = new ComparisonRedactor();
        [$previousText, $latestText] = self::readPair($store, $previous, $latest, $password, $redactor);
        if ($previousText === $latestText) {
            return '';
        }

        $before = self::stageConfig($previousText);
        try {
            $after = self::stageConfig($latestText);
            try {
                $process = new Process([
                    'diff', '-u', '--label', 'From', '--label', 'To', '--',
                    stream_get_meta_data($before)['uri'], stream_get_meta_data($after)['uri'],
                ]);
                $process->setTimeout(5);
                try {
                    $exit = $process->run();
                } catch (RuntimeException) {
                    throw new BackupFailure('Could not run the configuration comparison.');
                }
                if (!in_array($exit, [0, 1], true)) {
                    throw new BackupFailure('Could not run the configuration comparison.');
                }

                return $redactor->display($process->getOutput());
            } finally {
                fclose($after);
            }
        } finally {
            fclose($before);
        }
    }

    public static function hasChanges(
        BackupStore $store,
        object $previous,
        object $latest,
        #[\SensitiveParameter] string $password,
    ): bool {
        [$previousText, $latestText] = self::readPair($store, $previous, $latest, $password, new ComparisonRedactor());

        return $previousText !== $latestText;
    }

    private static function readPair(
        BackupStore $store,
        object $previous,
        object $latest,
        #[\SensitiveParameter] string $password,
        ComparisonRedactor $redactor,
    ): array {
        if (!self::supports($latest, $previous)) {
            throw new BackupFailure('Comparison requires two text configuration backups from the same profile.');
        }

        Archives::verifyAvailable();
        $member = Target::archiveMember($latest->profile);

        return [
            $redactor->prepare(self::readConfig($store, $previous, $member, $password), $latest->profile),
            $redactor->prepare(self::readConfig($store, $latest, $member, $password), $latest->profile),
        ];
    }

    /** Align removed and added lines within each contiguous change in a unified diff. */
    public static function sideBySide(string $diff): array {
        $hunks = [];
        $old = $new = [];
        $previous = $latest = 0;
        $rows = [];
        $lines = explode("\n", $diff, 3002);
        $truncated = count($lines) === 3002;
        array_pop($lines);

        $flush = static function () use (&$rows, &$old, &$new): void {
            for ($i = 0; $i < max(count($old), count($new)); $i++) {
                $rows[] = ['old' => $old[$i] ?? null, 'new' => $new[$i] ?? null, 'changed' => true];
            }
            $old = $new = [];
        };

        foreach ($lines as $line) {
            if (preg_match('/^@@ -(\d+)(?:,\d+)? \+(\d+)(?:,\d+)? @@/', $line, $match)) {
                $flush();
                if ($rows !== []) {
                    $hunks[] = $rows;
                    $rows = [];
                }
                $previous = (int) $match[1];
                $latest = (int) $match[2];
                continue;
            }
            if ($previous === 0 && $latest === 0) {
                continue;
            }
            $text = substr($line, 1);
            switch ($line[0] ?? '') {
                case '-':
                    $old[] = ['number' => $previous++, 'text' => $text];
                    break;
                case '+':
                    $new[] = ['number' => $latest++, 'text' => $text];
                    break;
                case ' ':
                    $flush();
                    $rows[] = [
                        'old' => ['number' => $previous++, 'text' => $text],
                        'new' => ['number' => $latest++, 'text' => $text],
                        'changed' => false,
                    ];
                    break;
            }
        }
        $flush();
        if ($rows !== []) {
            $hunks[] = $rows;
        }
        return ['hunks' => $hunks, 'truncated' => $truncated];
    }

    private static function readConfig(
        BackupStore $store,
        object $result,
        string $member,
        #[\SensitiveParameter] string $password,
    ): string {
        if ($result->archive_bytes > self::MAX_ARCHIVE_BYTES) {
            throw new BackupFailure('This backup is too large to compare in the browser.');
        }

        $archive = tmpfile();
        if ($archive === false) {
            throw new BackupFailure('Could not prepare the backup for comparison.');
        }
        try {
            $store->copyVerifiedArchive($result, $archive);
            $zip = new ZipArchive();
            if (!fflush($archive) || $zip->open(stream_get_meta_data($archive)['uri'], ZipArchive::RDONLY) !== true) {
                throw new BackupFailure('Could not open the backup archive.');
            }
            try {
                $entry = $zip->statName($member);
                if ($zip->numFiles !== 1 || ($entry['encryption_method'] ?? null) !== ZipArchive::EM_AES_256) {
                    throw new BackupFailure('The backup archive does not contain the expected encrypted configuration.');
                }
                if ($entry['size'] > self::MAX_CONFIG_BYTES) {
                    throw new BackupFailure('This configuration is too large to compare in the browser.');
                }
                $zip->setPassword($password);
                $text = $zip->getFromName($member, self::MAX_CONFIG_BYTES + 1);
                if ($text === false || strlen($text) !== $entry['size']) {
                    throw new BackupFailure('Could not decrypt the configuration with the current backup password.');
                }
            } finally {
                $zip->close();
            }
        } finally {
            fclose($archive);
        }

        if (str_contains($text, "\0") || !mb_check_encoding($text, 'UTF-8')) {
            throw new BackupFailure('The configuration is not UTF-8 text.');
        }

        return self::normalize($text, $result->profile);
    }

    /** Apply the same noise filters before fingerprinting and before rendering a diff. */
    public static function normalize(#[\SensitiveParameter] string $text, string $profile): string {
        $text = str_replace("\r\n", "\n", $text);
        if ($profile === 'timos') {
            $text = self::stripTimosFooter($text);
        }

        return preg_replace('/^(?:(?i:\h*(?:no\h+)?ntp\h+clock-period)(?=\h|\n|\z)|# Built on|# Generated )[^\n]*(?:\n|\z)/m', '', $text);
    }

    /** Recheck captures saved with the old fingerprint rules before storing a duplicate. */
    public static function matchesSwitchCapture(
        BackupStore $store, object $previous, string $fingerprint, #[\SensitiveParameter] string $password
    ): bool {
        $member = Target::archiveMember($previous->profile);
        try {
            $text = self::readConfig($store, $previous, $member, $password);
            return Archives::switchFingerprint($member, $text) === $fingerprint;
        } catch (BackupFailure) {
            // Keep the fresh archive if the previous one cannot be verified or compared.
            return false;
        }
    }

    public static function stripTimosFooter(string $text): string {
        return preg_replace('/^\h*# Finished(?=\h|\r?\n|\z)[^\n]*(?:\n|\z)/m', '', $text);
    }

    /** @return resource */
    private static function stageConfig(#[\SensitiveParameter] string $text) {
        $config = tmpfile();
        if ($config === false) {
            throw new BackupFailure('Could not prepare the configuration for comparison.');
        }
        if (fwrite($config, $text) !== strlen($text) || !fflush($config)) {
            fclose($config);
            throw new BackupFailure('Could not prepare the configuration for comparison.');
        }

        return $config;
    }
}
