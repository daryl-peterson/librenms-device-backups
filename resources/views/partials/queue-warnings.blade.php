@if ($queueWarnings)
    <div id="queue-warnings" class="alert alert-warning" role="status" data-backup-pending>
        <strong>Possible queue stall</strong> · Waiting at least {{ $queueMinutes }} {{ $queueMinutes === 1 ? 'minute' : 'minutes' }}
        <ul>
            @foreach ($queueWarnings as $label => $warning)
                <li>{{ $label }} · {{ number_format($warning->total) }} waiting · Oldest due {{ \DRP\DeviceBackups\Helper::localTime($warning->oldest, 'Y-m-d H:i:s T') }}</li>
            @endforeach
        </ul>
        Large batches can take longer. If the counts stop falling, check the LibreNMS scheduler.
    </div>
@endif
