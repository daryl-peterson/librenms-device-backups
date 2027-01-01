<?php

namespace DRP\DeviceBackups\Tests\Unit;

use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Tests\Support\DeviceFixture;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class TargetTest extends TestCase {
    public function testSplitsCombinedProfilesAndPreservesLegacyTarFlags(): void {
        $previousApp = Log::getFacadeApplication();
        $app = new Container();
        $app->instance('log', new NullLogger());
        Log::clearResolvedInstance('log');
        Log::setFacadeApplication($app);
        try {
            $captures = Target::captures(['profile' => 'dhcp-dns-old', 'server_paths' => ['dns' => ['/etc/bind']]]);
        } finally {
            Log::clearResolvedInstance('log');
            Log::setFacadeApplication($previousApp);
        }

        self::assertSame([
            'dns.tar.gz' => ['profile' => 'dns', 'paths' => ['/etc/bind'], 'legacy_tar' => true],
            'dhcp.tar.gz' => ['profile' => 'dhcp', 'paths' => [], 'legacy_tar' => true],
        ], $captures);
    }

    #[DataProvider('detectedDevices')]
    public function testSuggestsTheAppropriateBackupProfile(DeviceFixture $device, ?string $expected): void {
        self::assertSame($expected, Target::profile($device));
    }

    public static function detectedDevices(): array {
        return [
            'ePMP' => [new DeviceFixture(['os' => 'epmp']), 'epmp'],
            '450i' => [new DeviceFixture(['os' => 'pmp', 'hardware' => 'PMP 450i']), 'pmp450'],
            'Legacy Canopy' => [new DeviceFixture(['os' => 'pmp']), null],
            'LTU' => [new DeviceFixture(['os' => 'airos-af-ltu']), 'ltu'],
            'cnWave' => [new DeviceFixture(['os' => 'cnwave60']), 'cnwave'],
            'OPNsense' => [new DeviceFixture(['os' => 'opnsense']), 'opnsense'],
            'Cisco IOS XE' => [new DeviceFixture(['os' => 'iosxe']), 'ios'],
            'Dell PowerConnect' => [new DeviceFixture(['os' => 'powerconnect']), 'dell'],
            'EdgeRouter' => [new DeviceFixture(['os' => 'edgeos']), 'edgeos'],
            'pfSense' => [new DeviceFixture(['os' => 'pfsense']), 'pfsense'],
            'MikroTik RouterOS' => [new DeviceFixture(['os' => 'routeros']), 'routeros'],
            'Netonix WISP Switch' => [new DeviceFixture(['os' => 'netonix']), 'netonix'],
            'MikroTik SwOS' => [new DeviceFixture(['os' => 'swos']), 'swos'],
            'EdgeSwitch' => [new DeviceFixture(['os' => 'edgeswitch', 'hardware' => 'ES-24-250W']), 'edgeswitch'],
            'airOS' => [new DeviceFixture(['os' => 'airos']), 'airos'],
            'classic airFiber' => [new DeviceFixture(['os' => 'airos-af']), 'airfiber'],
            'airFiber 60' => [new DeviceFixture(['os' => 'airos-af60']), 'airfiber60'],
            'UniFi reported as EdgeSwitch' => [new DeviceFixture(['os' => 'edgeswitch', 'sysDescr' => 'USW-48']), null],
            'Linux needs an explicit server profile' => [new DeviceFixture(['os' => 'linux']), null],
        ];
    }

    #[DataProvider('archiveProfiles')]
    public function testSelectsArchiveMemberAndCliHostnameRequirement(string $profile, string $member, bool $needsHostname): void {
        self::assertContains($profile, Target::profiles());
        self::assertSame($member, Target::archiveMember($profile));
        self::assertSame($needsHostname, Target::needsCliHostname($profile));
    }

    public static function archiveProfiles(): array {
        return [
            ['ios', 'running-config.txt', true],
            ['edgeswitch', 'running-config.txt', false],
            ['edgeos', 'config.boot', false],
            ['pfsense', 'config.xml', false],
            ['routeros', 'routeros.rsc', false],
            ['netonix', 'netonix.NCFG', false],
            ['airos', 'system.cfg', false],
            ['airfiber', 'system.cfg', false],
            ['dhcp', 'configuration-and-state.tar.gz', false],
        ];
    }

    public function testDerivesPromptNameAndHonorsAnOverride(): void {
        $device = new DeviceFixture(['hostname' => 'inventory.example.test', 'sysName' => 'detected.example.test']);

        self::assertSame('detected', Target::promptName($device, []));
        self::assertSame('custom', Target::promptName($device, ['prompt_name' => 'custom']));
        $device->sysName = null;
        self::assertSame('inventory', Target::promptName($device, []));
    }
}
