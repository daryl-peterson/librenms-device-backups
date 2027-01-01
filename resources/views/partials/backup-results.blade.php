@php
    $showRun = $showRun ?? true;
    $canVerify = ($showDevice || isset($device)) && \Illuminate\Support\Facades\Route::has('device-backups.backups.bulk');
    $bulk = !$showDevice && $canVerify;
    $canManage = !$showDevice && isset($device) && \Illuminate\Support\Facades\Route::has('device-backups.backups.manage');
    $columns = array_filter([
        'select' => $bulk ? 'Select' : null,
        'device' => $showDevice ? 'Device' : null,
        'run' => $showRun ? 'Run' : null,
        'started' => 'Run started',
        'profile' => 'Profile',
        'status' => 'Status',
        'archive' => 'Archive',
    ]);
@endphp

@if ($bulk)
    @include('device-backups::partials.bulk-archives')
@endif
<div class="table-responsive">
    <table class="table backup-list table-striped">
        <thead>
            <tr>
                @foreach ($columns as $column => $label)
                    @php
                        $sortable =
                            isset($sortRoute) && isset(\DRP\DeviceBackups\Backup\BackupStore::RESULT_SORT_COLUMNS[$column])
                            && ($column !== 'archive' || ($sortArchive ?? false));
                        $sorted = $sortable && $sort === $column;
                    @endphp
                    <th scope="col" @class(['backup-sort' => $sortable])
                        @if ($sorted) aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}" @endif>
                        @if ($sortable)
                            @php
                                $nextDirection = $sorted
                                    ? ($direction === 'asc' ? 'desc' : 'asc')
                                    : \DRP\DeviceBackups\Backup\BackupStore::defaultSortDirection($column);
                                $sortUrl = route($sortRoute, array_replace($sortQuery, [
                                    'sort' => $column,
                                    'direction' => $nextDirection,
                                ]));
                            @endphp
                            <a href="{{ $sortUrl }}#backup-attempts">
                                {{ $label }}
                                <i class="fa {{ $sorted ? 'fa-sort-' . $direction : 'fa-sort' }}" aria-hidden="true"></i>
                            </a>
                        @else
                            {{ $label }}
                        @endif
                    </th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse ($results as $result)
                @php
                    $available = $result->status === 'success' && $result->sha256 && $result->archive_bytes > 0;
                    $editor = $canManage && $available && isset($result->archive_protected);
                    $tags = array_filter(explode(',', $result->archive_tags ?? ''), 'strlen');
                    $hasDetails = filled($result->archive_reason ?? null) || $result->status === 'failed' || filled($result->error)
                        || $tags !== [] || filled($result->archive_notes ?? null)
                        || ($result->baseline_device_id ?? false) || ($result->archive_protected ?? false);
                    $detailsId = $hasDetails ? 'backup-details-' . $result->id : null;
                @endphp
                <tr>
                    @if ($bulk)
                        <td data-label="Select">
                            @if ($available)
                                <label><input type="checkbox" form="bulk-archives" name="archives[]" value="{{ $result->id }}">
                                    #{{ $result->id }}</label>
                            @endif
                        </td>
                    @endif
                    @if ($showDevice)
                        <td data-label="Device"><a
                                href="{{ route('device-backups.backups.history', ['device' => $result->device_id]) }}">{{ $result->hostname }}</a>
                        </td>
                    @endif
                    @if ($showRun)
                        <td data-label="Run"><a
                                href="{{ route('device-backups.backups.status', ['run' => $result->run_id]) }}">#{{ $result->run_id }}</a>
                        </td>
                    @endif
                    <td data-label="Run started">{{ \DRP\DeviceBackups\Helper::localTime($result->run_started_at) }}</td>
                    <td data-label="Profile">{{ $result->profile ?? '—' }}</td>
                    <td data-label="Status">@include('device-backups::partials.backup-status-badge', [
                        'state' => $result->status,
                        'detailsId' => $detailsId,
                    ])</td>
                    <td data-label="Archive">
                        @if ($available)
                            @php
                                $queued = isset($result->integrity_requested_at);
                                $checked = isset($result->integrity_checked_at);
                                $color = $checked ? ($result->integrity_passed ? 'success' : 'danger') : 'default';
                                $icon = $queued ? 'clock-o' : ($checked ? ($result->integrity_passed ? 'check' : 'times') : 'search');
                                $lastCheck = $checked
                                    ? ($result->integrity_passed ? 'Passed' : 'Failed') . ' on '
                                        . \DRP\DeviceBackups\Helper::localTime($result->integrity_checked_at, 'Y-m-d H:i:s T')
                                    : '';
                                $tooltip = $queued ? 'Integrity check queued' : ($checked ? 'Recheck integrity' : 'Queue an integrity check');
                                $tooltip .= ' for archive #' . $result->id . ($checked ? ' — ' . $lastCheck : '');
                            @endphp
                            @if ($canVerify)
                                <form method="post" style="display: inline-block; vertical-align: middle; margin: 0"
                                    action="{{ route('device-backups.backups.bulk', ['device' => $result->device_id]) }}">
                                    @csrf
                                    <input type="hidden" name="archives[]" value="{{ $result->id }}">
                                    @if ($showDevice)
                                        <input type="hidden" name="from" value="status">
                                        @foreach ($attemptQuery as $field => $value)
                                            @if ($value !== null)
                                                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                                            @endif
                                        @endforeach
                                    @endif
                                    <input type="hidden" name="page" value="{{ $results->currentPage() }}">
                                    <button type="{{ $queued ? 'button' : 'submit' }}" class="btn btn-{{ $color }}"
                                        name="action" value="verify" title="{{ $tooltip }}" aria-label="{{ $tooltip }}"
                                        @if ($queued) data-backup-pending aria-disabled="true" @endif>
                                        <i class="fa fa-{{ $icon }}" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @else
                                @if ($queued)
                                    <span class="text-{{ $checked ? $color : 'info' }}" role="img"
                                        title="{{ $tooltip }}" aria-label="{{ $tooltip }}" style="margin-right: 6px">
                                        <i class="fa fa-{{ $icon }} fa-lg" aria-hidden="true"></i>
                                    </span>
                                @elseif ($checked)
                                    <div class="text-{{ $color }}">Checksum {{ $lastCheck }}</div>
                                @endif
                            @endif
                            <a href="{{ route('device-backups.backups.download', ['device' => $result->device_id, 'backup' => $result->id]) }}"
                                class="btn btn-info" title="Download encrypted ZIP for archive #{{ $result->id }}"
                                aria-label="Download encrypted ZIP for archive #{{ $result->id }}">
                                <i class="fa fa-download" aria-hidden="true"></i>
                            </a>
                            @if ($editor)
                                <button type="button" class="btn btn-primary" title="Manage archive #{{ $result->id }}"
                                    aria-label="Manage archive #{{ $result->id }}" aria-expanded="false"
                                    aria-controls="archive-editor-{{ $result->id }}" data-archive-toggle>
                                    <i class="fa fa-cog" aria-hidden="true"></i>
                                </button>
                            @endif
                        @elseif ($result->status === 'failed' && !empty($result->run_finished_at) && $result->profile !== 'upload')
                            <form method="POST" action="{{ route('device-backups.backups.retry', ['run' => $result->run_id, 'deviceId' => $result->device_id]) }}">
                                @csrf
                                <button type="submit" class="btn btn-default btn-sm" aria-label="Retry backup for {{ $result->hostname }}">
                                    <i class="fa fa-repeat" aria-hidden="true"></i> Retry
                                </button>
                            </form>
                        @else
                            —
                        @endif
                    </td>
                </tr>
                @if ($hasDetails)
                    <tr id="{{ $detailsId }}" hidden>
                        <td colspan="{{ count($columns) }}">
                            <strong>Backup details</strong>
                            @if (filled($result->archive_reason ?? null))
                                <div><strong>Archive reason</strong> · {{ $result->archive_reason }}</div>
                            @endif
                            @if ($result->status === 'failed' || filled($result->error))
                                <div style="white-space: pre-wrap; overflow-wrap: anywhere">{{ filled($result->error) ? $result->error : 'No error details were recorded.' }}</div>
                            @endif
                            @foreach ($tags as $tag)
                                <span class="label label-info">{{ $tag }}</span>
                            @endforeach
                            @if ($result->baseline_device_id ?? false)
                                <span class="label label-primary">Known-good baseline</span>
                            @endif
                            @if (filled($result->archive_notes ?? null))
                                <div style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $result->archive_notes }}</div>
                            @endif
                            @if ($result->archive_protected ?? false)
                                <span class="label label-success"><i class="fa fa-lock" aria-hidden="true"></i> Protected</span>
                            @endif
                        </td>
                    </tr>
                @endif
                @if ($editor)
                    <tr id="archive-editor-{{ $result->id }}" hidden>
                        <td colspan="{{ count($columns) }}">
                            @include('device-backups::partials.manage-archive')
                        </td>
                    </tr>
                @endif
            @empty
                <tr>
                    <td colspan="{{ count($columns) }}">No backup attempts found.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $results->links('pagination::simple-bootstrap-3') }}

@once
    <script>
        document.addEventListener('click', event => {
            const button = event.target.closest('[data-archive-toggle], [data-backup-details-toggle]');
            if (!button) return;
            const row = document.getElementById(button.getAttribute('aria-controls'));
            if (!row) return;
            row.hidden = !row.hidden;
            button.setAttribute('aria-expanded', String(!row.hidden));
            if (button.hasAttribute('data-backup-details-toggle')) {
                button.title = row.hidden ? 'Show backup details' : 'Hide backup details';
                button.setAttribute('aria-label', button.textContent.trim() + ': ' + button.title);
            } else {
                button.dataset.openLabel ??= button.title;
                button.title = row.hidden ? button.dataset.openLabel : 'Close archive settings';
                button.setAttribute('aria-label', button.title);
            }
            button.classList.toggle('active', !row.hidden);
        });
    </script>
@endonce
