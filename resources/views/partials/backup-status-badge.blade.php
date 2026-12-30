@php
    [$badge, $label] = match ($state) {
        'success' => ['success', 'Success'],
        'unchanged' => ['default', 'No change'],
        'failed' => ['danger', 'Failed'],
        'queued' => ['warning', 'Queued'],
        'not_sent' => ['default', 'Not sent'],
        'running' => ['info', 'Running'],
        'sent' => ['success', 'Sent'],
        'pending' => ['default', 'Pending'],
        'not_configured' => ['warning', 'Not configured'],
        default => ['default', 'No backups'],
    };
    $tag = isset($detailsId) ? 'button' : 'span';
@endphp
<{{ $tag }} class="label label-{{ $badge }} backup-status-badge tw:text-sm"
    @if (isset($detailsId))
        type="button" data-backup-details-toggle aria-expanded="false" aria-controls="{{ $detailsId }}"
        title="Show backup details" aria-label="{{ $label }}: Show backup details"
    @endif
    @if (in_array($state, ['queued', 'running'], true)) data-backup-pending @endif
    style="display: inline-flex; align-items: center; justify-content: center; gap: 4px; box-sizing: border-box; border: 0; width: 96px; height: 32px;">
    {{ $label }}
    @if (isset($detailsId))
        <i class="fa fa-angle-down" aria-hidden="true"></i>
    @endif
</{{ $tag }}>
