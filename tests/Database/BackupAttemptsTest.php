<?php

namespace DRP\DeviceBackups\Tests\Database;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DRP\DeviceBackups\Backup\BackupSchedule;
use DRP\DeviceBackups\Controllers\BackupScheduleController;
use DRP\DeviceBackups\PluginSettings;
use Dom\HTMLDocument;
use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\ManualBackupRequests;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Controllers\BackupController;
use DRP\DeviceBackups\Helper;
use DRP\DeviceBackups\Tests\Support\PluginTestCase;
use DRP\DeviceBackups\Tests\Support\UserFixture;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

final class BackupAttemptsTest extends PluginTestCase {
    public function testCoverageFiltersAndFailedRunRetries(): void {
        app('view')->share('errors', new ViewErrorBag());
        $this->registerViewFixtures();
        $store = new BackupStore();
        $requests = new ManualBackupRequests();
        $controller = new BackupController();
        $run = $store->start();
        foreach (['first', 'second', 'disabled', 'ok', 'new', 'unenrolled'] as $name) {
            $device = $this->device(['hostname' => "$name.example.test", 'disabled' => $name === 'disabled']);
            $ids[$name] = $device->getKey();
            if ($name === 'unenrolled') {
                continue;
            }
            self::assertTrue(Target::save($device, $this->enrollment()));
            if ($name === 'new') {
                continue;
            }
            $data = ['run_id' => $run, 'device_id' => $device->getKey(), 'hostname' => $device->hostname];
            $store->record($data + ['profile' => 'ios', 'status' => $name === 'ok' ? 'unchanged' : 'failed']);
            if ($name === 'first') {
                $store->record($data + ['profile' => 'upload', 'status' => 'success']);
            }
        }
        $controller->retry($requests, $run);
        self::assertNull($requests->pending($ids['first']));
        $store->finish($run, true, 'sent');
        $html = $this->backupStatus(['run' => $run])->render();
        self::assertStringContainsString('Retry all failed devices in run', $html);
        self::assertStringContainsString('Retry backup for first.example.test', $html);
        self::assertStringContainsString('1 of 5 enabled devices', $html);
        foreach (['failed' => ['first', 'second'], 'covered' => ['ok'], 'disabled' => ['disabled'],
            'unenrolled' => ['unenrolled'], 'never' => ['new'], 'failed&search=first' => ['first']] as $filter => $names) {
            $view = $controller->devices($this->request('/?filter=' . $filter), $requests);
            self::assertSame(array_map(fn($name) => $ids[$name], $names), $view->getData()['devices']->getCollection()->modelKeys());
        }
        $controller->retry($requests, $run, $ids['ok']);
        self::assertNull($requests->pending($ids['ok']));
        $controller->retry($requests, $run, $ids['first']);
        self::assertNotNull($requests->pending($ids['first']));
        self::assertNull($requests->pending($ids['second']));
        $controller->retry($requests, $run);
        $controller->retry($requests, $run);
        self::assertNotNull($requests->pending($ids['second']));
        self::assertNull($requests->pending($ids['disabled']));
        self::assertSame(2, DB::table('device_backup_runs')->where('status', 'queued')->count());
        self::assertSame('failed', $store->findRun($run)->status);
    }

    public function testScheduleSavesWarningSettingsWhilePaused(): void {
        $this->enableLayoutRendering();
        $controller = new BackupScheduleController();
        $controller->update($this->request('/', 'POST', [
            'enabled' => '0', 'days' => [1, 5], 'time' => '18:00', 'timezone' => 'UTC',
            'grace_minutes' => '45', 'queue_minutes' => '25',
        ]));
        $schedule = BackupSchedule::fromSettings((new PluginSettings())->all());
        self::assertNull($schedule->dueSince());
        self::assertSame(45, $schedule->graceMinutes);
        self::assertSame(25, $schedule->queueMinutes);
        self::assertStringContainsString('Dashboard warnings', $controller->edit()->render());
    }

    public function testOverdueFilterUsesLocalScheduleGraceAndCollectedAttemptsOnly(): void {
        app('view')->share('errors', new ViewErrorBag());
        $this->registerViewFixtures();
        $settings = ['enabled' => true, 'days' => [5], 'time' => '18:00', 'timezone' => 'America/Chicago',
            'grace_minutes' => 30, 'queue_minutes' => 12];
        $this->plugin(['backup_schedule' => $settings]);
        $device = $this->device(['hostname' => 'stale.example.test']);
        $disabled = $this->device(['hostname' => 'disabled.example.test', 'disabled' => true]);
        $this->device(['hostname' => 'unenrolled.example.test']);
        foreach ([$device, $disabled] as $target) {
            self::assertTrue(Target::save($target, $this->enrollment()));
        }
        $store = new BackupStore();
        $data = ['device_id' => $device->getKey(), 'hostname' => $device->hostname, 'status' => 'success', 'profile' => 'ios'];
        $run = $store->start();
        DB::table('device_backup_runs')->where('id', $run)->update(['started_at' => '2026-12-26 00:05:00']);
        $store->record($data + ['run_id' => $run]);
        $schedule = BackupSchedule::fromSettings(['backup_schedule' => $settings]);
        CarbonImmutable::withTestNow('2027-01-02 00:29:00 UTC', function () use ($store, $schedule): void {
            self::assertTrue($store->overdueDevices($schedule)->isEmpty());
        });
        CarbonImmutable::withTestNow('2027-01-02 00:30:00 UTC', function () use ($store, $data, $schedule): void {
            self::assertSame('2027-01-02 00:00:00', $schedule->dueSince()->toDateTimeString());
            $run = $store->start();
            DB::table('device_backup_runs')->where('id', $run)->update(['started_at' => '2027-01-02 00:05:00']);
            $store->record(['run_id' => $run, 'profile' => 'upload'] + $data);
            $store->record(['run_id' => $run, 'status' => 'failed'] + $data);
            self::assertStringContainsString('Overdue backups · 1 device', $this->backupStatus([])->render());
            $view = (new BackupController())->devices($this->request('/?overdue=1'), new ManualBackupRequests());
            self::assertSame([$data['device_id']], $view->getData()['devices']->getCollection()->modelKeys());
            self::assertStringContainsString('Last successful collection', $view->render());
            $store->record(['run_id' => $run, 'status' => 'unchanged'] + $data);
            self::assertTrue($store->overdueDevices($schedule)->isEmpty());
        });
    }

    public function testOnlyLatePendingWorkTriggersQueueWarnings(): void {
        $this->registerViewFixtures();
        $device = $this->device(['hostname' => 'queued.example.test']);
        [$id] = $this->storedArchive($device);
        $run = (new ManualBackupRequests())->enqueue($device->getKey());
        $store = new BackupStore();
        $result = DB::table('device_backup_results')->where('id', $id);
        $result->update(['integrity_requested_at' => now('UTC'), 'sftp_due_at' => now('UTC')->addHour()]);
        self::assertSame([], $store->queueWarnings(15, true));
        $past = now('UTC')->subMinutes(16);
        $result->update(['integrity_requested_at' => $past]);
        DB::table('device_backup_runs')->where('id', $run)->update(['requested_at' => $past]);
        self::assertSame(['Backup requests', 'Integrity checks'], array_keys($store->queueWarnings(15, true)));
        $result->update(['sftp_due_at' => $past]);
        self::assertCount(2, $store->queueWarnings(15, false));
        self::assertCount(3, $store->queueWarnings(15, true));
        self::assertSame([], $store->queueWarnings(20, true));
        self::assertStringContainsString('Possible queue stall', $this->backupStatus([])->render());
        $storage = (new BackupController())->storage($this->request())->render();
        self::assertStringContainsString('Integrity checks · 1 waiting', $storage);
        self::assertStringNotContainsString('Backup requests ·', $storage);
        $result->update(['integrity_requested_at' => null, 'sftp_due_at' => null]);
        $store->finish($run, false, 'not_sent');
        self::assertSame([], $store->queueWarnings(15, true));
    }

    public function testSearchMatchesEverySearchFieldAndTreatsWildcardsLiterally(): void {
        $store = new BackupStore();
        $run = $store->start();
        $store->record([
            'run_id' => $run, 'device_id' => 1, 'hostname' => 'edge-01.example.test',
            'profile' => 'edgeos', 'status' => 'failed', 'error' => 'Transfer reached 50%_done!',
        ]);
        $store->record([
            'run_id' => $run, 'device_id' => 2, 'hostname' => 'edge-02.example.test',
            'profile' => 'ios', 'status' => 'failed', 'error' => 'Transfer reached 50XXdone!',
        ]);

        foreach (['EDGE-01', '  EdgeOS  ', '50%_DONE!'] as $search) {
            $results = $this->backupStatus(['search' => $search])->getData()['results'];
            self::assertSame([1], $results->getCollection()->pluck('device_id')->all());
        }
        self::assertCount(0, $this->backupStatus(['search' => 'missing'])->getData()['results']->items());
    }

    public function testMalformedSearchAndSortUseDefaults(): void {
        $data = $this->backupStatus([
            'search' => ['edge'], 'profile' => ['ios'], 'sort' => ['device'], 'direction' => 'invalid',
        ])->getData();

        self::assertSame('', $data['search']);
        self::assertNull($data['profile']);
        self::assertSame('started', $data['sort']);
        self::assertSame('desc', $data['direction']);
        self::assertSame('started', $this->backupStatus(['sort' => 'archive'])->getData()['sort']);
    }

    public function testRefreshControlTracksVisiblePendingWork(): void {
        $this->registerViewFixtures();
        $store = new BackupStore();
        $run = $store->start();
        $status = fn() => HTMLDocument::createFromString($this->backupStatus([])->render(), LIBXML_NOERROR);
        $document = $status();
        $control = $document->querySelector('[data-refresh-view="backup-status"]');
        self::assertNotNull($control->querySelector('[data-countdown][aria-hidden="true"]'));
        self::assertNotNull($control->querySelector('[data-last-refresh][hidden]'));
        self::assertSame('15', $control->querySelector('option[selected]')->getAttribute('value'));
        self::assertNotNull($control->querySelector('option[value="0"]'));
        self::assertNotNull($document->querySelector('.device-backups-panel [data-backup-pending]'));
        $store->finish($run, false, 'sent');
        self::assertNull($status()->querySelector('.device-backups-panel [data-backup-pending]'));

        $device = $this->device();
        [$id] = $this->storedArchive($device);
        $store->manageArchive($this->user, $device->getKey(), $id, 'verify');
        self::assertNotNull($status()->querySelector('button[data-backup-pending]'));
        $store->verifyStoredArchive($store->findDownload($device->getKey(), $id));
        self::assertNull($status()->querySelector('.device-backups-panel [data-backup-pending]'));
    }

    public function testStatusIntegrityButtonsAndRecheck(): void {
        $this->registerViewFixtures();
        $this->session->put('preferences.timezone', 'America/Chicago');
        $device = $this->device();
        [$id] = $this->storedArchive($device);
        foreach ([1 => ['success', 'check', 'Passed'], 0 => ['danger', 'times', 'Failed']] as $passed => [$color, $icon, $label]) {
            DB::table('device_backup_results')->where('id', $id)->update([
                'integrity_checked_at' => '2026-12-29 12:00:00', 'integrity_passed' => $passed,
            ]);
            $document = HTMLDocument::createFromString($this->backupStatus(['status' => 'success'])->render(), LIBXML_NOERROR);
            $button = $document->querySelector("#backup-attempts button.btn-$color .fa-$icon")->parentElement;
            self::assertSame("Recheck integrity for archive #$id — $label on 2026-12-29 06:00:00 CST", $button->getAttribute('title'));
            self::assertSame('verify', $button->getAttribute('value'));
            self::assertSame('status', $button->parentElement->querySelector('input[name="from"]')->getAttribute('value'));
        }
        $response = (new BackupController())->bulk($this->request('/', 'POST', [
            'from' => 'status', 'action' => 'verify', 'archives' => [$id], 'status' => 'success', 'page' => 2,
        ]), $device);
        self::assertStringContainsString('status=success&page=2#backup-attempts', $response->getTargetUrl());
        self::assertNotNull((new BackupStore())->findDownload($device->getKey(), $id)->integrity_requested_at);
    }

    public function testWeeklySummaryUsesCompletedRunsAndKeepsOlderLastSuccess(): void {
        $this->registerViewFixtures();
        $store = new BackupStore();
        self::assertNull($store->statusSummary()['rate']);
        self::assertNull($store->statusSummary()['last']);
        $old = $store->start();
        $recent = $store->start();
        $running = $store->start();
        $store->finish($old, false, 'sent');
        DB::table('device_backup_runs')->where('id', $old)->update(['finished_at' => now('UTC')->subDays(8)]);
        foreach ([$old => ['success'], $recent => ['success', 'unchanged', 'failed'], $running => ['failed']] as $run => $states) {
            foreach ($states as $index => $state) {
                $store->record(['run_id' => $run, 'device_id' => $index + 1, 'hostname' => 'edge', 'status' => $state]);
            }
        }
        $store->finish($recent, true, 'sent');
        $view = $this->backupStatus(['status' => 'failed', 'runs_page' => 2]);
        $summary = $view->getData()['summary'];
        self::assertSame(66.7, $summary['rate']);
        self::assertSame(1, $summary['unchanged']);
        self::assertSame(1, $summary['failed']);
        self::assertSame($old, $summary['last']->id);
        $document = HTMLDocument::createFromString($view->render(), LIBXML_NOERROR);
        self::assertCount(4, $document->querySelectorAll('.backup-summary dd'));
        self::assertStringContainsString("run=$old#backup-attempts", $document->querySelector('.backup-summary a')->getAttribute('href'));
    }

    public function testCompactManualRunAndDuration(): void {
        $this->registerViewFixtures();
        $run = (new BackupStore())->start();
        DB::table('device_backup_runs')->where('id', $run)->update([
            'requested_device_id' => 18, 'requested_at' => '2026-12-28 23:58:00',
            'started_at' => '2026-12-28 23:59:30', 'finished_at' => '2026-12-29 00:00:35', 'status' => 'success',
        ]);
        $document = HTMLDocument::createFromString($this->backupStatus(['run' => $run])->render(), LIBXML_NOERROR);
        $row = $document->querySelector('tbody tr');
        self::assertSame("#$run", trim($row->querySelector('td')->textContent));
        self::assertSame("Manual run #$run · Device #18", $row->querySelector('a')->getAttribute('title'));
        self::assertSame('1m 05s', trim($row->querySelector('td:nth-child(4)')->textContent));
        self::assertStringContainsString('Device #18', $document->querySelector('#backup-attempts')->textContent);
        self::assertSame('—', Helper::runDuration('2026-12-28 00:00:00', null));
        self::assertSame('37s', Helper::runDuration('2026-12-28 00:00:00', '2026-12-28 00:00:37'));
        self::assertSame('25h 02m 03s', Helper::runDuration('2026-12-28 00:00:00', '2026-12-29 01:02:03'));
    }

    public function testPositiveCountsFilterAttemptsByRunAndOutcome(): void {
        $this->registerViewFixtures();
        $store = new BackupStore();
        $run = $store->start();
        $columns = [6 => 'success', 7 => 'unchanged', 8 => 'failed'];
        foreach ($columns as $device => $outcome) {
            $store->record(['run_id' => $run, 'device_id' => $device, 'hostname' => 'edge', 'status' => $outcome]);
        }
        $store->finish($run, true, 'sent');
        $store->finish($store->start(), false, 'sent');
        $view = $this->backupStatus(['search' => 'other', 'status' => 'success']);
        $document = HTMLDocument::createFromString($view->render(), LIBXML_NOERROR);
        foreach ($columns as $column => $outcome) {
            $links = $document->querySelectorAll("tbody td:nth-child($column) a");
            self::assertCount(1, $links);
            self::assertSame('1', $links[0]->textContent);
            $url = $links[0]->getAttribute('href');
            self::assertStringEndsWith('#backup-attempts', $url);
            parse_str(parse_url($url, PHP_URL_QUERY), $filters);
            self::assertSame((string) $run, $filters['run']);
            self::assertSame($outcome, $filters['status']);
            self::assertArrayNotHasKey('search', $filters);
            $results = $this->backupStatus($filters)->getData()['results'];
            self::assertSame([$outcome], $results->getCollection()->pluck('status')->all());
        }
    }

    public function testRunBadgesAndReportEmailIcons(): void {
        $this->registerViewFixtures();
        $store = new BackupStore();
        $states = [
            'sent' => ['sent', '#24833c'],
            'not_sent' => ['not sent', '#c9302c'],
            'failed' => ['delivery failed', '#c9302c'],
            'not_configured' => ['not configured', '#c79500'],
            'pending' => ['pending', '#707780'],
        ];
        foreach ($states as $state => $expected) {
            $store->finish($store->start(), $state === 'failed', $state, $state === 'not_configured' ? null : $state);
        }
        $document = HTMLDocument::createFromString($this->backupStatus([])->render(), LIBXML_NOERROR);
        foreach ($states as $state => [$description, $color]) {
            $alert = 'Change alert ' . $description;
            $bell = $document->querySelector('.fa-bell[title="' . $alert . '"]');
            self::assertNotNull($bell);
            self::assertSame($alert, $bell->getAttribute('aria-label'));
            self::assertSame('color: ' . $color, $bell->getAttribute('style'));
            $label = 'Report email ' . $description;
            $icon = $document->querySelector('.fa-envelope[title="' . $label . '"]');
            self::assertNotNull($icon);
            self::assertSame($label, $icon->getAttribute('aria-label'));
            self::assertSame('color: ' . $color, $icon->getAttribute('style'));
        }
        $success = $document->querySelector('.label-success');
        $failed = $document->querySelector('.label-danger');
        self::assertSame('Success', trim($success->textContent));
        self::assertSame('Failed', trim($failed->textContent));
        self::assertSame($success->getAttribute('style'), $failed->getAttribute('style'));
    }

    public function testQueuedCheckTooltip(): void {
        $this->registerViewFixtures();
        $device = $this->device();
        [$id] = $this->storedArchive($device);
        (new BackupStore())->manageArchive($this->user, $device->getKey(), $id, 'verify');
        $document = HTMLDocument::createFromString($this->backupStatus([])->render(), LIBXML_NOERROR);
        $clock = $document->querySelector('#backup-attempts button[aria-disabled="true"] .fa-clock-o');
        self::assertNotNull($clock);
        $label = "Integrity check queued for archive #$id";
        self::assertSame($label, $clock->parentElement->getAttribute('title'));
        self::assertSame($label, $clock->parentElement->getAttribute('aria-label'));
    }

    public function testStatusFiltersAndRendersUnchangedAttempts(): void {
        $this->registerViewFixtures();
        $store = new BackupStore();
        $run = $store->start();
        $attempt = ['run_id' => $run, 'device_id' => 1, 'hostname' => 'edge-01', 'profile' => 'ios'];
        $store->record($attempt + ['status' => 'success']);
        $id = $store->record($attempt + ['status' => 'unchanged']);
        $store->finish($run, false, 'not_sent');

        $view = $this->backupStatus(['status' => 'unchanged']);
        self::assertSame([$id], $view->getData()['results']->getCollection()->pluck('id')->all());
        $document = HTMLDocument::createFromString($view->render(), LIBXML_NOERROR);
        $row = $document->querySelector('#backup-attempts tbody tr');
        self::assertSame('No change', trim($row->querySelector('.backup-status-badge')->textContent));
        self::assertNull($row->querySelector('a[aria-label="Download Backup"]'));

        $all = HTMLDocument::createFromString($this->backupStatus([])->render(), LIBXML_NOERROR);
        self::assertSame(
            ['No change', 'Success'],
            array_map(static fn ($badge) => trim($badge->textContent), iterator_to_array(
                $all->querySelectorAll('#backup-attempts tbody .backup-status-badge'),
            )),
        );
    }

    #[DataProvider('sortColumns')]
    public function testSortColumnsUseTheCorrespondingDatabaseValues(string $column, array $ascending): void {
        $store = new BackupStore();
        $older = $store->start();
        $newer = $store->start();
        DB::table('device_backup_runs')->where('id', $older)->update(['started_at' => '2026-01-01 10:00:00']);
        DB::table('device_backup_runs')->where('id', $newer)->update(['started_at' => '2026-01-02 10:00:00']);
        $store->record([
            'run_id' => $newer, 'device_id' => 1, 'hostname' => 'a-edge',
            'profile' => 'timos', 'status' => 'success', 'error' => 'Z details',
        ]);
        $store->record([
            'run_id' => $older, 'device_id' => 2, 'hostname' => 'z-edge',
            'profile' => 'ios', 'status' => 'failed', 'error' => 'A details',
        ]);

        $forward = $this->backupStatus(['sort' => $column, 'direction' => 'asc'])->getData()['results'];
        $reverse = $this->backupStatus(['sort' => $column, 'direction' => 'desc'])->getData()['results'];

        self::assertSame($ascending, $forward->getCollection()->pluck('device_id')->all());
        self::assertSame(array_reverse($ascending), $reverse->getCollection()->pluck('device_id')->all());
    }

    public static function sortColumns(): array {
        return [
            'device' => ['device', [1, 2]],
            'run started' => ['started', [2, 1]],
            'profile' => ['profile', [2, 1]],
            'status' => ['status', [2, 1]],
        ];
    }

    public function testSearchSortAndRunFiltersApplyBeforePagination(): void {
        $store = new BackupStore();
        $otherRun = $store->start();
        $run = $store->start();
        for ($device = 1; $device <= 27; $device++) {
            $store->record([
                'run_id' => $run, 'device_id' => $device, 'hostname' => sprintf('edge-%02d', $device),
                'profile' => 'ios', 'status' => 'failed',
            ]);
        }
        $store->record(['run_id' => $otherRun, 'device_id' => 28, 'hostname' => 'edge-00', 'profile' => 'ios', 'status' => 'failed']);
        $store->record(['run_id' => $run, 'device_id' => 29, 'hostname' => 'edge-99', 'profile' => 'ios', 'status' => 'success']);
        $store->record(['run_id' => $run, 'device_id' => 30, 'hostname' => 'edge-00', 'profile' => 'nxos', 'status' => 'failed']);
        $store->record(['run_id' => $run, 'device_id' => 31, 'hostname' => 'branch-01', 'profile' => 'ios', 'status' => 'failed']);

        $query = [
            'run' => $run, 'status' => 'failed', 'profile' => 'ios', 'search' => 'edge-',
            'sort' => 'device', 'direction' => 'asc',
        ];
        $data = $this->backupStatus($query)->getData();
        self::assertSame(['ios', 'nxos'], $data['profiles']);
        $page = $data['results'];
        self::assertSame(range(1, 25), $page->getCollection()->pluck('device_id')->all());
        $nextUrl = parse_url($page->nextPageUrl());
        parse_str($nextUrl['query'], $nextQuery);
        self::assertSame(array_map('strval', $query + ['page' => 2]), $nextQuery);
        self::assertSame('backup-attempts', $nextUrl['fragment']);
        self::assertSame([26, 27], $this->backupStatus($nextQuery)->getData()['results']->getCollection()->pluck('device_id')->all());
        $descending = $this->backupStatus(array_replace($query, ['direction' => 'desc']))->getData()['results'];
        self::assertSame(range(27, 3), $descending->getCollection()->pluck('device_id')->all());
    }

    public function testAttemptsRenderSortableHeadingsAndLocalTime(): void {
        $this->registerViewFixtures();
        $this->session->put('preferences.timezone', 'America/Chicago');
        $store = new BackupStore();
        $run = $store->start();
        DB::table('device_backup_runs')->where('id', $run)->update(['started_at' => '2026-11-24 00:00:01']);
        $id = $store->record([
            'run_id' => $run, 'device_id' => 1, 'hostname' => 'edge-01', 'profile' => 'ios', 'status' => 'failed',
            'error' => 'Timed out waiting for <device>.',
        ]);
        $query = [
            'run' => $run, 'status' => 'failed', 'profile' => 'ios', 'search' => 'IOS',
            'sort' => 'device', 'direction' => 'asc', 'runs_page' => 2,
        ];

        $view = $this->backupStatus($query);
        $document = HTMLDocument::createFromString($view->render(), LIBXML_NOERROR);
        $attempts = $document->querySelector('#backup-attempts');
        self::assertSame('IOS', $attempts->querySelector('input[type=search]')->getAttribute('value'));
        self::assertSame('ios', $attempts->querySelector('select[name=profile] option[selected]')->getAttribute('value'));
        $clearUrl = parse_url($attempts->querySelector('.btn-link')->getAttribute('href'));
        parse_str($clearUrl['query'], $clearQuery);
        self::assertSame(['sort' => 'device', 'direction' => 'asc', 'runs_page' => '2'], $clearQuery);
        self::assertSame(
            ['Device', 'Run started', 'Profile', 'Status', 'Archive'],
            array_map(static fn ($heading) => trim($heading->textContent), iterator_to_array($attempts->querySelectorAll('th'))),
        );
        self::assertCount(4, $attempts->querySelectorAll('th a'));
        $attempt = $attempts->querySelector('tbody tr');
        self::assertCount(5, $attempt->querySelectorAll('td'));
        $toggle = $attempt->querySelector('button[data-backup-details-toggle]');
        self::assertSame('Failed', trim($toggle->textContent));
        self::assertSame('false', $toggle->getAttribute('aria-expanded'));
        self::assertSame("backup-details-$id", $toggle->getAttribute('aria-controls'));
        $details = $attempts->querySelector("tbody tr + tr#backup-details-{$id}[hidden]");
        self::assertSame('5', $details->querySelector('td')->getAttribute('colspan'));
        self::assertStringContainsString('Timed out waiting for <device>.', $details->textContent);
        self::assertNull($details->querySelector('device'));
        self::assertStringContainsString('2026-11-23 18:00:01', $attempts->querySelector('tbody')->textContent);

        $heading = $attempts->querySelector('th[aria-sort=ascending] a');
        self::assertSame('Device', trim($heading->textContent));
        $sortUrl = parse_url($heading->getAttribute('href'));
        parse_str($sortUrl['query'], $sortQuery);
        self::assertSame(array_map('strval', array_replace($query, ['direction' => 'desc'])), $sortQuery);
        self::assertSame('backup-attempts', $sortUrl['fragment']);

        $empty = $this->backupStatus(['search' => 'missing'])->render();
        self::assertStringContainsString('<td colspan="5">No backup attempts found.</td>', $empty);
        self::assertSame('started', $this->backupStatus(['sort' => 'details'])->getData()['sort']);

        $history = app('view')->make('device-backups::partials.backup-results', [
            'showDevice' => false,
            'results' => $store->results(device: 1),
        ])->render();
        $historyDocument = HTMLDocument::createFromString($history, LIBXML_NOERROR);
        self::assertCount(0, $historyDocument->querySelectorAll('th a'));
        self::assertSame('Run', trim($historyDocument->querySelector('th')->textContent));
    }

    public function testDeviceHistorySortsRunNumbersAndShowsViewerTime(): void {
        $this->registerViewFixtures();
        $this->session->put('preferences.timezone', 'America/Chicago');
        $device = $this->device(['hostname' => 'edge-01']);
        $store = new BackupStore();
        $first = $store->start();
        $second = $store->start();
        DB::table('device_backup_runs')->where('id', $first)->update(['started_at' => '2026-11-24 00:00:01']);
        $result = ['device_id' => $device->getKey(), 'hostname' => $device->hostname, 'status' => 'failed'];
        $store->record($result + ['run_id' => $first]);
        $store->record($result + ['run_id' => $second]);
        $this->request('/?sort=run&direction=asc');
        $view = (new BackupController())->history($device->getKey(), new ManualBackupRequests());

        self::assertSame([$first, $second], $view->getData()['results']->getCollection()->pluck('run_id')->all());
        $document = HTMLDocument::createFromString($view->with('errors', new ViewErrorBag())->render(), LIBXML_NOERROR);
        $table = $document->querySelector('#backup-attempts table');
        self::assertCount(5, $table->querySelectorAll('th a'));
        self::assertStringContainsString('2026-11-23 18:00:01', $table->querySelector('tbody tr')->textContent);
        $runHeading = $table->querySelector('th[aria-sort=ascending] a');
        self::assertSame('Run', trim($runHeading->textContent));
        self::assertSame(route('device-backups.backups.history', [
            'device' => $device->getKey(), 'sort' => 'run', 'direction' => 'desc',
        ]) . '#backup-attempts', $runHeading->getAttribute('href'));
    }

    public function testLocalTimePreservesTheInstantAndFallsBackToAppTimezone(): void {
        config(['app.timezone' => 'America/Chicago']);
        $timestamp = new DateTimeImmutable('2026-07-24T01:00:00+02:00');
        self::assertSame('2026-07-23 18:00:00', Helper::localTime($timestamp));
        self::assertSame('—', Helper::localTime(null));

        $this->session->put('preferences.timezone', 'America/New_York');
        self::assertSame('2026-07-23 19:00:00 EDT', Helper::localTime($timestamp, 'Y-m-d H:i:s T'));
    }

    public function testComparisonShowsEscapedChangesFromTheTwoLatestRetainedBackups(): void {
        $this->registerViewFixtures();
        $device = $this->device();
        $store = new BackupStore();
        $this->recordConfig($store, $device->getKey(), "hostname expired\n");
        $previous = $this->recordConfig($store, $device->getKey(), "hostname old\n");
        $store->record([
            'run_id' => $store->start(), 'device_id' => $device->getKey(),
            'hostname' => $device->hostname, 'profile' => 'ios', 'status' => 'failed',
        ]);
        $latest = $this->recordConfig($store, $device->getKey(), "hostname <script>\n", 2);
        $this->recordConfig($store, $device->getKey() + 1, "hostname other-device\n");
        $controller = new BackupController();

        $history = $controller->history($device->getKey(), new ManualBackupRequests());
        $historyHtml = $history->with('errors', new ViewErrorBag())->render();
        self::assertStringContainsString(route('device-backups.backups.compare', ['device' => $device->getKey()]), $historyHtml);
        self::assertStringContainsString('Compare Latest with Previous', $historyHtml);

        $response = $controller->compare($device->getKey());
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        $html = $response->getContent();
        self::assertStringContainsString("Run #$previous", $html);
        self::assertStringContainsString("Run #$latest", $html);
        self::assertStringContainsString('-hostname old', $html);
        self::assertStringContainsString('+hostname &lt;script&gt;', $html);
        self::assertStringNotContainsString('+hostname <script>', $html);
        self::assertStringNotContainsString('hostname expired', $html);
        self::assertStringNotContainsString('hostname other-device', $html);
    }

    public function testComparisonHandlesInsufficientBackupsAndIdenticalConfigurations(): void {
        $this->registerViewFixtures();
        $device = $this->device();
        $store = new BackupStore();
        $controller = new BackupController();
        $this->recordConfig($store, $device->getKey(), "hostname same\r\n");
        $this->assertHttpError(404, fn () => $controller->compare($device->getKey()));

        $this->recordConfig($store, $device->getKey(), "hostname same\n");
        $response = $controller->compare($device->getKey());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('No configuration changes.', $response->getContent());
    }

    public function testComparesRouterOsConfigurationExports(): void {
        $this->registerViewFixtures();
        $device = $this->device(['os' => 'routeros']);
        $store = new BackupStore();
        $this->recordConfig($store, $device->getKey(), "/system identity\nset name=old\n", profile: 'routeros');
        $this->recordConfig($store, $device->getKey(), "/system identity\nset name=new\n", profile: 'routeros');

        $response = (new BackupController())->compare($device->getKey());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('-set name=old', $response->getContent());
        self::assertStringContainsString('+set name=new', $response->getContent());
    }

    public function testNetonixConfigurationCanBeDownloadedWithoutExposingCredentialsInABrowserDiff(): void {
        $this->registerViewFixtures();
        $device = $this->device(['os' => 'netonix']);
        $store = new BackupStore();
        $this->recordConfig($store, $device->getKey(), '{"Credentials_Password":"old-fixture"}', profile: 'netonix');
        $this->recordConfig($store, $device->getKey(), '{"Credentials_Password":"new-fixture"}', profile: 'netonix');
        $controller = new BackupController();

        self::assertSame('application/zip', $controller->latest($device->getKey())->headers->get('Content-Type'));
        $response = $controller->compare($device->getKey());
        self::assertSame(422, $response->getStatusCode());
        self::assertStringNotContainsString('old-fixture', $response->getContent());
        self::assertStringNotContainsString('new-fixture', $response->getContent());
    }

    public function testComparisonRequiresDeviceVisibility(): void {
        $device = $this->device();
        $this->user = new UserFixture(['id' => 2, 'role' => 'admin', 'hiddenDevice' => $device->getKey()]);

        $this->expectException(AuthorizationException::class);
        (new BackupController())->compare($device->getKey());
    }

    public function testComparisonDoesNotShowConfigurationWhenDecryptionFails(): void {
        $this->registerViewFixtures();
        $device = $this->device();
        $store = new BackupStore();
        $this->recordConfig($store, $device->getKey(), "hostname previous\n");
        $this->recordConfig($store, $device->getKey(), "hostname latest\n");
        $controller = new BackupController();
        config(['device-backups.archive_password' => 'wrong password']);
        $response = $controller->compare($device->getKey());
        self::assertSame(422, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertStringContainsString('Could not decrypt the configuration', $response->getContent());
        self::assertStringNotContainsString('hostname latest', $response->getContent());
        self::assertStringNotContainsString('hostname previous', $response->getContent());
    }

    private function recordConfig(BackupStore $store, int $device, string $configuration, int $archiveLimit = 0, string $profile = 'ios'): int {
        $run = $store->start();
        $source = $this->path("config-$run.txt");
        $archive = $this->path("archive-$run.zip");
        file_put_contents($source, $configuration);
        $checksum = Archives::zip($archive, $source, Target::archiveMember($profile), config('device-backups.archive_password'));
        $store->record([
            'run_id' => $run, 'device_id' => $device, 'hostname' => 'edge.example.test',
            'profile' => $profile, 'status' => 'success', 'sha256' => $checksum, 'archive_bytes' => filesize($archive),
        ], $archive, $archiveLimit);

        return $run;
    }

    private function backupStatus(array $query): View {
        return (new BackupController())->status($this->request('/?' . http_build_query($query)));
    }

    private function registerViewFixtures(): void {
        $path = $this->path('storage/views');
        mkdir($path . '/layouts', 0700, true);
        file_put_contents($path . '/layouts/librenmsv1.blade.php', "@yield('content')");
        app('view')->getFinder()->prependLocation($path);
        $paginationPath = dirname((new ReflectionClass(Paginator::class))->getFileName()) . '/resources/views';
        app('view')->addNamespace('pagination', $paginationPath);

        app()->instance('session', $this->session);
        app('router')->get('/plugin/{plugin}', static fn () => '')->name('plugin.page');
        app('router')->get('/device/{device}', static fn () => '')->name('device.overview');
        app('router')->getRoutes()->refreshNameLookups();
    }
}
