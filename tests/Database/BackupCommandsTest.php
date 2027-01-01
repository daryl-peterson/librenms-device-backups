<?php

namespace DRP\DeviceBackups\Tests\Database;

use DRP\DeviceBackups\Backup\ManualBackupRequests;
use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\OffsiteSftp;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Console\ConfigureBackup;
use DRP\DeviceBackups\Console\ExportBackup;
use DRP\DeviceBackups\Console\ProcessManualBackups;
use DRP\DeviceBackups\Console\RunBackups;
use DRP\DeviceBackups\Console\UploadOffsiteBackups;
use DRP\DeviceBackups\Controllers\PluginController;
use DRP\DeviceBackups\PluginDb;
use DRP\DeviceBackups\PluginSettings;
use DRP\DeviceBackups\Tests\Support\MailFixture;
use DRP\DeviceBackups\Tests\Support\PluginTestCase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class BackupCommandsTest extends PluginTestCase {
    public function testCommandsRequireAReadyDatabase(): void {
        $this->plugin([]);
        $arguments = [
            ConfigureBackup::class => ['device' => '1'],
            ExportBackup::class => ['result' => '1', 'path' => $this->path('export.zip')],
            ProcessManualBackups::class => [],
            RunBackups::class => [],
        ];
        foreach ($arguments as $command => $input) {
            $this->assertCommand($command, $input, Command::FAILURE, PluginDb::SETUP_REQUIRED);
        }
    }

    public function testOffsiteRetryUsesTheSameEncryptedZipAndKeepsItThroughRetention(): void {
        $destination = [
            'enabled' => true, 'host' => 'offsite.example.test', 'port' => 22, 'username' => 'backup',
            'fingerprint' => $this->enrollment()['fingerprint'], 'directory' => '/backups',
        ];
        self::assertTrue((new PluginSettings())->saveOffsiteDestination($destination, 'sftp test password'));
        self::assertTrue((new PluginSettings())->set('backups_per_device', 1));

        $device = $this->device();
        $store = new BackupStore();
        $source = $this->path('configuration.txt');
        $path = $this->path('encrypted.zip');
        file_put_contents($source, 'original configuration');
        $checksum = Archives::zip($path, $source, 'configuration.txt', 'archive test password');
        $encrypted = file_get_contents($path);
        $result = [
            'device_id' => $device->getKey(), 'hostname' => $device->hostname, 'profile' => 'ios',
            'run_id' => $store->start(), 'status' => 'success', 'sha256' => $checksum, 'archive_bytes' => strlen($encrypted),
            'content_sha256' => hash_file('sha256', $source),
        ];
        $id = $store->recordCapture($result, $path, 1, offsite: true)['id'];
        self::assertSame('unchanged', $store->recordCapture($result, $path, 1, offsite: true)['status']);
        self::assertSame(1, (int) $store->sftpQueueSummary()->pending);
        $store->recordCapture(array_replace($result, ['content_sha256' => hash('sha256', 'new configuration')]), $path, 1);
        self::assertNotNull($store->findDownload($device->getKey(), $id));
        unlink($path);

        $transport = $this->createMock(OffsiteSftp::class);
        $calls = 0;
        $transport->expects(self::exactly(2))->method('upload')->willReturnCallback(
            function (array $settings, string $password, object $archive, $stream) use ($id, $destination, $encrypted, &$calls): void {
                self::assertSame($destination, $settings);
                self::assertSame('sftp test password', $password);
                self::assertSame($id, $archive->id);
                $bytes = stream_get_contents($stream);
                self::assertSame($encrypted, $bytes);
                if (++$calls === 1) {
                    throw new BackupFailure('Temporary transfer failure.');
                }
                $copy = $this->path('offsite.zip');
                file_put_contents($copy, $bytes);
                $zip = new \ZipArchive();
                self::assertTrue($zip->open($copy));
                self::assertSame(\ZipArchive::EM_AES_256, $zip->statName('configuration.txt')['encryption_method']);
                $zip->setPassword('archive test password');
                self::assertSame('original configuration', $zip->getFromName('configuration.txt'));
                $zip->close();
            }
        );
        app()->instance(OffsiteSftp::class, $transport);

        $this->assertCommand(UploadOffsiteBackups::class, [], Command::FAILURE, 'will retry');
        self::assertSame(1, (int) $store->sftpQueueSummary()->retrying);
        $this->assertCommand(UploadOffsiteBackups::class, [], Command::SUCCESS, '');
        DB::table('device_backup_results')->where('id', $id)->update(['sftp_due_at' => now('UTC')->subMinute()]);
        $this->assertCommand(UploadOffsiteBackups::class, [], Command::SUCCESS, '');
        self::assertSame(0, (int) $store->sftpQueueSummary()->pending);
        self::assertNotNull($store->sftpQueueSummary()->last_uploaded);
        self::assertNull($store->findDownload($device->getKey(), $id));
        self::assertSame(1, DB::table('device_backup_runs')->count());
    }

    public function testConfigureValidatesInputAndPersistsThenRemovesEnrollment(): void {
        $device = $this->device(['os' => 'ios', 'hostname' => 'edge.example.test']);
        $id = (string) $device->getKey();

        $this->assertCommand(ConfigureBackup::class, ['device' => '0'], Command::FAILURE, 'valid LibreNMS device ID');
        $this->assertCommand(ConfigureBackup::class, ['device' => $id, '--profile' => 'unknown'], Command::FAILURE, 'supported --profile');
        $this->assertCommand(ConfigureBackup::class, ['device' => $id], Command::FAILURE, 'interactively');

        $fingerprint = $this->enrollment()['fingerprint'];
        $this->assertCommand(ConfigureBackup::class, ['device' => $id], Command::FAILURE, 'Check the SSH credentials', [
            'backup', '0', $fingerprint, 'test-password', 'edge', '',
        ]);
        self::assertNull(Target::revision($device));

        $this->assertCommand(ConfigureBackup::class, ['device' => $id], Command::SUCCESS, 'enrolled with the ios profile', [
            'backup', '2222', $fingerprint, 'test-password', 'edge', 'test-enable',
        ]);
        self::assertSame('edge', Target::get($device)['prompt_name']);
        self::assertSame('test-password', Target::get($device)['password']);
        self::assertSame(2222, Target::get($device)['port']);

        $this->assertCommand(ConfigureBackup::class, ['device' => $id, '--disable' => true], Command::SUCCESS, 'removed');
        self::assertNull(Target::revision($device));
    }

    public function testConfigureAcceptsMultiplePathsForOneBackupGroup(): void {
        $device = $this->device();
        $this->assertCommand(ConfigureBackup::class, [
            'device' => (string) $device->getKey(),
            '--profile' => 'server',
            '--dns-path' => ['/etc/bind', '/var/cache/bind'],
            '--dhcp-path' => ['/etc/kea'],
        ], Command::SUCCESS, 'enrolled with the server profile', [
            'backup', '22', $this->enrollment()['fingerprint'], 'test-password',
        ]);

        self::assertSame([
            'dns' => ['/etc/bind', '/var/cache/bind'],
            'dhcp' => ['/etc/kea'],
        ], Target::get($device)['server_paths']);
    }

    public function testWebProfilesPassPreflightWithoutAnSshKey(): void {
        foreach (['swos', 'pmp450'] as $profile) {
            $device = $this->device(['hostname' => "$profile.example.test"]);
            self::assertTrue(Target::save($device, [
                'profile' => $profile, 'port' => 443, 'web_user' => 'backup', 'web_password' => 'fixture',
                'export_path' => '/radio.cfg', 'http_digest' => false,
            ]));
            $this->assertCommand(RunBackups::class, ['device' => $device->getKey(), '--check' => true],
                Command::SUCCESS, '1 device(s) enrolled');
        }
    }

    public function testWeb600CanEnrollWithoutSshAndPassLocalBackupCheck(): void {
        $device = $this->device(['os' => Web600Collector::PROFILE, 'hostname' => 'web600.example.test']);
        $input = ['device' => (string) $device->getKey()];
        $this->assertCommand(ConfigureBackup::class, $input + ['--modbus-port' => '0'], Command::FAILURE, 'Check the WEB600');
        $this->assertCommand(ConfigureBackup::class, $input, Command::SUCCESS, 'enrolled with the sensaphone-web600 profile');
        self::assertSame(['profile' => Web600Collector::PROFILE, 'port' => '502', 'byte_order' => 'modbus'], Target::get($device));
        $this->assertCommand(RunBackups::class, $input + ['--check' => true], Command::SUCCESS, '1 device(s) enrolled');
    }

    public function testIntegrityQueueWeeklyChecksCorruptionAndRecovery(): void {
        $command = \DRP\DeviceBackups\Console\VerifyBackups::class;
        $device = $this->device();
        [$id] = $this->storedArchive($device);
        $scheduled = ['--scheduled' => true];
        $store = new \DRP\DeviceBackups\Backup\BackupStore();
        $this->assertCommand($command, $scheduled, Command::SUCCESS, '');
        $store->manageArchive($this->user, $device->getKey(), $id, 'verify');
        $this->assertCommand($command, $scheduled, Command::SUCCESS, 'Checked 1 archives. Failed: 0');
        $row = $store->findDownload($device->getKey(), $id);
        self::assertTrue((bool) $row->integrity_passed);
        self::assertNull($row->integrity_requested_at);
        self::assertNotNull($row->integrity_checked_at);
        $chunks = DB::table('device_backup_chunks')->where('result_id', $id);
        $payload = $chunks->value('payload');
        $chunks->update(['payload' => str_repeat('X', strlen($payload))]);
        $this->plugin(['weekly_integrity' => true] + \DRP\DeviceBackups\PluginData::getSettings());
        $this->assertCommand($command, $scheduled, Command::SUCCESS, '');
        DB::table('device_backup_results')->where('id', $id)->update(['integrity_checked_at' => now('UTC')->subDays(8)]);
        $this->assertCommand($command, $scheduled, Command::FAILURE, "archive #$id");
        self::assertSame(1, $store->storageByDevice()->sum('failed_count'));
        self::assertSame('Integrity check failed', $store->auditLog($device->getKey())->items()[0]->action);
        $chunks->update(['payload' => $payload]);
        $this->assertCommand($command, ['--device' => $device->getKey()], Command::SUCCESS, 'Checked 1 archives. Failed: 0');
        self::assertSame(0, $store->storageByDevice()->sum('failed_count'));
        self::assertSame('Integrity check passed', $store->auditLog($device->getKey())->items()[0]->action);
        $this->assertCommand($command, ['--device' => '0'], Command::FAILURE, 'positive device ID');
    }

    public function testExportValidatesTheIdAndProtectsExistingFiles(): void {
        [$id, $source] = $this->storedArchive($this->device());
        $path = $this->path('export.zip');

        $this->assertCommand(ExportBackup::class, ['result' => '0', 'path' => $path], Command::FAILURE, 'valid backup result ID');
        $this->assertCommand(ExportBackup::class, ['result' => (string) ($id + 1), 'path' => $path], Command::FAILURE, 'No successful backup');
        self::assertFileDoesNotExist($path);

        $input = ['result' => (string) $id, 'path' => $path];
        $this->assertCommand(ExportBackup::class, $input, Command::SUCCESS, 'checksum verified');
        self::assertSame(file_get_contents($source), file_get_contents($path));
        $this->assertCommand(ExportBackup::class, $input, Command::FAILURE, 'Choose a new filename');

        Schema::drop('device_backup_chunks');
        $this->assertCommand(ExportBackup::class, [
            'result' => (string) $id, 'path' => $this->path('other.zip'),
        ], Command::FAILURE, 'Could not export');
    }

    public function testQueueCheckDistinguishesReadableMissingAndUnqueryableSchemas(): void {
        $input = ['--check' => true];
        $this->assertCommand(ProcessManualBackups::class, $input, Command::SUCCESS, 'queue is readable');

        Schema::drop('device_backup_chunks');
        Schema::drop('device_backup_results');
        Schema::drop('device_backup_runs');
        $this->assertCommand(ProcessManualBackups::class, $input, Command::FAILURE, 'queue schema is missing');

        DB::connection()->setPdo(static function (): never {
            throw new \PDOException('Simulated database access failure');
        });
        $this->assertCommand(ProcessManualBackups::class, $input, Command::FAILURE, 'Could not access the manual backup queue');
    }

    public function testQueueWorkerDispatchesRequestsAndRecordsTheOutcome(): void {
        $device = $this->device();
        self::assertTrue(Target::save($device, $this->enrollment(['port' => 0])));
        $requests = new ManualBackupRequests();
        $id = $requests->enqueue($device->getKey());

        $this->assertCommand(ProcessManualBackups::class, [], Command::FAILURE, 'Failed: 1');
        self::assertSame('failed', $requests->latest($device->getKey())->status);
        self::assertSame('Invalid device backup enrollment.', DB::table('device_backup_results')->value('error'));

        $this->assertCommand(ProcessManualBackups::class, [], Command::SUCCESS, '');
        $this->assertCommand(RunBackups::class, [
            'device' => (string) $device->getKey(), '--request' => (string) $id,
        ], Command::SUCCESS, '');
        self::assertSame(1, DB::table('device_backup_results')->count());
    }

    public function testDebugLoggingCanBeEnabledDownloadedAndDisabled(): void {
        $device = $this->device();
        self::assertTrue(Target::save($device, $this->enrollment(['port' => 0])));
        $input = ['device' => (string) $device->getKey()];
        $controller = new PluginController();

        $this->assertCommand(RunBackups::class, $input, Command::FAILURE, 'Invalid device backup enrollment.');
        self::assertStringContainsString('No backup debug entries', $controller->downloadDebugLog()->getContent());

        $controller->saveDebugLogging($this->request('/', 'POST', ['enabled' => '1']));
        $this->assertCommand(RunBackups::class, $input, Command::FAILURE, 'Invalid device backup enrollment.');
        $response = $controller->downloadDebugLog();
        self::assertStringContainsString('device-backups-debug.log', $response->headers->get('Content-Disposition'));
        $log = $response->getContent();
        $entry = json_decode($log, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($device->getKey(), $entry['device_id']);
        self::assertSame('failed', $entry['status']);
        self::assertSame('load device enrollment', end($entry['steps'])['stage']);
        self::assertStringNotContainsString('test SSH password', $log);

        $controller->saveDebugLogging($this->request('/', 'POST', ['enabled' => '0']));
        $this->assertCommand(RunBackups::class, $input, Command::FAILURE, 'Invalid device backup enrollment.');
        self::assertSame($log, $controller->downloadDebugLog()->getContent());
    }

    public function testRunValidatesOptionsAndChecksEnrollmentWithoutDialingDevices(): void {
        $this->assertCommand(RunBackups::class, ['device' => '-1'], Command::FAILURE, 'valid device ID');
        $this->assertCommand(RunBackups::class, ['device' => '1', '--scheduled' => true], Command::FAILURE, 'without a device ID');
        $this->assertCommand(RunBackups::class, ['--request' => '1', '--check' => true], Command::FAILURE, 'manual request ID');
        $this->assertCommand(RunBackups::class, ['--check' => true], Command::FAILURE, 'No enabled, enrolled devices');

        $device = $this->device();
        self::assertTrue(Target::save($device, $this->enrollment(['port' => 0])));
        $this->assertCommand(RunBackups::class, ['--check' => true], Command::FAILURE, 'could not be loaded');

        self::assertTrue(Target::save($device, $this->enrollment()));
        config(['device-backups.archive_password' => '']);
        $this->assertCommand(RunBackups::class, ['--check' => true], Command::FAILURE, 'ARCHIVE_PASSWORD');
        config(['device-backups.archive_password' => 'test archive password']);

        $this->assertCommand(RunBackups::class, ['--check' => true, '--scheduled' => true], Command::SUCCESS, '1 device(s) enrolled');
        self::assertSame([], MailFixture::$messages);
        self::assertSame(0, DB::table('device_backup_runs')->count());

        Schema::drop('device_backup_chunks');
        $this->assertCommand(RunBackups::class, ['--check' => true], Command::FAILURE, 'tables are missing');
    }

    public function testChangeMailIsGroupedAndExcludesConfigurationText(): void {
        $send = fn($changes) => \DRP\DeviceBackups\Backup\ChangeAlerts::send('alerts@example.test', 8, $changes);
        self::assertSame('not_sent', $send([]));
        self::assertSame([], MailFixture::$messages);
        $change = ['id' => 10, 'change' => 'Configuration changed', 'hostname' => 'edge', 'config' => 'private text'];
        self::assertSame('sent', $send([$change + ['device_id' => 4], $change + ['device_id' => 5]]));
        self::assertCount(1, MailFixture::$messages);
        $body = MailFixture::$messages[0]['body'];
        self::assertStringContainsString('device #4', $body);
        self::assertStringContainsString('device #5', $body);
        self::assertStringNotContainsString('private text', $body);
        MailFixture::$delivered = false;
        $status = $send([$change + ['device_id' => 4]]);
        self::assertSame('failed', $status);
        $store = new \DRP\DeviceBackups\Backup\BackupStore();
        $run = $store->start();
        $store->finish($run, false, 'sent', $status);
        self::assertSame('failed', $store->findRun($run)->change_alert_status);
        self::assertSame('success', $store->findRun($run)->status);
        self::assertSame('sent', $store->findRun($run)->email_status);
    }

    public function testScheduledRunReportsFailuresAndRecordsMailStatus(): void {
        $settings = ['database_connection' => ['database' => 'backups'], 'database_migrations' => PluginDb::migrationVersion()];
        $this->plugin($settings + ['backup_report_email' => 'reports@example.test']);
        $device = $this->device(['hostname' => 'edge.example.test']);
        self::assertTrue(Target::save($device, $this->enrollment(['port' => 0])));

        $this->assertCommand(RunBackups::class, ['--scheduled' => true], Command::FAILURE, 'Email: sent');
        $report = MailFixture::$messages[0];
        self::assertSame('reports@example.test', $report['recipient']);
        self::assertStringStartsWith('[ACTION REQUIRED]', $report['subject']);
        self::assertStringContainsString('FAILED edge.example.test', $report['body']);
        self::assertStringContainsString('Weekly configuration comparison', $report['body']);
        self::assertStringContainsString('weekly-report?run=', $report['body']);
        self::assertSame('sent', DB::table('device_backup_runs')->value('email_status'));

        MailFixture::$delivered = false;
        $this->assertCommand(RunBackups::class, ['--scheduled' => true], Command::FAILURE, 'Email: failed');
        self::assertSame('failed', DB::table('device_backup_runs')->latest('id')->value('email_status'));
    }

    public function testRunKeepsQueuedRequestsWhenAnotherProcessHoldsTheLock(): void {
        $device = $this->device();
        self::assertTrue(Target::save($device, $this->enrollment()));
        $requests = new ManualBackupRequests();
        $id = $requests->enqueue($device->getKey());
        $storage = storage_path('app/private/device-backups');
        mkdir($storage, 0700, true);
        $handle = fopen($storage . '/run.lock', 'c');
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        try {
            $this->assertCommand(RunBackups::class, [], Command::FAILURE, 'Another Device Backups run is active');
            $this->assertCommand(RunBackups::class, [
                'device' => (string) $device->getKey(), '--request' => (string) $id,
            ], Command::SUCCESS, '');
            self::assertTrue($requests->isQueued($id, $device->getKey()));
        } finally {
            fclose($handle);
        }
    }

    private function assertCommand(string $commandClass, array $arguments, int $status, string $output, array $answers = []): void {
        $console = new Application();
        $command = new $commandClass();
        $command->setLaravel(app());
        $console->addCommand($command);
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $exitCode = $tester->execute($arguments, ['interactive' => $answers !== []]);
        $display = $tester->getDisplay();
        self::assertSame($status, $exitCode, $display);
        if ($output === '') {
            self::assertSame('', $display);
        } else {
            self::assertStringContainsString($output, $display);
        }
    }
}
