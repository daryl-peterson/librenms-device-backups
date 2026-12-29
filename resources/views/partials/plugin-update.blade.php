<section aria-labelledby="plugin-updates">
    <h2 class="h4" id="plugin-updates">Plugin updates</h2>
    @if ($release)
        <p>
            @if ($release['version'])
                <span style="margin-right: 8px" class="label {{ $updateAvailable ? 'label-info' : 'label-success' }}">
                    {{ $updateAvailable ? 'Update available' : 'Up to date' }}
                </span>
                <a href="https://github.com/daryl-peterson/librenms-device-backups/releases/tag/v{{ $release['version'] }}"
                    target="_blank" rel="noopener">v{{ $release['version'] }} release notes</a>
            @else
                Could not retrieve the latest stable release.
            @endif
            · Last check {{ \DRP\DeviceBackups\Helper::localTime($release['checked']) }}
        </p>
    @else
        <p>The scheduler checks Packagist daily for stable releases.</p>
    @endif
    @php($busy = \DRP\DeviceBackups\PluginUpdater::busy($updateJob))
    @if ($updateJob)
        @if ($busy)
            <p class="alert alert-info">Update to v{{ $updateJob['version'] }} {{ $updateJob['status'] }}.
                Reload Settings to check progress.</p>
        @elseif ($updateJob['status'] === 'installed')
            <p>Installed v{{ $updateJob['version'] }}. Check for pending migrations below.</p>
        @else
            <p class="alert alert-warning">Update to v{{ $updateJob['version'] }} failed or expired.
                Check scheduler access, Composer permissions and the installed version before retrying.</p>
        @endif
    @endif
    @if (\Illuminate\Support\Facades\Route::has(['device-backups.update-check', 'device-backups.update-install']))
        <div class="backup-actions">
            <form method="post" action="{{ route('device-backups.update-check') }}">
                @csrf
                <button class="btn btn-default" type="submit"><i class="fa fa-refresh" aria-hidden="true"></i> Check for updates</button>
            </form>
            @if ($updateAvailable && $managedInstall && !$busy)
                <form method="post" action="{{ route('device-backups.update-install') }}">
                    @csrf
                    <input type="hidden" name="version" value="{{ $release['version'] }}">
                    <label><input type="checkbox" name="confirm" value="1" required>
                        Pin this installation to v{{ $release['version'] }}, replacing any dev-main or version constraint.</label>
                    <button class="btn btn-primary" type="submit">Update to v{{ $release['version'] }}</button>
                </form>
            @endif
        </div>
    @else
        <p>Run <code>./lnms route:clear</code> to enable the update controls.</p>
    @endif
    @unless ($managedInstall)
        <p class="help-block">This installation is linked or managed outside the standard vendor directory. Update it from its original source.</p>
    @endunless
</section>
