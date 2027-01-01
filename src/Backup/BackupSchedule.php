<?php

namespace DRP\DeviceBackups\Backup;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeInterface;

/**
 * LibreNMS Device Backups Schedule Utility.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final readonly class BackupSchedule {
    public const SETTINGS_KEY = 'backup_schedule';

    public const WEEKDAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        0 => 'Sunday',
    ];

    /**
     * BackupSchedule constructor.
     *
     * @param bool $enabled
     * @param list<int> $days
     * @param string $time
     * @param string $timezone
     * @param int $graceMinutes
     * @param int $queueMinutes
     */
    public function __construct(
        public bool $enabled,
        public array $days,
        public string $time,
        public string $timezone,
        public int $graceMinutes = 60,
        public int $queueMinutes = 15,
    ) {
    }

    /**
     * Create a BackupSchedule instance from the given settings array.
     *
     * @param array $settings
     * @return self
     *
     * @since 0.0.1
     */
    public static function fromSettings(array $settings): self {
        $schedule = $settings[self::SETTINGS_KEY] ?? null;
        if (!is_array($schedule)) {
            return new self((bool) config('device-backups.scheduled'), [5], '18:00', 'America/Chicago');
        }

        return new self(
            $schedule['enabled'],
            $schedule['days'],
            $schedule['time'],
            $schedule['timezone'],
            (int) ($schedule['grace_minutes'] ?? 60),
            (int) ($schedule['queue_minutes'] ?? 15)
        );
    }

    /**
     * Most recent scheduled start whose grace period has elapsed, in UTC.
     *
     * @return CarbonImmutable|null
     *
     * @since 0.0.1
     */
    public function dueSince(): ?CarbonImmutable {
        if (!$this->enabled) {
            return null;
        }

        $cutoff = CarbonImmutable::now('UTC')->subMinutes($this->graceMinutes)->setTimezone($this->timezone);
        $previous = (new CronExpression($this->expression()))->getPreviousRunDate($cutoff, 0, true, $this->timezone);
        return CarbonImmutable::instance($previous)->utc();
    }

    /**
     * Get the cron expression for the backup schedule.
     *
     * @return string
     *
     * @since 0.0.1
     */
    public function expression(): string {
        [$hours, $minutes] = explode(':', $this->time);

        return (int) $minutes . ' ' . (int) $hours . ' * * ' . implode(',', $this->days);
    }

    /**
     * Get the next run date for the backup schedule.
     *
     * @return DateTimeInterface|null
     *
     * @since 0.0.1
     */
    public function nextRun(): ?DateTimeInterface {
        return $this->enabled
            ? (new CronExpression($this->expression()))->getNextRunDate('now', 0, false, $this->timezone)
            : null;
    }
}
