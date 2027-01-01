<?php

namespace DRP\DeviceBackups\Tests\Database;

use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupComparison;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Tests\Support\DatabaseTestCase;
use Illuminate\Support\Facades\DB;

final class BackupStoreTest extends DatabaseTestCase {
    public function testStoresAndExportsAnEncryptedArchiveAcrossMultipleChunks(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $id = $store->record($metadata, $archive);
        $export = $this->path('export.zip');

        self::assertGreaterThan(1, DB::table('device_backup_chunks')->where('result_id', $id)->count());
        self::assertSame($id, $store->findDownload(12)?->id);
        self::assertNull($store->findDownload(18, $id));
        $store->export($id, $export);
        self::assertSame(file_get_contents($archive), file_get_contents($export));
    }

    public function testArchiveProtectionTagsAndDeletion(): void {
        $actor = new \Illuminate\Auth\GenericUser(['id' => 34, 'username' => 'admin']);
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $metadata['content_sha256'] = hash('sha256', 'A');
        $id = $store->record($metadata, $archive);
        self::assertFalse($store->manageArchive($actor, 18, $id, 'delete'));
        self::assertTrue($store->manageArchive($actor, 12, $id, 'protect'));
        self::assertTrue($store->manageArchive($actor, 12, $id, 'tags', ' baseline, ticket-123,baseline '));
        self::assertSame('baseline,ticket-123', $store->results(search: 'TICKET-123')->items()[0]->archive_tags);
        self::assertFalse($store->manageArchive($actor, 12, $id, 'delete'));
        $other = $store->record(array_replace($metadata, ['content_sha256' => hash('sha256', 'B')]), $archive, 1);
        self::assertNotNull($store->findDownload(12, $other));
        $store->record($metadata, $archive, 1);
        self::assertNull($store->findDownload(12, $other));
        $store->export($id, $this->path('protected.zip'));
        self::assertTrue($store->manageArchive($actor, 12, $id, 'unprotect'));
        self::assertTrue($store->manageArchive($actor, 12, $id, 'delete'));
        self::assertFalse($store->manageArchive($actor, 12, $id, 'protect'));
        self::assertNull($store->findDownload(12, $id));
        self::assertSame(0, DB::table('device_backup_chunks')->where('result_id', $id)->count());
        self::assertSame(3, DB::table('device_backup_results')->count());
    }

    public function testBaselineSwitchPreservesExplicitProtectionAndOtherDevices(): void {
        $actor = new \Illuminate\Auth\GenericUser(['id' => 34, 'username' => 'admin']);
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $first = $store->record($metadata, $archive);
        $other = $store->record(array_replace($metadata, ['device_id' => 18]), $archive);
        self::assertTrue($store->manageArchive($actor, 18, $other, 'baseline'));
        self::assertTrue($store->manageArchive($actor, 12, $first, 'baseline'));
        self::assertFalse($store->manageArchive($actor, 12, $first, 'delete'));
        $second = $store->record($metadata, $archive, 1);
        self::assertTrue($store->manageArchive($actor, 12, $first, 'protect'));
        self::assertTrue($store->manageArchive($actor, 12, $first, 'notes', notes: 'Approved after upgrade'));
        self::assertTrue($store->manageArchive($actor, 12, $second, 'baseline'));
        self::assertSame([$second], $store->archiveChoices(12)->whereNotNull('baseline_device_id')->pluck('id')->all());
        $replacement = $store->auditLog(12)->items()[0];
        self::assertSame('Baseline replaced', $replacement->action);
        self::assertSame($first, $replacement->previous_baseline_id);
        self::assertSame($second, $replacement->result_id);
        self::assertSame(18, $store->findDownload(18, $other)->baseline_device_id);
        self::assertFalse($store->manageArchive($actor, 12, $first, 'delete'));
        self::assertSame($first, $store->results(search: 'approved')->items()[0]->id);
        self::assertTrue($store->manageArchive($actor, 12, $first, 'notes', notes: ''));
        self::assertNull($store->findDownload(12, $first)->archive_notes);
        self::assertTrue($store->manageArchive($actor, 12, $second, 'clear-baseline'));
        self::assertTrue($store->manageArchive($actor, 12, $second, 'delete'));
    }

    public function testAuditTracksOnlyChangesAndRollsBackWhenLoggingFails(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $id = $store->record($metadata, $archive);
        $actor = new \Illuminate\Auth\GenericUser(['id' => 42, 'username' => 'operator']);
        $store->manageArchive($actor, 12, $id, 'tags', 'core');
        $store->manageArchive($actor, 12, $id, 'tags', 'core, upgrade');
        $store->manageArchive($actor, 12, $id, 'tags', 'core,upgrade');
        $store->manageArchive($actor, 12, $id, 'protect');
        self::assertFalse($store->manageArchive($actor, 12, $id, 'delete'));
        $store->manageArchive($actor, 12, $id, 'unprotect');
        $store->manageArchive($actor, 12, $id, 'delete');
        $events = $store->auditLog(12)->items();
        self::assertSame(['Archive deleted', 'Protection removed', 'Protection enabled', 'Tags changed', 'Tags changed'],
            array_column($events, 'action'));
        self::assertSame('core', $events[3]->old_tags);
        self::assertSame('core,upgrade', $events[3]->new_tags);
        self::assertSame(42, $events[0]->user_id);
        self::assertSame('operator', $events[0]->username);
        self::assertSame([], $store->auditLog(18)->items());

        $next = $store->record($metadata, $archive);
        DB::statement('DROP TABLE device_backup_audit');
        $this->expectException(\Illuminate\Database\QueryException::class);
        try {
            $store->manageArchive($actor, 12, $next, 'protect');
        } finally {
            self::assertFalse((bool) $store->findDownload(12, $next)->archive_protected);
        }
    }

    public function testBadChecksumRollsBackTheResultAndItsChunks(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $metadata['sha256'] = str_repeat('0', 64);

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('changed while being stored');
        try {
            $store->record($metadata, $archive);
        } finally {
            self::assertSame(0, DB::table('device_backup_results')->count());
            self::assertSame(0, DB::table('device_backup_chunks')->count());
        }
    }

    public function testRetentionKeepsTheNewestArchivesAndPreservesAttemptHistory(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $oldest = $store->record($metadata, $archive);
        $older = $store->record($metadata, $archive);
        $newer = $store->record($metadata, $archive);
        $otherDevice = $store->record(array_replace($metadata, ['device_id' => 18]), $archive);
        $failed = $store->record(array_replace($metadata, [
            'status' => 'failed', 'sha256' => null, 'archive_bytes' => null,
        ]), archiveLimit: 2);
        self::assertNotNull($store->findDownload(12, $oldest));

        $newest = $store->record($metadata, $archive, archiveLimit: 2);

        self::assertSame($newest, $store->findDownload(12)?->id);
        self::assertNotNull($store->findDownload(12, $newer));
        self::assertNotNull($store->findDownload(18, $otherDevice));
        self::assertNull($store->findDownload(12, $oldest));
        self::assertNull($store->findDownload(12, $older));
        self::assertSame(0, DB::table('device_backup_chunks')->whereIn('result_id', [$oldest, $older])->count());
        self::assertSame([$newest, $failed, $newer, $older, $oldest], $store->results(device: 12)->getCollection()->pluck('id')->all());
        self::assertSame([$newest, $newer, $failed, $older, $oldest], $store->results(device: 12, sort: 'archive')->getCollection()->pluck('id')->all());
        self::assertNull($store->auditLog(12)->items()[0]->user_id);
        self::assertSame('Retention limit reached', $store->auditLog(12)->items()[0]->action);
        self::assertSame(5, $store->runs()->items()[0]->succeeded);
    }

    public function testUnverifiedArchiveDoesNotExpireAnOlderBackup(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $previous = $store->record($metadata, $archive);
        $metadata['sha256'] = str_repeat('0', 64);

        $this->expectException(BackupFailure::class);
        try {
            $store->record($metadata, $archive, archiveLimit: 1);
        } finally {
            self::assertSame($previous, $store->findDownload(12)?->id);
            self::assertSame(1, DB::table('device_backup_results')->count());
            self::assertGreaterThan(0, DB::table('device_backup_chunks')->where('result_id', $previous)->count());
        }
    }

    public function testProgrammingUploadsHaveIndependentRetentionAndLatestDownload(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $text = array_replace($metadata, ['profile' => Web600Collector::PROFILE]);
        $primary = $store->record($text, $archive, archiveLimit: 1);
        $programming = array_replace($metadata, ['profile' => Web600Collector::PROGRAMMING_PROFILE]);
        $oldSecondary = $store->recordUpload($programming, $archive, 1)['id'];
        $secondary = $store->recordUpload($programming, $archive, 1)['id'];
        self::assertSame($primary, $store->findDownload(12)->id);
        self::assertSame($primary, $store->latestAttempts([12])[12]->id);
        self::assertSame([$primary], $store->recentDownloads(12)->pluck('id')->all());
        self::assertSame($secondary, $store->latestWeb600Programming(12)->id);
        self::assertSame('Manual upload', $store->latestWeb600Programming(12)->archive_reason);
        self::assertTrue($store->lastConfigurationChanges([12])->isEmpty());
        self::assertNull($store->findDownload(12, $oldSecondary));

        $newPrimary = $store->record($text, $archive, archiveLimit: 1);
        self::assertSame($newPrimary, $store->findDownload(12)->id);
        self::assertNull($store->findDownload(12, $primary));
        self::assertSame($secondary, $store->findDownload(12, $secondary)->id);
    }

    public function testUnchangedAttemptsDoNotUseARetentionSlot(): void {
        $store = new BackupStore();
        $first = $this->capture($store, 'first');
        $latest = $this->capture($store, 'second');
        $repeat = $this->capture($store, 'second');
        self::assertSame('unchanged', $repeat['status']);
        self::assertSame($latest['id'], $store->findDownload(12)?->id);
        self::assertNotNull($store->findDownload(12, $first['id']));
        self::assertNull($store->findDownload(12, $repeat['id']));
        self::assertFalse(DB::table('device_backup_chunks')->where('result_id', $repeat['id'])->exists());
        self::assertSame('unchanged', $store->latestAttempts([12])[12]->status);
        self::assertSame(1, $store->runs()->items()[0]->unchanged);

        $next = $this->capture($store, 'third');
        self::assertSame('success', $next['status']);
        self::assertSame([$next['id'], $latest['id']], $store->recentDownloads(12)->pluck('id')->all());
        self::assertSame('success', DB::table('device_backup_results')->where('id', $first['id'])->value('status'));
    }

    public function testPasswordOnlyChangesAppearInDiffsWithoutExposingTheValue(): void {
        $store = new BackupStore();
        $first = $this->capture($store, "interface ethernet0\nusername operator secret old-fixture\n");
        $second = $this->capture($store, "interface ethernet0\nusername operator secret new-fixture\n");
        $before = $store->findDownload(12, $first['id']);
        $after = $store->findDownload(12, $second['id']);
        $diff = BackupComparison::compare($store, $before, $after, 'fixture-password');

        self::assertStringContainsString("-username operator secret [redacted]\n+username operator secret [redacted]", $diff);
        self::assertStringNotContainsString('old-fixture', $diff);
        self::assertStringNotContainsString('new-fixture', $diff);
        self::assertTrue(BackupComparison::sideBySide($diff)['hunks'][0][1]['changed']);
    }

    public function testReturningToAnOlderConfigurationKeepsOnlyItsNewestArchivePerDevice(): void {
        $store = new BackupStore();
        $first = $this->capture($store, 'original', limit: 0);
        $other = $this->capture($store, 'original', limit: 0, device: 18);
        $middle = $this->capture($store, 'edited', limit: 0);
        $reverted = $this->capture($store, 'original', limit: 0);

        self::assertSame('success', $reverted['status']);
        self::assertSame([$reverted['id'], $middle['id']], $store->recentDownloads(12)->pluck('id')->all());
        self::assertSame($other['id'], $store->findDownload(18)?->id);
        self::assertNull($store->findDownload(12, $first['id']));
        self::assertFalse(DB::table('device_backup_chunks')->where('result_id', $first['id'])->exists());
    }

    public function testCorruptedChunksAreNeverPublishedAsAnExport(): void {
        $store = new BackupStore();
        [$archive, $metadata] = $this->backupFixture($store);
        $id = $store->record($metadata, $archive);
        DB::table('device_backup_chunks')->where('result_id', $id)->where('sequence', 0)->update(['payload' => 'damaged']);

        $export = $this->path('export.zip');
        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('failed checksum verification');
        try {
            $store->export($id, $export);
        } finally {
            self::assertFileDoesNotExist($export);
            self::assertSame([], glob($this->path('.*.partial')));
        }
    }

    private function backupFixture(BackupStore $store): array {
        $run = $store->start();
        $source = $this->path('configuration.txt');
        $archive = $this->path('encrypted.zip');
        file_put_contents($source, random_bytes(120000));
        $checksum = Archives::zip($archive, $source, 'running-config.txt', 'fixture-password');

        return [$archive, [
            'run_id' => $run,
            'device_id' => 12,
            'hostname' => 'router.example.test',
            'profile' => 'ios',
            'status' => 'success',
            'sha256' => $checksum,
            'archive_bytes' => filesize($archive),
        ]];
    }

    public function testFailedChecksAllowFreshIdenticalCaptureWithoutChangeAlert(): void {
        $store = new BackupStore();
        $first = $this->capture($store, 'hostname edge');
        $row = $store->findDownload(12, $first['id']);
        $actor = new \Illuminate\Auth\GenericUser(['id' => 42, 'username' => 'admin']);
        $store->manageArchive($actor, 12, $row->id, 'baseline');
        DB::table('device_backup_chunks')->where('result_id', $row->id)->delete();
        self::assertFalse($store->verifyStoredArchive($row));
        $fresh = $this->capture($store, 'hostname edge', 1, 12, 'fixture-password');
        self::assertSame('success', $fresh['status']);
        self::assertSame('Previous archive failed its integrity check', $store->findDownload(12)->archive_reason);
        self::assertTrue($store->lastConfigurationChanges([12])->isEmpty());
        self::assertArrayNotHasKey('change', $fresh);
        self::assertTrue($store->verifyStoredArchive($store->findDownload(12, $fresh['id'])));
        self::assertSame(12, $store->findDownload(12, $row->id)->baseline_device_id);
        self::assertSame('unchanged', $this->capture($store, 'hostname edge')['status']);
    }

    public function testAlertComparesBeforeRetentionAndSkipsNoise(): void {
        $store = new BackupStore();
        $capture = fn($text) => $this->capture($store, $text, 1, 12, 'fixture-password');
        $first = $capture("header\nntp clock-period 10\n");
        self::assertArrayNotHasKey('change', $first);
        self::assertArrayNotHasKey('change', $capture("header\nntp clock-period 10\n"));
        $noise = $capture("header\nntp clock-period 20\n");
        self::assertSame('unchanged', $noise['status']);
        self::assertArrayNotHasKey('change', $noise);
        $changed = $capture("header\nhostname core\n");
        self::assertSame('Configuration changed', $changed['change']);
        self::assertNull($store->findDownload(12, $noise['id']));
        self::assertArrayNotHasKey('change', $this->capture($store, 'alerts disabled'));
    }

    public function testTimosNoiseMatchesLegacyArchivesEvenWithoutAlerts(): void {
        $store = new BackupStore();
        $first = $this->capture($store, "# Generated Monday\r\nexit all\r\n# Finished Monday\r\n", profile: 'timos');
        $legacy = Archives::switchFingerprint('running-config.txt', "# Generated Monday\r\nexit all\r\n");
        DB::table('device_backup_results')->where('id', $first['id'])->update(['content_sha256' => $legacy]);
        $capture = fn($text) => $this->capture($store, $text, password: 'fixture-password', profile: 'timos', alerts: false);
        $repeat = $capture("# Built on Tuesday\n# Generated Tuesday\nexit all\n# Finished Tuesday\n");
        self::assertSame('unchanged', $repeat['status']);
        self::assertNull($store->findDownload(12, $repeat['id']));
        self::assertSame($legacy, DB::table('device_backup_results')->where('id', $repeat['id'])->value('content_sha256'));
        $changed = $capture("configure router\nexit all\n# Finished Wednesday\n");
        self::assertSame('success', $changed['status']);
        self::assertArrayNotHasKey('change', $changed);
        self::assertSame('unchanged', $capture("# Generated Thursday\nconfigure router\nexit all\n")['status']);
    }

    public function testLastConfirmedChangeSurvivesUnchangedAttemptsAndRetentionWithoutEmail(): void {
        $store = new BackupStore();
        $capture = fn($text) => $this->capture($store, $text, limit: 1, password: 'fixture-password', alerts: false);
        $capture("hostname first\n");
        self::assertSame('No previous archive retained', $store->findDownload(12)->archive_reason);
        self::assertTrue($store->lastConfigurationChanges([12])->isEmpty());
        $change = $capture("hostname second\n");
        self::assertArrayNotHasKey('change', $change);
        self::assertSame('Configuration changed', $store->findDownload(12)->archive_reason);
        self::assertNotNull($store->findDownload(12)->configuration_changed_at);
        DB::table('device_backup_results')->where('id', $change['id'])->update(['configuration_changed_at' => '2027-01-01 11:12:13']);
        self::assertSame('unchanged', $capture("hostname second\nntp clock-period 101\n")['status']);
        self::assertNull($store->latestAttempts([12])[12]->archive_reason);
        $this->capture($store, 'cannot compare', limit: 1, password: 'wrong password', alerts: false);
        self::assertNull($store->findDownload(12, $change['id']));
        self::assertSame('Review required (text comparison unavailable)', $store->findDownload(12)->archive_reason);
        self::assertSame([12 => '2027-01-01 11:12:13'], $store->lastConfigurationChanges([12, 18])->all());
    }

    public function testUploadCannotDisplaceCollectedComparisonOrWeeklySnapshot(): void {
        $store = new BackupStore();
        $first = $this->capture($store, 'hostname original', limit: 1);
        [$zip, $metadata] = $this->backupFixture($store);
        $metadata['profile'] = 'upload';
        $metadata['content_sha256'] = hash('sha256', 'manual');
        $upload = $store->recordUpload($metadata, $zip, 1)['id'];
        self::assertSame([$first['id']], $store->recentDownloads(12)->pluck('id')->all());
        self::assertSame('unchanged', $this->capture($store, 'hostname original', limit: 1)['status']);
        $changed = $this->capture($store, 'hostname different', limit: 2, password: 'fixture-password');
        self::assertSame('Configuration changed', $changed['change']);
        $repeat = $store->recordUpload($metadata, $zip, 1);
        self::assertSame('unchanged', $repeat['status']);
        self::assertSame([$changed['id'], $first['id']], $store->recentDownloads(12)->pluck('id')->all());
        self::assertNotNull($store->findDownload(12, $upload));
        $week = $store->weeklySnapshots(now('UTC')->subWeek(), now('UTC')->addMinute())->get(12);
        self::assertSame($changed['id'], $week['latest']->id);
        self::assertSame($first['id'], $week['previous']->id);
    }

    private function capture(BackupStore $store, string $configuration, int $limit = 2, int $device = 12, ?string $password = null, string $profile = 'ios', bool $alerts = true): array {
        $run = $store->start();
        $source = $this->path("capture-$run.txt");
        $archive = $this->path("capture-$run.zip");
        file_put_contents($source, $configuration);
        $checksum = Archives::zip($archive, $source, 'running-config.txt', 'fixture-password');

        return $store->recordCapture([
            'run_id' => $run, 'device_id' => $device, 'hostname' => 'router.example.test',
            'profile' => $profile, 'status' => 'success', 'sha256' => $checksum, 'archive_bytes' => filesize($archive),
            'content_sha256' => Archives::captureFingerprint(['running-config.txt' => $source], $profile),
        ], $archive, $limit, $password, alerts: $alerts);
    }
}
