@php
    $pluginName = \DRP\DeviceBackups\PLUGIN_NAME;
    $links = [['Plugin', route('plugin.page', ['plugin' => $pluginName]), ['plugin.page']]];

    $admin = auth()->user()?->hasRole('admin');
    if ($admin && \DRP\DeviceBackups\PluginDb::isReady($info['settings'] ?? null)) {
        $links = array_merge($links, [
            ['Status', route('device-backups.backups.status'), ['device-backups.backups.status']],
            [
                'By Device',
                route('device-backups.backups.devices'),
                ['device-backups.backups.devices', 'device-backups.backups.history', 'device-backups.backups.compare'],
            ],
            ['SSH Status', route('device-backups.backups.ssh.index'), ['device-backups.backups.ssh.*']],
            ['Schedule', route('device-backups.backups.schedule'), ['device-backups.backups.schedule']],
        ]);
    }
    if ($admin && \Illuminate\Support\Facades\Route::has('device-backups.backups.weekly-report') && $plugin->isDbReady) {
        $links[] = ['Weekly Report', route('device-backups.backups.weekly-report'), ['device-backups.backups.weekly-report']];
    }
    if ($admin && \Illuminate\Support\Facades\Route::has('device-backups.backups.storage') && $plugin->isDbReady) {
        $links[] = ['Storage', route('device-backups.backups.storage'), ['device-backups.backups.storage']];
    }
    if ($admin) {
        $links[] = ['Settings', route('device-backups.settings'), ['device-backups.settings']];
    }
    $currentPage = collect($links)->first(fn($link) => request()->routeIs(...$link[2]))[0] ?? 'Menu';
@endphp

<nav class="tw:flex tw:justify-between" aria-label="Device Backups">
    <details class="backup-mobile-nav">
        <summary>
            <strong>{{ \DRP\DeviceBackups\PLUGIN_TITLE }}</strong>
            <span>{{ $currentPage }} <i class="fa fa-chevron-down" aria-hidden="true"></i></span>
        </summary>
        <div>
            @foreach ($links as [$label, $url, $routes])
                <a href="{{ $url }}" class="sync-filter-url" @if ($label === $currentPage) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </div>
    </details>
    <div class="backup-desktop-nav tw:min-h-8 tw:p-2">
        <strong style="font-size: 1.1em;">{{ \DRP\DeviceBackups\PLUGIN_TITLE }}</strong> »
        @foreach ($links as [$label, $url, $routes])
            @if (!$loop->first)
                <span aria-hidden="true"> | </span>
            @endif
            @php($selected = request()->routeIs(...$routes))
            <span @class(['backup-nav-link', 'pagemenu-selected' => $selected])>
                <a href="{{ $url }}" class="sync-filter-url"
                    @if ($selected) aria-current="page" @endif>{{ $label }}</a>
            </span>
        @endforeach
    </div>
</nav>
