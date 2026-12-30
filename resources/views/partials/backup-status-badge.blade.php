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
@endphp
<span class="label label-{{ $badge }} backup-status-badge tw:text-sm"
    @if (in_array($state, ['queued', 'running'], true)) data-backup-pending @endif
    style="display: inline-flex; align-items: center; justify-content: center; box-sizing: border-box; width: 96px; height: 32px;">{{ $label }}</span>
