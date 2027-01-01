<?php

namespace DRP\DeviceBackups\Backup;

use DRP\DeviceBackups\PluginDb;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use DateTimeInterface;

/**
 * LibreNMS Device Backups Store Utility.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class BackupStore {
    public const RESULT_SORT_COLUMNS = [
        'device' => 'results.hostname',
        'run' => 'results.run_id',
        'started' => 'runs.started_at',
        'profile' => 'results.profile',
        'status' => 'results.status',
        'archive' => 'has_archive',
    ];

    private const UPLOAD_PROFILES = ['upload', Web600Collector::PROGRAMMING_PROFILE];
    private const CHUNK_SIZE = 48 * 1024;
    private Connection $db;

    /**
     * Get the default sort direction for a given column.
     *
     * @param string $column The column name.
     * @return string The default sort direction ('asc' or 'desc').
     *
     * @since 0.0.1
     */
    public static function defaultSortDirection(string $column): string {
        return in_array($column, ['started', 'archive'], true) ? 'desc' : 'asc';
    }

    /**
     * BackupStore constructor.
     *
     * @since 0.0.1
     */
    public function __construct() {
        $this->db = DB::connection(PluginDb::getDbConnection());
    }

    /**
     * Start a new backup run.
     *
     * @return int The ID of the newly started run.
     *
     * @since 0.0.1
     */
    public function start(): int {
        return $this->db->table('device_backup_runs')->insertGetId(['started_at' => now('UTC'), 'status' => 'running']);
    }

    /**
     * Finish a backup run.
     *
     * @param int $run The ID of the run to finish.
     * @param bool $failed Whether the run failed.
     * @param string $emailStatus The email status for the run.
     *
     * @since 0.0.1
     */
    public function finish(int $run, bool $failed, string $emailStatus, ?string $alertStatus = null): void {
        $this->db->table('device_backup_runs')->where('id', $run)->update([
            'finished_at' => now('UTC'),
            'status' => $failed ? 'failed' : 'success',
            'email_status' => $emailStatus,
            'change_alert_status' => $alertStatus,
        ]);
    }

    /**
     * Record the result of a backup run.
     *
     * @param array $result The result data to record.
     * @param string|null $archive The path to the encrypted archive, if any.
     * @param int $archiveLimit The maximum stored archives for this device, or zero for unlimited.
     * @return int The ID of the recorded result.
     *
     * @since 0.0.1
     */
    public function record(array $result, ?string $archive = null, int $archiveLimit = 0): int {
        return $this->recordAttempt($result, $archive, $archiveLimit)['id'];
    }

    /**
     * Record a verified capture and return the outcome for this attempt.
     *
     * @param array $result The result data to record.
     * @param string $archive The path to the encrypted archive.
     * @param int $archiveLimit The maximum stored archives for this device, or zero for unlimited.
     * @param string|null $comparisonPassword The password used for comparison, if any.
     * @param bool $offsite Whether the capture is offsite.
     * @param bool $alerts Whether to trigger alerts.
     * @return array The outcome of the recorded attempt.
     *
     * @since 0.0.1
     */
    public function recordCapture(array $result, string $archive, int $archiveLimit, #[\SensitiveParameter] ?string $comparisonPassword = null, bool $offsite = false, bool $alerts = true): array {
        return $this->recordAttempt($result, $archive, $archiveLimit, $comparisonPassword, $offsite, $alerts);
    }

    /**
     * Publish a verified upload and its completed run together.
     *
     * @param array $result The result data to record.
     * @param string $archive The path to the encrypted archive.
     * @param int $archiveLimit The maximum stored archives for this device, or zero for unlimited.
     * @param bool $offsite Whether the upload is offsite.
     * @return array The outcome of the recorded upload.
     *
     * @since 0.0.1
     */
    public function recordUpload(array $result, string $archive, int $archiveLimit, bool $offsite = false): array {
        return $this->db->transaction(function () use ($result, $archive, $archiveLimit, $offsite): array {
            $result['run_id'] = $this->start();
            $result['archive_reason'] = 'Manual upload';
            $attempt = $this->recordCapture($result, $archive, $archiveLimit, offsite: $offsite);
            $this->finish($result['run_id'], false, 'not_sent');

            return $attempt;
        }, 3);
    }

    /**
     * Record an attempt for a backup capture.
     *
     * @param array $result The result data to record.
     * @param string|null $archive The path to the encrypted archive, if any.
     * @param int $archiveLimit The maximum stored archives for this device, or zero for unlimited.
     * @param string|null $comparisonPassword The password used for comparison, if any.
     * @param bool $offsite Whether the capture is offsite.
     * @param bool $alerts Whether to trigger alerts.
     * @return array The outcome of the recorded attempt.
     *
     * @since 0.0.1
     */
    private function recordAttempt(array $result, ?string $archive, int $archiveLimit, #[\SensitiveParameter] ?string $comparisonPassword = null, bool $offsite = false, bool $alerts = true): array {
        return $this->db->transaction(function () use ($result, $archive, $archiveLimit, $comparisonPassword, $offsite, $alerts): array {
            $change = null;
            $device = $result['device_id'];
            $fingerprint = $result['content_sha256'] ?? null;
            $profile = $result['profile'] ?? null;
            if ($archive !== null && $result['status'] === 'success' && $fingerprint !== null) {
                $latest = $this->storedArchives($device, $profile)->orderByDesc('id')->lockForUpdate()->first();
                // Never rely on a failed copy to suppress storage of a fresh capture.
                $sameContent = $latest !== null && $latest->content_sha256 === $fingerprint;
                $usable = $latest !== null && ($latest->integrity_passed === null || $latest->integrity_passed);
                if (
                    $usable && !$sameContent && $comparisonPassword !== null && $latest->content_sha256 !== null
                    && $latest->profile === $result['profile'] && in_array($latest->profile, Target::SWITCHES, true)
                ) {
                    $sameContent = BackupComparison::matchesSwitchCapture($this, $latest, $fingerprint, $comparisonPassword);
                }
                if ($usable && $sameContent) {
                    // Weekly snapshots resolve unchanged attempts using the retained archive's fingerprint.
                    $result['content_sha256'] = $latest->content_sha256;
                    unset($result['archive_reason']);
                    $result['status'] = 'unchanged';
                    $result['sha256'] = null;
                    $result['archive_bytes'] = null;
                    $archive = null;
                }
            }

            if ($offsite && $archive !== null && $result['status'] === 'success') {
                $result['sftp_due_at'] = now('UTC');
            }
            $id = $this->db->table('device_backup_results')->insertGetId($result);
            if ($archive !== null) {
                $this->storeArchive($id, $archive, $result);
                if ($result['status'] === 'success' && $fingerprint !== null) {
                    // Compare while both archives still exist, even with retention set to one.
                    if ($comparisonPassword !== null && $latest !== null && !$sameContent) {
                        $change = ChangeAlerts::inspect($this, $latest, (object) (['id' => $id] + $result), $comparisonPassword);
                    }
                    $reason = match (true) {
                        isset($result['archive_reason']) => $result['archive_reason'],
                        $latest === null => 'No previous archive retained',
                        !$usable => 'Previous archive failed its integrity check',
                        $latest->profile !== $result['profile'] => 'Backup profile changed',
                        $change !== null => $change,
                        $comparisonPassword === null || !BackupComparison::supports((object) $result, $latest)
                        => 'No comparable configuration available',
                        default => 'Archive content changed outside the compared configuration',
                    };
                    $this->db->table('device_backup_results')->where('id', $id)->update([
                        'archive_reason' => $reason,
                        'configuration_changed_at' => $reason === ChangeAlerts::CONFIGURATION_CHANGED ? now('UTC') : null,
                    ]);
                    // A return to an older configuration is a change. Keep its newest copy.
                    $duplicates = $this->storedArchives($device, $profile)->where('content_sha256', $fingerprint)->where('id', '<', $id);
                    $this->removeArchives($duplicates->whereNull('sftp_due_at'), $device, 'Duplicate removed');
                }
            }

            if ($archiveLimit > 0 && ($archive !== null && $result['status'] === 'success' || $result['status'] === 'unchanged')) {
                $this->expireArchives($device, $archiveLimit, $profile);
            }

            $attempt = ['id' => $id, 'status' => $result['status']];
            if ($alerts && $change !== null) {
                $attempt['change'] = $change;
            }

            return $attempt;
        }, 3);
    }

    /**
     * Get the list of SFTP uploads that are due.
     *
     * @param int $limit The maximum number of uploads to retrieve.
     * @return Collection The collection of due SFTP uploads.
     *
     * @since 0.0.1
     */
    public function dueSftpUploads(int $limit): Collection {
        return $this->db->table('device_backup_results')->where('sftp_due_at', '<=', now('UTC'))
            ->orderBy('sftp_due_at')->orderBy('id')->limit($limit)
            ->get(['id', 'device_id', 'profile', 'sha256', 'archive_bytes', 'content_sha256', 'sftp_attempts']);
    }

    /**
     * Finish an SFTP upload attempt.
     *
     * @param object $archive The archive being uploaded.
     * @param bool $uploaded Whether the upload was successful.
     * @param int $archiveLimit The maximum stored archives for this device, or zero for unlimited.
     *
     * @since 0.0.1
     */
    public function finishSftpUpload(object $archive, bool $uploaded, int $archiveLimit): void {
        $this->db->transaction(function () use ($archive, $uploaded, $archiveLimit): void {
            $attempts = $archive->sftp_attempts + 1;
            $now = now('UTC');
            $updated = $this->db->table('device_backup_results')->where('id', $archive->id)->whereNotNull('sftp_due_at')
                ->update([
                    'sftp_attempts' => $attempts,
                    'sftp_uploaded_at' => $uploaded ? $now : null,
                    'sftp_due_at' => $uploaded ? null : $now->copy()->addMinutes(2 ** min($attempts - 1, 6)),
                ]);
            if (!$updated || !$uploaded) {
                return;
            }

            $device = $archive->device_id;
            $profile = $archive->profile;
            $stored = $this->storedArchives($device, $profile);
            if (
                $archive->content_sha256 !== null
                && (clone $stored)->where('content_sha256', $archive->content_sha256)->where('id', '>', $archive->id)->exists()
            ) {
                $this->removeArchives((clone $stored)->where('id', $archive->id), $device, 'Duplicate removed');
            }
            if ($archiveLimit > 0) {
                $this->expireArchives($device, $archiveLimit, $profile);
            }
        }, 3);
    }

    /**
     * Get a summary of the SFTP upload queue.
     *
     * @return object The summary object containing pending and retrying counts.
     *
     * @since 0.0.1
     */
    public function sftpQueueSummary(): object {
        return $this->db->table('device_backup_results')
            ->selectRaw('COUNT(CASE WHEN sftp_due_at IS NOT NULL THEN 1 END) AS pending')
            ->selectRaw('COUNT(CASE WHEN sftp_due_at IS NOT NULL AND sftp_attempts > 0 THEN 1 END) AS retrying')
            ->selectRaw('MAX(sftp_uploaded_at) AS last_uploaded')
            ->first();
    }

    /**
     * Store an encrypted archive in the database.
     *
     * @param int $id The ID of the backup result.
     * @param string $archive The path to the encrypted archive.
     * @param array $result The result data associated with the archive.
     *
     * @throws BackupFailure If the archive could not be read or verified.
     *
     * @since 0.0.1
     */
    private function storeArchive(int $id, string $archive, array $result): void {
        $stream = fopen($archive, 'rb');
        if (!$stream) {
            throw new BackupFailure('Could not read the encrypted archive for database storage.');
        }
        $hash = hash_init('sha256');
        $bytes = 0;
        $sequence = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, self::CHUNK_SIZE);
                if ($chunk === false) {
                    throw new BackupFailure('Could not read the encrypted archive.');
                }
                if ($chunk === '') {
                    break;
                }
                $this->db->table('device_backup_chunks')->insert([
                    'result_id' => $id,
                    'sequence' => $sequence++,
                    'payload' => $chunk,
                ]);
                $bytes += strlen($chunk);
                hash_update($hash, $chunk);
            }
        } finally {
            fclose($stream);
        }
        if ($bytes !== $result['archive_bytes'] || !hash_equals($result['sha256'], hash_final($hash))) {
            throw new BackupFailure('The archive changed while being stored.');
        }
    }

    /**
     * Get the stored archives for a device and profile.
     *
     * @param int $device The ID of the device.
     * @param string|null $profile The upload profile, if any.
     * @return Builder The query builder for the stored archives.
     *
     * @since 0.0.1
     */
    private function storedArchives(int $device, ?string $profile): Builder {
        $query = $this->db->table('device_backup_results')
            ->where('device_id', $device)->where('status', 'success')
            ->whereNotNull('sha256')->where('archive_bytes', '>', 0);
        // Retention, deduplication and comparison must use the same archive group.
        return in_array($profile, self::UPLOAD_PROFILES, true)
            ? $query->where('profile', $profile)
            : $this->collected($query, 'profile');
    }

    /**
     * Expire old archives for a device based on the retention limit.
     *
     * @param int $device The ID of the device.
     * @param int $limit The maximum number of archives to keep.
     * @param string|null $profile The upload profile, if any.
     *
     * @since 0.0.1
     */
    private function expireArchives(int $device, int $limit, ?string $profile): void {
        $archives = $this->storedArchives($device, $profile)
            ->whereNull('baseline_device_id')->where('archive_protected', false);
        $oldestKept = (clone $archives)->orderByDesc('id')->offset($limit - 1)->value('id');
        if ($oldestKept === null) {
            return;
        }

        $this->removeArchives($archives->where('id', '<', $oldestKept)->whereNull('sftp_due_at'), $device, 'Retention limit reached');
    }

    /**
     * Remove the specified archives for a device.
     *
     * @param Builder $archives The query builder for the archives to remove.
     * @param int $device The ID of the device.
     * @param string $action The action triggering the removal.
     * @param Authenticatable|null $actor The user performing the action, if any.
     *
     * @since 0.0.1
     */
    private function removeArchives(Builder $archives, int $device, string $action, ?Authenticatable $actor = null): void {
        // Lock the same rows for chunk deletion and metadata updates, including duplicate cleanup.
        $ids = $archives->whereNull('baseline_device_id')->where('archive_protected', false)->lockForUpdate()->pluck('id');
        foreach ($ids->chunk(100) as $batch) {
            $events = $batch->map(fn($id) => $this->auditEvent($device, $id, $action, $actor));
            $this->db->table('device_backup_audit')->insert($events->values()->all());
            $this->db->table('device_backup_chunks')->whereIn('result_id', $batch)->delete();
            $this->db->table('device_backup_results')->whereIn('id', $batch)
                ->update(['sha256' => null, 'archive_bytes' => null, 'integrity_requested_at' => null, 'sftp_due_at' => null]);
        }
    }

    /**
     * Create an audit event array for a device backup action.
     *
     * @param int $device The ID of the device.
     * @param int $id The ID of the backup result.
     * @param string $action The action performed.
     * @param Authenticatable|null $actor The user performing the action, if any.
     *
     * @return array The audit event data.
     *
     * @since 0.0.1
     */
    private function auditEvent(int $device, int $id, string $action, ?Authenticatable $actor): array {
        return [
            'device_id' => $device,
            'result_id' => $id,
            'user_id' => $actor?->getAuthIdentifier(),
            'username' => $actor->username ?? $actor->name ?? null,
            'created_at' => now('UTC'),
            'action' => $action,
        ];
    }
    /**
     * Get the audit log for a device's backup actions.
     *
     * @param int $device The ID of the device.
     *
     * @return Paginator The paginated audit log.
     *
     * @since 0.0.1
     */
    public function auditLog(int $device): Paginator {
        return $this->db->table('device_backup_audit')->where('device_id', $device)
            ->orderByDesc('id')->simplePaginate(20, ['*'], 'audit_page')
            ->withQueryString()->fragment('backup-audit');
    }

    /**
     * Apply all changes together, including the audit records.
     *
     * @param Authenticatable $actor The user performing the action.
     * @param int $device The ID of the device.
     * @param array $ids The IDs of the backup results to manage.
     * @param string $action The action to perform.
     * @param string|null $tags The tags to apply, if any.
     *
     * @since 0.0.1
     */
    public function manageSelection(Authenticatable $actor, int $device, array $ids, string $action, ?string $tags): void {
        if (!$ids || count($ids) > 25 || !in_array($action, ['verify', 'protect', 'unprotect', 'add-tags', 'remove-tags', 'delete'], true)) {
            throw new BackupFailure('Choose an action and up to 25 archives.');
        }
        sort($ids, SORT_NUMERIC);
        $this->db->transaction(function () use ($actor, $device, $ids, $action, $tags): void {
            foreach ($ids as $id) {
                if (!$this->manageArchive($actor, $device, (int) $id, $action, $tags)) {
                    throw new BackupFailure("Archive #$id is unavailable or protected from deletion.");
                }
            }
        }, 3);
    }

    /**
     * Manage a single backup archive for a device.
     *
     * @param Authenticatable $actor The user performing the action.
     * @param int $device The ID of the device.
     * @param int $id The ID of the backup result.
     * @param string $action The action to perform.
     * @param string|null $tags The tags to apply, if any.
     * @param string|null $notes The notes to apply, if any.
     *
     * @return bool True if the action was successful, false otherwise.
     *
     * @since 0.0.1
     */
    public function manageArchive(
        Authenticatable $actor,
        int $device,
        int $id,
        string $action,
        ?string $tags = null,
        ?string $notes = null,
    ): bool {
        return $this->db->transaction(function () use ($actor, $device, $id, $action, $tags, $notes): bool {
            $query = $this->db->table('device_backup_results')->where('device_id', $device)
                ->where('id', $id)->where('status', 'success')->whereNotNull('sha256')->where('archive_bytes', '>', 0);
            $row = (clone $query)->lockForUpdate()->first();
            if (!$row) {
                return false;
            }

            $details = [];
            switch ($action) {
                case 'notes':
                    $notes = trim($notes ?? '');
                    $notes = $notes === '' ? null : $notes;
                    if ($row->archive_notes === $notes) {
                        return true;
                    }
                    $event = $notes === null ? 'Notes cleared' : ($row->archive_notes === null ? 'Notes added' : 'Notes edited');
                    $query->update(['archive_notes' => $notes]);
                    break;
                case 'baseline':
                    // The nullable unique key permits only one baseline per device.
                    if ($row->baseline_device_id !== null) {
                        return true;
                    }
                    $current = $this->db->table('device_backup_results')->where('baseline_device_id', $device);
                    $previous = (clone $current)->lockForUpdate()->value('id');
                    $event = $previous === null ? 'Baseline set' : 'Baseline replaced';
                    $details['previous_baseline_id'] = $previous;
                    $current->update(['baseline_device_id' => null]);
                    $query->update(['baseline_device_id' => $device]);
                    break;
                case 'clear-baseline':
                    if ($row->baseline_device_id === null) {
                        return true;
                    }
                    $event = 'Baseline cleared';
                    $query->update(['baseline_device_id' => null]);
                    break;
                case 'verify':
                    if ($row->integrity_requested_at !== null) {
                        return true;
                    }
                    $query->update(['integrity_requested_at' => now('UTC')]);
                    $event = 'Integrity check requested';
                    break;
                case 'add-tags':
                case 'remove-tags':
                case 'tags':
                    $labels = array_map('trim', explode(',', $tags ?? ''));
                    $labels = array_unique(array_filter($labels, 'strlen'));
                    $existing = $row->archive_tags === null ? [] : explode(',', $row->archive_tags);
                    if ($action === 'add-tags') {
                        $labels = array_unique(array_merge($existing, $labels));
                    } elseif ($action === 'remove-tags') {
                        $labels = array_diff($existing, $labels);
                    }
                    $tags = $labels ? implode(',', $labels) : null;
                    if (mb_strlen($tags ?? '') > 255) {
                        throw new BackupFailure("Archive #$id would exceed the 255-character tag limit.");
                    }
                    if ($row->archive_tags === $tags) {
                        return true;
                    }
                    $event = 'Tags changed';
                    $details = ['old_tags' => $row->archive_tags, 'new_tags' => $tags];
                    $query->update(['archive_tags' => $tags]);
                    break;
                case 'protect':
                case 'unprotect':
                    if ((bool) $row->archive_protected === ($action === 'protect')) {
                        return true;
                    }
                    $event = $action === 'protect' ? 'Protection enabled' : 'Protection removed';
                    $query->update(['archive_protected' => $action === 'protect']);
                    break;
                case 'delete':
                    if ($row->archive_protected || $row->baseline_device_id !== null) {
                        return false;
                    }
                    $this->removeArchives($query, $device, 'Archive deleted', $actor);
                    return true;
                default:
                    return false;
            }

            $this->db->table('device_backup_audit')->insert($this->auditEvent($device, $id, $event, $actor) + $details);
            return true;
        }, 3);
    }

    /**
     * Find a backup run by its ID.
     *
     * @param int $id The ID of the run to find.
     * @return object|null The run object if found, null otherwise.
     *
     * @since 0.0.1
     */
    public function findRun(int $id): ?object {
        return $this->db->table('device_backup_runs')->where('id', $id)->first();
    }

    /** One latest collection per enabled, enrolled device, independent of pagination. */
    public function coverage(): array {
        $devices = Target::inventory('')->reorder()->select('device_id', 'disabled')
            ->withExists(['attribs as enrolled' => fn($q) => $q->where('attrib_type', Target::ATTRIBUTE)])
            ->toBase()->get();
        $enabled = $devices->where('disabled', false);
        $ids = $enabled->where('enrolled', true)->pluck('device_id')->all();
        $latest = $this->collected($this->db->table('device_backup_results'), 'profile')
            ->whereIntegerInRaw('device_id', $ids)->groupBy('device_id')->selectRaw('MAX(id)');
        $states = $this->db->table('device_backup_results')->whereIn('id', $latest)->pluck('status', 'device_id');

        return [
            'total' => $devices->count(),
            'enabled' => $enabled->count(),
            'enrolled' => count($ids),
            'covered' => $states->filter(fn($state) => in_array($state, ['success', 'unchanged'], true))->keys(),
            'failed' => $states->filter(fn($state) => $state === 'failed')->keys(),
            'never' => collect($ids)->diff($states->keys())->values(),
        ];
    }

    public function failedDevices(int $run, ?int $deviceId): Collection {
        return $this->collected($this->db->table('device_backup_results'), 'profile')
            ->where('run_id', $run)->where('status', 'failed')
            ->when($deviceId !== null, fn($query) => $query->where('device_id', $deviceId))
            ->distinct()->pluck('device_id');
    }

    /**
     * Get a summary of backup statuses for the past 7 days.
     *
     * @return array The status summary, including rate, total, failed, unchanged, and last successful run.
     *
     * @since 0.0.1
     */
    public function statusSummary(): array {
        $now = now('UTC')->toImmutable();
        $counts = $this->db->table('device_backup_runs as runs')
            ->join('device_backup_results as results', 'results.run_id', '=', 'runs.id')
            ->whereBetween('runs.finished_at', [$now->subDays(7), $now])
            ->selectRaw('results.status, COUNT(*) AS attempts')
            ->groupBy('results.status')->pluck('attempts', 'status');
        $unchanged = (int) $counts->get('unchanged', 0);
        $failed = (int) $counts->get('failed', 0);
        $completed = (int) $counts->get('success', 0) + $unchanged;
        $total = $completed + $failed;

        return [
            'rate' => $total ? round(100 * $completed / $total, 1) : null,
            'total' => $total,
            'failed' => $failed,
            'unchanged' => $unchanged,
            'last' => $this->db->table('device_backup_runs')->where('status', 'success')
                ->whereNotNull('finished_at')->orderByDesc('finished_at')->orderByDesc('id')
                ->first(['id', 'finished_at']),
        ];
    }

    /**
     * Get a paginated list of backup runs.
     *
     * @param int $perPage The number of runs per page.
     * @return Paginator
     *
     * @since 0.0.1
     */
    public function runs(): Paginator {
        $counts = $this->db->table('device_backup_results')
            ->whereColumn('run_id', 'device_backup_runs.id');

        return $this->db->table('device_backup_runs')->select('device_backup_runs.*')
            ->selectSub((clone $counts)->where('status', 'success')->selectRaw('count(*)'), 'succeeded')
            ->selectSub((clone $counts)->where('status', 'unchanged')->selectRaw('count(*)'), 'unchanged')
            ->selectSub((clone $counts)->where('status', 'failed')->selectRaw('count(*)'), 'failed')
            ->orderByDesc('id')->simplePaginate(10, ['*'], 'runs_page')->withQueryString();
    }

    /**
     * Get a list of distinct result profiles.
     *
     * @return list<string> The list of result profiles.
     *
     * @since 0.0.1
     */
    public function resultProfiles(): array {
        return $this->db->table('device_backup_results')
            ->where('profile', '<>', '')
            ->distinct()
            ->orderBy('profile')
            ->pluck('profile')
            ->all();
    }

    /**
     * Get a paginated list of backup results.
     *
     * @param int|null $device The device ID to filter by.
     * @param int|null $run The run ID to filter by.
     * @param string|null $status The status to filter by.
     * @param string $search A substring of the hostname, profile, or details.
     * @param string|null $sort The result column key to sort by.
     * @param string $direction The sort direction.
     * @param string|null $profile The exact recorded profile to filter by.
     * @return Paginator
     *
     * @since 0.0.1
     */
    public function results(
        ?int $device = null,
        ?int $run = null,
        ?string $status = null,
        string $search = '',
        ?string $sort = null,
        string $direction = 'desc',
        ?string $profile = null,
    ): Paginator {
        $query = $this->resultDetails()
            ->when($device !== null, fn(Builder $query) => $query->where('results.device_id', $device))
            ->when($run !== null, fn(Builder $query) => $query->where('results.run_id', $run))
            ->when($status !== null, fn(Builder $query) => $query->where('results.status', $status))
            ->when($profile !== null, fn(Builder $query) => $query->where('results.profile', $profile));

        if ($search !== '') {
            $pattern = '%' . strtr(mb_strtolower($search), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->where(function (Builder $query) use ($pattern): void {
                $query->whereRaw("LOWER(results.hostname) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(results.profile) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(results.archive_notes) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(results.archive_tags) LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("LOWER(results.error) LIKE ? ESCAPE '!'", [$pattern]);
            });
        }

        if ($sort === 'archive') {
            $query->selectRaw("CASE WHEN results.status = 'success' AND results.sha256 IS NOT NULL
                AND results.archive_bytes > 0 THEN 1 ELSE 0 END AS has_archive");
        }
        if ($sort !== null && isset(self::RESULT_SORT_COLUMNS[$sort])) {
            $query->orderBy(self::RESULT_SORT_COLUMNS[$sort], $direction === 'asc' ? 'asc' : 'desc');
        }

        return $query->orderByDesc('results.id')->simplePaginate(25)->withQueryString();
    }

    /**
     * Return device IDs and the last successful collection, including unchanged observations.
     *
     * @param BackupSchedule $schedule The backup schedule to check for overdue devices.
     *
     * @return Collection<int, string|null> A collection mapping device IDs to the last successful collection time.
     *
     * @since 0.0.1
     */
    public function overdueDevices(BackupSchedule $schedule): Collection {
        $due = $schedule->dueSince();
        if ($due === null) {
            return collect();
        }
        $ids = Target::inventory('')->reorder()->where('disabled', false)
            ->whereHas('attribs', fn($query) => $query->where('attrib_type', Target::ATTRIBUTE))
            ->pluck('device_id');
        $last = $this->collected($this->resultDetails(), 'results.profile')
            ->whereIntegerInRaw('results.device_id', $ids)
            ->whereIn('results.status', ['success', 'unchanged'])
            ->select('results.device_id', DB::raw('MAX(runs.started_at) AS last_success'))
            ->groupBy('results.device_id')->pluck('last_success', 'device_id');

        $cutoff = $due->toDateTimeString();
        return $ids->mapWithKeys(fn($id) => [$id => $last->get($id)])
            ->filter(fn($time) => $time === null || $time < $cutoff);
    }

    /**
     * Use due times so intentional SFTP retry delays do not count as a stalled worker.
     *
     * @param int $minutes The number of minutes to check for warnings.
     * @param bool $sftp Whether to include SFTP transfers in the warnings.
     *
     * @return array The list of queue warnings.
     *
     * @since 0.0.1
     */
    public function queueWarnings(int $minutes, bool $sftp): array {
        $cutoff = now('UTC')->subMinutes($minutes);
        $warnings = [];
        $queues = [
            'Backup requests' => [$this->db->table('device_backup_runs')->where('status', 'queued'), 'requested_at'],
            'Integrity checks' => [$this->db->table('device_backup_results'), 'integrity_requested_at'],
        ];
        if ($sftp) {
            $queues['SFTP transfers'] = [$this->db->table('device_backup_results'), 'sftp_due_at'];
        }
        foreach ($queues as $label => [$query, $column]) {
            $row = $query->where($column, '<=', $cutoff)
                ->selectRaw("COUNT(*) AS total, MIN($column) AS oldest")->first();
            if ($row->total) {
                $warnings[$label] = $row;
            }
        }

        return $warnings;
    }

    /**
     * Get the latest backup attempts for the given devices.
     *
     * @param array $devices The list of device IDs.
     * @return Collection
     *
     * @since 0.0.1
     */
    public function latestAttempts(array $devices, bool $collectionsOnly = false): Collection {
        $latest = $this->excludeProgramming($this->db->table('device_backup_results'), 'profile')
            ->when($collectionsOnly, fn($q) => $this->collected($q, 'profile'))
            ->selectRaw('max(id) as id')
            ->whereIn('device_id', $devices)
            ->groupBy('device_id');

        return $this->resultDetails()->whereIn('results.id', $latest)->get()->keyBy('device_id');
    }

    /**
     * Keep confirmed changes visible after archive retention removes the ZIP.
     *
     * @param array $devices The list of device IDs.
     * @return Collection
     *
     * @since 0.0.1
     */
    public function lastConfigurationChanges(array $devices): Collection {
        return $this->db->table('device_backup_results')
            ->whereIn('device_id', $devices)->whereNotNull('configuration_changed_at')
            ->groupBy('device_id')->selectRaw('device_id, MAX(configuration_changed_at) AS changed_at')
            ->pluck('changed_at', 'device_id');
    }

    /**
     * Find a downloadable backup for the given device and optional result ID.
     *
     * @param int $device The device ID.
     * @param int|null $id The result ID, if any.
     * @return object|null The downloadable backup object if found, null otherwise.
     *
     * @since 0.0.1
     */
    public function findDownload(int $device, ?int $id = null): ?object {
        $query = $this->downloadable()->where('results.device_id', $device);
        return $id === null
            ? $this->excludeProgramming($query, 'results.profile')->orderByDesc('results.id')->first()
            : $query->where('results.id', $id)->first();
    }

    /**
     * Queue integrity checks for all eligible backups.
     *
     * @param Authenticatable $actor The actor requesting the integrity checks.
     * @return int The number of backups queued for integrity checks.
     *
     * @since 0.0.1
     */
    public function queueAllIntegrityChecks(Authenticatable $actor): int {
        return $this->db->transaction(function () use ($actor): int {
            $count = 0;
            $requested = now('UTC');
            $this->db->table('device_backup_results')
                ->where('status', 'success')->whereNotNull('sha256')->where('archive_bytes', '>', 0)
                ->whereNull('integrity_requested_at')->select('id', 'device_id')->lockForUpdate()
                ->chunkById(100, function ($rows) use ($actor, $requested, &$count): void {
                    $count += $this->db->table('device_backup_results')->whereIn('id', $rows->pluck('id'))
                        ->update(['integrity_requested_at' => $requested]);
                    $events = $rows->map(fn($row) => $this->auditEvent(
                        $row->device_id,
                        $row->id,
                        'Integrity check requested',
                        $actor
                    ));
                    $this->db->table('device_backup_audit')->insert($events->all());
                });
            return $count;
        });
    }

    /**
     * Scheduled passes prioritize user requests and bound work per minute.
     *
     * @param int|null $device The device ID to filter by, or null for all devices.
     * @param bool $scheduled Whether this is a scheduled pass.
     * @param bool $weekly Whether this is a weekly pass.
     *
     * @return iterable The list of integrity check candidates.
     *
     * @since 0.0.1
     */
    public function integrityCandidates(?int $device, bool $scheduled, bool $weekly): iterable {
        $query = $this->db->table('device_backup_results')
            ->select('id', 'device_id', 'archive_bytes', 'sha256')
            ->where('status', 'success')->whereNotNull('sha256')->where('archive_bytes', '>', 0)
            ->when($device !== null, fn(Builder $query) => $query->where('device_id', $device));
        if (!$scheduled) {
            return $query->lazyById(100);
        }

        return $query->where(function (Builder $query) use ($weekly): void {
            $query->whereNotNull('integrity_requested_at');
            if ($weekly) {
                $query->orWhereNull('integrity_checked_at')
                    ->orWhere('integrity_checked_at', '<=', now('UTC')->subWeek());
            }
        })->orderByRaw('CASE WHEN integrity_requested_at IS NULL THEN 1 ELSE 0 END')
            ->orderBy('integrity_requested_at')->orderBy('integrity_checked_at')->orderBy('id')->limit(10)->get();
    }

    /**
     * Verify the integrity of a stored archive.
     *
     * @param object $archive The archive to verify.
     * @return bool|null True if the archive passed the integrity check, false if it failed, or null if the archive was not found.
     *
     * @since 0.0.1
     */
    public function verifyStoredArchive(object $archive): ?bool {
        try {
            $this->readArchive($archive, null);
            $passed = true;
        } catch (BackupFailure) {
            $passed = false;
        }

        // Avoid holding locks during the read. Ignore a copy removed by concurrent retention.
        return $this->db->transaction(function () use ($archive, $passed): ?bool {
            $query = $this->db->table('device_backup_results')->where('id', $archive->id)
                ->where('device_id', $archive->device_id)->where('sha256', $archive->sha256)
                ->where('archive_bytes', $archive->archive_bytes);
            $row = (clone $query)->lockForUpdate()->first();
            if (!$row) {
                return null;
            }
            $query->update([
                'integrity_requested_at' => null,
                'integrity_checked_at' => now('UTC'),
                'integrity_passed' => $passed,
            ]);
            if ($row->integrity_requested_at !== null || !$passed || (string) $row->integrity_passed === '0') {
                $event = $passed ? 'Integrity check passed' : 'Integrity check failed';
                $this->db->table('device_backup_audit')->insert($this->auditEvent($row->device_id, $row->id, $event, null));
            }
            return $passed;
        }, 3);
    }

    /**
     * Get storage usage by device.
     *
     * @return Collection The collection of storage usage statistics per device.
     *
     * @since 0.0.1
     */
    public function storageByDevice(): Collection {
        $protected = 'archive_protected = 1 OR baseline_device_id IS NOT NULL';
        $usage = $this->db->table('device_backup_results')
            ->where('status', 'success')->whereNotNull('sha256')->where('archive_bytes', '>', 0)
            ->groupBy('device_id')
            ->selectRaw('device_id, MAX(id) AS newest, COUNT(*) AS archives, SUM(archive_bytes) AS bytes')
            ->selectRaw("SUM(CASE WHEN $protected THEN 1 ELSE 0 END) AS protected_count")
            ->selectRaw("SUM(CASE WHEN $protected THEN archive_bytes ELSE 0 END) AS protected_bytes")
            ->selectRaw('COUNT(baseline_device_id) AS baselines')
            ->selectRaw('MAX(integrity_checked_at) AS last_checked')
            ->selectRaw('COUNT(integrity_checked_at) AS checked_count, COUNT(integrity_requested_at) AS queued_count')
            ->selectRaw('SUM(CASE WHEN integrity_passed = 0 THEN 1 ELSE 0 END) AS failed_count');

        return $this->db->query()->fromSub($usage, 'usage_totals')
            ->join('device_backup_results as latest', 'latest.id', '=', 'usage_totals.newest')
            ->select('usage_totals.*', 'latest.hostname')
            ->orderByDesc('usage_totals.bytes')->orderBy('usage_totals.device_id')->get();
    }

    /**
     * Get the available archive choices for a device.
     *
     * @param int $device The device ID.
     * @return Collection The collection of archive choices.
     *
     * @since 0.0.1
     */
    public function archiveChoices(int $device): Collection {
        return $this->downloadable()->where('results.device_id', $device)
            ->select(
                'results.id',
                'results.profile',
                'results.archive_tags',
                'results.baseline_device_id',
                'runs.started_at as run_started_at'
            )
            ->orderByDesc('results.id')->get();
    }

    /**
     * Get the most recent downloads for a device.
     *
     * @param int $device The device ID.
     * @return Collection The collection of recent downloads.
     *
     * @since 0.0.1
     */
    public function recentDownloads(int $device): Collection {
        return $this->collected($this->downloadable(), 'results.profile')->where('results.device_id', $device)
            ->orderByDesc('results.id')->limit(2)->get();
    }

    /**
     * Compare each device's last observed configuration in the window with its preceding snapshot.
     *
     * @param DateTimeInterface $start The start of the observation window.
     * @param DateTimeInterface $end The end of the observation window.
     * @return Collection The collection of weekly snapshots.
     *
     * @since 0.0.1
     */
    public function weeklySnapshots(DateTimeInterface $start, DateTimeInterface $end): Collection {
        $successful = $this->collected($this->resultDetails(), 'results.profile')
            ->whereIn('results.status', ['success', 'unchanged']);
        $period = (clone $successful)->where('runs.started_at', '>', $start)->where('runs.started_at', '<=', $end);
        $latest = $this->weeklyRanked($period, 'desc');
        $devices = (clone $period)->select('results.device_id')->distinct();
        $previous = $this->weeklyRanked((clone $successful)->where('runs.started_at', '<=', $start)
            ->whereIn('results.device_id', $devices), 'desc');
        $first = $this->weeklyRanked($period, 'asc');

        return $latest->map(static function (object $snapshot, int $device) use ($previous, $first): array {
            $baseline = $previous->get($device) ?? $first->get($device);

            return ['latest' => $snapshot, 'previous' => $baseline->id === $snapshot->id ? null : $baseline];
        });
    }

    /**
     * Rank snapshots within a weekly observation window.
     *
     * @param Builder $query The query builder for snapshots.
     * @param string $direction The direction to rank snapshots ('asc' or 'desc').
     * @return Collection The collection of ranked snapshots.
     *
     * @since 0.0.1
     */
    private function weeklyRanked(Builder $query, string $direction): Collection {
        $query = (clone $query)->selectRaw(
            "row_number() over (partition by results.device_id order by runs.started_at $direction, results.id $direction) as snapshot_rank"
        );

        return $this->db->query()->fromSub($query, 'snapshots')->where('snapshot_rank', 1)->get()->keyBy('device_id');
    }

    /**
     * A newer retained copy can supply the same archived bytes of a deduplicated snapshot.
     *
     * @param object $snapshot The snapshot to find an archive for.
     * @return object|null The archive object if found, or null if not found.
     *
     * @since 0.0.1
     */
    public function weeklyArchive(object $snapshot): ?object {
        $archive = $this->findDownload($snapshot->device_id, $snapshot->id);
        if ($archive !== null || $snapshot->content_sha256 === null) {
            return $archive;
        }

        return $this->downloadable()->where('results.device_id', $snapshot->device_id)
            ->where('results.profile', $snapshot->profile)
            ->where('results.content_sha256', $snapshot->content_sha256)
            ->orderByDesc('results.id')->first();
    }

    /**
     * Get the latest Web600 programming snapshot for a device.
     *
     * @param int $device The device ID.
     * @return object|null The latest programming snapshot, or null if not found.
     *
     * @since 0.0.1
     */
    public function latestWeb600Programming(int $device): ?object {
        return $this->downloadable()->where('results.device_id', $device)
            ->where('results.profile', Web600Collector::PROGRAMMING_PROFILE)->orderByDesc('results.id')->first();
    }

    /**
     * Filter snapshots that have been collected but not uploaded.
     *
     * @param Builder $query The query builder for snapshots.
     * @param string $column The column to check for upload status.
     * @return Builder The modified query builder.
     *
     * @since 0.0.1
     */
    private function collected(Builder $query, string $column): Builder {
        return $query->where(fn(Builder $profiles) => $profiles
            ->whereNull($column)->orWhereNotIn($column, self::UPLOAD_PROFILES));
    }

    /**
     * Exclude Web600 programming snapshots from the query.
     *
     * @param Builder $query The query builder for snapshots.
     * @param string $column The column to check for the programming profile.
     * @return Builder The modified query builder.
     *
     * @since 0.0.1
     */
    private function excludeProgramming(Builder $query, string $column): Builder {
        return $query->where(fn(Builder $profiles) => $profiles
            ->whereNull($column)->orWhere($column, '<>', Web600Collector::PROGRAMMING_PROFILE));
    }

    /**
     * Get the details of backup results.
     *
     * @return Builder
     *
     * @since 0.0.1
     */
    private function resultDetails(): Builder {
        return $this->db->table('device_backup_results as results')
            ->join('device_backup_runs as runs', 'runs.id', '=', 'results.run_id')
            ->select('results.*', 'runs.started_at as run_started_at', 'runs.finished_at as run_finished_at');
    }

    /**
     * Get the query builder for downloadable backup results.
     *
     * @return Builder
     *
     * @since 0.0.1
     */
    private function downloadable(): Builder {
        return $this->resultDetails()->where('results.status', 'success')
            ->whereNotNull('results.sha256')->where('results.archive_bytes', '>', 0);
    }

    /**
     * Export a downloadable backup to the specified path.
     *
     * @param int $id The result ID of the backup to export.
     * @param string $path The path to export the backup to.
     *
     * @throws BackupFailure If the export fails.
     *
     * @since 0.0.1
     */
    public function export(int $id, string $path): void {
        $result = $this->downloadable()->where('results.id', $id)->first();
        if (!$result) {
            throw new BackupFailure('No successful backup has that result ID.');
        }
        if (file_exists($path) || !is_dir(dirname($path))) {
            throw new BackupFailure('Choose a new filename in an existing directory.');
        }
        $temporary = dirname($path) . '/.' . bin2hex(random_bytes(12)) . '.partial';
        $stream = fopen($temporary, 'xb');
        if (!$stream) {
            throw new BackupFailure('Could not open the backup export file.');
        }
        try {
            $this->copyVerifiedArchive($result, $stream);
            if (!fflush($stream) || !@link($temporary, $path)) {
                throw new BackupFailure('Could not publish the export. Choose a new, writable filename.');
            }
        } finally {
            fclose($stream);
            unlink($temporary);
        }
    }
    /**
     * Copy the verified archive to the given stream.
     *
     * @param object $result The backup result object.
     * @param resource $stream The stream to copy the archive to.
     *
     * @throws BackupFailure If the copy or verification fails.
     *
     * @since 0.0.1
     */
    public function copyVerifiedArchive(object $result, $stream): void {
        $this->readArchive($result, $stream);
    }

    /**
     * Read and verify the archive from the database chunks.
     *
     * @param object $result The backup result object.
     * @param resource|null $stream The stream to write the archive to, or null to skip writing.
     *
     * @throws BackupFailure If the verification fails.
     *
     * @since 0.0.1
     */
    private function readArchive(object $result, $stream): void {
        $hash = hash_init('sha256');
        $size = 0;
        $chunks = $this->db->table('device_backup_chunks')->where('result_id', $result->id)->lazyById(20, 'sequence');
        foreach ($chunks as $chunk) {
            if ($stream !== null && fwrite($stream, $chunk->payload) !== strlen($chunk->payload)) {
                throw new BackupFailure('Could not write the backup export.');
            }
            hash_update($hash, $chunk->payload);
            $size += strlen($chunk->payload);
        }
        if ($size !== (int) $result->archive_bytes || !hash_equals($result->sha256, hash_final($hash))) {
            throw new BackupFailure('The stored archive failed checksum verification.');
        }
    }
}
