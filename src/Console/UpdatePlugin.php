<?php

namespace DRP\DeviceBackups\Console;

use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\PluginUpdater;
use Illuminate\Console\Command;

final class UpdatePlugin extends Command {
    protected $signature = 'device-backups:update {--check : Check Packagist without installing anything}';
    protected $description = 'Process a confirmed Device Backups update or check for a stable release';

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
