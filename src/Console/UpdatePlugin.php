<?php

namespace DRP\DeviceBackups\Console;

use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginUpdater;
use Illuminate\Console\Command;

/**
 * LibreNMS Device Backups Update Plugin Command
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class UpdatePlugin extends Command {

    protected $signature = 'device-backups:update {--check : Check Packagist without installing anything}';
    protected $description = 'Process a confirmed Device Backups update or check for a stable release';

    /**
     * Execute the console command.
     *
     * @param PluginUpdater $updater
     * @return int
     */
    public function handle(PluginUpdater $updater): int {
        if ($this->option('check')) {
            $latest = $updater->check();
            if (!$latest) {
                $this->error('Unable to check Packagist for Device Backups releases.');
                return self::FAILURE;
            }
            $this->info("Latest stable Device Backups release: v$latest");
            return self::SUCCESS;
        }
        if (!PluginData::getPluginModel()?->plugin_active || !$updater->process()) {
            $this->error('Device Backups update failed. Check the installation and release in Settings.');
            return self::FAILURE;
        }
        return self::SUCCESS;
    }
}
