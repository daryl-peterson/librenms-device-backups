<?php

/**
 * LibreNMS Device Backups Plugin Settings.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */

namespace DRP\DeviceBackups;

use Throwable;
use App\Models\Plugin;
use Closure;
use DRP\DeviceBackups\Backup\BackupDebugLog;
use DRP\DeviceBackups\Backup\BackupSchedule;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\OffsiteSftp;
use DRP\DeviceBackups\Log;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * LibreNMS Device Backups Plugin Settings.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
class PluginSettings {
    private const ENCRYPTED_ARCHIVE_PASSWORD = 'encrypted_archive_password';

    /**
     * Import settings for the Device Backups plugin.
     *
     * @since 0.0.1
     */
    public array $settings;

    /**
     * The plugin instance.
     *
     * @since 0.0.1
     */
    public Plugin|null $plugin = null;

    /**
     * Device Backups plugin settings constructor.
     *
     * @since 0.0.1
     */
    public function __construct() {
        $this->plugin = PluginData::getPluginModel();
        $this->settings = (array) $this->plugin?->settings;
    }

    /**
     * Check if there is a saved database connection.
     *
     * @param array $settings The plugin settings.
     * @return bool
     *
     * @since 0.0.1
     */
    public static function hasSavedDatabase(array $settings): bool {
        return is_array($settings['database_connection'] ?? null);
    }

    public static function offsitePassword(#[\SensitiveParameter] array $saved, array $destination): ?string {
        foreach (['host', 'port', 'username', 'fingerprint'] as $key) {
            if (($saved[$key] ?? null) !== ($destination[$key] ?? null)) {
                return null;
            }
        }

        return isset($saved['encrypted_password']) ? Crypt::decryptString($saved['encrypted_password']) : null;
    }

    public function saveOffsiteDestination(array $destination, #[\SensitiveParameter] ?string $password): bool {
        return $this->updateSettings(static function (array $settings) use ($destination, $password): array {
            $saved = $settings[OffsiteSftp::SETTINGS_KEY] ?? [];
            if ($password === null || $password === '') {
                $password = self::offsitePassword($saved, $destination);
            }
            if ($password === null) {
                throw new BackupFailure('Enter the SFTP password for this destination.');
            }

            $destination['encrypted_password'] = Crypt::encryptString($password);
            $settings[OffsiteSftp::SETTINGS_KEY] = $destination;
            return $settings;
        });
    }

    /**
     * Check if there is a saved archive password.
     *
     * @param array $settings The plugin settings.
     * @return bool
     *
     * @since 0.0.1
     */
    public static function hasSavedArchivePassword(array $settings): bool {
        return array_key_exists(self::ENCRYPTED_ARCHIVE_PASSWORD, $settings);
    }

    /**
     * Get the archive password from the plugin settings.
     *
     * @param array $settings The plugin settings.
     * @return string|null
     *
     * @since 0.0.1
     */
    public static function archivePassword(array $settings): ?string {
        if (!self::hasSavedArchivePassword($settings)) {
            $password = config('device-backups.archive_password');
            return is_string($password) && $password !== '' ? $password : null;
        }

        $encrypted = $settings[self::ENCRYPTED_ARCHIVE_PASSWORD];
        if (!is_string($encrypted)) {
            return null;
        }

        try {
            $password = Crypt::decryptString($encrypted);
            return $password !== '' ? $password : null;
        } catch (DecryptException) {
            return null;
        }
    }

    /**
     * Save the archive password to the plugin settings.
     *
     * @param string|null $password The archive password.
     * @return bool
     *
     * @since 0.0.1
     */
    public function saveArchivePassword(#[\SensitiveParameter] ?string $password): bool {
        $encrypted = $password === null || $password === '' ? null : Crypt::encryptString($password);

        return $this->updateSettings(static function (array $settings) use ($encrypted): array {
            if ($encrypted === null) {
                unset($settings[self::ENCRYPTED_ARCHIVE_PASSWORD]);
            } else {
                $settings[self::ENCRYPTED_ARCHIVE_PASSWORD] = $encrypted;
            }

            return $settings;
        });
    }

    /**
     * Get the database connection settings from the plugin settings.
     *
     * @param array $settings The plugin settings.
     * @return array
     *
     * @since 0.0.1
     */
    public static function databaseSettings(array $settings): array {
        $saved = $settings['database_connection'] ?? null;
        if (is_array($saved)) {
            return [
                'database' => $saved['database'],
                'host' => $saved['host'],
                'port' => $saved['port'],
                'username' => $saved['username'],
                'password' => Crypt::decryptString($saved['encrypted_password']),
            ];
        }

        return [
            'database' => env('PLUGIN_DB_DATABASE', PLUGIN_DB_DATABASE),
            'host' => env('PLUGIN_DB_HOST', PLUGIN_DB_HOST),
            'port' => env('PLUGIN_DB_PORT', PLUGIN_DB_PORT),
            'username' => env('PLUGIN_DB_USERNAME', PLUGIN_DB_USERNAME),
            'password' => env('PLUGIN_DB_PASSWORD', PLUGIN_DB_PASSWORD),
        ];
    }

    /**
     * Save the database connection settings to the plugin settings.
     *
     * @param array $database The database connection settings.
     * @param array $formSettings The form settings.
     * @return bool
     *
     * @since 0.0.1
     */
    public function saveConnections(array $database, array $formSettings): bool {
        return $this->updateSettings(function (array $settings) use ($database, $formSettings): array {
            if (!self::sameDatabase($settings, $database)) {
                $database['encrypted_password'] = Crypt::encryptString($database['password']);
                unset($database['password']);
                $settings['database_connection'] = $database;
                $settings['database_migrations'] = false;
            }
            unset($settings['password']);

            if (array_key_exists('weekly_integrity', $formSettings)) {
                $settings['weekly_integrity'] = (bool) $formSettings['weekly_integrity'];
            }

            if (array_key_exists('change_alert_email', $formSettings)) {
                $settings['change_alert_email'] = $formSettings['change_alert_email'];
            }

            if (array_key_exists('backup_report_email', $formSettings)) {
                $settings['backup_report_email'] = $formSettings['backup_report_email'];
            }

            if (array_key_exists('backups_per_device', $formSettings)) {
                $settings['backups_per_device'] = (int) $formSettings['backups_per_device'];
            }

            return $settings;
        });
    }

    /**
     * Check if the given database connection matches the saved one.
     *
     * @param array $settings The plugin settings.
     * @param array $database The database connection settings.
     * @return bool
     *
     * @since 0.0.1
     */
    private static function sameDatabase(array $settings, #[\SensitiveParameter] array $database): bool {
        if (!self::hasSavedDatabase($settings)) {
            return false;
        }

        try {
            return array_diff_assoc(self::databaseSettings($settings), $database) === [];
        } catch (DecryptException) {
            return false;
        }
    }

    /**
     * Get the database connection settings from the plugin settings.
     *
     * @param array $settings The plugin settings.
     * @return array
     *
     * @since 0.0.1
     */
    public function markMigrationsComplete(array $connection, string $version): bool {
        return $this->updateSettings(static function (array $settings) use ($connection, $version): ?array {
            if (($settings['database_connection'] ?? null) !== $connection) {
                return null;
            }

            $settings['database_migrations'] = $version;
            return $settings;
        });
    }

    /**
     * Save the debug logging setting to the plugin settings.
     *
     * @param bool $enabled Whether debug logging is enabled.
     * @return bool
     *
     * @since 0.0.1
     */
    public function saveDebugLogging(bool $enabled): bool {
        return $this->updateSettings(static function (array $settings) use ($enabled): array {
            $settings[BackupDebugLog::SETTINGS_KEY] = $enabled;
            return $settings;
        });
    }

    /**
     * Save the backup schedule to the plugin settings.
     *
     * @param BackupSchedule $schedule The backup schedule.
     * @return bool
     *
     * @since 0.0.1
     */
    public function saveSchedule(BackupSchedule $schedule): bool {
        return $this->updateSettings(static function (array $settings) use ($schedule): array {
            $settings[BackupSchedule::SETTINGS_KEY] = [
                'enabled' => $schedule->enabled,
                'days' => $schedule->days,
                'time' => $schedule->time,
                'timezone' => $schedule->timezone,
                'grace_minutes' => $schedule->graceMinutes,
                'queue_minutes' => $schedule->queueMinutes,
            ];

            return $settings;
        });
    }

    /** Claim a queued update exactly once, even with multiple scheduler workers. */
    public function transitionUpdate(?array $expected, array $next): bool {
        return $this->updateSettings(static function (array $settings) use ($expected, $next): ?array {
            if (($settings['plugin_update'] ?? null) !== $expected) {
                return null;
            }

            $settings['plugin_update'] = $next;
            return $settings;
        });
    }

    /**
     * Save the database connection settings to the plugin settings.
     *
     * @param array $connection The database connection settings.
     * @return bool
     *
     * @since 0.0.1
     */
    private function updateSettings(Closure $update): bool {
        if ($this->plugin === null) {
            return false;
        }

        return $this->plugin->getConnection()->transaction(function () use ($update): bool {
            $plugin = $this->plugin->newQuery()->lockForUpdate()->findOrFail($this->plugin->getKey());
            $settings = $update((array) $plugin->settings);
            if ($settings === null) {
                return false;
            }
            $plugin->settings = $settings;

            return $plugin->save();
        });
    }

    /**
     * Get all plugin settings.
     *
     * @return array
     *
     * @since 0.0.1
     */
    public function all(): array {
        return $this->settings;
    }

    /**
     * Get a specific plugin setting.
     *
     * @param string $key The setting key to retrieve.
     * @param mixed $default The default value to return if the setting key does not exist.
     * @return mixed
     *
     * @since 0.0.1
     */
    public function get(string $key, $default = null) {
        return $this->settings[$key] ?? $default;
    }

    /**
     * Set a plugin setting.
     *
     * @param string $key The setting key to set.
     * @param mixed $value The value to set for the specified setting key.
     * @return bool
     *
     * @since 0.0.1
     */
    public function set(string $key, $value): bool {
        try {
            $this->settings[$key] = $value;

            if (is_null($this->plugin)) {
                return false;
            }

            $this->plugin->settings = $this->settings;
            return $this->plugin->save();
        } catch (Throwable $th) {
            Log::error("Error setting plugin setting: " . $th->getMessage());
            return false;
        }
    }

    /**
     * Check if a plugin setting exists.
     *
     * @param string $key The setting key to check for existence.
     * @return bool
     *
     * @since 0.0.1
     */
    public function has(string $key): bool {
        return isset($this->settings[$key]);
    }

    /**
     * Reset all plugin settings.
     *
     * @return void
     *
     * @since 0.0.1
     */
    public function reset() {
        $this->settings = [];
        if (!is_null($this->plugin)) {
            $this->plugin->settings = $this->settings;
            $this->plugin->save();
        }
    }

    /**
     * Delete a specific plugin setting.
     *
     * @param string $key The setting key to delete.
     * @return bool
     *
     * @since 0.0.1
     */
    public function delete(string $key): bool {
        try {
            if (isset($this->settings[$key])) {
                unset($this->settings[$key]);
            }

            if (is_null($this->plugin)) {
                return false;
            }

            $this->plugin->settings = $this->settings;
            return $this->plugin->save();
        } catch (Throwable $th) {
            Log::error("Error deleting plugin setting: " . $th->getMessage());
            return false;
        }
    }
}
