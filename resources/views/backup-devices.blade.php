@extends('layouts.librenmsv1')

@push('styles')
    <style>
        .backup-device-actions .btn {
            box-sizing: border-box;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 48px;
            height: 34px;
            padding: 0;
        }
        .backup-change-time {
            display: inline-block;
            vertical-align: middle;
            margin-left: 4px;
        }
        .backup-change-time summary {
            list-style: none;
        }
        .backup-change-time summary::-webkit-details-marker {
            display: none;
        }
        .backup-change-time:not([open]) summary:focus-visible::after {
            content: attr(title);
            margin-left: 4px;
            white-space: normal;
        }
        .backup-change-time[open] summary {
            background-color: #e6e6e6;
        }
    </style>
@endpush

@section('content')
    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin, 'refreshView' => 'backup-devices'])
        <div style="font-size: 1.1em; font-weight: 600; margin-bottom: var(--form-space);">Backups by Device</div>
        @include($plugin->name . '::layouts.flash-messages')
        @include('device-backups::partials.coverage')
        <form method="GET" action="{{ route($plugin->name . '.backups.devices') }}" class="form-inline">
            <label for="backup-device-search">Find a Device</label>
            <input id="backup-device-search" type="search" name="search" class="form-control" value="{{ $search }}"
                placeholder="Hostname or device ID">
            <select name="filter" class="form-control" aria-label="Device status">
                @foreach (['' => 'All devices', 'failed' => 'Failed', 'overdue' => 'Overdue', 'covered' => 'Covered',
                    'never' => 'Never collected', 'enrolled' => 'Enrolled', 'unenrolled' => 'Not enrolled', 'disabled' => 'Disabled'] as $key => $label)
                    <option value="{{ $key }}" @selected($filter === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn-default">Search</button>
            @if ($filter)
                <a class="btn btn-link" href="{{ route($plugin->name . '.backups.devices', ['search' => $search]) }}">All devices</a>
            @endif
            @if ($direction === 'desc')
                <input type="hidden" name="direction" value="desc">
            @endif
            @if ($search !== '')
                <a class="btn btn-link" href="{{ route($plugin->name . '.backups.devices', ['filter' => $filter, 'direction' => $direction === 'desc' ? 'desc' : null]) }}">Clear Search</a>
            @endif
        </form>

        <div class="table-responsive">
            <table class="table backup-list table-striped">
                <thead>
                    <tr>
                        <th scope="col" class="backup-sort" aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}">
                            <a href="{{ route($plugin->name . '.backups.devices', [
                                'filter' => $filter,
                                'search' => $search !== '' ? $search : null,
                                'direction' => $direction === 'asc' ? 'desc' : null,
                            ]) }}">
                                Device <i class="fa {{ $direction === 'asc' ? 'fa-sort-up' : 'fa-sort-down' }}" aria-hidden="true"></i>
                            </a>
                        </th>
                        <th scope="col">Enrollment</th>
                        <th scope="col">Latest collection</th>
                        <th scope="col">Run started</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($devices as $device)
                        @php($attempt = $attempts->get($device->getKey()))
                        <tr>
                            <td data-label="Device"><a href="{{ route('device.overview', ['device' => $device->getKey()]) }}">{{ $device->hostname }}</a></td>
                            <td data-label="Enrollment">{{ $device->disabled ? 'Disabled device' : ($device->backup_enrolled ? 'Enrolled' : 'Not enrolled') }}</td>
                            <td data-label="Latest collection">
                                @include($plugin->name . '::partials.backup-status-badge', ['state' => $attempt?->status])
                                @if ($changedAt = $lastChanges->get($device->getKey()))
                                    @php($time = \DRP\DeviceBackups\Helper::localTime($changedAt, 'Y-m-d H:i:s T'))
                                    <details class="backup-change-time">
                                        <summary class="btn btn-default btn-sm" title="Last configuration change detected · {{ $time }}"
                                            aria-label="Last configuration change detected for {{ $device->hostname }} · {{ $time }}">
                                            <i class="fa fa-clock-o" aria-hidden="true"></i>
                                        </summary>
                                        <div class="small">Last change detected<br>{{ $time }}</div>
                                    </details>
                                @endif
                            </td>
                            <td data-label="Run started">
                                {{ \DRP\DeviceBackups\Helper::localTime($attempt?->run_started_at) }}
                                @if ($overdue->has($device->getKey()))
                                    @php($lastSuccess = $overdue->get($device->getKey()))
                                    <div><span class="label label-warning">Overdue</span>
                                        <small>{{ $lastSuccess ? 'Last successful collection · ' . \DRP\DeviceBackups\Helper::localTime($lastSuccess, 'Y-m-d H:i:s T') : 'No successful collection yet' }}</small>
                                    </div>
                                @endif
                            </td>
                            <td data-label="Actions" class="backup-device-actions">
                                <a href="{{ route($plugin->name . '.backups.history', ['device' => $device->getKey()]) }}"
                                    class="btn btn-primary mr-3" role="button" title="Backup History" aria-label="Backup History">
                                    <i class="fa fa-eye fa-lg" aria-hidden="true"></i>
                                </a>


                                <a href="{{ route($plugin->name . '.backups.ssh.edit', ['device' => $device->getKey()]) }}"
                                    class="btn btn-info mr-3" role="button" title="Backup Settings" aria-label="Backup Settings">
                                    <i class="fa fa-cogs fa-lg" aria-hidden="true"></i>
                                </a>

                                @include($plugin->name . '::partials.run-backup', [
                                    'deviceId' => $device->getKey(),
                                    'canStartBackup' => !$device->disabled && $device->backup_enrolled,
                                    'manualRequest' => $pendingRequests->get($device->getKey()),
                                    'returnQuery' => [
                                        'from' => 'devices',
                                        'filter' => $filter,
                                        'search' => $search,
                                        'page' => $devices->currentPage(),
                                        'direction' => $direction === 'desc' ? 'desc' : null,
                                    ],
                                ])
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">No matching devices.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $devices->links('pagination::simple-bootstrap-3') }}
    @endcomponent
@endsection
