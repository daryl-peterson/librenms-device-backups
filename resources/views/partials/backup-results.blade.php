@php
    $showRun = $showRun ?? true;
    $bulk = !$showDevice && isset($device) && \Illuminate\Support\Facades\Route::has('device-backups.backups.bulk');
    $canManage = !$showDevice && isset($device) && \Illuminate\Support\Facades\Route::has('device-backups.backups.manage');
    $columns = array_filter([
        'select' => $bulk ? 'Select' : null,
        'device' => $showDevice ? 'Device' : null,
        'run' => $showRun ? 'Run' : null,
        'started' => 'Run started',
        'profile' => 'Profile',
        'status' => 'Status',
        'details' => 'Details',
        'archive' => 'Archive',
    ]);
@endphp

@if ($bulk)
    @include('device-backups::partials.bulk-archives')
@endif
<div class="table-responsive">
    <table class="table table-striped">
        <thead>
            <tr>
                @foreach ($columns as $column => $label)
                    @php
                        $sortable =
                            isset($sortRoute) && isset(\DRP\DeviceBackups\Backup\BackupStore::RESULT_SORT_COLUMNS[$column])
                            && ($column !== 'archive' || ($sortArchive ?? false));
                        $sorted = $sortable && $sort === $column;
                    @endphp
                    <th scope="col"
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
                @endphp
                <tr>
                    @if ($bulk)
                        <td>
                            @if ($available)
                                <label><input type="checkbox" form="bulk-archives" name="archives[]" value="{{ $result->id }}">
                                    #{{ $result->id }}</label>
                            @endif
                        </td>
                    @endif
                    @if ($showDevice)
                        <td><a
                                href="{{ route('device-backups.backups.history', ['device' => $result->device_id]) }}">{{ $result->hostname }}</a>
                        </td>
                    @endif
                    @if ($showRun)
                        <td><a
                                href="{{ route('device-backups.backups.status', ['run' => $result->run_id]) }}">#{{ $result->run_id }}</a>
                        </td>
                    @endif
                    <td>{{ \DRP\DeviceBackups\Helper::localTime($result->run_started_at) }}</td>
                    <td>{{ $result->profile ?? '—' }}</td>
                    <td>@include('device-backups::partials.backup-status-badge', ['state' => $result->status])</td>
                    <td>
                        {{ $result->error ?? (isset($result->archive_tags) ? '' : '—') }}
                        @foreach (array_filter(explode(',', $result->archive_tags ?? ''), 'strlen') as $tag)
                            <span class="label label-info">{{ $tag }}</span>
                        @endforeach
                        @if ($result->baseline_device_id ?? false)
                            <span class="label label-primary">Known-good baseline</span>
                        @endif
                        @if (isset($result->archive_notes))
                            <div style="white-space: pre-wrap; overflow-wrap: anywhere">{{ $result->archive_notes }}</div>
                        @endif
                        @if ($result->archive_protected ?? false)
                            <span class="label label-success"><i class="fa fa-lock"></i> Protected</span>
                        @endif
                    </td>
                    <td>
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
                            @if ($bulk)
                                <form method="post" style="display: inline-block; vertical-align: middle; margin: 0"
                                    action="{{ route('device-backups.backups.bulk', ['device' => $deviceId]) }}">
                                    @csrf
                                    <input type="hidden" name="archives[]" value="{{ $result->id }}">
                                    <input type="hidden" name="page" value="{{ $results->currentPage() }}">
                                    <button type="{{ $queued ? 'button' : 'submit' }}" class="btn btn-{{ $color }}"
                                        name="action" value="verify" title="{{ $tooltip }}" aria-label="{{ $tooltip }}"
                                        @if ($queued) aria-disabled="true" @endif>
                                        <i class="fa fa-{{ $icon }}" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @else
                                @if ($queued)
                                    <div class="text-info">Check queued</div>
                                @endif
                                @if ($checked)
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
                        @else
                            —
                        @endif
                    </td>
                </tr>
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

@if ($canManage)
    <script>
        document.querySelectorAll('[data-archive-toggle]').forEach(button => {
            const openLabel = button.title;
            button.addEventListener('click', () => {
                const row = document.getElementById(button.getAttribute('aria-controls'));
                row.hidden = !row.hidden;
                button.setAttribute('aria-expanded', String(!row.hidden));
                button.title = row.hidden ? openLabel : 'Close archive settings';
                button.setAttribute('aria-label', button.title);
                button.classList.toggle('active', !row.hidden);
            });
        });
    </script>
@endif
