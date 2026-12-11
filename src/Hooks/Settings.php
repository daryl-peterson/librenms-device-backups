<?php

namespace DRP\DeviceBackups\Hooks;

use DRP\DeviceBackups\Helper;
use LibreNMS\Interfaces\Plugins\Hooks\SettingsHook;

final class Settings implements SettingsHook {
    public function authorize(): bool {
        return Helper::isAdmin();
    }

    public function handle(): array {
        return [
            'content_view' => 'device-backups::settings-link',
            'settings' => [],
        ];
    }
}
