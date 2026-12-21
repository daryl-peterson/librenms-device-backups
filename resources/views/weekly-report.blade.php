@extends('layouts.librenmsv1')

@push('styles')
    <style>
        .weekly-config-line { white-space: pre-wrap; overflow-wrap: anywhere; }
        .weekly-config-changes { table-layout: fixed; }
        .weekly-config-changes td:nth-child(odd) { width: 4.5em; text-align: right; }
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
                <table class="table table-striped">
                    <thead>
                        <tr><th scope="col">Device</th><th scope="col">Profile</th><th scope="col">Previous capture</th>
                            <th scope="col">Latest capture</th><th scope="col">Result</th></tr>
                    </thead>
                    <tbody>
                        @forelse ($rows as $id => $row)
                            <tr>
                                <td><a href="{{ route($reportRoute, $query + ['device' => $id]) }}">{{ $row['hostname'] }}</a></td>
                                <td>{{ $row['latest']->profile ?? '—' }}</td>
                                <td>{{ $backupDate($row['previous']) }}</td>
                                <td>{{ $backupDate($row['latest']) }}</td>
                                <td>{{ $labels[$row['status']] }}</td>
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
            <table class="table table-bordered">
                <thead><tr><th scope="col">Previous capture</th><th scope="col">Latest capture</th></tr></thead>
                <tbody>
                    <tr>
                        <td>
                            {{ $backupDate($selected['previous']) }}
                            @if ($selected['previous']) · Backup #{{ $selected['previous']->id }} @endif
                        </td>
                        <td>{{ $backupDate($selected['latest']) }} · Backup #{{ $selected['latest']->id }}</td>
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
                @if ($comparison['truncated'])
                    <p class="alert alert-warning">This report shows the first 3,001 diff lines.</p>
                @endif
                <p><code>−</code> Removed · <code>+</code> Added. Recognized passwords and secrets appear as <code>[redacted]</code>.</p>
                <div class="table-responsive">
                    <table class="table table-bordered weekly-config-changes">
                        <thead><tr><th colspan="2" scope="colgroup">Previous</th><th colspan="2" scope="colgroup">Latest</th></tr></thead>
                        @foreach ($comparison['hunks'] as $hunk)
                            <tbody>
                                @unless ($loop->first)
                                    <tr><td colspan="4" class="text-muted">…</td></tr>
                                @endunless
                                @foreach ($hunk as $line)
                                    <tr>
                                        <td>{{ $line['old']['number'] ?? '' }}</td>
                                        <td @class(['weekly-config-line', 'danger' => $line['changed'] && $line['old']])>@if ($line['changed'] && $line['old'])<span aria-label="Removed">− </span>@endif<code>{{ $line['old']['text'] ?? '' }}</code></td>
                                        <td>{{ $line['new']['number'] ?? '' }}</td>
                                        <td @class(['weekly-config-line', 'success' => $line['changed'] && $line['new']])>@if ($line['changed'] && $line['new'])<span aria-label="Added">+ </span>@endif<code>{{ $line['new']['text'] ?? '' }}</code></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        @endforeach
                    </table>
                </div>
            @endif
        @endif
    @endcomponent
@endsection
