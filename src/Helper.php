<?php

/**
 * LibreNMS Device Backups Helper.
 *
 * @package     device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */

namespace DRP\DeviceBackups;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\Auth;
use function Illuminate\Support\minutes;
use function Illuminate\Support\hours;
use function Illuminate\Support\days;
use DateTimeImmutable;

/**
 * LibreNMS Device Backups Helper.
 *
 * @package     device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
class Helper {

    /**
     * Check if the current user is an admin.
     *
     * @return bool True if the current user is an admin, false otherwise.
     * @since 0.0.1
     */
    public static function isAdmin(): bool {
        if (!Auth::check() || !Auth::user()->hasRole('admin')) {
            return false;
        }
        return true;
    }

    /**
     * Convert minutes to seconds.
     *
     * @param int $value The number of minutes.
     * @return int The equivalent number of seconds.
     * @since 0.0.1
     */
    public static function minutes(int $value): int {
        $result = minutes($value);

        return (int) $result->totalSeconds;
    }

    /**
     * Convert hours to seconds.
     *
     * @param int $value The number of hours.
     * @return int The equivalent number of seconds.
     * @since 0.0.1
     */
    public static function hours(int $value): int {
        $result = hours($value);

        return (int) $result->totalSeconds;
    }

    /**
     * Convert days to seconds.
     *
     * @param int $value The number of days.
     * @return int The equivalent number of seconds.
     * @since 0.0.1
     */
    public static function days(int $value): int {
        $result = days($value);

        return (int) $result->totalSeconds;
    }

    /**
     * Get the current date and time.
     *
     * @param string $format The date format (default: 'Y-m-d H:i:s').
     * @return string The formatted date and time.
     * @since 0.0.1
     */
    public static function getDate($format = 'Y-m-d H:i:s'): string {
        $date = new DateTimeImmutable();
        return $date->format($format);
    }

    /** Elapsed time between the recorded UTC timestamps, including runs longer than a day. */
    public static function runDuration(?string $start, ?string $finish): string {
        if ($start === null || $finish === null) {
            return '—';
        }
        $seconds = CarbonImmutable::parse($finish, 'UTC')->getTimestamp()
            - CarbonImmutable::parse($start, 'UTC')->getTimestamp();
        if ($seconds < 0) {
            return '—';
        }
        if ($seconds >= 3600) {
            return sprintf('%dh %02dm %02ds', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
        }
        return $seconds >= 60 ? sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60) : $seconds . 's';
    }

    /** Format a backup timestamp for the current LibreNMS viewer. */
    public static function localTime(string|DateTimeInterface|null $timestamp, string $format = 'Y-m-d H:i:s'): string {
        if ($timestamp === null) {
            return '—';
        }

        $request = request();
        $timezone = $request->hasSession() ? $request->session()->get('preferences.timezone') : null;

        return CarbonImmutable::parse($timestamp, 'UTC')
            ->setTimezone($timezone ?: config('app.timezone'))
            ->format($format);
    }

    /**
     * Check if the LibreNMS service is active.
     *
     * @return bool True if the service is active, false otherwise.
     * @since 0.0.1
     */
    public static function isServiceActive() {

        try {
            // Check if the librenms systemd service is active on the host machine
            $isServiceActive = shell_exec('systemctl is-active librenms.service') === "active\n";

            if ($isServiceActive) {
                return true;
            }
            return false;
        } catch (\Throwable $th) {
            Log::error("Error checking if LibreNMS service is active: " . $th->getMessage());
        }
        return false;
    }
}
