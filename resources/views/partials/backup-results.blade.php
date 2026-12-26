@php
    $showRun = $showRun ?? true;
    $bulk = !$showDevice && isset($device) && \Illuminate\Support\Facades\Route::has('device-backups.backups.bulk');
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
                <tr>
                    @if ($bulk)
                        <td>
                            @if ($result->status === 'success' && $result->sha256 && $result->archive_bytes > 0)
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
                        @if ($result->status === 'success' && $result->sha256 && $result->archive_bytes > 0)
                            @if (isset($result->integrity_requested_at))
                                <div class="text-info">Check queued</div>
                            @endif
                            @if (isset($result->integrity_checked_at))
                                <div class="{{ $result->integrity_passed ? 'text-success' : 'text-danger' }}">
                                    <strong>{{ $result->integrity_passed ? 'Checksum passed' : 'Checksum failed' }}</strong>
                                    <br>{{ \DRP\DeviceBackups\Helper::localTime($result->integrity_checked_at) }}
                                </div>
                            @elseif ($bulk && !isset($result->integrity_requested_at))
                                <div class="text-muted">Unchecked</div>
                            @endif
                            <a href="{{ route('device-backups.backups.download', ['device' => $result->device_id, 'backup' => $result->id]) }}"
                                class="btn btn-info mr-3" title="Download Backup" aria-label="Download Backup">
                                <i class="fa fa-download" aria-hidden="true"></i>
                            </a>
                            @if (!$showDevice && isset($device) && isset($result->archive_protected) && \Illuminate\Support\Facades\Route::has('device-backups.backups.manage'))
                                @include('device-backups::partials.manage-archive')
                            @endif
                        @else
                            —
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($columns) }}">No backup attempts found.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
{{ $results->links('pagination::simple-bootstrap-3') }}
