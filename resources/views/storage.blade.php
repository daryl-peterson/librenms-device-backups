@extends('layouts.librenmsv1')

@section('content')
    @php
        $size = static function ($bytes) {
            $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB'];
            $index = min(count($units) - 1, (int) floor(log(max(1, $bytes), 1024)));
            return number_format($bytes / (1024 ** $index), $index ? 2 : 0) . ' ' . $units[$index];
        };
        $percent = $bytes ? 100 * $protectedBytes / $bytes : 0;
    @endphp
    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin, 'refreshView' => 'storage'])
        <h3>Backup storage</h3>
        <p>Encrypted archives across all devices. Sizes exclude database indexes, history, and other database overhead.</p>
        <div class="row">
            <div class="col-sm-4">
                <h4>Total stored</h4>
                <strong class="h3">{{ $size($bytes) }}</strong>
                <p>{{ number_format($archives) }} archives across {{ number_format($deviceCount) }} devices</p>
            </div>
            <div class="col-sm-4">
                <h4>Protected</h4>
                <strong class="h3">{{ $size($protectedBytes) }}</strong>
                <p>{{ number_format($protectedCount) }} archives including {{ number_format($baselines) }} known-good baselines</p>
            </div>
            <div class="col-sm-4">
                <h4>Subject to retention</h4>
                <strong class="h3">{{ $size($bytes - $protectedBytes) }}</strong>
                <p>{{ number_format($archives - $protectedCount) }} unprotected archives</p>
            </div>
        </div>
        @if ($bytes)
            <div class="progress" aria-hidden="true" style="margin-bottom: 4px">
                <div class="progress-bar progress-bar-success" style="width: {{ $percent }}%"></div>
                <div class="progress-bar" style="width: {{ 100 - $percent }}%"></div>
            </div>
            <p>{{ number_format($percent, 1) }}% of archive storage is protected.</p>
        @endif
        @include($plugin->name . '::partials.queue-warnings')
        <h4 @if ($queued) data-backup-pending @endif>Archive integrity</h4>
        <p class="{{ $failed ? 'alert alert-danger' : '' }}">
            <strong>{{ number_format($failed) }} failed</strong> · {{ number_format($checked - $failed) }} passed ·
            {{ number_format($archives - $checked) }} unchecked · {{ number_format($queued) }} queued
        </p>
        @if (session()->has('success'))
            @include($plugin->name . '::layouts.flash-messages')
        @endif
        <form method="post" class="backup-actions"
              action="{{ route('device-backups.backups.storage.verify', ['search' => $search, 'page' => $devices->currentPage()]) }}">
            @csrf
            <button type="submit" class="btn btn-primary" @disabled($archives <= $queued)>
                <i class="fa fa-search" aria-hidden="true"></i> Check All Archives
            </button>
            <span>Last integrity check: {{ $lastChecked ? \DRP\DeviceBackups\Helper::localTime($lastChecked, 'Y-m-d H:i:s T') : 'Never' }}</span>
        </form>
        <p class="help-block">Checks cover all devices, regardless of search. The scheduler processes up to 10 archives per minute.</p>
        @if ($failed)
            <p>Open the affected device’s history to review failed checks. Verify another copy before relying on these archives.</p>
        @endif
        <h4>Usage by device</h4>
        <form method="get" class="form-inline" action="{{ route('device-backups.backups.storage') }}">
            <label for="storage-search">Hostname or device ID</label>
            <input class="form-control" type="search" name="search" id="storage-search" maxlength="128" value="{{ $search }}">
            <button class="btn btn-default">Search</button>
            @if ($search !== '')
                <a href="{{ route('device-backups.backups.storage') }}">Clear search</a>
            @endif
        </form>
        <div class="table-responsive">
            <table class="table backup-list table-striped">
                <thead>
                    <tr>
                        <th scope="col">Device</th>
                        <th scope="col">Archives</th>
                        <th scope="col">Stored</th>
                        <th scope="col">Share of total</th>
                        <th scope="col">Protected</th>
                        <th scope="col">Baseline</th>
                        <th scope="col">Integrity</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($devices as $row)
                        @php $share = 100 * $row->bytes / $bytes; @endphp
                        <tr>
                            <td data-label="Device"><a href="{{ route('device-backups.backups.history', ['device' => $row->device_id]) }}">{{ $row->hostname }} (#{{ $row->device_id }})</a></td>
                            <td data-label="Archives">{{ number_format($row->archives) }}</td>
                            <td data-label="Stored" title="{{ number_format($row->bytes) }} bytes">{{ $size($row->bytes) }}</td>
                            <td data-label="Share of total">
                                {{ number_format($share, 1) }}%
                                <div class="progress" aria-hidden="true" style="height: 6px; margin-bottom: 0">
                                    <div class="progress-bar" style="width: {{ $share }}%"></div>
                                </div>
                            </td>
                            <td data-label="Protected">{{ $size($row->protected_bytes) }} ({{ $row->protected_count }})</td>
                            <td data-label="Baseline">{{ $row->baselines ? 'Yes' : '—' }}</td>
                            <td data-label="Integrity">
                                @if ($row->failed_count)
                                    <strong class="text-danger">{{ $row->failed_count }} failed</strong> ·
                                @endif
                                {{ $row->checked_count }}/{{ $row->archives }} checked
                                @if ($row->queued_count)
                                    · {{ $row->queued_count }} queued
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7">{{ $search === '' ? 'No retained archives yet.' : 'No matching devices.' }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $devices->links('pagination::simple-bootstrap-3') }}
    @endcomponent
@endsection
