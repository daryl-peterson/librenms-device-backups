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
<span class="label label-{{ $badge }} tw:inline-block tw:text-sm tw:px-3 tw:py-2"
    @if (in_array($state, ['queued', 'running'], true)) data-backup-pending @endif
    @if (in_array($state, ['success', 'failed'], true)) style="display: inline-block; min-width: 95px; text-align: center" @endif>{{ $label }}</span>
