<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Net\SSH2;

final class SwitchCliCollector {
    public static function capture(SSH2 $ssh, string $hostname, string $profile, #[\SensitiveParameter] ?string $enable, string $path, ?BackupDebugLog $debug = null): void {
        $configuration = self::switchConfig($ssh, $hostname, $profile, $enable, $debug);
        $debug?->step('stage configuration');
        if (file_put_contents($path, $configuration, LOCK_EX) !== strlen($configuration)) {
            throw new BackupFailure('Could not stage the running configuration.');
        }
    }

    /**
     * Get running configuration of a switch.
     *
     * @param SSH2 $ssh
     * @param string $hostname
     * @param string $profile
     * @param string|null $enable
     * @param BackupDebugLog|null $debug
     * @return string
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    private static function switchConfig(SSH2 $ssh, string $hostname, string $profile, #[\SensitiveParameter] ?string $enable, ?BackupDebugLog $debug): string {
        $hostnamePattern = '(?i:' . preg_quote($hostname, '~') . ')';
        $stem = match ($profile) {
            'edgeswitch' => '\([^()\r\n]+\)\h*',
            'timos' => '\\*?[AB]:' . $hostnamePattern,
            default => $hostnamePattern,
        };
        $ssh->setWindowSize(200, 24);
        $ssh->setTimeout(15);
        $debug?->step('open CLI shell');
        $ssh->openShell();
        $debug?->step('wait for initial CLI prompt');
        $screen = SshCapture::readPrompt($ssh, "~^{$stem}[>#]\\h*\\z~m");
        if ($profile === 'edgeswitch') {
            preg_match('~^(\([^()\r\n]+\))\h*[>#]\h*\z~m', $screen, $matches);
            $stem = preg_quote($matches[1], '~') . '\h*';
        }
        $prompt = "~^$stem#\\h*\\z~m";
        if (str_ends_with(rtrim($screen), '>')) {
            $debug?->step('enter privileged CLI');
            $ssh->write("enable\n");
            $screen = SshCapture::readPrompt($ssh, "~^(?:$stem#|(?i:password:))\\h*\\z~m");
            if (preg_match('/password:\h*\z/i', $screen)) {
                $debug?->step('enable password requested');
                if ($enable === null || $enable === '') {
                    throw new BackupFailure('This device needs an enable password.');
                }

                $ssh->write($enable . "\n");
                SshCapture::readPrompt($ssh, $prompt);
            }
        }

        [$pagination, $command] = match ($profile) {
            'timos' => ['environment no more', 'admin display-config'],
            'asa' => ['terminal pager 0', 'more system:running-config'],
            default => ['terminal length 0', 'show running-config'],
        };

        $debug?->step('disable CLI pagination');
        $ssh->write($pagination . "\n");
        if (preg_match(SshCapture::CLI_ERRORS, SshCapture::readPrompt($ssh, $prompt))) {
            throw new BackupFailure('Device rejected the pagination command.');
        }
        $debug?->step('read running configuration');
        $text = SshCapture::shellOutput($ssh, $command, $prompt);
        $debug?->step('validate running configuration');

        return self::validateConfig($profile, $hostname, $text) . "\n";
    }

    /**
     * Validate the captured device configuration.
     *
     * @param string $profile
     * @param string $hostname
     * @param string $text
     * @return string
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    private static function validateConfig(string $profile, string $hostname, string $text): string {
        if (strlen($text) < ($profile === 'edgeswitch' ? 20 : 1000) || preg_match(SshCapture::CLI_ERRORS, $text)) {
            throw new BackupFailure('Configuration was too short or contained CLI errors or pagination.');
        }

        $hasInterfaces = preg_match('/^\h*interface\h+/m', $text);
        $hasHostname = preg_match('/^hostname\h+(?i:' . preg_quote($hostname, '/') . ')\h*$/m', $text);
        $complete = match ($profile) {
            'timos' => str_contains($text, '# TiMOS') && str_contains($text, '# Finished'),
            'ios' => $hasInterfaces && $hasHostname && preg_match('/^end\h*\z/m', $text),
            'nxos' => $hasInterfaces && $hasHostname,
            'asa' => $hasInterfaces && preg_match('/^: end\h*$/m', $text),
            'edgeswitch' => preg_match('/^!?\h*Current Configuration:\h*$/mi', $text)
                && preg_match('/^\h*(?:configure|vlan database|interface\h+.+)\h*$/m', $text),
            default => $hasInterfaces,
        };
        if (!$complete) {
            throw new BackupFailure('Expected configuration markers or hostname were missing.');
        }

        return $text;
    }
}
