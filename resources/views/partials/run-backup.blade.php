@php($pending = in_array($manualRequest?->status, ['queued', 'running'], true))
@if ($canStartBackup && !$pending)
    <form method="POST" class="form-inline tw:inline-block"
        action="{{ route('device-backups.backups.start', ['device' => $deviceId] + ($returnQuery ?? [])) }}">
        @csrf
        <button type="submit" class="btn btn-success" title="Run Backup" aria-label="Run Backup">
            <i class="fa fa-history fa-lg" aria-hidden="true"></i>
        </button>
    </form>
@endif
@if ($manualRequest)
    <p class="help-block" role="status" @style(['margin: 0' => $inlineStatus ?? false])>
        <a href="{{ route('device-backups.backups.status', ['run' => $manualRequest->id]) }}"
            title="View backup run #{{ $manualRequest->id }}">
            @include('device-backups::partials.backup-status-badge', ['state' => $manualRequest->status])
        </a>
        @if ($manualRequest->request_error)
            {{ $manualRequest->request_error }}
        @endif
    </p>
@endif
