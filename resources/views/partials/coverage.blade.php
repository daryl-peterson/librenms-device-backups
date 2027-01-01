<div style="margin-bottom: var(--form-space); line-height: 1.8">
    <strong>Backup coverage</strong>
    @if ($coverage['enabled'])
        · <a href="{{ route('device-backups.backups.devices', ['filter' => 'covered']) }}">{{ number_format($coverage['covered']->count()) }} of {{ number_format($coverage['enabled']) }} enabled devices</a>
        ({{ round(100 * $coverage['covered']->count() / $coverage['enabled'], 1) }}%)
    @else
        · No enabled devices
    @endif
    <div>
        @foreach (['enrolled' => ['Enrolled', $coverage['enrolled']], 'never' => ['Never collected', $coverage['never']->count()],
            'unenrolled' => ['Not enrolled', $coverage['enabled'] - $coverage['enrolled']], 'disabled' => ['Disabled', $coverage['total'] - $coverage['enabled']]] as $key => [$label, $count])
            <a href="{{ route('device-backups.backups.devices', ['filter' => $key]) }}">{{ $label }} ({{ number_format($count) }})</a>@unless ($loop->last) · @endunless
        @endforeach
    </div>
    <small class="text-muted">Coverage counts enabled, enrolled devices whose latest collection succeeded or had no changes. Uploads are excluded.</small>
</div>
