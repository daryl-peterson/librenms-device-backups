<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Net\SSH2;
use Throwable;

final class NetonixCollector {
    private const CLI_PROMPT = '~^[\w.()@/: -]+#\h*\z~m';
    private const SHELL_PROMPT = '~^[\w.-]+@[^:\r\n]+:/[^#\r\n]*#\h*\z~m';
    private const REMOTE_ARCHIVE = '/tmp/wispswitch_config.tar';
    private const READY = '__NETONIX_NCFG_READY__';
    private const BASE64 = '__NETONIX_NCFG_BASE64__';
    private const END = '__NETONIX_NCFG_END__';

    public static function capture(SSH2 $ssh, string $path): void {
        $ssh->setTimeout(15);
        $ssh->setWindowColumns(160);
        $ssh->openShell();
        SshCapture::readPrompt($ssh, self::CLI_PROMPT);

        $ssh->write("cmdline\n");
        $shell = SshCapture::readPrompt($ssh, self::CLI_PROMPT);
        if (!preg_match(self::SHELL_PROMPT, $shell)) {
            throw new BackupFailure('The Netonix SSH account could not enter the command shell.');
        }

        $ready = SshCapture::shellOutput($ssh, 'umask 077; config_backup >/dev/null && echo ' . self::READY, self::SHELL_PROMPT);
        if ($ready !== self::READY) {
            throw new BackupFailure('Netonix could not generate a native configuration backup.');
        }

        // Text encoding preserves the native bytes across the interactive SSH terminal.
        $base64 = SshCapture::shellOutput($ssh, 'command -v base64 >/dev/null && echo ' . self::BASE64, self::SHELL_PROMPT) === self::BASE64;
        $encoder = $base64 ? 'base64' : 'od -An -v -tx1';
        $output = SshCapture::shellOutput($ssh, "$encoder " . self::REMOTE_ARCHIVE . ' && echo ' . self::END, self::SHELL_PROMPT);
        $end = "\n" . self::END;
        if (!str_ends_with($output, $end)) {
            throw new BackupFailure('The Netonix native backup transfer did not complete.');
        }
        $encoded = preg_replace('/\s+/', '', substr($output, 0, -strlen($end)));
        $archive = $base64
            ? base64_decode($encoded, true)
            : (ctype_xdigit($encoded) && strlen($encoded) % 2 === 0 ? hex2bin($encoded) : false);
        if ($archive === false || $archive === '') {
            throw new BackupFailure('The switch returned an invalid Netonix native backup.');
        }

        try {
            if (file_put_contents($path, $archive, LOCK_EX) !== strlen($archive)) {
                throw new BackupFailure('Could not stage the Netonix native backup.');
            }
            NetonixArchive::fingerprint($path);
        } catch (Throwable $e) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $e;
        }
    }
}
