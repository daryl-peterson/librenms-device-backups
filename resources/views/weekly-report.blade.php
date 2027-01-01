@extends('layouts.librenmsv1')

@push('styles')
    <style>
        @media print { .weekly-report-controls { display: none !important; } }
    </style>
@endpush

@section('content')
    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin])
        @php
            $reportRoute = $plugin->name . '.backups.weekly-report';
            $labels = \DRP\DeviceBackups\Backup\WeeklyBackupReport::LABELS;
            $backupDate = static fn ($snapshot) => $snapshot
                ? \Carbon\CarbonImmutable::parse($snapshot->run_started_at, 'UTC')->setTimezone($end->getTimezone())->format('M j, Y g:i a T')
                : '—';
        @endphp
        <h3>Weekly Configuration Report</h3>
        <p>{{ $start->format('M j, Y g:i a T') }} through {{ $end->format('M j, Y g:i a T') }}</p>
        @if ($selected === null)
            <form method="GET" action="{{ route($reportRoute) }}" class="form-inline weekly-report-controls">
                <label for="weekly-report-ending">Week ending</label>
                <input type="date" class="form-control" id="weekly-report-ending" name="ending" value="{{ $end->format('Y-m-d') }}" required>
                <button type="submit" class="btn btn-default">Show Week</button>
            </form>
            <p class="tw:mt-4">Compares the latest successful capture in the week with the last capture before it, or the first capture in the week when there is no earlier backup.</p>
            <p>
                @foreach ($labels as $key => $label)
                    <span class="tw:mr-4"><strong>{{ $counts[$key] ?? 0 }}</strong> {{ $label }}</span>
                @endforeach
            </p>
            <div class="table-responsive">
                <table class="table backup-list table-striped">
                    <thead>
                        <tr><th scope="col">Device</th><th scope="col">Profile</th><th scope="col">Previous capture</th>
                            <th scope="col">Latest capture</th><th scope="col">Result</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $id => $row)
                            <tr>
                                <td data-label="Device"><a href="{{ route($reportRoute, $query + ['device' => $id]) }}">{{ $row['hostname'] }}</a></td>
                                <td data-label="Profile">{{ $row['latest']->profile ?? '—' }}</td>
                                <td data-label="Previous capture">{{ $backupDate($row['previous']) }}</td>
                                <td data-label="Latest capture">{{ $backupDate($row['latest']) }}</td>
                                <td data-label="Result">{{ $labels[$row['status']] }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5">{{ $counts ? 'No devices with changes to review.' : 'No successful captures in this week.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @else
            <p class="weekly-report-controls">
                <a href="{{ route($reportRoute, $query) }}">Back to Weekly Report</a>
                <button type="button" class="btn btn-default btn-sm" onclick="window.print()">Print Comparison</button>
            </p>
            <h4>{{ $selected['hostname'] }} <small>{{ $selected['latest']->profile ?? '—' }}</small></h4>
            <table class="table backup-list table-bordered">
                <thead><tr><th scope="col">Previous capture</th><th scope="col">Latest capture</th></tr></thead>
                <tbody>
                    <tr>
                        <td data-label="Previous capture">
                            {{ $backupDate($selected['previous']) }}
                            @if ($selected['previous']) · Backup #{{ $selected['previous']->id }} @endif
                        </td>
                        <td data-label="Latest capture">{{ $backupDate($selected['latest']) }} · Backup #{{ $selected['latest']->id }}</td>
                    </tr>
                </tbody>
            </table>
            @if ($error)
                <p class="alert alert-warning" role="alert">{{ $error }}</p>
            @elseif ($comparison === null)
                <p>{{ $labels[$selected['status']] }}.</p>
            @elseif ($comparison['hunks'] === [])
                <p>No configuration lines changed.</p>
            @else
                <h4>Configuration Differences</h4>
                @include('device-backups::partials.configuration-diff', [
                    'previous' => $selected['previous'],
                    'latest' => $selected['latest'],
                    'diff' => $selected['diff'],
                ])
            @endif
        @endif
    @endcomponent
@endsection
