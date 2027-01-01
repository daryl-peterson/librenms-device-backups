<?php

namespace DRP\DeviceBackups\Controllers;


use PDOException;
use Throwable;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use LibreNMS\Util\Mail;

use DRP\DeviceBackups\Backup\BackupDebugLog;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupStore;
use DRP\DeviceBackups\Backup\OffsiteSftp;
use DRP\DeviceBackups\Backup\SshConnection;
use DRP\DeviceBackups\Log;
use DRP\DeviceBackups\TraitHidePrivates;
use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginDb;
use DRP\DeviceBackups\PluginSettings;
use DRP\DeviceBackups\PluginUpdater;
use DRP\DeviceBackups\TraitValidateAdmin;

/**
 * LibreNMS Device Backups Plugin Controller
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
class PluginController extends Controller {
    use TraitHidePrivates;
    use TraitValidateAdmin;

    private PluginData $plugin;

    /**
     * Constructor.
     *
     * @since 0.0.1
     */
    public function __construct() {
        $this->plugin = PluginData::getInstance();
    }

    /**
     * Plugin main page.
     *
     * @return View
     * @since 0.0.1
     */
    public function index(): View {
        return view("{$this->plugin->name}::page");
    }

    /**
     * Settings page.
     *
     * @return View
     * @since 0.0.1
     */
    public function settings(): View {
        $this->validateAdmin();

        $updater = app(PluginUpdater::class);
        $release = $updater->cached();
        $database = PluginSettings::databaseSettings($this->plugin->settings);
        unset($database['password']);
        $databaseReady = PluginDb::isReady($this->plugin->settings);
        $sftp = $this->plugin->settings[OffsiteSftp::SETTINGS_KEY] ?? [];
        unset($sftp['encrypted_password']);
        try {
            $sftpQueue = $databaseReady && $sftp !== [] ? (new BackupStore())->sftpQueueSummary() : null;
        } catch (QueryException) {
            $sftpQueue = null;
        }

        return view("{$this->plugin->name}::settings", [
            'plugin' => $this->plugin,
            'database' => $database,
            'release' => $release,
            'updateAvailable' => $updater->newer($release['version'] ?? null),
            'managedInstall' => $updater->managed(),
            'updateJob' => $this->plugin->settings['plugin_update'] ?? null,
            'databaseSaved' => PluginSettings::hasSavedDatabase($this->plugin->settings),
            'databaseReady' => $databaseReady,
            'sftp' => $sftp,
            'sftpQueue' => $sftpQueue,
            'archivePasswordSaved' => PluginSettings::hasSavedArchivePassword($this->plugin->settings),
            'debugEnabled' => $this->plugin->settings[BackupDebugLog::SETTINGS_KEY] ?? false,
        ]);
    }

    /**
     * Save the plugin database settings.
     *
     * @param Request $request
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function checkUpdate(PluginUpdater $updater): RedirectResponse {
        $this->validateAdmin();
        $latest = $updater->check();
        return redirect()->route('device-backups.settings')->with(
            $latest ? 'success' : 'error',
            $latest ? "Latest stable release: v$latest." : 'Could not check Packagist. Try again later.'
        );
    }

    /**
     * Install a plugin update.
     *
     * @param Request $request
     * @param PluginUpdater $updater
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function installUpdate(Request $request, PluginUpdater $updater): RedirectResponse {
        $this->validateAdmin();
        abort_unless(PluginData::getPluginModel()?->plugin_active, 404);
        $data = $request->validate(['version' => ['required', 'string'], 'confirm' => ['accepted']]);
        $queued = $updater->queue($data['version'], (int) auth()->id());
        return redirect()->route('device-backups.settings')->with(
            $queued ? 'success' : 'error',
            $queued ? 'Update queued for the LibreNMS scheduler.' : 'Update unavailable or already pending. Check for updates again.'
        );
    }

    /**
     * Save the debug logging setting.
     *
     * @param Request $request
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    public function saveDebugLogging(Request $request): RedirectResponse {
        $this->validateAdmin();
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        try {
            $saved = (new PluginSettings())->saveDebugLogging((bool) $enabled);
        } catch (QueryException) {
            $saved = false;
        }

        return $saved
            ? $this->settingsResponse($request, true, 'success', 'Backup debug logging ' . ($enabled ? 'enabled.' : 'disabled.'))
            : $this->settingsResponse($request, true, 'error', 'Could not save the debug logging setting.');
    }

    /**
     * Download the debug log.
     *
     * @return Response
     *
     * @since 0.0.1
     */
    public function downloadDebugLog(): Response {
        $this->validateAdmin();
        $log = BackupDebugLog::read();

        return response($log !== '' ? $log : "No backup debug entries are available.\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="device-backups-debug.log"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Test database connection.
     *
     * @param Request $request
     * @return JsonResponse|RedirectResponse
     * @since 0.0.1
     */
    public function testConnection(Request $request): JsonResponse|RedirectResponse {
        return $this->handleSettings($request, false);
    }

    /**
     * Test report email.
     *
     * @param Request $request
     * @return JsonResponse|RedirectResponse
     * @since 0.0.1
     */
    public function testReportEmail(Request $request): JsonResponse|RedirectResponse {
        $this->validateAdmin();

        $validator = Validator::make($request->only('backup_report_email'), [
            'backup_report_email' => ['required', 'email', 'max:254'],
        ], attributes: ['backup_report_email' => 'Backup Report Email']);
        if ($validator->fails()) {
            return $this->settingsResponse($request, false, 'error', $validator->errors()->first());
        }

        $recipient = $validator->validated()['backup_report_email'];
        try {
            $sent = Mail::send(
                $recipient,
                'Device Backups test email',
                'This is a test of the LibreNMS mail settings used for scheduled Device Backups reports.',
                false,
                false,
                false
            );
        } catch (Throwable) {
            $sent = false;
        }

        return $sent
            ? $this->settingsResponse($request, false, 'success', "Test email sent to $recipient.")
            : $this->settingsResponse($request, false, 'error', 'Could not send the test email. Check the LibreNMS mail settings.');
    }

    /**
     * Save plugin settings.
     *
     * @param Request $request
     * @return RedirectResponse
     * @since 0.0.1
     */
    public function saveSettings(Request $request): JsonResponse|RedirectResponse {
        if ($request->input('settings_action') === 'archive-password') {
            return $this->saveArchivePassword($request);
        }
        if (in_array($request->input('settings_action'), ['sftp-test', 'sftp-save'], true)) {
            return $this->handleSftp($request);
        }
        if ($request->input('database_action') === 'migrate') {
            return $this->migrateDatabase($request);
        }

        return $this->handleSettings($request, true);
    }

    /**
     * Handle SFTP settings.
     *
     * @param Request $request
     * @return JsonResponse|RedirectResponse
     *
     * @since 0.0.1
     */
    private function handleSftp(Request $request): JsonResponse|RedirectResponse {
        $this->validateAdmin();
        $test = $request->input('settings_action') === 'sftp-test';
        $validator = Validator::make($request->all(), [
            'sftp_enabled' => ['sometimes', 'boolean'],
            'sftp_host' => ['required', 'string', 'max:253'],
            'sftp_port' => ['required', 'integer', 'between:1,65535'],
            'sftp_username' => ['required', 'string', 'max:255', 'not_regex:/[\x00-\x1f\x7f]/'],
            'sftp_fingerprint' => ['required', 'string', 'max:50'],
            'sftp_directory' => ['required', 'string', 'max:1024', 'starts_with:/', 'not_regex:/[\x00-\x1f\x7f]/'],
            'sftp_password' => ['nullable', 'string', 'max:4096', 'not_regex:/\x00/'],
        ]);
        if ($validator->fails()) {
            return $this->settingsResponse($request, !$test, 'error', $validator->errors()->first());
        }

        $fields = $validator->validated();
        $password = $fields['sftp_password'] ?? null;
        try {
            $destination = [
                'enabled' => $request->boolean('sftp_enabled'),
                'host' => SshConnection::host($fields['sftp_host']),
                'port' => (int) $fields['sftp_port'],
                'username' => $fields['sftp_username'],
                'fingerprint' => $fields['sftp_fingerprint'],
                'directory' => $fields['sftp_directory'],
            ];
            if (!SshConnection::validFingerprint($destination['fingerprint'])) {
                throw new BackupFailure('Enter the SFTP server host key fingerprint in SHA256 format.');
            }

            if ($test) {
                $saved = (new PluginSettings())->all()[OffsiteSftp::SETTINGS_KEY] ?? [];
                if ($password === null || $password === '') {
                    $password = PluginSettings::offsitePassword($saved, $destination);
                }
                if ($password === null) {
                    throw new BackupFailure('Enter the SFTP password for this destination.');
                }
                app(OffsiteSftp::class)->test($destination, $password);
            } elseif (!(new PluginSettings())->saveOffsiteDestination($destination, $password)) {
                throw new BackupFailure('Could not save the SFTP destination.');
            }
        } catch (BackupFailure $error) {
            return $this->settingsResponse($request, !$test, 'error', $error->getMessage());
        } catch (DecryptException | EncryptException | QueryException) {
            return $this->settingsResponse($request, !$test, 'error', 'Could not access the SFTP settings. Re-enter the password and try again.');
        }

        return $this->settingsResponse($request, !$test, 'success', $test
            ? 'SFTP connection and directory write test passed.'
            : 'Off-site SFTP settings saved.');
    }

    /**
     * Save the ZIP archive password.
     *
     * @param Request $request
     * @return RedirectResponse
     *
     * @since 0.0.1
     */
    private function saveArchivePassword(Request $request): RedirectResponse {
        $this->validateAdmin();
        $validator = Validator::make(
            $request->only('archive_password'),
            ['archive_password' => ['present', 'nullable', 'string', 'not_regex:/\x00/']],
            attributes: ['archive_password' => 'ZIP archive password'],
        );
        if ($validator->fails()) {
            return $this->settingsResponse($request, true, 'error', $validator->errors()->first());
        }

        $password = $validator->validated()['archive_password'];
        try {
            $saved = (new PluginSettings())->saveArchivePassword($password);
        } catch (EncryptException | QueryException) {
            $saved = false;
        }
        if (!$saved) {
            return $this->settingsResponse($request, true, 'error', 'Could not save the ZIP archive password.');
        }

        $message = $password === null || $password === ''
            ? 'ZIP archive password now uses the LibreNMS environment setting.'
            : 'ZIP archive password saved.';
        return $this->settingsResponse($request, true, 'success', $message);
    }

    /**
     * Handle plugin settings.
     *
     * @param Request $request
     * @param bool $save
     * @return JsonResponse|RedirectResponse
     * @since 0.0.1
     */
    private function handleSettings(Request $request, bool $save): JsonResponse|RedirectResponse {
        $this->validateAdmin();

        $rules = [
            'host' => ['required', 'string', 'max:255', 'regex:/\A[a-zA-Z0-9_.:-]+\z/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'database' => ['required', 'string', 'max:64', 'not_regex:/[;\x00-\x1f\x7f]/'],
            'username' => ['required', 'string'],
            'password' => ['nullable', 'string'],
        ];
        if ($save) {
            $rules['weekly_integrity'] = ['sometimes', 'boolean'];
            $rules['change_alert_email'] = ['nullable', 'email:filter', 'max:254'];
            $rules['backup_report_email'] = ['nullable', 'email', 'max:254'];
            $rules['backups_per_device'] = ['sometimes', 'required', 'integer', 'min:0'];
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->settingsResponse($request, $save, 'error', $validator->errors()->first());
        }

        $validated = $validator->validated();
        $database = array_intersect_key($validated, array_flip(['database', 'host', 'port', 'username', 'password']));
        $database['password'] ??= PluginSettings::databaseSettings($this->plugin->settings)['password'];

        try {
            $this->verifyDatabaseConnection($database);
        } catch (PDOException $e) {
            return $this->settingsResponse($request, $save, 'error', $this->databaseConnectionError($e));
        }

        if (!$save) {
            return $this->settingsResponse($request, false, 'success', 'Connected to the backup database successfully.');
        }

        $formSettings = array_diff_key($validated, $database);
        try {
            $saved = (new PluginSettings())->saveConnections($database, $formSettings);
        } catch (QueryException) {
            $saved = false;
        }

        if (!$saved) {
            return $this->settingsResponse($request, true, 'error', 'Could not save the Device Backups settings.');
        }

        PluginDb::clearConnectionChecks();

        return $this->settingsResponse($request, true, 'success', 'Database connection verified and settings saved.');
    }

    /**
     * Run database migrations for the plugin.
     *
     * @param Request $request
     * @return RedirectResponse
     * @since 0.0.1
     */
    private function migrateDatabase(Request $request): RedirectResponse {
        $this->validateAdmin();
        $settings = new PluginSettings();
        $saved = $settings->all();
        if (!PluginSettings::hasSavedDatabase($saved)) {
            return $this->settingsResponse($request, true, 'error', 'Test and save the database settings before running migrations.');
        }

        try {
            $database = PluginSettings::databaseSettings($saved);
            $this->verifyDatabaseConnection($database);
        } catch (DecryptException) {
            return $this->settingsResponse($request, true, 'error', 'The saved database password could not be read. Enter it again and save the settings.');
        } catch (PDOException $e) {
            return $this->settingsResponse($request, true, 'error', $this->databaseConnectionError($e));
        }

        try {
            if (!PluginDb::migrateSettings($database)) {
                return $this->settingsResponse(
                    $request,
                    true,
                    'error',
                    'Migrations did not complete. Try again after any running migrations finish.'
                );
            }

            if (!$settings->markMigrationsComplete($saved['database_connection'], PluginDb::migrationVersion())) {
                return $this->settingsResponse(
                    $request,
                    true,
                    'error',
                    'Could not confirm migrations for the saved settings. Reload Settings and run migrations again.'
                );
            }
        } catch (Throwable $e) {
            $code = $e instanceof PDOException ? ' (database error ' . ($e->errorInfo[1] ?? $e->getCode()) . ')' : '';
            Log::error('Device Backups migrations did not complete' . $code . '.');
            return $this->settingsResponse(
                $request,
                true,
                'error',
                'Could not complete database setup. Check the backup database user’s schema permissions and the LibreNMS log.'
            );
        }

        PluginDb::clearConnectionChecks();

        return $this->settingsResponse($request, true, 'success', 'Migrations are up to date. Backup functions are enabled.');
    }

    /**
     * Get a human-readable database connection error message.
     *
     * @param PDOException $e
     * @return string
     * @since 0.0.1
     */
    private function databaseConnectionError(PDOException $e): string {
        return match ((int) ($e->errorInfo[1] ?? $e->getCode())) {
            1045, 1698 => 'The database rejected the login. Check the username, password, and account authentication method.',
            1044 => 'The database user does not have access to the selected database.',
            1049 => 'The selected database does not exist.',
            2002, 2003, 2005 => 'Could not reach the database server. Check the host, port, and network access.',
            default => 'Could not connect to the backup database with the supplied settings.',
        };
    }

    /**
     * Verify the database connection with the provided settings.
     *
     * @param array $database
     * @return void
     *
     * @since 0.0.1
     */
    protected function verifyDatabaseConnection(#[\SensitiveParameter] array $database): void {
        PluginDb::testConnection($database);
    }

    /**
     * Generate a response for plugin settings actions.
     *
     * @param Request $request
     * @param bool $save
     * @param string $status
     * @param string $message
     * @return JsonResponse|RedirectResponse
     * @since 0.0.1
     */
    private function settingsResponse(Request $request, bool $save, string $status, string $message): JsonResponse|RedirectResponse {
        $plugin = $this->plugin->name;
        if (!$save && $request->expectsJson()) {
            return response()->json(['message' => $message], $status === 'success' ? 200 : 422);
        }

        $redirect = redirect()->route("$plugin.settings")->with($status, $message);
        if (!$save || $status === 'error') {
            $fields = ['database', 'host', 'port', 'username', 'weekly_integrity', 'change_alert_email', 'backup_report_email', 'backups_per_device'];
            if (in_array($request->input('settings_action'), ['sftp-save', 'sftp-test'], true)) {
                $fields = ['sftp_enabled', 'sftp_host', 'sftp_port', 'sftp_username', 'sftp_fingerprint', 'sftp_directory'];
            }
            $redirect->withInput(array_filter($request->only($fields), 'is_scalar'));
        }

        return $redirect;
    }
}
