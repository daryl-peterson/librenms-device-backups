<?php

namespace DRP\DeviceBackups\Tests\Unit;

use Closure;
use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\Collector;
use DRP\DeviceBackups\Tests\Support\TemporaryFilesTestCase;
use PharData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Constraint\Constraint;
use phpseclib4\Net\SSH2;
use ZipArchive;

final class CollectorTest extends TemporaryFilesTestCase {
    public function testCapturesIosConfigurationAfterEnteringEnableMode(): void {
        $configuration = "hostname ROUTER\ninterface GigabitEthernet0/1\n" . str_repeat("! example line\n", 80) . "end\n";
        $ssh = $this->shell(
            ['Router>', 'Password:', 'Router#', 'Router#', "show running-config\r\n" . $configuration . 'Router#'],
            ["enable\n", "fixture-enable\n", "terminal length 0\n", "show running-config\n"],
        );
        $path = $this->path('running-config.txt');

        Collector::capture($ssh, 'router', ['profile' => 'ios', 'enable' => 'fixture-enable'], $path);

        self::assertSame($configuration, file_get_contents($path));
    }

    public function testCapturesAsaWithADifferentlyCasedPromptHostname(): void {
        $configuration = "ASA Version 9.22(2)14\nhostname branch-asa\ninterface Ethernet1/1\n"
            . str_repeat("! example line\n", 80) . ": end\n";
        $ssh = $this->shell(
            ['Branch-ASA>', 'Password:', 'Branch-ASA#', 'Branch-ASA#', "more system:running-config\r\n" . $configuration . 'Branch-ASA#'],
            ["enable\n", "fixture-enable\n", "terminal pager 0\n", "more system:running-config\n"],
        );
        $path = $this->path('running-config.txt');

        Collector::capture($ssh, 'branch-asa', ['profile' => 'asa', 'enable' => 'fixture-enable'], $path);

        self::assertSame($configuration, file_get_contents($path));
    }

    #[DataProvider('mixedCaseSwitchPrompts')]
    public function testCapturesOtherSwitchProfilesWithMixedCasePromptHostnames(
        string $profile,
        string $prompt,
        string $pagination,
        string $command,
        string $header,
        string $footer,
    ): void {
        $configuration = $header . "interface Ethernet1/1\n" . str_repeat("! example line\n", 80) . $footer;
        $ssh = $this->shell(
            [$prompt, $prompt, "$command\r\n" . $configuration . $prompt],
            ["$pagination\n", "$command\n"],
        );
        $path = $this->path('running-config.txt');

        Collector::capture($ssh, 'branch-sw', ['profile' => $profile, 'enable' => null], $path);

        self::assertSame($configuration, file_get_contents($path));
    }

    public static function mixedCaseSwitchPrompts(): array {
        return [
            'NX-OS' => ['nxos', 'Branch-SW#', 'terminal length 0', 'show running-config', "hostname BRANCH-SW\n", ''],
            'Dell' => ['dell', 'Branch-SW#', 'terminal length 0', 'show running-config', '', ''],
            'TiMOS' => ['timos', 'A:Branch-SW#', 'environment no more', 'admin display-config', "# TiMOS\n", "# Finished\n"],
        ];
    }

    public function testDetectsEdgeSwitchPromptAndAcceptsAShortConfiguration(): void {
        $configuration = "!Current Configuration:\nconfigure\ninterface 0/1\nexit\nexit\n";
        $ssh = $this->shell(
            ['(UBNT EdgeSwitch) #', '(UBNT EdgeSwitch) #', "show running-config\n" . $configuration . '(UBNT EdgeSwitch) #'],
            ["terminal length 0\n", "show running-config\n"],
        );
        $path = $this->path('running-config.txt');

        Collector::capture($ssh, '', ['profile' => 'edgeswitch', 'enable' => null], $path);

        self::assertSame($configuration, file_get_contents($path));
    }

    public function testRejectsPaginatedOutputWithoutPublishingAConfiguration(): void {
        $ssh = $this->shell(
            ['(UBNT EdgeSwitch) #', '(UBNT EdgeSwitch) #', "!Current Configuration:\ninterface 0/1\n--More--\n(UBNT EdgeSwitch) #"],
            ["terminal length 0\n", "show running-config\n"],
        );
        $path = $this->path('running-config.txt');

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('pagination');
        try {
            Collector::capture($ssh, '', ['profile' => 'edgeswitch', 'enable' => null], $path);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testCapturesClassicAirFiberFromItsInteractivePrompt(): void {
        $configuration = "system.hostname=radio\nradio.1.status=enabled\n";
        $ssh = $this->shell(
            ['AF11FX# ', "cat /tmp/system.cfg\n" . $configuration . 'AF11FX# '],
            ["cat /tmp/system.cfg\n"],
        );
        $path = $this->path('system.cfg');

        Collector::capture($ssh, '', ['profile' => 'airfiber'], $path);

        self::assertSame($configuration, file_get_contents($path));
    }

    #[DataProvider('netonixTransfers')]
    public function testCapturesNetonixNativeArchiveByteForByte(bool $base64): void {
        $tar = new PharData($this->path('native.tar'));
        $tar->addFromString('www/config.json', '{"System_Name":"Switch","Vlans":[1,50]}');
        $tar->addFromString('etc/fixture', "binary\0data");
        $native = file_get_contents($this->path('native.tar'));
        $encoded = $base64 ? chunk_split(base64_encode($native)) : chunk_split(bin2hex($native), 32);
        $ssh = $this->netonixShell($encoded . "__NETONIX_NCFG_END__\r\n", $base64);
        $path = $this->path('netonix.NCFG');

        Collector::capture($ssh, '', ['profile' => 'netonix'], $path);

        self::assertSame($native, file_get_contents($path));
        $zipPath = $this->path('backup.zip');
        Archives::zip($zipPath, $path, 'netonix.NCFG', 'fixture-password');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($zipPath, ZipArchive::RDONLY));
        try {
            $zip->setPassword('fixture-password');
            self::assertSame($native, $zip->getFromName('netonix.NCFG'));
        } finally {
            $zip->close();
        }
    }

    public static function netonixTransfers(): array {
        return ['base64' => [true], 'legacy hex' => [false]];
    }

    public function testRejectsNetonixOutputWhenTheAccountCannotEnterTheShell(): void {
        $ssh = $this->shell(['Netonix Switch# ', "Permission denied\r\nNetonix Switch# "], ["cmdline\n"]);
        $path = $this->path('netonix.NCFG');

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('could not enter the command shell');
        try {
            Collector::capture($ssh, '', ['profile' => 'netonix'], $path);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testRejectsAnInterruptedNetonixNativeBackupTransfer(): void {
        $ssh = $this->netonixShell(base64_encode('partial') . "\r\n", true);

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('transfer did not complete');
        Collector::capture($ssh, '', ['profile' => 'netonix'], $this->path('netonix.NCFG'));
    }

    public function testRejectsAndRemovesAnInvalidNetonixNativeBackup(): void {
        $ssh = $this->netonixShell(base64_encode('not a tar') . "\r\n__NETONIX_NCFG_END__\r\n", true);
        $path = $this->path('netonix.NCFG');

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('incomplete or invalid');
        try {
            Collector::capture($ssh, '', ['profile' => 'netonix'], $path);
        } finally {
            self::assertFileDoesNotExist($path);
        }
    }

    private function netonixShell(string $transfer, bool $base64): SSH2 {
        $generate = 'umask 077; config_backup >/dev/null && echo __NETONIX_NCFG_READY__';
        $probe = 'command -v base64 >/dev/null && echo __NETONIX_NCFG_BASE64__';
        $encoder = $base64 ? 'base64' : 'od -An -v -tx1';
        $download = "$encoder /tmp/wispswitch_config.tar && echo __NETONIX_NCFG_END__";
        $prompt = 'admin@Netonix-Switch:/www# ';
        $capability = $base64 ? "__NETONIX_NCFG_BASE64__\r\n" : '';

        return $this->shell([
            'Netonix Switch# ',
            "cmdline\r\nBusyBox (ash)\r\n$prompt",
            "$generate\r\n__NETONIX_NCFG_READY__\r\n$prompt",
            "$probe\r\n$capability$prompt",
            "$download\r\n$transfer",
            $prompt,
        ], ["cmdline\n", "$generate\n", "$probe\n", "$download\n"]);
    }

    public function testEpmpCapturesJsonWithoutCommandOrPrompt(): void {
        $text = '{"device_props":{"systemConfigName":"fixture"}}';
        $ssh = $this->shell(["Cambium ePMP> ", "config show json\r\n$text\r\nePMP> "], ["config show json\n"]);
        $path = $this->path('epmp.json');
        Collector::capture($ssh, '', ['profile' => 'epmp'], $path);
        self::assertSame($text, file_get_contents($path));
    }

    public function testEpmpRejectsPartialJson(): void {
        $ssh = $this->shell(['ePMP#', "config show json\n{\n ePMP#"], ["config show json\n"]);
        $this->expectException(BackupFailure::class);
        Collector::capture($ssh, '', ['profile' => 'epmp'], $this->path('epmp.json'));
    }

    public function testUniFiCopiesTheNativeBinaryExport(): void {
        $text = str_repeat("\x01\x00\xfe", 200);
        $ssh = $this->exec(self::stringContains('/var/lib/unifi/backup/autobackup'), $text);
        $path = $this->path('network.unf');
        Collector::capture($ssh, '', ['profile' => 'unifi'], $path);
        self::assertSame($text, file_get_contents($path));
    }

    #[DataProvider('configurationFiles')]
    public function testReadsTheExpectedConfigFileWithoutChangingItsContents(
        string $profile,
        string $command,
        string $configuration,
    ): void {
        $ssh = $this->exec($command, $configuration);
        $path = $this->path('configuration');

        Collector::capture($ssh, '', ['profile' => $profile], $path);

        self::assertSame($configuration, file_get_contents($path));
    }

    public static function configurationFiles(): array {
        return [
            'OPNsense' => ['opnsense', 'cat /conf/config.xml', '<opnsense><system><hostname>gateway</hostname></system></opnsense>'],
            'LTU' => ['ltu', 'cat /tmp/system.cfg', "system.hostname=radio\nwireless.1.status=enabled\n"],
            'airFiber 60' => ['airfiber60', 'cat /tmp/system.cfg', "radio.1.mode=ap\nnetconf.1.devname=eth0\n"],
            'cnWave' => ['cnwave', 'cat /data/cfg/node_config.json', '{"envParams":{"NODE_NAME":"fixture"}}'],
            'EdgeRouter' => ['edgeos', 'cat /config/config.boot', "system {\n    host-name fixture\n}\n"],
            'pfSense' => ['pfsense', 'cat /conf/config.xml', "<?xml version=\"1.0\"?>\n<pfsense>\n<system><hostname>fixture</hostname></system>\n</pfsense>\n"],
            'airOS' => ['airos', 'cat /tmp/system.cfg', "system.hostname=radio\nnetconf.1.devname=eth0\n"],
        ];
    }

    #[DataProvider('invalidPfSenseConfigurations')]
    public function testRejectsUnexpectedPfSenseXml(string $configuration): void {
        $ssh = $this->exec('cat /conf/config.xml', $configuration);
        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('complete pfSense configuration XML');

        Collector::capture($ssh, '', ['profile' => 'pfsense'], $this->path('config.xml'));
    }

    public static function invalidPfSenseConfigurations(): array {
        return [
            'truncated' => ['<pfsense><system/>'],
            'wrong root' => ['<html><body>Login required</body></html>'],
            'empty root' => ['<pfsense/>'],
            'doctype' => ['<!DOCTYPE pfsense SYSTEM "about:invalid"><pfsense><system/></pfsense>'],
        ];
    }

    #[DataProvider('routerOsExports')]
    public function testCapturesRouterOsWithoutTreatingTheExportTimestampAsAChange(
        string $version,
        string $command,
        string $firstTimestamp,
        string $secondTimestamp,
    ): void {
        $config = "# model = CRS326\r\n/interface bridge\r\nadd name=bridge\r\n";
        $fingerprints = [];
        foreach ([$firstTimestamp, $secondTimestamp] as $attempt => $timestamp) {
            $ssh = $this->execSequence([
                [':put [/system resource get version]', "$version (stable)\r\n"],
                [$command, "# $timestamp by RouterOS $version\r\n$config"],
            ]);
            $path = $this->path("routeros-$attempt.rsc");
            Collector::capture($ssh, '', ['profile' => 'routeros'], $path);
            self::assertSame("# Exported by RouterOS $version\n" . str_replace("\r\n", "\n", $config), file_get_contents($path));
            $fingerprints[] = Archives::captureFingerprint(['routeros.rsc' => $path]);
        }
        self::assertSame($fingerprints[0], $fingerprints[1]);
    }

    public static function routerOsExports(): array {
        return [
            'RouterOS 6' => ['6.49.18', '/export hide-sensitive', 'dec/09/2026 06:00:00', 'dec/10/2026 06:00:00'],
            'RouterOS 7' => ['7.22.1', '/export', '2026-12-09 06:00:00', '2026-12-10 06:00:00'],
        ];
    }

    public function testRejectsRouterOsExportWithAMenuTimeout(): void {
        $ssh = $this->execSequence([
            [':put [/system resource get version]', "7.22.1\n"],
            ['/export', "# 2026-12-09 06:00:00 by RouterOS 7.22.1\n/interface bridge\nadd name=bridge\n"
                . '#error exporting "/ip/firewall" (timeout)' . "\n"],
        ]);

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('incomplete export');
        Collector::capture($ssh, '', ['profile' => 'routeros'], $this->path('routeros.rsc'));
    }

    public function testRejectsUnknownRouterOsVersionBeforeExporting(): void {
        $ssh = $this->exec(':put [/system resource get version]', "permission denied\n");

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('supported RouterOS version');
        Collector::capture($ssh, '', ['profile' => 'routeros'], $this->path('routeros.rsc'));
    }

    public function testRejectsUnexpectedContentEvenWhenTheRemoteCommandSucceeds(): void {
        $ssh = $this->exec('cat /tmp/system.cfg', "Login page\n");

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('expected format');

        Collector::capture($ssh, '', ['profile' => 'airos'], $this->path('system.cfg'));
    }

    public function testRejectsOutputWhenTheRemoteCommandExitsUnsuccessfully(): void {
        $ssh = $this->exec('cat /config/config.boot', "system {\n    host-name fixture\n}\n", 1);

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('Remote export failed');

        Collector::capture($ssh, '', ['profile' => 'edgeos'], $this->path('config.boot'));
    }

    public function testValidatesTheDhcpConfigurationAndLeaseFile(): void {
        $data = $this->dhcpArchive(includeLeases: true);
        $ssh = $this->exec(self::stringContains('/bin/tar'), $data);
        $path = $this->path('configuration-and-state.tar.gz');

        Collector::capture($ssh, '', ['profile' => 'dhcp'], $path);

        self::assertSame($data, file_get_contents($path));
    }

    public function testRejectsADhcpArchiveWithoutTheLeaseFile(): void {
        $ssh = $this->exec(self::stringContains('/bin/tar'), $this->dhcpArchive(includeLeases: false));

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('missing required configuration or lease files');

        Collector::capture($ssh, '', ['profile' => 'dhcp'], $this->path('configuration-and-state.tar.gz'));
    }

    public function testRejectsCorruptedGzipOutput(): void {
        $data = $this->dhcpArchive(includeLeases: true);
        $data[-8] = chr(ord($data[-8]) ^ 1);
        $ssh = $this->exec(self::stringContains('/bin/tar'), $data);

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('gzip integrity');

        Collector::capture($ssh, '', ['profile' => 'dhcp'], $this->path('configuration-and-state.tar.gz'));
    }

    public function testRejectsAnArchiveMissingACustomDnsPath(): void {
        $tarPath = $this->path('fixture.tar');
        $tar = new PharData($tarPath);
        $tar->addFromString('etc/bind/named.conf', '# fixture');
        $ssh = $this->exec(self::stringContains('etc/bind'), gzencode(file_get_contents($tarPath)));
        $settings = ['profile' => 'dns', 'paths' => ['/etc/bind', '/srv/dns/zones']];

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('missing the selected path /srv/dns/zones');

        Collector::capture($ssh, '', $settings, $this->path('dns.tar.gz'));
    }

    private function dhcpArchive(bool $includeLeases): string {
        $path = $this->path('fixture.tar');
        $tar = new PharData($path);
        $tar->addFromString('etc/dhcp/dhcpd.conf', "# fixture\n");
        if ($includeLeases) {
            $tar->addFromString('var/lib/dhcpd/dhcpd.leases', "# fixture lease data\n");
        }

        return gzencode(file_get_contents($path));
    }

    private function shell(array $output, array $commands): SSH2 {
        $ssh = $this->createMock(SSH2::class);
        $ssh->expects(self::once())->method('openShell');
        $ssh->expects(self::exactly(count($output)))->method('read')->willReturnOnConsecutiveCalls(...$output);
        $ssh->method('isTimeout')->willReturn(false);
        $commandIndex = 0;
        $ssh->expects(self::exactly(count($commands)))->method('write')
            ->willReturnCallback(static function (string $command) use ($commands, &$commandIndex): void {
                self::assertSame($commands[$commandIndex++], $command);
            });

        return $ssh;
    }

    private function exec(string|Constraint $command, string $output, int $exitStatus = 0): SSH2 {
        return $this->execSequence([[$command, $output]], $exitStatus);
    }

    private function execSequence(array $replies, int $exitStatus = 0): SSH2 {
        $ssh = $this->createMock(SSH2::class);
        $index = 0;
        $ssh->expects(self::exactly(count($replies)))->method('exec')
            ->willReturnCallback(static function (string $command, Closure $receive) use ($replies, &$index): ?string {
                [$expected, $output] = $replies[$index++];
                if ($expected instanceof Constraint) {
                    self::assertThat($command, $expected);
                } else {
                    self::assertSame($expected, $command);
                }
                $receive($output);
                return null;
            });
        $ssh->method('getExitStatus')->willReturn($exitStatus);
        $ssh->method('isTimeout')->willReturn(false);

        return $ssh;
    }
}
