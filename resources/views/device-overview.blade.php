<div class="panel panel-default">

    <div class="panel-heading" style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
        <i class="fa fa-floppy-o fa-2x" aria-hidden="true"></i>
        <span><strong>{{ $title }}</strong></span>
        @include('device-backups::partials.auto-refresh', ['refreshView' => 'overview-' . $device->getKey()])
    </div>
    <div class="panel-body">
        @if ($latest)
            <p>Latest successful backup from run #{{ $latest->run_id }} ({{ \DRP\DeviceBackups\Helper::localTime($latest->run_started_at) }}).</p>
        @elseif ($unavailable)
            <p>The backup database is unavailable.</p>
        @else
            <p>No successful backup yet.</p>
        @endif
        <div class="device-backup-actions" style="display: flex; flex-wrap: wrap; align-items: center; gap: 4px;">
            @if ($latest)
                <a class="btn btn-primary" title="Download Latest Backup" aria-label="Download Latest Backup"
                    href="{{ route('device-backups.backups.latest', ['device' => $device->getKey()]) }}">
                    <i class="fa fa-download fa-lg" aria-hidden="true"></i>
                </a>
            @endif
            @unless ($unavailable)
                <a class="btn btn-default" title="View Backup History" aria-label="View Backup History"
                    href="{{ route('device-backups.backups.history', ['device' => $device->getKey()]) }}">
                    <i class="fa fa-list fa-lg" aria-hidden="true"></i>
                </a>
            @endunless
            <a class="btn btn-default" title="SSH Settings" aria-label="SSH Settings"
                href="{{ route('device-backups.backups.ssh.edit', ['device' => $device->getKey()]) }}">
                <i class="fa fa-cog fa-lg" aria-hidden="true"></i>
            </a>
            @include('device-backups::partials.run-backup', ['deviceId' => $device->getKey(), 'inlineStatus' => true])
        </div>
    </div>
</div>
