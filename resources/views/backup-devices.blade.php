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
    </style>
@endpush

@section('content')
    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin, 'refreshView' => 'backup-devices'])
        <div style="font-size: 1.1em; font-weight: 600; margin-bottom: var(--form-space);">Backups by Device</div>
        @include($plugin->name . '::layouts.flash-messages')
        <form method="GET" action="{{ route($plugin->name . '.backups.devices') }}" class="form-inline">
            <label for="backup-device-search">Find a Device</label>
            <input id="backup-device-search" name="search" class="form-control" value="{{ $search }}"
                placeholder="Hostname or device ID">
            @if ($direction === 'desc')
                <input type="hidden" name="direction" value="desc">
            @endif
            <button type="submit" class="btn btn-default">Search</button>
            @if ($search !== '')
                <a class="btn btn-link" href="{{ route($plugin->name . '.backups.devices', ['direction' => $direction === 'desc' ? 'desc' : null]) }}">Clear Search</a>
            @endif
        </form>

        <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th scope="col" aria-sort="{{ $direction === 'asc' ? 'ascending' : 'descending' }}">
                            <a href="{{ route($plugin->name . '.backups.devices', [
                                'search' => $search !== '' ? $search : null,
                                'direction' => $direction === 'asc' ? 'desc' : null,
                            ]) }}">
                                Device <i class="fa {{ $direction === 'asc' ? 'fa-sort-up' : 'fa-sort-down' }}" aria-hidden="true"></i>
                            </a>
                        </th>
                        <th scope="col">Enrollment</th>
                        <th scope="col">Latest Attempt</th>
                        <th scope="col">Run started</th>
                        <th scope="col">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($devices as $device)
                        @php($attempt = $attempts->get($device->getKey()))
                        <tr>
                            <td><a href="{{ route('device.overview', ['device' => $device->getKey()]) }}">{{ $device->hostname }}</a></td>
                            <td>{{ $device->disabled ? 'Disabled device' : ($device->backup_enrolled ? 'Enrolled' : 'Not enrolled') }}</td>
                            <td>@include($plugin->name . '::partials.backup-status-badge', ['state' => $attempt?->status])</td>
                            <td>{{ \DRP\DeviceBackups\Helper::localTime($attempt?->run_started_at) }}</td>
                            <td class="backup-device-actions">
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
