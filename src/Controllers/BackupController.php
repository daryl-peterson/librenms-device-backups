<?php

namespace DRP\DeviceBackups\Controllers;

use App\Models\Device;
use Carbon\CarbonImmutable;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupComparison;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupSchedule;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\ManualBackupRequests;
use DRP\DeviceBackups\Backup\OffsiteSftp;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Backup\WeeklyBackupReport;
use DRP\DeviceBackups\Helper;
use DRP\DeviceBackups\Middleware\RequireBackupDatabase;
use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginSettings;
use DRP\DeviceBackups\TraitValidateAdmin;

/**
 * LibreNMS Device Backup Controller.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class BackupController extends Controller {
    use TraitValidateAdmin;

    private PluginData $plugin;

    public function __construct() {
        $this->middleware(RequireBackupDatabase::class);
        $this->plugin = PluginData::getInstance();
    }

    /**
     * Display the status of backup runs.
     *
     * @param Request $request
     * @return View|RedirectResponse
     *
     * @since 0.0.1
     */
    public function status(Request $request): View|RedirectResponse {
        $store = $this->store();
        $run = filter_var($request->query('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $status = $request->query('status');
        $status = in_array($status, ['success', 'unchanged', 'failed'], true) ? $status : null;
        $search = $this->searchTerm($request->query('search'));
        [$sort, $direction] = $this->resultSort($request, ['run', 'archive']);

        $pname = $this->plugin->name;

        try {
            $settings = PluginData::getSettings();
            $schedule = BackupSchedule::fromSettings($settings);
            $profiles = $store->resultProfiles();
            $profile = $request->query('profile');
            $profile = in_array($profile, $profiles, true) ? $profile : null;

            return view($pname . '::backup-status', [
                'plugin' => $this->plugin,
                'summary' => $store->statusSummary(),
                'coverage' => $store->coverage(),
                'overdueCount' => $store->overdueDevices($schedule)->count(),
                'queueMinutes' => $schedule->queueMinutes,
                'queueWarnings' => $store->queueWarnings($schedule->queueMinutes, !empty($settings[OffsiteSftp::SETTINGS_KEY]['enabled'])),
                'runs' => $store->runs(),
                'results' => $store->results(
                    run: $run,
                    status: $status,
                    search: $search,
                    sort: $sort,
                    direction: $direction,
                    profile: $profile,
                )->fragment('backup-attempts'),
                'run' => $run,
                'selectedRun' => $run === null ? null : $store->findRun($run),
                'retryCount' => $run ? $store->failedDevices($run, null)->count() : 0,
                'status' => $status,
                'profiles' => $profiles,
                'profile' => $profile,
                'search' => $search,
                'sort' => $sort,
                'direction' => $direction,
            ]);
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }
    }

    /**
     * Display the list of devices available for backup.
     *
     * @param Request $request
     * @param ManualBackupRequests $requests
     * @return View|RedirectResponse
     *
     * @since 0.0.1
     */
    public function devices(Request $request, ManualBackupRequests $requests): View|RedirectResponse {
        $store = $this->store();
        $search = $this->searchTerm($request->query('search'));
        $direction = $request->query('direction') === 'desc' ? 'desc' : 'asc';
        $filter = $request->boolean('overdue') ? 'overdue' : $request->query('filter');
        $filter = in_array($filter, ['overdue', 'failed', 'covered', 'never', 'disabled', 'unenrolled', 'enrolled'], true) ? $filter : null;
        try {
            $overdue = $store->overdueDevices(BackupSchedule::fromSettings(PluginData::getSettings()));
            $coverage = $store->coverage();
            $enrolled = fn($q) => $q->where('attrib_type', Target::ATTRIBUTE);
            $inventory = Target::inventory($search)->withExists(['attribs as backup_enrolled' => $enrolled]);
            match ($filter) {
                'overdue' => $inventory->whereIntegerInRaw('device_id', $overdue->keys()),
                'covered', 'failed', 'never' => $inventory->whereIntegerInRaw('device_id', $coverage[$filter]),
                'disabled' => $inventory->where('disabled', true),
                'unenrolled' => $inventory->where('disabled', false)->whereDoesntHave('attribs', $enrolled),
                'enrolled' => $inventory->where('disabled', false)->whereHas('attribs', $enrolled),
                default => null,
            };
            $inventory = $inventory->reorder()->orderByRaw('LOWER(hostname) ' . $direction)->orderBy('device_id')
                ->simplePaginate(25)->withQueryString();

            $deviceIds = $inventory->getCollection()->modelKeys();
            $pname = $this->plugin->name;

            return view($pname . '::backup-devices', [
                'plugin' => $this->plugin,
                'devices' => $inventory,
                'overdue' => $overdue,
                'filter' => $filter,
                'coverage' => $coverage,
                'attempts' => $store->latestAttempts($deviceIds, collectionsOnly: true),
                'lastChanges' => $store->lastConfigurationChanges($deviceIds),
                'pendingRequests' => $requests->pendingFor($deviceIds),
                'search' => $search,
                'direction' => $direction,
            ]);
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }
    }

    /**
     * Display the backup history for a specific device.
     *
     * @param int $device
     * @param ManualBackupRequests $requests
     * @return View|RedirectResponse
     *
     * @since 0.0.1
     */
    public function history(int $device, ManualBackupRequests $requests): View|RedirectResponse {
        $store = $this->store();
        $model = $this->visibleDevice($device);
        [$sort, $direction] = $this->resultSort(request(), ['device']);

        try {
            $results = $store->results(device: $device, sort: $sort, direction: $direction)->fragment('backup-attempts');
            $archives = $store->recentDownloads($device);
            $choices = $store->archiveChoices($device);
            $hostname = $model?->hostname ?? $store->latestAttempts([$device])->get($device)?->hostname;
            abort_if($hostname === null, 404);

            return view($this->plugin->name . '::backup-device', [
                'plugin' => $this->plugin,
                'device' => $model,
                'deviceId' => $device,
                'hostname' => $hostname,
                'results' => $results,
                'sort' => $sort,
                'direction' => $direction,
                'latest' => $store->findDownload($device),
                'lastChange' => $store->lastConfigurationChanges([$device])->get($device),
                'isWeb600' => $model !== null && Target::isWeb600($model),
                'latestProgramming' => $store->latestWeb600Programming($device),
                'audit' => $store->auditLog($device),
                'baseline' => $choices->firstWhere('baseline_device_id', $device),
                'comparisonGroups' => $choices->groupBy('profile')->filter(
                    fn($group) => BackupComparison::supports($group->first(), $group->get(1))
                ),
                'canCompare' => BackupComparison::supports($archives->first(), $archives->get(1)),
                'manualRequest' => $requests->pending($device) ?? $requests->latest($device),
                'canStartBackup' => $model !== null && !$model->disabled && Target::revision($model) !== null,
            ]);
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }
    }

    /**
     * Redirect to the backup settings page with an error message if the backup database cannot be loaded.
     *
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    private function backupDatabaseSettings(): RedirectResponse {
        return redirect()->route('device-backups.settings')->with(
            'error',
            'Could not load the backup database. Test and save the connection in Settings, then run migrations.'
        );
    }

    /**
     * Handle bulk actions on device backups.
     *
     * @param Request $request
     * @param Device $device
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function bulk(Request $request, Device $device): RedirectResponse {
        $store = $this->store();
        Gate::authorize('view', $device);
        $id = (int) $device->getKey();
        $page = max(1, $request->integer('page', 1));
        if ($request->input('from') === 'status' && $request->input('action') === 'verify') {
            $filters = array_filter($request->only(['run', 'status', 'profile', 'search', 'sort', 'direction', 'runs_page']), 'is_scalar');
            $redirect = redirect()->to(route('device-backups.backups.status', $filters + ['page' => $page]) . '#backup-attempts');
        } else {
            $redirect = redirect()->route('device-backups.backups.history', ['device' => $id, 'page' => $page]);
        }
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'archives' => 'required|array|min:1|max:25',
            'archives.*' => 'required|integer|min:1|distinct',
            'action' => 'required|string|in:verify,add-tags,remove-tags,protect,unprotect,delete',
            'tags' => 'required_if:action,add-tags,remove-tags|nullable|string|max:255',
            'confirm' => 'exclude_unless:action,delete|required|string|in:DELETE',
        ], [
            'archives.required' => 'Select at least one archive.',
            'confirm.required' => 'Type DELETE to confirm permanent deletion.',
            'confirm.in' => 'Type DELETE to confirm permanent deletion.',
        ]);
        if ($validator->fails()) {
            return $redirect->with('error', $validator->errors()->first());
        }

        $data = $validator->validated();
        $tags = $data['tags'] ?? null;
        if (in_array($data['action'], ['add-tags', 'remove-tags'], true) && trim($tags ?? '', " ,\t\r\n") === '') {
            return $redirect->with('error', 'Enter at least one tag.');
        }
        try {
            $store->manageSelection(Auth::user(), $id, $data['archives'], $data['action'], $tags);
        } catch (BackupFailure $e) {
            return $redirect->with('error', $e->getMessage() . ' No changes were made.');
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }

        $message = match ($data['action']) {
            'verify' => 'Integrity checks queued for the scheduler.',
            'delete' => 'Archives permanently deleted. Attempt history retained.',
            'protect' => 'Protection enabled.',
            'unprotect' => 'Separate protection removed. Baselines remain protected.',
            default => 'Tags updated.',
        };
        return $redirect->with('success', $message . ' Selected archives: ' . count($data['archives']));
    }

    /**
     * Manage a single archive for the specified device.
     *
     * @param Request $request
     * @param Device $device
     * @param int $backup
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function manageArchive(Request $request, Device $device, int $backup): RedirectResponse {
        $store = $this->store();
        Gate::authorize('view', $device);
        $data = $request->validate([
            'action' => 'required|string|in:tags,protect,unprotect,delete,notes,baseline,clear-baseline',
            'notes' => 'nullable|string|max:2000',
            'tags' => 'nullable|string|max:255',
            'confirm' => 'required_if:action,delete|accepted_if:action,delete',
        ]);
        $id = (int) $device->getKey();
        $redirect = redirect()->route('device-backups.backups.history', ['device' => $id]);
        try {
            if (!$store->manageArchive(Auth::user(), $id, $backup, $data['action'], $data['tags'] ?? null, $data['notes'] ?? null)) {
                return $redirect->with('error', 'The archive is unavailable or protected from deletion.');
            }
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }

        return $redirect->with('success', match ($data['action']) {
            'delete' => 'Archive deleted. Attempt history retained.',
            'protect' => 'Archive protected.',
            'unprotect' => 'Protection removed. Retention rules apply again.',
            'tags' => 'Archive tags saved.',
            'notes' => 'Backup notes saved.',
            'baseline' => 'Known-good baseline set for this device.',
            'clear-baseline' => 'Baseline cleared. Normal retention and protection settings apply.',
        });
    }

    /**
     * Start a backup for the specified device.
     *
     * @param Request $request
     * @param Device $device
     * @param ManualBackupRequests $requests
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function start(Request $request, Device $device, ManualBackupRequests $requests): RedirectResponse {
        $this->authorizePlugin();
        Gate::authorize('view', $device);
        $search = $this->searchTerm($request->query('search'));
        $redirect = $request->query('from') === 'devices'
            ? redirect()->route('device-backups.backups.devices', [
                'search' => $search !== '' ? $search : null,
                'overdue' => $request->boolean('overdue') ? 1 : null,
                'filter' => $request->query('filter'),
                'page' => filter_var($request->query('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]) ?: null,
                'direction' => $request->query('direction') === 'desc' ? 'desc' : null,
            ])
            : redirect()->route('device-backups.backups.history', ['device' => $device->getKey()]);

        if (PluginSettings::archivePassword($this->plugin->settings) === null) {
            return $redirect->with('error', 'Set a ZIP archive password in Settings or use DEVICE_BACKUPS_ARCHIVE_PASSWORD before starting a backup.');
        }

        try {
            [$id, $queued] = $this->queueDevice($device, $requests);
        } catch (BackupFailure $e) {
            return $redirect->with('error', $e->getMessage());
        } catch (QueryException) {
            return $redirect->with('error', 'Could not queue the backup. Check the backup database.');
        }

        return $redirect->with(
            $queued ? 'success' : 'info',
            $queued ? "Backup #$id queued. LibreNMS will pick it up on a scheduler pass." : "Backup #$id is already queued or running.",
        );
    }

    private function queueDevice(Device $device, ManualBackupRequests $requests): array {
        return Target::withLockedDevice($device, static function (Device $current) use ($requests): array {
            if ($current->disabled || Target::revision($current) === null) {
                throw new BackupFailure('Enable the device and save its SSH settings before starting a backup.');
            }

            $pending = $requests->pending($current->getKey());
            return $pending
                ? [$pending->id, false]
                : [$requests->enqueue($current->getKey()), true];
        });
    }

    /** Retry only failures belonging to this completed run, using current device settings. */
    public function retry(ManualBackupRequests $requests, int $run, ?int $deviceId = null): RedirectResponse {
        $store = $this->store();
        $redirect = redirect()->route('device-backups.backups.status', ['run' => $run, 'status' => 'failed'])
            ->withFragment('backup-attempts');
        if (PluginSettings::archivePassword($this->plugin->settings) === null) {
            return $redirect->with('error', 'Set a ZIP archive password before retrying backups.');
        }

        $queued = 0;
        try {
            $entry = $store->findRun($run);
            abort_unless($entry, 404);
            if (!$entry->finished_at) {
                return $redirect->with('error', 'Wait for the run to finish before retrying.');
            }
            $ids = $store->failedDevices($run, $deviceId);
            if ($ids->isEmpty()) {
                return $redirect->with('error', 'No matching failed collections in this run.');
            }
            foreach (Device::whereIntegerInRaw('device_id', $ids)->lazyById(100, 'device_id') as $device) {
                if (!Gate::allows('view', $device)) {
                    continue;
                }
                try {
                    [, $added] = $this->queueDevice($device, $requests);
                    $queued += (int) $added;
                } catch (BackupFailure|ModelNotFoundException) {
                    // Disabled, unenrolled or removed while the run was being reviewed.
                }
            }
        } catch (QueryException) {
            return $redirect->with('error', "Database error after queuing $queued retries. Check the queue before retrying.");
        }

        $skipped = $ids->count() - $queued;
        $message = "Retries queued · $queued";
        if ($skipped) {
            $message .= " · $skipped skipped (already pending or unavailable)";
        }
        return $redirect->with($queued ? 'success' : 'error', $message);
    }

    /**
     * Upload a backup for the specified device.
     *
     * @param Request $request
     * @param Device $device
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function upload(Request $request, Device $device): RedirectResponse {
        $store = $this->store();
        Gate::authorize('view', $device);
        $redirect = redirect()->route('device-backups.backups.history', ['device' => $device->getKey()]);
        $file = $request->file('configuration');
        $size = $file instanceof UploadedFile && $file->isValid() ? $file->getSize() : 0;
        if ($size < 1 || $size > 16 * 1024 ** 2) {
            return $redirect->with('error', 'Select a nonempty configuration file up to 16 MiB. The server may enforce a smaller limit.');
        }
        $isWeb600 = Target::isWeb600($device);
        if ($isWeb600 && strcasecmp($file->getClientOriginalName(), Web600Collector::PROGRAMMING) !== 0) {
            return $redirect->with('error', 'Choose the WEB600 programming.bin file from Setup → Admin → Programming Save.');
        }

        $password = PluginSettings::archivePassword($this->plugin->settings);
        if ($password === null) {
            return $redirect->with('error', 'Set a ZIP archive password in Settings or use DEVICE_BACKUPS_ARCHIVE_PASSWORD before uploading a backup.');
        }

        $temp = tmpfile();
        if ($temp === false) {
            return $redirect->with('error', 'Could not prepare storage for the uploaded backup.');
        }
        $archive = stream_get_meta_data($temp)['uri'] . '.zip';

        try {
            Archives::verifyAvailable();
            Archives::checkSpace(dirname($archive), max(0, (int) config('device-backups.reserve_bytes')) + $size);
            $member = trim(substr(preg_replace('/[^a-zA-Z0-9._-]+/', '_', $file->getClientOriginalName()), 0, 160), '._-');
            $member = $isWeb600 ? Web600Collector::PROGRAMMING : ($member !== '' ? $member : 'configuration.bin');
            $source = $file->getPathname();
            $fingerprint = hash_file('sha256', $source);
            if ($fingerprint === false) {
                throw new BackupFailure('Could not read the uploaded configuration.');
            }
            $checksum = Archives::zip($archive, $source, $member, $password);
            $bytes = filesize($archive);
            if ($bytes === false) {
                throw new BackupFailure('Could not verify the size of the uploaded backup.');
            }

            $settings = PluginData::getSettings();
            $limit = (int) ($settings['backups_per_device'] ?? 0);
            $offsite = (bool) ($settings[OffsiteSftp::SETTINGS_KEY]['enabled'] ?? false);
            $attempt = Target::withLockedDevice($device, static fn(Device $current): array => $store->recordUpload([
                'device_id' => $current->getKey(),
                'hostname' => $current->hostname,
                'profile' => $isWeb600 ? Web600Collector::PROGRAMMING_PROFILE : 'upload',
                'status' => 'success',
                'sha256' => $checksum,
                'archive_bytes' => $bytes,
                'content_sha256' => hash('sha256', "upload\0$member\0" . $fingerprint),
            ], $archive, $limit, $offsite));
        } catch (BackupFailure $error) {
            return $redirect->with('error', $error->getMessage());
        } catch (QueryException | ModelNotFoundException) {
            return $redirect->with('error', 'Could not store the uploaded backup for this device.');
        } finally {
            if (is_file($archive)) {
                unlink($archive);
            }
            fclose($temp);
        }

        return $redirect->with('success', $attempt['status'] === 'unchanged'
            ? 'This file matches the last upload. The existing archive is available for download.'
            : 'Configuration uploaded and stored as an encrypted backup.');
    }

    /**
     * Retrieve the latest backup for the specified device.
     *
     * @param int $device
     * @return StreamedResponse
     *
     * @since 0.0.1
     */
    public function latest(int $device): StreamedResponse {
        return $this->sendArchive($device);
    }

    /**
     * Compare two backups for the specified device.
     *
     * @param int $device
     * @return Response
     *
     * @since 0.0.1
     */
    public function compare(int $device): Response {
        $store = $this->store();
        $model = $this->visibleDevice($device);
        $password = PluginSettings::archivePassword($this->plugin->settings);
        $diff = null;
        $error = null;

        try {
            $selection = request()->query();
            if (array_key_exists('from', $selection) || array_key_exists('to', $selection)) {
                $from = filter_var($selection['from'] ?? null, FILTER_VALIDATE_INT);
                $to = filter_var($selection['to'] ?? null, FILTER_VALIDATE_INT);
                abort_unless($from > 0 && $to > 0 && $from !== $to, 422, 'Choose two different backups.');
                $previous = $store->findDownload($device, $from);
                $latest = $store->findDownload($device, $to);
            } else {
                $archives = $store->recentDownloads($device);
                $latest = $archives->first();
                $previous = $archives->get(1);
            }
            abort_unless($previous && $latest, 404, 'One or both archives are unavailable.');
            if ($password === null) {
                throw new BackupFailure('The backup archive password is unavailable.');
            }
            $diff = BackupComparison::compare($store, $previous, $latest, $password);
        } catch (BackupFailure $e) {
            $error = $e->getMessage();
        } catch (QueryException) {
            abort(503, 'The backup database is unavailable.');
        }

        return response()->view($this->plugin->name . '::backup-comparison', [
            'plugin' => $this->plugin,
            'deviceId' => $device,
            'hostname' => $model?->hostname ?? $latest->hostname,
            'previous' => $previous,
            'latest' => $latest,
            'diff' => $diff,
            'comparison' => $diff ? BackupComparison::sideBySide($diff) : null,
            'error' => $error,
        ], $error === null ? 200 : 422, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Queue integrity checks for all backups.
     *
     * @param Request $request
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function verifyAll(Request $request): RedirectResponse {
        $store = $this->store();
        try {
            $count = $store->queueAllIntegrityChecks(Auth::user());
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }

        return redirect()->route('device-backups.backups.storage', [
            'search' => $this->searchTerm($request->query('search')),
            'page' => max(1, $request->integer('page', 1)),
        ])->with('success', $count ? "New integrity checks queued: $count." : 'No additional archives to queue.');
    }

    /**
     * Display storage usage for backups.
     *
     * @param Request $request
     * @return View|RedirectResponse
     *
     * @since 0.0.1
     */
    public function storage(Request $request): View|RedirectResponse {
        $store = $this->store();
        try {
            $usage = $store->storageByDevice();
            $schedule = BackupSchedule::fromSettings(PluginData::getSettings());
            $warnings = $store->queueWarnings($schedule->queueMinutes, false);
        } catch (QueryException) {
            return $this->backupDatabaseSettings();
        }

        $search = $this->searchTerm($request->query('search'));
        $filtered = $usage->filter(static fn($row) => $search === ''
            || str_contains(mb_strtolower($row->hostname), mb_strtolower($search))
            || (string) $row->device_id === $search);
        $page = max(1, min($request->integer('page', 1), (int) ceil($filtered->count() / 25)));
        $devices = new \Illuminate\Pagination\LengthAwarePaginator(
            $filtered->forPage($page, 25)->values(),
            $filtered->count(),
            25,
            $page,
            ['path' => $request->url(), 'query' => ['search' => $search]]
        );

        return view($this->plugin->name . '::storage', [
            'plugin' => $this->plugin,
            'devices' => $devices,
            'search' => $search,
            'deviceCount' => $usage->count(),
            'queueMinutes' => $schedule->queueMinutes,
            'queueWarnings' => array_intersect_key($warnings, ['Integrity checks' => true]),
            'bytes' => $usage->sum('bytes'),
            'archives' => $usage->sum('archives'),
            'protectedBytes' => $usage->sum('protected_bytes'),
            'protectedCount' => $usage->sum('protected_count'),
            'baselines' => $usage->sum('baselines'),
            'lastChecked' => $usage->max('last_checked'),
            'checked' => $usage->sum('checked_count'),
            'queued' => $usage->sum('queued_count'),
            'failed' => $usage->sum('failed_count'),
        ]);
    }
    /**
     * Display the weekly backup report.
     *
     * @param Request $request
     * @return Response
     *
     * @since 0.0.1
     */
    public function weeklyReport(Request $request): Response {
        $store = $this->store();
        $timezone = BackupSchedule::fromSettings(PluginData::getSettings())->timezone;
        $now = CarbonImmutable::now($timezone);
        $end = $now;
        $runId = $request->query('run');
        $date = $request->query('ending');
        $device = $request->query('device');

        try {
            if ($runId !== null) {
                $runId = filter_var($runId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                abort_unless($runId && ($run = $store->findRun($runId)), 404);
                $end = CarbonImmutable::parse($run->started_at, 'UTC')->setTimezone($timezone);
            } elseif ($date !== null) {
                abort_unless(
                    is_string($date) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)
                        && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) && $date <= $now->format('Y-m-d'),
                    422,
                    'Choose a valid report date up to today.'
                );
                $end = min($now, CarbonImmutable::parse($date, $timezone)->endOfDay());
            }

            $selected = null;
            if ($device !== null) {
                $device = filter_var($device, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                abort_unless($device && $this->visibleDevice($device), 404);
            }
            $start = WeeklyBackupReport::start($end);
            $snapshots = $store->weeklySnapshots($start, $end->utc());
            $password = PluginSettings::archivePassword($this->plugin->settings);
            $counts = $rows = [];
            foreach (Device::query()->whereIntegerInRaw('device_id', $snapshots->keys()->all())->orderBy('hostname')->cursor() as $model) {
                if (Gate::denies('view', $model)) {
                    continue;
                }
                $id = (int) $model->getKey();
                $row = $snapshots->get($id);
                $row += WeeklyBackupReport::inspect($store, $row['previous'], $row['latest'], $password, $device === $id);
                $row['hostname'] = $model->hostname;
                $counts[$row['status']] = ($counts[$row['status']] ?? 0) + 1;
                if ($row['status'] !== 'unchanged') {
                    $rows[$id] = $row;
                }
                if ($device === $id) {
                    $selected = $row;
                }
            }
            abort_if($device !== null && $selected === null, 404, 'No backup captures for this device in the selected week.');
        } catch (QueryException) {
            abort(503, 'The backup database is unavailable.');
        }

        return response()->view('device-backups::weekly-report', [
            'plugin' => $this->plugin,
            'start' => $start->setTimezone($timezone),
            'end' => $end,
            'query' => $runId ? ['run' => $runId] : ['ending' => $end->format('Y-m-d')],
            'counts' => $counts,
            'rows' => $rows,
            'selected' => $selected,
            'comparison' => $selected['comparison'] ?? null,
            'error' => $selected['error'] ?? null,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Download a specific backup for the specified device.
     *
     * @param int $device
     * @param int $backup
     * @return StreamedResponse
     *
     * @since 0.0.1
     */
    public function download(int $device, int $backup): StreamedResponse {
        return $this->sendArchive($device, $backup);
    }

    /**
     * Send the backup archive for the specified device and backup.
     *
     * @param int $device
     * @param int|null $backup
     * @return StreamedResponse
     *
     * @since 0.0.1
     */
    private function sendArchive(int $device, ?int $backup = null): StreamedResponse {
        $store = $this->store();
        $model = $this->visibleDevice($device);

        try {
            $result = $store->findDownload($device, $backup);
            abort_unless($result, 404);
            $filename = $this->archiveFilename($model, $result);

            $stream = tmpfile();
            abort_unless($stream, 503, 'Could not prepare the backup download.');
            try {
                $store->copyVerifiedArchive($result, $stream);
                if (!rewind($stream)) {
                    throw new BackupFailure('Could not prepare the verified backup.');
                }
            } catch (BackupFailure $e) {
                fclose($stream);
                abort(503, $e->getMessage());
            } catch (QueryException $e) {
                fclose($stream);
                throw $e;
            }
        } catch (QueryException) {
            abort(503, 'The backup database is unavailable.');
        }

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $filename, [
            'Content-Type' => 'application/zip',
            'Content-Length' => (string) $result->archive_bytes,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Generate the filename for the backup archive.
     *
     * @param Device|null $device
     * @param object $result
     * @return string
     *
     * @since 0.0.1
     */
    private function archiveFilename(?Device $device, object $result): string {
        $name = trim((string) $device?->sysName);
        if ($name === '') {
            $name = trim($result->hostname);
        }
        if (!filter_var($name, FILTER_VALIDATE_IP)) {
            $name = explode('.', $name, 2)[0];
        }

        $name = trim(preg_replace('/[^A-Za-z0-9_.-]+/', '-', $name), '._-');
        $name = $name !== '' ? $name : "device-{$result->device_id}";
        if (($result->profile ?? null) === Web600Collector::PROGRAMMING_PROFILE) {
            $name .= '.programming';
        }
        $date = Helper::localTime($result->run_started_at, 'YmdHs');

        return "$name.$date.zip";
    }

    /**
     * Determine the sort order for backup results.
     *
     * @param Request $request
     * @param array $excludedColumns
     * @return array
     *
     * @since 0.0.1
     */
    private function resultSort(Request $request, array $excludedColumns): array {
        $sort = $request->query('sort');
        if (!is_string($sort) || !isset(BackupStore::RESULT_SORT_COLUMNS[$sort]) || in_array($sort, $excludedColumns, true)) {
            $sort = 'started';
        }
        $direction = $request->query('direction');

        return [$sort, in_array($direction, ['asc', 'desc'], true) ? $direction : BackupStore::defaultSortDirection($sort)];
    }

    /**
     * Normalize a search term from a query parameter.
     *
     * @param mixed $value
     * @return string
     *
     * @since 0.0.1
     */
    private function searchTerm(mixed $value): string {
        return is_string($value) ? mb_substr(trim($value), 0, 128) : '';
    }

    /**
     * Get an instance of the backup store.
     *
     * @return BackupStore
     *
     * @since 0.0.1
     */
    private function store(): BackupStore {
        $this->authorizePlugin();

        return new BackupStore();
    }

    /**
     * Authorize the plugin for the current user.
     *
     * @return void
     *
     * @since 0.0.1
     */
    private function authorizePlugin(): void {
        $this->validateAdmin();
        abort_unless(PluginData::getPluginModel()?->plugin_active, 404);
    }

    /**
     * Retrieve a device if it is visible to the current user.
     *
     * @param integer $id
     * @return Device|null
     */
    private function visibleDevice(int $id): ?Device {
        $device = Device::find($id);
        if ($device !== null) {
            Gate::authorize('view', $device);
        }

        return $device;
    }
}
