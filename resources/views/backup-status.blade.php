@extends('layouts.librenmsv1')

@section('content')
    @php
        $attemptQuery = [
            'run' => $run,
            'status' => $status,
            'search' => $search !== '' ? $search : null,
            'sort' => $sort,
            'direction' => $direction,
            'runs_page' => $runs->currentPage() > 1 ? $runs->currentPage() : null,
        ];
    @endphp

    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin])
        <fieldset style="margin: .5em;">
            <legend style="border: 0px; font-size: 1.1em; font-weight: 600; margin-bottom: .5em;">Backup Runs
            </legend>
            <div class="table-responsive">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th scope="col">Run</th>
                            <th scope="col">Started</th>
                            <th scope="col">Finished</th>
                            <th scope="col">Status</th>
                            <th scope="col">Succeeded</th>
                            <th scope="col">No change</th>
                            <th scope="col">Failed</th>
                            <th scope="col">Report Email</th>
                            <th scope="col">Change Alert</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($runs as $entry)
                            <tr>
                                <td><a
                                        href="{{ route('device-backups.backups.status', array_replace($attemptQuery, ['run' => $entry->id])) }}#backup-attempts">#{{ $entry->id }}</a>
                                    @if ($entry->requested_device_id)
                                        <small>
                                            Manual · <a
                                                href="{{ route('device-backups.backups.history', ['device' => $entry->requested_device_id]) }}">Device
                                                #{{ $entry->requested_device_id }}</a>
                                        </small>
                                    @endif
                                </td>
                                <td>{{ $entry->status === 'queued' ? '—' : \DRP\DeviceBackups\Helper::localTime($entry->started_at) }}</td>
                                <td>{{ \DRP\DeviceBackups\Helper::localTime($entry->finished_at) }}</td>
                                <td>@include($plugin->name . '::partials.backup-status-badge', [
                                    'state' => $entry->status,
                                ])</td>
                                <td>{{ $entry->succeeded }}</td>
                                <td>{{ $entry->unchanged }}</td>
                                <td>{{ $entry->failed }}</td>
                                <td>@include($plugin->name . '::partials.backup-status-badge', [
                                    'state' => $entry->email_status,
                                ])</td>
                                <td>@if ($entry->change_alert_status ?? null)
                                    @include($plugin->name . '::partials.backup-status-badge', ['state' => $entry->change_alert_status])
                                @else
                                    —
                                @endif</td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="9">No backup runs yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $runs->links('pagination::simple-bootstrap-3') }}
        </fieldset>
        <fieldset id="backup-attempts" style="margin: .5em;">
            <legend style="border: 0px; font-size: 1.1em; font-weight: 600; margin-bottom: .5em;">
                {{ $run ? "Backup Attempts for Run #$run" : 'Backup Attempts' }}
            </legend>


            @if ($selectedRun?->requested_at)
                <p>
                    Requested {{ \DRP\DeviceBackups\Helper::localTime($selectedRun->requested_at) }}
                    @include($plugin->name . '::partials.backup-status-badge', ['state' => $selectedRun->status])
                </p>
                @if ($selectedRun->request_error)
                    <p class="alert alert-danger">{{ $selectedRun->request_error }}</p>
                @endif
            @endif

            <form method="GET" action="{{ route('device-backups.backups.status') }}#backup-attempts" class="form-inline">
                @if ($run)
                    <input type="hidden" name="run" value="{{ $run }}">
                @endif
                @if ($attemptQuery['runs_page'])
                    <input type="hidden" name="runs_page" value="{{ $attemptQuery['runs_page'] }}">
                @endif
                <input type="hidden" name="sort" value="{{ $sort }}">
                <input type="hidden" name="direction" value="{{ $direction }}">
                <label for="backup-attempts-search" style="margin-left: .5em;">Search</label>
                <input type="search" id="backup-attempts-search" name="search" class="form-control" value="{{ $search }}"
                    placeholder="Device, profile, tag, notes, or details" maxlength="128">
                <label for="backup-status-filter" style="margin-left: .5em;">Status</label>
                <select id="backup-status-filter" name="status" class="form-control">
                    <option value="">All</option>
                    <option value="success" @selected($status === 'success')>Succeeded</option>
                    <option value="unchanged" @selected($status === 'unchanged')>No change</option>
                    <option value="failed" @selected($status === 'failed')>Failed</option>
                </select>
                <button class="btn btn-default" type="submit">Filter</button>
                @if ($run || $status || $search !== '')
                    <a class="btn btn-link"
                        href="{{ route('device-backups.backups.status', array_replace($attemptQuery, ['run' => null, 'status' => null, 'search' => null])) }}#backup-attempts">Clear
                        Filters</a>
                @endif
            </form>
            @include($plugin->name . '::partials.backup-results', [
                'showDevice' => true,
                'showRun' => false,
                'sortRoute' => 'device-backups.backups.status',
                'sortQuery' => $attemptQuery,
            ])
        </fieldset>
    @endcomponent
@endsection
