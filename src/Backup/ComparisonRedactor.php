<?php

namespace DRP\DeviceBackups\Backup;

use DOMDocument;
use DOMElement;

/**
 * Mask credentials in comparison output while preserving password-only changes.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class ComparisonRedactor {
    private const MASK = '[redacted]';

    /**
     * Regular expression to match CLI credentials.
     *
     * @since 0.0.1
     */
    private const CLI_CREDENTIAL = <<<'REGEX'
        ~(?<prefix>
            (?<![\w.-])
            (?:
                (?:[\w.-]+[-_.])?
                (?:password|passwd|passphrase|secret|psk|pre[-_]?shared[-_]?key|shared[-_]?key|
                   authentication-key|auth-key|privacy-key|priv-key|encryption-key|key-string|community)
                (?:[-_.](?:hash|encoded|encrypted))?
                | (?:aaa-server|radius-server|tacacs-server|server-private)\b[^\n]*?\h+key
                | snmp-server\h+user\b[^\n]*?\h+(?:auth|priv)
            )
            (?:\h*[=:]\h*|\h+)
        )(?<value>\S[\s\S]*)~ix
        REGEX;

    private readonly string $key;
    private readonly string $prefix;

    /**
     * ComparisonRedactor constructor.
     *
     * @since 0.0.1
     */
    public function __construct() {
        $this->key = random_bytes(32);
        $this->prefix = '__credential_' . bin2hex(random_bytes(12)) . '_';
    }

    /**
     * Prepare the text for comparison by redacting sensitive information.
     *
     * @param string $text The text to prepare.
     * @param string $profile The profile of the device.
     *
     * @return string The redacted text.
     *
     * @since 0.0.1
     */
    public function prepare(#[\SensitiveParameter] string $text, string $profile): string {
        if (in_array($profile, ['pfsense', 'opnsense'], true)) {
            return $this->xml($text);
        }

        $text = preg_replace_callback(
            '~-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----[\s\S]*?(?:-----END [A-Z0-9 ]*PRIVATE KEY-----|\z)~',
            fn(array $match): string => $this->token($match[0]),
            $text,
        );
        if ($text === null) {
            throw new BackupFailure('Could not redact credentials for comparison.');
        }

        $lines = explode("\n", $text);
        $output = [];
        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $line = $lines[$i];
            while ($i + 1 < $count && (strlen($lines[$i]) - strlen(rtrim($lines[$i], '\\'))) % 2 === 1) {
                $line .= "\n" . $lines[++$i];
            }
            $line = preg_replace_callback(
                self::CLI_CREDENTIAL,
                fn(array $match): string => $match['prefix'] . $this->token($match['value']),
                $line,
                1
            );
            $output[] = $this->maskUrlPassword($line);
        }
        return implode("\n", $output);
    }

    /**
     * Display the diff with sensitive information masked.
     *
     * @param string $diff The diff to display.
     * @return string The diff with sensitive information masked.
     *
     * @since 0.0.1
     */
    public function display(string $diff): string {
        return preg_replace('~' . $this->prefix . '[0-9a-f]{64}~', self::MASK, $diff);
    }

    /**
     * Redact sensitive information from the XML configuration.
     *
     * @param string $text The XML configuration text.
     * @return string The redacted XML configuration.
     *
     * @since 0.0.1
     */
    private function xml(#[\SensitiveParameter] string $text): string {
        if (!class_exists(DOMDocument::class)) {
            throw new BackupFailure('PHP DOM is required to redact the XML configuration.');
        }
        $xml = new DOMDocument();
        if (trim($text) === '' || !$xml->loadXML($text, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $xml->doctype !== null) {
            throw new BackupFailure('Could not safely redact the XML configuration.');
        }

        $elements = iterator_to_array($xml->getElementsByTagName('*'), false);
        foreach ($elements as $element) {
            $this->maskXmlElement($element);
        }
        $result = $xml->saveXML();
        if ($result === false) {
            throw new BackupFailure('Could not safely redact the XML configuration.');
        }
        return $result;
    }

    /**
     * Mask sensitive information in an XML element.
     *
     * @param DOMElement $element The XML element to mask.
     *
     * @since 0.0.1
     */
    private function maskXmlElement(DOMElement $element): void {
        $credential = $this->credentialName($element->localName)
            || $this->credentialName($element->getAttribute('name'))
            || $this->credentialName($element->getAttribute('key'));
        if ($credential) {
            $value = $element->textContent;
            if ($value !== '') {
                $element->textContent = $this->token($value);
            }
        }
        foreach ($element->attributes as $attribute) {
            $value = $attribute->value;
            $masked = ($this->credentialName($attribute->localName) || ($credential && $attribute->localName === 'value')) && $value !== ''
                ? $this->token($value)
                : $this->maskUrlPassword($value);
            if ($masked !== $value) {
                $attribute->textContent = $masked;
            }
        }
        foreach ($element->childNodes as $node) {
            if ($node instanceof \DOMText) {
                $value = $node->nodeValue;
                $masked = $this->maskUrlPassword($value);
                if ($masked !== $value) {
                    $node->nodeValue = $masked;
                }
            }
        }
    }

    /**
     * Determine if the given name represents a credential.
     *
     * @param string $name The name to check.
     * @return bool True if the name represents a credential, false otherwise.
     *
     * @since 0.0.1
     */
    private function credentialName(string $name): bool {
        $name = strtolower(str_replace(['-', '_', '.'], '', $name));
        return preg_match('/password|passwd|passphrase|secret|bindpw|sharedkey|privatekey|privkey|authkey|community|apikey|token|presharedkey/', $name)
            || in_array($name, ['pass', 'pwd', 'psk', 'prv', 'key', 'bcrypt', 'bcrypthash', 'sha512hash', 'md5hash'], true);
    }

    /**
     * Mask the password in a URL.
     *
     * @param string|null $value The URL to mask.
     * @return string The URL with the password masked.
     * @throws BackupFailure If the URL cannot be safely redacted.
     *
     * @since 0.0.1
     */
    private function maskUrlPassword(#[\SensitiveParameter] ?string $value): string {
        if ($value === null) {
            throw new BackupFailure('Could not redact credentials for comparison.');
        }
        $masked = preg_replace_callback(
            '~(?<prefix>\b[a-z][a-z0-9.+-]*://[^\s:/@<>"\x27]+:)(?<value>[^@\s/<>"\x27]+)(?=@)~i',
            fn(array $match): string => $match['prefix'] . $this->token($match['value']),
            $value,
        );
        if ($masked === null) {
            throw new BackupFailure('Could not redact credentials for comparison.');
        }
        return $masked;
    }

    /**
     * Generate a token for the given sensitive value.
     *
     * @param string $value The sensitive value to tokenize.
     * @return string The token representing the sensitive value.
     *
     * @since 0.0.1
     */
    private function token(#[\SensitiveParameter] string $value): string {
        return $this->prefix . hash_hmac('sha256', $value, $this->key) . str_repeat("\n", substr_count($value, "\n"));
    }
}
