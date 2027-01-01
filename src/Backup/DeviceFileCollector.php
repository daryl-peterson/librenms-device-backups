<?php

namespace DRP\DeviceBackups\Backup;

use DOMDocument;
use phpseclib4\Net\SSH2;

/**
 * Collect configuration files from network devices.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class DeviceFileCollector {
    /**
     * Capture the configuration file from the device.
     *
     * @param SSH2 $ssh
     * @param string $profile
     * @param string $path
     * @throws BackupFailure
     *
     * @since 0.0.1
     */
    public static function capture(SSH2 $ssh, string $profile, string $path): void {
        $command = 'cat ' . Target::CONFIG_FILES[$profile];
        if ($profile === 'airfiber') {
            $prompt = '/^AF[\w.-]+#\h*\z/im';
            $ssh->setTimeout(15);
            $ssh->openShell();
            SshCapture::readPrompt($ssh, $prompt);
            $text = SshCapture::shellOutput($ssh, $command, $prompt) . "\n";
            if (file_put_contents($path, $text, LOCK_EX) !== strlen($text)) {
                throw new BackupFailure('Could not stage the airFiber configuration.');
            }
        } else {
            SshCapture::export($ssh, $command, $path, SshCapture::CONFIG_LIMIT);
            $text = file_get_contents($path);
        }

        if (!is_string($text)) {
            throw new BackupFailure('The device did not return a readable configuration file.');
        }
        if (in_array($profile, ['pfsense', 'opnsense'], true)) {
            self::validateFirewall($text, $profile);
            return;
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text) || preg_match(SshCapture::CLI_ERRORS, $text)) {
            throw new BackupFailure('The device did not return a readable configuration file.');
        }

        $valid = $profile === 'edgeos'
            ? preg_match('/^(?:system|interfaces)\h*\{\h*\r?$/m', $text) && preg_match('/^\}\h*\r?$/m', $text)
            : preg_match_all('/^(?:system|netconf|wireless|radio|bridge|users|aaa|httpd|ssh)\.[\w.-]+=.*$/m', $text) >= 2;
        if (!$valid) {
            throw new BackupFailure('The device configuration file was empty or did not have the expected format.');
        }
    }

    /**
     * Validate the firewall configuration XML.
     *
     * @param string $text The XML configuration text.
     *
     * @throws BackupFailure If the XML is invalid or incomplete.
     *
     * @since 0.0.1
     */
    private static function validateFirewall(#[\SensitiveParameter] string $text, string $profile): void {
        $name = $profile === 'opnsense' ? 'OPNsense' : 'pfSense';
        if (!class_exists(DOMDocument::class)) {
            throw new BackupFailure('The PHP DOM extension is required to verify firewall configuration backups.');
        }
        $xml = new DOMDocument();
        $flags = LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING;
        if (defined('LIBXML_NO_XXE')) {
            $flags |= LIBXML_NO_XXE;
        }
        if (
            trim($text) === '' || !$xml->loadXML($text, $flags)
            || $xml->doctype !== null || $xml->documentElement?->tagName !== $profile
            || $xml->documentElement->getElementsByTagName('system')->length === 0
        ) {
            throw new BackupFailure("The device did not return a complete $name configuration XML file.");
        }
    }
}
