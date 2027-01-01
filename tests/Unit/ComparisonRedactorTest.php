<?php

namespace DRP\DeviceBackups\Tests\Unit;

use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\ComparisonRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComparisonRedactorTest extends TestCase {
    #[DataProvider('credentials')]
    public function testHidesCredentialValuesAndKeepsTheComparisonContext(string $profile, string $original, string $visible): void {
        $redactor = new ComparisonRedactor();
        $prepared = $redactor->prepare($original, $profile);
        self::assertStringNotContainsString('hidden-fixture', $prepared);
        $display = $redactor->display($prepared);
        self::assertStringContainsString($visible, $display);
        self::assertStringContainsString('[redacted]', $display);
        self::assertStringNotContainsString('__credential_', $display);
    }

    public static function credentials(): array {
        return [
            'IOS user hash' => ['ios', 'username operator privilege 15 secret 9 hidden-fixture', 'username operator privilege 15 secret'],
            'ASA tunnel' => ['asa', ' ikev1 pre-shared-key hidden-fixture', 'ikev1 pre-shared-key'],
            'TiMOS login' => ['timos', 'password "hidden-fixture test" hash2', 'password'],
            'RouterOS continuation' => ['routeros', "/user add name=operator password=\\\n  \"hidden-fixture\"\n/interface bridge", '/interface bridge'],
            'airOS property' => ['airos', 'users.1.password=hidden-fixture', 'users.1.password='],
            'RADIUS key' => ['ios', 'radius-server host 192.0.2.10 auth-port 1812 key 7 hidden-fixture', 'radius-server host 192.0.2.10'],
            'Cisco SNMPv3' => ['nxos', 'snmp-server user monitor auth sha hidden-fixture priv aes-128 hidden-fixture', 'snmp-server user monitor'],
            'URL user info' => ['ios', 'backup url https://admin:hidden-fixture@example.test/path', 'https://admin:[redacted]@example.test/path'],
            'OPNsense API key' => ['opnsense', '<opnsense><apikey>hidden-fixture</apikey><hostname>gateway</hostname></opnsense>', '<hostname>gateway</hostname>'],
            'pfSense multi-line CDATA' => ['pfsense', "<pfsense><bcrypt-hash><![CDATA[hidden-fixture\nsecret]]></bcrypt-hash><hostname>gateway</hostname></pfsense>", '<hostname>gateway</hostname>'],
            'pfSense attributes' => ['pfsense', '<pfsense><peer password="hidden-fixture" service="test &amp; values"/></pfsense>', 'service="test &amp; values"'],
            'pfSense named setting' => ['pfsense', '<pfsense><option name="ldap-password" value="hidden-fixture"/></pfsense>', 'name="ldap-password"'],
            'pfSense private key' => ['pfsense', '<pfsense><prv>hidden-fixture</prv><cert>certificate</cert></pfsense>', '<cert>certificate</cert>'],
        ];
    }

    public function testMalformedXmlFailsClosed(): void {
        $this->expectException(BackupFailure::class);
        (new ComparisonRedactor())->prepare('<pfsense><password>hidden-fixture', 'pfsense');
    }
}
