<?php

namespace DRP\DeviceBackups\Tests\Database;

use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\ManualBackupRequests;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Controllers\BackupController;
use DRP\DeviceBackups\PluginSettings;
use DRP\DeviceBackups\Tests\Support\PluginTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ZipArchive;

final class BackupControllerTest extends PluginTestCase {
    public function testBulkActionsAreDeviceScopedAtomicAndAudited(): void {
        $device = $this->device(['hostname' => 'edge.example.test']);
        $id = $device->getKey();
        [$first] = $this->storedArchive($device);
        [$second] = $this->storedArchive($device);
        [$foreign] = $this->storedArchive($this->device(['hostname' => 'other.example.test']));
        $controller = new BackupController();
        $store = new BackupStore();
        $bulk = fn($action, $archives, $extra = []) => $controller->bulk(
            $this->request('/', 'POST', compact('action', 'archives') + $extra), $device
        );
        $both = [$first, $second];
        $bulk('add-tags', [$first], ['tags' => 'core']);
        $bulk('add-tags', $both, ['tags' => 'upgrade, ticket']);
        $bulk('remove-tags', $both, ['tags' => 'upgrade']);
        self::assertSame('core,ticket', $store->findDownload($id, $first)->archive_tags);
        self::assertSame('ticket', $store->findDownload($id, $second)->archive_tags);
        $bulk('protect', [$first, $foreign]);
        self::assertFalse((bool) $store->findDownload($id, $first)->archive_protected);
        $bulk('delete', $both);
        self::assertNotNull($store->findDownload($id, $first));
        $bulk('protect', [$second]);
        $audit = $store->auditLog($id)->items();
        $bulk('delete', $both, ['confirm' => 'DELETE']);
        self::assertSame($audit[0]->id, $store->auditLog($id)->items()[0]->id);
        self::assertNotNull($store->findDownload($id, $first));
        self::assertGreaterThan(0, DB::table('device_backup_chunks')->where('result_id', $first)->count());
        $bulk('unprotect', $both);
        $store->manageArchive($this->user, $id, $second, 'baseline');
        $bulk('delete', $both, ['confirm' => 'DELETE']);
        self::assertNotNull($store->findDownload($id, $first));
        $bulk('verify', $both);
        self::assertSame(2, $store->storageByDevice()->sum('queued_count'));
        $store->manageArchive($this->user, $id, $second, 'clear-baseline');
        $bulk('delete', $both, ['confirm' => 'DELETE']);
        self::assertNull($store->findDownload($id, $first));
        self::assertNull($store->findDownload($id, $second));
        self::assertSame('Archive deleted', $store->auditLog($id)->items()[0]->action);
    }

    public function testStatusFiltersTheResultsAndShowsRunCounts(): void {
        $store = new BackupStore();
        $run = $store->start();
        $store->record(['run_id' => $run, 'device_id' => 4, 'hostname' => 'one.example.test', 'status' => 'failed']);
        $store->record(['run_id' => $run, 'device_id' => 5, 'hostname' => 'two.example.test', 'status' => 'success']);
        $store->finish($run, true, 'not_sent');

        $view = (new BackupController())->status($this->request("/?run=$run&status=failed"));

        self::assertSame('device-backups::backup-status', $view->getName());
        $data = $view->getData();
        self::assertSame($run, $data['selectedRun']->id);
        self::assertSame(1, $data['runs']->items()[0]->failed);
        self::assertSame(1, $data['runs']->items()[0]->succeeded);
        self::assertSame(['one.example.test'], $data['results']->getCollection()->pluck('hostname')->all());
    }

    public function testWeeklyReportUsesSnapshotsAndShowsTheActualChangedLines(): void {
        $this->enableLayoutRendering();
        $device = $this->device(['hostname' => 'core-nokia.example.test', 'os' => 'timos']);
        $other = $this->device(['hostname' => 'unchanged.example.test', 'os' => 'timos']);
        $store = new BackupStore();
        $save = function (int $id, string $time, string $text) use ($store): array {
            $run = $store->start();
            DB::table('device_backup_runs')->where('id', $run)->update(['started_at' => $time]);
            $file = $this->path("$run.txt");
            $archive = $this->path("$run.zip");
            file_put_contents($file, $text);
            $checksum = Archives::zip($archive, $file, 'running-config.txt', 'test archive password');
            return $store->recordCapture([
                'run_id' => $run, 'device_id' => $id, 'hostname' => 'fixture.example.test',
                'profile' => 'timos', 'status' => 'success', 'sha256' => $checksum,
                'archive_bytes' => filesize($archive), 'content_sha256' => hash('sha256', $text),
            ], $archive, 0) + ['run' => $run];
        };
        $save($device->getKey(), '2026-12-02 12:00:00', "older configuration\n");
        $before = $save($device->getKey(), '2026-12-03 12:00:00', "# Built on Monday\nheader\n ntp clock-period 100\nntp server 192.0.2.1\npassword fixture-context\n");
        $updated = "# Built on Friday\nheader\n\tNTP clock-period 101\n# Generated at 08:30\nntp server 192.0.2.2\n# GeneratedOverride changed\npassword fixture-context\n";
        $save($device->getKey(), '2026-12-08 12:00:00', $updated);
        $save($other->getKey(), '2026-12-02 12:00:00', "# Built on Monday\nsame config\nntp clock-period 100\n# Generated yesterday\n# Finished MON DEC 28 00:00:13 2026 UTC\n");
        $save($other->getKey(), '2026-12-08 12:00:00', "# Built on Friday\nsame config\n# Generated today");
        $last = $save($device->getKey(), '2026-12-10 12:00:00', $updated);
        $later = $save($device->getKey(), '2026-12-12 12:00:00', "later configuration\n");

        $controller = new BackupController();
        $response = $controller->weeklyReport($this->request('/?run=' . $last['run'] . '&device=' . $device->getKey()));
        $data = $response->original->getData();
        self::assertSame(['changed' => 1, 'unchanged' => 1], $data['counts']);
        self::assertArrayNotHasKey($other->getKey(), $data['rows']);
        self::assertSame($before['id'], $data['selected']['previous']->id);
        self::assertSame($last['id'], $data['selected']['latest']->id);
        self::assertSame('unchanged', $last['status']);
        self::assertSame([
            'old' => ['number' => 2, 'text' => 'ntp server 192.0.2.1'],
            'new' => ['number' => 2, 'text' => 'ntp server 192.0.2.2'],
            'changed' => true,
        ], $data['comparison']['hunks'][0][1]);
        self::assertNull($data['comparison']['hunks'][0][2]['old']);
        self::assertSame('# GeneratedOverride changed', $data['comparison']['hunks'][0][2]['new']['text']);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString('clock-period', $response->getContent());
        self::assertStringNotContainsString('# Built on', $response->getContent());
        self::assertStringNotContainsString('# Generated ', $response->getContent());
        self::assertStringNotContainsString('fixture-context', $response->getContent());
        self::assertStringContainsString('password [redacted]', $response->getContent());

        $weekly = $response->getContent();
        self::assertStringContainsString('+ 2 added', $weekly);
        self::assertStringContainsString('− 1 removed', $weekly);
        self::assertStringContainsString('class="diff-line diff-added"', $weekly);
        self::assertStringContainsString('class="diff-line diff-removed"', $weekly);
        self::assertStringContainsString('Changes only', $weekly);
        self::assertStringContainsString('Stack lines', $weekly);
        self::assertStringContainsString('Full unified diff', $weekly);
        self::assertStringContainsString('From #' . $before['id'], $weekly);
        self::assertStringContainsString('To #' . $last['id'], $weekly);

        $manual = $controller->compare($other->getKey());
        self::assertSame('', $manual->original->getData()['diff']);

        $this->request('/?from=' . $before['id'] . '&to=' . $later['id']);
        $response = $controller->compare($device->getKey());
        $html = $response->getContent();
        self::assertStringContainsString('+ 1 added', $html);
        self::assertStringContainsString('− 3 removed', $html);
        self::assertStringContainsString('class="diff-line diff-added"', $html);
        self::assertStringContainsString('class="diff-line diff-removed"', $html);
        self::assertStringContainsString('Changes only', $html);
        self::assertStringContainsString('Stack lines', $html);
        self::assertStringNotContainsString('fixture-context', $html);
        $selected = $response->original->getData();
        self::assertStringContainsString('-ntp server 192.0.2.1', $selected['diff']);
        self::assertStringContainsString('+later configuration', $selected['diff']);
        self::assertStringNotContainsString('fixture-context', $selected['diff']);

        $archive = $this->path('unfiltered-export.zip');
        $store->export($before['id'], $archive);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive));
        $zip->setPassword('test archive password');
        self::assertStringContainsString('ntp clock-period 100', $zip->getFromName('running-config.txt'));
        $zip->close();
    }

    public function testBaselineAndNotesInHistoryAndComparisonDeviceScope(): void {
        $this->enableLayoutRendering();
        $pagination = new \ReflectionClass(\Illuminate\Pagination\Paginator::class);
        app('view')->addNamespace('pagination', dirname($pagination->getFileName()) . '/resources/views');
        app('router')->get('/device/{device}', static fn () => '')->name('device.overview');
        app('router')->getRoutes()->refreshNameLookups();
        $device = $this->device(['hostname' => 'edge.example.test']);
        $id = $device->getKey();
        self::assertTrue(Target::save($device, $this->enrollment()));
        $store = new BackupStore();
        $file = $this->path('sample.zip');
        file_put_contents($file, 'fixture');
        $data = [
            'run_id' => $store->start(), 'device_id' => $id, 'hostname' => 'edge.example.test',
            'profile' => 'timos', 'status' => 'success', 'sha256' => hash_file('sha256', $file),
            'archive_bytes' => filesize($file),
        ];
        $first = $store->record($data, $file);
        $store->record($data, $file);
        $foreign = $store->record(array_replace($data, ['device_id' => $id + 1]), $file);
        $this->user->username = 'network-admin';
        DB::table('device_backup_results')->where('id', $first)->update([
            'archive_reason' => 'Configuration changed', 'configuration_changed_at' => '2027-01-01 11:12:13',
        ]);
        $store->manageArchive($this->user, $id, $first, 'baseline');
        $store->manageArchive($this->user, $id, $first, 'notes', notes: 'Approved <change>');
        $controller = new BackupController();
        $this->request();
        $html = $controller->history($id, new ManualBackupRequests())->render();
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $actions = '//div[@class="backup-history-actions"]';
        foreach (['Download Latest Backup', 'Device Overview', 'Backup Settings'] as $title) {
            self::assertSame(1.0, $xpath->evaluate(
                "count($actions/a[@title='$title' and @aria-label='$title' and i[@aria-hidden='true'] and normalize-space(.)=''])"
            ));
        }
        self::assertSame(1.0, $xpath->evaluate("count($actions/form/button[@title='Run Backup'])"));
        self::assertSame(1.0, $xpath->evaluate(
            "count($actions/following-sibling::form[1][input[@type='file']]"
                . "/button[@title='Upload Backup' and @aria-label='Upload Backup' and i[@aria-hidden='true'] and normalize-space(.)=''])"
        ));
        self::assertStringContainsString('Known-good baseline', $html);
        self::assertStringContainsString('Approved &lt;change&gt;', $html);
        self::assertStringContainsString('Compare selected', $html);
        self::assertStringContainsString('form="bulk-archives"', $html);
        self::assertStringContainsString('Check integrity', $html);
        self::assertStringContainsString('fa fa-search', $html);
        self::assertStringContainsString('title="Queue an integrity check for archive #' . $first . '"', $html);
        self::assertStringContainsString('title="Download encrypted ZIP for archive #' . $first . '"', $html);
        self::assertStringContainsString('title="Manage archive #' . $first . '"', $html);
        self::assertStringContainsString('aria-controls="archive-editor-' . $first . '"', $html);
        self::assertMatchesRegularExpression('/<tr id="archive-editor-' . $first . '" hidden>\s*<td colspan="6">/', $html);
        self::assertStringContainsString('Manage archive #' . $first, $html);
        self::assertStringContainsString('network-admin (#1)', $html);
        self::assertStringContainsString('Notes added', $html);

        $this->session->put('preferences.timezone', 'UTC');
        $devices = $controller->devices($this->request(), new ManualBackupRequests())->render();
        self::assertStringContainsString('title="Last configuration change detected · 2027-01-01 11:12:13 UTC"', $devices);
        $history = $controller->history($id, new ManualBackupRequests())->render();
        self::assertStringContainsString('Last configuration change detected · 2027-01-01 11:12:13 UTC', $history);
        self::assertStringContainsString('Archive reason</strong> · Configuration changed', $history);
        foreach ([true => 'success', false => 'danger'] as $passed => $color) {
            DB::table('device_backup_results')->where('id', $first)->update([
                'integrity_checked_at' => '2026-12-26 10:15:30', 'integrity_passed' => $passed,
            ]);
            $html = $controller->history($id, new ManualBackupRequests())->render();
            $label = $passed ? 'Passed' : 'Failed';
            self::assertStringContainsString('type="submit" class="btn btn-' . $color . '"', $html);
            self::assertStringContainsString("Recheck integrity for archive #$first — $label on 2026-12-26 10:15:30 UTC", $html);
        }
        $controller->bulk($this->request('/', 'POST', ['action' => 'verify', 'archives' => [$first]]), $device);
        $html = $controller->history($id, new ManualBackupRequests())->render();
        self::assertStringContainsString("Integrity check queued for archive #$first — Failed on 2026-12-26 10:15:30 UTC", $html);
        self::assertStringContainsString('type="button" class="btn btn-danger"', $html);

        $store->manageArchive($this->user, $id, $first, 'protect');
        $storage = $controller->storage($this->request('/?search=' . $id));
        $usage = $storage->getData();
        self::assertSame(3 * filesize($file), $usage['bytes']);
        self::assertSame(filesize($file), $usage['protectedBytes']);
        self::assertSame(1, $usage['baselines']);
        self::assertSame(1, $usage['devices']->total());
        $html = $storage->render();
        self::assertStringContainsString('Backup storage', $html);
        self::assertStringContainsString('Check All Archives', $html);
        self::assertStringContainsString('Last integrity check: 2026-12-26 10:15:30 UTC', $html);
        $request = $this->request('/?search=' . $id, 'POST');
        $controller->verifyAll($request);
        $controller->verifyAll($request);
        self::assertSame(3, $controller->storage($this->request())->getData()['queued']);
        self::assertSame(3, DB::table('device_backup_audit')->where('action', 'Integrity check requested')
            ->where('username', 'network-admin')->count());
        $store->manageArchive($this->user, $id, $first + 1, 'delete');
        self::assertSame(2, $controller->storage($this->request())->getData()['archives']);

        $this->request("/?from=$first&to=$foreign");
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $controller->compare($id);
    }

    public function testDevicesAndHistoryIncludePendingRequestsForTheMatchingDevice(): void {
        $device = $this->device(['hostname' => 'test-edge.example.test']);
        $this->device(['hostname' => 'other.example.test']);
        self::assertTrue(Target::save($device, $this->enrollment()));
        $requests = new ManualBackupRequests();
        $id = $requests->enqueue($device->getKey());
        $controller = new BackupController();

        $view = $controller->devices($this->request('/?search=%20test-edge%20'), $requests);
        self::assertSame('device-backups::backup-devices', $view->getName());
        $data = $view->getData();
        self::assertSame([$device->getKey()], $data['devices']->getCollection()->modelKeys());
        self::assertTrue($data['devices']->items()[0]->backup_enrolled);
        self::assertSame($id, $data['pendingRequests'][$device->getKey()]->id);

        $view = $controller->history($device->getKey(), $requests);
        self::assertSame('device-backups::backup-device', $view->getName());
        $data = $view->getData();
        self::assertSame('device-backups', $data['plugin']->name);
        self::assertSame($device->hostname, $data['hostname']);
        self::assertSame($id, $data['manualRequest']->id);
        self::assertTrue($data['canStartBackup']);
    }

    public function testDevicesDefaultToCaseInsensitiveHostnameOrderAndCanReverseIt(): void {
        $this->device(['hostname' => 'Zulu-edge']);
        $this->device(['hostname' => 'alpha-edge']);
        $this->device(['hostname' => 'Bravo-edge']);
        $this->device(['hostname' => 'other']);
        $controller = new BackupController();
        $requests = new ManualBackupRequests();

        $default = $controller->devices($this->request(), $requests)->getData();
        self::assertSame('asc', $default['direction']);
        self::assertSame(['alpha-edge', 'Bravo-edge', 'other', 'Zulu-edge'], $default['devices']->pluck('hostname')->all());

        $reversed = $controller->devices($this->request('/?search=edge&direction=desc'), $requests)->getData();
        self::assertSame('desc', $reversed['direction']);
        self::assertSame(['Zulu-edge', 'Bravo-edge', 'alpha-edge'], $reversed['devices']->pluck('hostname')->all());
    }

    public function testStartRequiresEnrollmentAndAvoidsDuplicateQueuedRequests(): void {
        $device = $this->device();
        $requests = new ManualBackupRequests();
        $controller = new BackupController();
        $request = $this->request('/?from=devices&search=edge&page=2&direction=desc', 'POST');

        config(['device-backups.archive_password' => null]);
        $response = $controller->start($request, $device, $requests);
        self::assertStringContainsString('search=edge&page=2&direction=desc', $response->getTargetUrl());
        self::assertStringContainsString('ARCHIVE_PASSWORD', $this->session->get('error'));

        config(['device-backups.archive_password' => 'test archive password']);
        $controller->start($request, $device, $requests);
        self::assertStringContainsString('save its SSH settings', $this->session->get('error'));
        self::assertNull($requests->pending($device->getKey()));

        self::assertTrue(Target::save($device, $this->enrollment()));
        $controller->start($request, $device, $requests);
        self::assertStringContainsString('queued', $this->session->get('success'));
        $queued = $requests->pending($device->getKey());
        self::assertNotNull($queued);

        $controller->start($request, $device, $requests);
        self::assertStringContainsString('already queued', $this->session->get('info'));
        self::assertSame($queued->id, $requests->pending($device->getKey())->id);
        self::assertSame(1, DB::table('device_backup_runs')->count());
    }

    public function testUnenrolledDeviceCanUploadAndDownloadANativeConfiguration(): void {
        $password = 'saved ZIP test password';
        self::assertTrue((new PluginSettings())->saveArchivePassword($password));
        $device = $this->device(['os' => 'sensaphone-web600']);
        $controller = new BackupController();
        $contents = "\0WEB600 fixture\xff";
        $upload = function (string $data) use ($controller, $device): void {
            $request = $this->request('/', 'POST');
            $request->files->set('configuration', UploadedFile::fake()->createWithContent('programming.bin', $data));
            $response = $controller->upload($request, $device);
            self::assertStringEndsWith('/backups/devices/' . $device->getKey(), $response->getTargetUrl());
        };

        $upload('');
        self::assertStringContainsString('nonempty configuration', $this->session->get('error'));
        self::assertSame(0, DB::table('device_backup_runs')->count());

        $upload($contents);
        $upload($contents);
        self::assertNull(Target::revision($device));
        $store = new BackupStore();
        $backup = $store->latestWeb600Programming($device->getKey());
        self::assertSame(Web600Collector::PROGRAMMING_PROFILE, $backup->profile);
        self::assertNull($store->findDownload($device->getKey()));
        self::assertSame($backup->id, $store->findDownload($device->getKey(), $backup->id)->id);
        self::assertSame('unchanged', $store->results(device: $device->getKey())->items()[0]->status);
        self::assertSame(1, DB::table('device_backup_results')->whereNotNull('sha256')->count());

        $path = $this->path('uploaded.zip');
        $store->export($backup->id, $path);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        self::assertSame(ZipArchive::EM_AES_256, $zip->statName('programming.bin')['encryption_method']);
        $zip->setPassword($password);
        self::assertSame($contents, $zip->getFromName('programming.bin'));
        $zip->close();
    }

    public function testDownloadsVerifiedArchivesAndRejectsCorruptOrUnknownResults(): void {
        $device = $this->device(['sysName' => 'edge-1.example.test']);
        [$id, $archive] = $this->storedArchive($device);
        $controller = new BackupController();

        foreach ([$controller->latest($device->getKey()), $controller->download($device->getKey(), $id)] as $response) {
            self::assertSame('application/zip', $response->headers->get('Content-Type'));
            self::assertStringContainsString('edge-1.', $response->headers->get('Content-Disposition'));
            ob_start();
            try {
                $response->sendContent();
                self::assertSame(file_get_contents($archive), ob_get_contents());
            } finally {
                ob_end_clean();
            }
        }

        $this->assertHttpError(404, fn () => $controller->download($device->getKey(), $id + 1));
        DB::table('device_backup_chunks')->where('result_id', $id)->update(['payload' => 'damaged']);
        $this->assertHttpError(503, fn () => $controller->download($device->getKey(), $id));
    }

    public function testStatusAndDeviceListRedirectWhenBackupQueriesFail(): void {
        $controller = new BackupController();
        Schema::drop('device_backup_chunks');
        Schema::drop('device_backup_results');

        $response = $controller->status($this->request());
        self::assertStringEndsWith('/plugin/device-backups/settings', $response->getTargetUrl());
        self::assertStringContainsString('Could not load', $this->session->get('error'));

        $this->device();
        $response = $controller->devices($this->request(), new ManualBackupRequests());
        self::assertStringEndsWith('/plugin/device-backups/settings', $response->getTargetUrl());
    }
}
