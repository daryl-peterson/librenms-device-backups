<?php

namespace DRP\DeviceBackups\Console;

use App\Models\Device;
use Carbon\CarbonImmutable;
use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupDebugLog;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupSchedule;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\Collector;
use DRP\DeviceBackups\Backup\DeviceSshStatus;
use DRP\DeviceBackups\Backup\ManualBackupRequests;
use DRP\DeviceBackups\Backup\OffsiteSftp;
use DRP\DeviceBackups\Backup\SshConnection;
use DRP\DeviceBackups\Backup\SshFailure;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Backup\WebExport;
use DRP\DeviceBackups\Backup\ChangeAlerts;
use DRP\DeviceBackups\Backup\WeeklyBackupReport;
use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginDb;
use DRP\DeviceBackups\PluginSettings;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use phpseclib4\Exception\BaseException as SshException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use LibreNMS\Util\Mail;
use Throwable;

/**
 * LibreNMS Device Backups Plugin Run Backups Console Command.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class RunBackups extends Command {
    protected $signature = 'device-backups:run
        {device? : Back up only this LibreNMS device ID}
        {--check : Validate local settings and enrollment without contacting devices}
        {--scheduled : Run all enrolled devices and send the scheduled report}
        {--request= : Process the specified queued manual backup request}';

    protected $description = 'Collect and verify encrypted backups from enrolled LibreNMS devices';

    public function handle(ManualBackupRequests $requests): int {
        if (!PluginDb::isReady()) {
            $this->error(PluginDb::SETUP_REQUIRED);
            return self::FAILURE;
        }

        $id = $this->positiveInt($this->argument('device'));
        $request = $this->positiveInt($this->option('request'));
        if (($this->argument('device') !== null && $id === null)
            || ($this->option('request') !== null && ($request === null || $id === null || $this->option('check')))
        ) {
            $this->error('Enter a valid device ID and manual request ID.');
            return self::FAILURE;
        }
        if ($id !== null && $this->option('scheduled')) {
            $this->error('Scheduled backups must run without a device ID.');
            return self::FAILURE;
        }

        $claimed = false;
        $previousUmask = umask(0077);
        try {
            if ($request !== null && !$requests->isQueued($request, $id)) {
                return self::SUCCESS;
            }

            return $this->runBackups($id, $request, $requests, $claimed);
        } catch (BackupFailure $e) {
            $message = $e->getMessage();
        } catch (Throwable) {
            $message = 'Device Backups could not complete the run. Check backup database access and storage.';
        } finally {
            umask($previousUmask);
        }

        if ($request !== null) {
            try {
                $requests->fail($request, $id, $claimed, $message);
            } catch (Throwable) {
                $this->warn('Could not update the manual request in the backup database.');
            }
        }
        $this->error($message);
        return self::FAILURE;
    }

    private function positiveInt(mixed $value): ?int {
        return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    private function runBackups(?int $id, ?int $request, ManualBackupRequests $requests, bool &$claimed): int {
        if (!PluginData::getPluginModel()?->plugin_active) {
            throw new BackupFailure('Enable Device Backups in LibreNMS first.');
        }

        $targets = Device::query()
            ->where('disabled', false)
            ->whereHas('attribs', fn($query) => $query->where('attrib_type', Target::ATTRIBUTE))
            ->with(['attribs' => fn($query) => $query->where('attrib_type', Target::ATTRIBUTE)])
            ->when($id !== null, fn($query) => $query->whereKey($id));
        if (!$targets->exists()) {
            throw new BackupFailure('No enabled, enrolled devices matched. Enroll a device through Device Backups SSH Status or device-backups:configure.');
        }

        $settings = PluginData::getSettings();
        $password = PluginSettings::archivePassword($settings);
        if ($password === null) {
            throw new BackupFailure('Set a ZIP archive password in Settings or use DEVICE_BACKUPS_ARCHIVE_PASSWORD before running backups.');
        }
        Archives::verifyAvailable();
        $storage = storage_path('app/private/device-backups');
        $reserve = max(0, (int) config('device-backups.reserve_bytes'));
        $recipient = $this->option('scheduled')
            ? (string) ($settings['backup_report_email'] ?? '')
            : null;
        $schema = Schema::connection(PluginDb::getDbConnection());
        foreach (['device_backup_runs', 'device_backup_results', 'device_backup_chunks', 'device_backup_audit'] as $table) {
            if (!$schema->hasTable($table)) {
                throw new BackupFailure('Backup database tables are missing. Run the Device Backups migration for the configured database.');
            }
        }

        if ($this->option('check')) {
            $count = 0;
            foreach ($targets->lazyById(100, 'device_id') as $device) {
                try {
                    $this->deviceSettings($device);
                } catch (Throwable) {
                    throw new BackupFailure("Backup enrollment for device {$device->getKey()} could not be loaded.");
                }
                $count++;
            }
            Archives::checkSpace(is_dir($storage) ? $storage : storage_path(), $reserve);
            $this->info("$count device(s) enrolled. Backup database tables are available.");
            if ($recipient !== null && !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                $this->warn('Set a backup report email address in Device Backups Settings.');
            }
            return self::SUCCESS;
        }

        if (!is_dir($storage) && !mkdir($storage, 0700, true) && !is_dir($storage)) {
            throw new BackupFailure('Could not create the private backup storage directory.');
        }
        $lock = fopen($storage . '/run.lock', 'c');
        if (!$lock) {
            throw new BackupFailure('Could not open the backup run lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                if ($request !== null) {
                    return self::SUCCESS;
                }
                throw new BackupFailure('Another Device Backups run is active.');
            }

            if ($request !== null) {
                $claimed = $requests->claim($request, $id);
                if (!$claimed) {
                    return self::SUCCESS;
                }
            }

            $run = $storage . '/work-' . bin2hex(random_bytes(12));
            if (!mkdir($run, 0700)) {
                throw new BackupFailure('Could not create the private backup staging directory.');
            }

            try {
                return $this->collect(new BackupStore(), $targets, $run, $password, $reserve, $recipient, $request);
            } finally {
                rmdir($run);
            }
        } finally {
            fclose($lock);
        }
    }

    private function collect(BackupStore $store, Builder $targets, string $work, #[\SensitiveParameter] string $password, int $reserve, ?string $recipient, ?int $request): int {
        $run = $request ?? $store->start();
        $settings = PluginData::getSettings();
        $archiveLimit = (int) ($settings['backups_per_device'] ?? 0);
        $offsite = (bool) ($settings[OffsiteSftp::SETTINGS_KEY]['enabled'] ?? false);
        $debugEnabled = (bool) ($settings[BackupDebugLog::SETTINGS_KEY] ?? false);
        $alertRecipient = filter_var($settings['change_alert_email'] ?? '', FILTER_VALIDATE_EMAIL);
        $changes = [];
        $failures = [];
        $success = 0;
        $unchanged = 0;
        $failure = 0;

        foreach ($targets->lazyById(100, 'device_id') as $device) {
            $archive = "$work/device-{$device->getKey()}.zip";
            $debug = $debugEnabled ? new BackupDebugLog($run, (int) $device->getKey()) : null;
            try {
                $result = $this->backupDevice($device, $work, $password, $reserve, $archive, $debug);
                $result['run_id'] = $run;
                try {
                    if ($result['status'] === 'success') {
                        $debug?->step('store backup');
                        $attempt = $store->recordCapture($result, $archive, $archiveLimit, $password, $offsite, alerts: (bool) $alertRecipient);
                        if (isset($attempt['change'])) {
                            $changes[] = $attempt + ['device_id' => $result['device_id'], 'hostname' => $result['hostname']];
                        }
                        $id = $attempt['id'];
                        $result['status'] = $attempt['status'];
                    } else {
                        $id = $store->record($result);
                    }
                } catch (Throwable) {
                    $debug?->step('store backup result failed');
                    $result['status'] = 'failed';
                    $result['error'] = 'Could not store the backup in the database.';
                    unset($result['sha256'], $result['archive_bytes'], $result['content_sha256']);
                    try {
                        $id = $store->record($result);
                    } catch (Throwable) {
                        $id = null;
                    }
                }
            } finally {
                if (is_file($archive)) {
                    unlink($archive);
                }
            }
            $debug?->write($result['profile'] ?? null, $result['status']);

            $name = preg_replace('/[\r\n]+/', ' ', $result['hostname']);
            $detail = match ($result['status']) {
                'success' => "OK $name (device {$result['device_id']}, backup ID $id)",
                'unchanged' => "NO CHANGE $name (device {$result['device_id']})",
                default => "FAILED $name (device {$result['device_id']}) - {$result['error']}",
            };
            $this->line($detail);
            if ($result['status'] === 'success') {
                $success++;
            } elseif ($result['status'] === 'unchanged') {
                $unchanged++;
            } else {
                $failures[] = $detail;
                $failure++;
            }
        }

        $completed = $success + $unchanged;
        $failed = $failure > 0 || $completed === 0;
        $emailStatus = $recipient === null ? 'not_sent' : 'not_configured';
        if ($recipient !== null && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            $title = "Device Backups scheduled run #$run";
            $subject = ($failed ? '[ACTION REQUIRED]' : '[SUCCESS]') . " $title";
            $body = "$title\nCompleted: $completed\nNo change: $unchanged\nFailed: $failure";
            if ($failures !== []) {
                $body .= "\n\nFailed devices\n" . implode("\n", $failures);
            }
            try {
                $end = CarbonImmutable::parse($store->findRun($run)->started_at, 'UTC')
                    ->setTimezone(BackupSchedule::fromSettings($settings)->timezone);
                $counts = $store->weeklySnapshots(WeeklyBackupReport::start($end), $end->utc())
                    ->countBy(static fn (array $row): string => WeeklyBackupReport::inspect($store, $row['previous'], $row['latest'], $password)['status']);
                $body .= "\n\nWeekly configuration comparison";
                foreach (WeeklyBackupReport::LABELS as $key => $label) {
                    $body .= "\n$label: " . $counts->get($key, 0);
                }
                if (Route::has('device-backups.backups.weekly-report')) {
                    $body .= "\n" . route('device-backups.backups.weekly-report', ['run' => $run]);
                }
            } catch (Throwable) {
                $body .= "\n\nWeekly configuration comparison could not be summarized.";
            }
            try {
                $emailStatus = Mail::send($recipient, $subject, $body, false, false, false) ? 'sent' : 'failed';
            } catch (Throwable) {
                $emailStatus = 'failed';
            }
        }

        $alertStatus = $alertRecipient ? ChangeAlerts::send($alertRecipient, $run, $changes) : null;
        if ($alertStatus === 'failed') {
            $this->warn('Configuration change alert delivery failed.');
        }
        $store->finish($run, $failed, $emailStatus, $alertStatus);
        $this->info("Run $run. Succeeded: $success. No change: $unchanged. Failed: $failure. Email: $emailStatus.");

        return $failed || $emailStatus === 'failed' || $alertStatus === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    private function deviceSettings(Device $device): array {
        $settings = Target::get($device);
        if (isset(WebExport::MEMBERS[$settings['profile'] ?? ''])) {
            WebExport::validate($settings);
            SshConnection::host($device->hostname);
            return $settings;
        }
        if (($settings['profile'] ?? null) === Web600Collector::PROFILE) {
            Web600Collector::validate($settings);
            SshConnection::host($device->hostname);

            return $settings;
        }
        if (
            !in_array($settings['profile'] ?? null, Target::profiles(), true)
            || !SshConnection::validFingerprint($settings['fingerprint'] ?? '')
            || ($settings['user'] ?? '') === '' || ($settings['password'] ?? '') === ''
            || !filter_var($settings['port'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
        ) {
            throw new BackupFailure('Invalid device backup enrollment.');
        }
        SshConnection::host($device->hostname);

        return $settings;
    }

    private function backupDevice(Device $device, string $run, #[\SensitiveParameter] string $password, int $reserve, string $archive, ?BackupDebugLog $debug): array {
        $id = $device->getKey();
        $result = ['device_id' => $id, 'hostname' => $device->hostname, 'status' => 'failed'];
        $staged = [];

        try {
            $debug?->step('check storage');
            Archives::checkSpace($run, $reserve);
            $debug?->step('load device enrollment');
            $settings = $this->deviceSettings($device);
            $result['profile'] = $settings['profile'];
            if (isset(WebExport::MEMBERS[$settings['profile']])) {
                $member = WebExport::MEMBERS[$settings['profile']];
                $staged[$member] = "$run/.$id-$member";
                $debug?->step('download device configuration');
                WebExport::capture($device->hostname, $settings, $staged[$member]);
            } elseif ($settings['profile'] === Web600Collector::PROFILE) {
                $member = Web600Collector::CONFIGURATION;
                $staged[$member] = "$run/.$id-$member";
                $debug?->step('read WEB600 configuration over Modbus TCP');
                Web600Collector::run($device, $settings, $staged[$member]);
            } else {
                $this->captureOverSsh($device, $settings, $run, $reserve, $debug, $staged);
            }

            $debug?->step('create and verify encrypted archive');
            Archives::checkSpace($run, $reserve);
            $fingerprint = Archives::captureFingerprint($staged, $settings['profile']);
            $checksum = Archives::zipFiles($archive, $staged, $password);
            $bytes = filesize($archive);
            if ($bytes === false) {
                throw new BackupFailure('Could not determine the encrypted archive size.');
            }

            return array_replace($result, [
                'status' => 'success', 'archive_bytes' => $bytes, 'sha256' => $checksum, 'content_sha256' => $fingerprint,
            ]);
        } catch (SshFailure $e) {
            $debug?->step($e->status, $e->debugReason);
            $result['error'] = $e->getMessage();
        } catch (BackupFailure $e) {
            $result['error'] = $e->getMessage();
        } catch (SshException) {
            $result['error'] = 'Device SSH connection or export failed.';
        } catch (Throwable) {
            $result['error'] = 'Could not read the device enrollment or verify the captured backup.';
        } finally {
            foreach ($staged as $stage) {
                if (is_file($stage)) {
                    unlink($stage);
                }
            }
        }

        return $result;
    }

    private function captureOverSsh(Device $device, #[\SensitiveParameter] array $settings, string $run, int $reserve, ?BackupDebugLog $debug, array &$staged): void {
        $id = $device->getKey();
        $captures = Target::captures($settings);
        $debug?->step('connect and authenticate over SSH');
        $ssh = DeviceSshStatus::connect($device, $settings);
        $hostname = Target::promptName($device, $settings);
        foreach ($captures as $member => $capture) {
            Archives::checkSpace($run, $reserve);
            $staged[$member] = "$run/.$id-$member";
            try {
                $debug?->step('capture configuration');
                Collector::capture($ssh, $hostname, $capture, $staged[$member], $debug);
            } catch (BackupFailure $e) {
                if (count($captures) === 1) {
                    throw $e;
                }
                throw new BackupFailure("$member: " . $e->getMessage(), previous: $e);
            }
        }
    }
}
