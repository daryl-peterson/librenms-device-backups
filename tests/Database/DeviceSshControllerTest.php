<?php

namespace DRP\DeviceBackups\Tests\Database;

use DRP\DeviceBackups\Backup\DeviceSshStatus;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Controllers\DeviceSshController;
use DRP\DeviceBackups\Tests\Support\PluginTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;

final class DeviceSshControllerTest extends PluginTestCase {
    public function testWebProfilesKeepCredentialsSeparateAndRejectForeignPaths(): void {
        $this->enableLayoutRendering();
        $device = $this->device(['os' => 'pmp', 'hardware' => 'PMP 450i', 'hostname' => 'radio.example.test']);
        $controller = new DeviceSshController();
        $data = ['profile' => 'pmp450', 'web_user' => 'backup', 'web_port' => '443',
            'export_path' => '/001122334455.cfg', 'web_password' => 'fixture-password'];
        $controller->update($this->request('/', 'POST', $data), $device);
        self::assertSame('fixture-password', Target::get($device)['web_password']);
        $html = $controller->edit($device)->render();
        self::assertStringContainsString('Test Saved Web Export', $html);
        self::assertStringNotContainsString('fixture-password', $html);
        $controller->update($this->request('/', 'POST', ['export_path' => '//other.example.test/other.cfg'] + $data), $device);
        self::assertSame($data['export_path'], Target::get($device)['export_path']);
        unset($data['web_password']);
        $controller->update($this->request('/', 'POST', ['http_digest' => 1] + $data), $device);
        self::assertFalse(Target::get($device)['http_digest']);
        self::assertArrayNotHasKey('web_password', $this->session->getOldInput());
    }

    #[TestWith(['epmp'])]
    #[TestWith(['routeros'])]
    #[TestWith(['netonix'])]
    public function testEnrollsConfigurationExportProfilesWithoutAnEnablePasswordOrCliHostname(string $profile): void {
        $device = $this->device(['os' => $profile, 'hostname' => "$profile.example.test"]);
        $controller = new DeviceSshController();
        $view = $controller->edit($device);
        self::assertSame($profile, $view->getData()['profile']);
        self::assertContains($profile, $view->getData()['exportProfiles']);

        $controller->update($this->request('/', 'POST', [
            'profile' => $profile, 'ssh_user' => 'backup', 'ssh_port' => '22',
            'fingerprint' => $this->enrollment()['fingerprint'], 'ssh_password' => 'test-password',
        ]), $device);
        self::assertSame('Device SSH settings saved.', $this->session->get('success'));
        $settings = Target::get($device);
        self::assertSame($profile, $settings['profile']);
        self::assertSame('', $settings['prompt_name']);
        self::assertNull($settings['enable']);
    }

    public function testIndexAndEditReportEnrollmentWithoutExposingPasswords(): void {
        $device = $this->device(['hostname' => 'branch.example.test']);
        $this->device(['hostname' => 'other.example.test']);
        $controller = new DeviceSshController();

        $form = $controller->edit($device)->getData();
        self::assertFalse($form['enrolled']);
        self::assertSame('edgeos', $form['profile']);

        $device->setAttrib(Target::ATTRIBUTE, 'unreadable ciphertext');
        self::assertTrue($controller->edit($device)->getData()['unreadable']);
        self::assertTrue(Target::save($device, $this->enrollment()));

        $index = $controller->index($this->request('/?search=branch'))->getData();
        self::assertSame([$device->getKey()], $index['devices']->getCollection()->modelKeys());

        $form = $controller->edit($device)->getData();
        self::assertTrue($form['enrolled']);
        self::assertTrue($form['hasPassword']);
        self::assertArrayNotHasKey('password', $form);
    }

    public function testUpdatingAndRemovingEnrollmentPreservesBlankPasswordAndClearsStatus(): void {
        $device = $this->device(['os' => 'ios']);
        $controller = new DeviceSshController();
        $data = [
            'profile' => 'ios',
            'ssh_user' => 'backup',
            'ssh_port' => '2222',
            'fingerprint' => $this->enrollment()['fingerprint'],
            'ssh_password' => 'saved password',
            'prompt_name' => 'router',
            'enable_password' => 'saved enable password',
        ];

        $response = $controller->update($this->request('/', 'POST', $data), $device);
        self::assertStringEndsWith('/ssh/' . $device->getKey(), $response->getTargetUrl());
        self::assertSame('saved password', Target::get($device)['password']);
        self::assertStringNotContainsString('saved password', $device->getAttrib(Target::ATTRIBUTE));

        $data['ssh_password'] = null;
        $data['clear_enable'] = true;
        $controller->update($this->request('/', 'POST', $data), $device);
        self::assertSame('saved password', Target::get($device)['password']);
        self::assertNull(Target::get($device)['enable']);

        $device->setAttrib(DeviceSshStatus::ATTRIBUTE, '{}');
        $controller->remove($device);
        self::assertNull(Target::revision($device));
        self::assertFalse($device->hasAttrib(DeviceSshStatus::ATTRIBUTE));
    }

    public function testSavesAndReloadsServerBackupPathsForTheDevice(): void {
        $device = $this->device();
        $controller = new DeviceSshController();
        self::assertTrue(Target::save($device, $this->enrollment()));
        $data = [
            'profile' => 'server',
            'ssh_user' => 'backup',
            'ssh_port' => 22,
            'fingerprint' => $this->enrollment()['fingerprint'],
            'server_paths' => '/srv/configuration',
            'dns_paths' => "/etc/bind/\r\n/var/cache/bind\r\n/etc/bind",
            'dhcp_paths' => null,
        ];
        $controller->update($this->request('/', 'POST', $data), $device);
        $expected = ['server' => ['/srv/configuration'], 'dns' => ['/etc/bind', '/var/cache/bind']];

        self::assertSame($expected, Target::get($device)['server_paths']);
        self::assertSame($expected, $controller->edit($device)->getData()['serverPaths']);
        self::assertSame($this->enrollment()['password'], Target::get($device)['password']);
        self::assertSame(['server.tar.gz', 'dns.tar.gz'], array_keys(Target::captures(Target::get($device))));

        $controller->update($this->request('/', 'POST', array_replace($data, ['dns_paths' => '/etc/../relative'])), $device);
        self::assertTrue($this->session->get('errors')->has('dns_paths'));
        self::assertSame($expected, Target::get($device)['server_paths']);

        $controller->update($this->request('/', 'POST', array_replace($data, ['server_paths' => null, 'dns_paths' => null])), $device);
        self::assertTrue($this->session->get('errors')->has('server_paths'));
        self::assertSame($expected, Target::get($device)['server_paths']);
    }

    public function testInvalidInputDoesNotFlashSecretsOrChangeEnrollment(): void {
        $device = $this->device();
        $controller = new DeviceSshController();
        $controller->update($this->request('/', 'POST', [
            'profile' => 'edgeos', 'ssh_port' => '0', 'ssh_password' => 'discard this',
        ]), $device);

        self::assertTrue($this->session->get('errors')->has('ssh_port'));
        self::assertArrayNotHasKey('ssh_password', $this->session->get('_old_input'));
        self::assertNull(Target::revision($device));
    }

    public function testChecksRejectMissingAndInvalidSettingsWithoutDialingADevice(): void {
        $device = $this->device(['hostname' => 'invalid/hostname']);
        $controller = new DeviceSshController();

        $response = $controller->check($this->request('/', 'POST', [
            'from' => 'status', 'search' => ' test ', 'page' => 2,
        ]), $device);
        self::assertStringContainsString('search=test&page=2', $response->getTargetUrl());
        self::assertStringContainsString('Save valid', $this->session->get('error'));

        self::assertTrue(Target::save($device, $this->enrollment(['port' => 0])));
        $controller->check($this->request('/', 'POST'), $device);
        self::assertSame('invalid_settings', DeviceSshStatus::get($device)['status']);
        self::assertStringContainsString('Check the saved SSH', $this->session->get('error'));

        self::assertTrue(Target::save($device, $this->enrollment()));
        $controller->check($this->request('/', 'POST'), $device);
        self::assertSame('connection_failed', DeviceSshStatus::get($device)['status']);
    }

    public function testFingerprintRejectsAnInvalidPortAndHost(): void {
        $device = $this->device(['hostname' => 'invalid/hostname']);
        $controller = new DeviceSshController();

        $response = $controller->fingerprint($this->request('/', 'POST', ['port' => '65536']), $device);
        self::assertSame(422, $response->getStatusCode());

        $response = $controller->fingerprint($this->request('/', 'POST', ['port' => '22']), $device);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Could not read the host key', $response->getContent());

        $response = $controller->fingerprint($this->request('/', 'POST', ['port' => '22', 'diagnose' => '1']), $device);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('The SSH host must be a hostname or IP address.', $response->getContent());
    }

    public function testHostKeyFailuresAreLoggedOnlyWhenDebugIsEnabled(): void {
        $device = $this->device(['hostname' => 'invalid/hostname']);
        $data = ['port' => '2222', 'ssh_password' => 'fixture-password', 'ssh_user' => 'fixture-user'];
        (new DeviceSshController())->fingerprint($this->request('/', 'POST', $data), $device);
        self::assertSame('', \DRP\DeviceBackups\Backup\BackupDebugLog::read());

        self::assertTrue((new \DRP\DeviceBackups\PluginSettings())->saveDebugLogging(true));
        $controller = new DeviceSshController();
        $controller->fingerprint($this->request('/', 'POST', $data), $device);
        $controller->fingerprint($this->request('/', 'POST', $data + ['diagnose' => '1']), $device);
        $log = \DRP\DeviceBackups\Backup\BackupDebugLog::read();
        $entries = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($log)));
        self::assertSame(['ssh_host_key_read', 'ssh_host_key_retry'], array_column($entries, 'operation'));
        foreach ($entries as $entry) {
            self::assertSame($device->getKey(), $entry['device_id']);
            self::assertSame(2222, $entry['port']);
            self::assertSame('failed', $entry['status']);
            self::assertSame('The SSH host must be a hostname or IP address.', $entry['steps'][1]['reason']);
        }
        self::assertStringNotContainsString('fixture-password', $log);
        self::assertStringNotContainsString('fixture-user', $log);
    }

    public function testDatabaseErrorLeavesExistingEnrollmentUnchanged(): void {
        $device = $this->device();
        $controller = new DeviceSshController();
        // Writes fail while reads of the current enrollment remain available.
        DB::connection('inventory')->statement(<<<'SQL'
            CREATE TRIGGER reject_enrollment BEFORE INSERT ON device_attribs
            BEGIN SELECT RAISE(ABORT, 'test enrollment write failure'); END
            SQL);

        $controller->update($this->request('/', 'POST', [
            'profile' => 'edgeos', 'ssh_user' => 'backup', 'ssh_port' => '22',
            'fingerprint' => $this->enrollment()['fingerprint'], 'ssh_password' => 'test',
        ]), $device);
        self::assertSame('Could not save the device SSH settings.', $this->session->get('error'));

        Schema::connection('inventory')->drop('device_attribs');
        $controller->remove($device);
        self::assertSame('Could not remove the device SSH settings.', $this->session->get('error'));
    }
}
