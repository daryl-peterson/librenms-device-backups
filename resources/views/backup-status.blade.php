@extends('layouts.librenmsv1')

@push('styles')
    <style>
        .backup-summary {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin: 0 0 20px;
        }
        .backup-summary > div {
            padding: 8px 12px;
            border: 1px solid rgba(128, 128, 128, .32);
            border-left: 3px solid var(--accent);
            border-radius: 5px;
        }
        .backup-summary dt { font-size: 13px; font-weight: 500; }
        .backup-summary dt i { margin-right: 5px; color: var(--accent); }
        .backup-summary dd { margin: 3px 0 0; font-size: 19px; font-weight: 600; line-height: 1.3; }
        .backup-summary dd a { font-size: 15px; }
        @media (max-width: 991px) { .backup-summary { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        @media screen and (max-width: 480px) {
            .backup-summary { gap: 6px; }
            .backup-summary > div { padding: 7px; }
            .backup-summary dd a { font-size: 13px; }
        }
    </style>
@endpush

@section('content')
    @php
        $attemptQuery = [
            'run' => $run,
            'status' => $status,
            'profile' => $profile,
            'search' => $search !== '' ? $search : null,
            'sort' => $sort,
            'direction' => $direction,
            'runs_page' => $runs->currentPage() > 1 ? $runs->currentPage() : null,
        ];
    @endphp

    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin, 'refreshView' => 'backup-status'])
        <dl class="backup-summary" aria-label="Backup summary">
            <div style="--accent: #24833c" title="Includes unchanged configurations across {{ number_format($summary['total']) }} attempts in completed runs">
                <dt><i class="fa fa-check-circle" aria-hidden="true"></i>Success rate · 7 days</dt>
                <dd>{{ $summary['rate'] === null ? '—' : $summary['rate'] . '%' }}</dd>
            </div>
            <div style="--accent: #c9302c">
                <dt><i class="fa fa-exclamation-circle" aria-hidden="true"></i>Failed backups · 7 days</dt>
                <dd>{{ number_format($summary['failed']) }}</dd>
            </div>
            <div style="--accent: #337ab7">
                <dt><i class="fa fa-minus-circle" aria-hidden="true"></i>Unchanged configs · 7 days</dt>
                <dd>{{ number_format($summary['unchanged']) }}</dd>
            </div>
            <div style="--accent: #737989">
                <dt><i class="fa fa-clock-o" aria-hidden="true"></i>Last successful run</dt>
                <dd>
                    @if ($summary['last'])
                        <a href="{{ route('device-backups.backups.status', ['run' => $summary['last']->id]) }}#backup-attempts"
                            title="View attempts for run #{{ $summary['last']->id }}">{{ \DRP\DeviceBackups\Helper::localTime($summary['last']->finished_at) }}</a>
                    @else
                        —
                    @endif
                </dd>
            </div>
        </dl>
        @include('device-backups::partials.coverage')
        @if ($coverage['failed']->isNotEmpty() || $overdueCount || $queueWarnings)
            <div class="alert alert-warning" role="status" style="display:flex; flex-wrap:wrap; gap:8px 18px">
                <strong>Needs attention</strong>
                @if ($coverage['failed']->isNotEmpty())
                    <a class="alert-link text-danger" href="{{ route('device-backups.backups.devices', ['filter' => 'failed']) }}">
                        Latest collection failed · {{ number_format($coverage['failed']->count()) }}
                    </a>
                @endif
                @if ($overdueCount)
                    <a class="alert-link" href="{{ route('device-backups.backups.devices', ['overdue' => 1]) }}">
                        Overdue backups · {{ number_format($overdueCount) }} {{ $overdueCount === 1 ? 'device' : 'devices' }}
                    </a>
                @endif
                @if ($queueWarnings)
                    <a class="alert-link" href="#queue-warnings">Possibly stalled · {{ number_format(collect($queueWarnings)->sum('total')) }}</a>
                @endif
            </div>
        @endif
        @include($plugin->name . '::partials.queue-warnings')
        <fieldset>
            <legend style="border: 0px; font-size: 1.1em; font-weight: 600; margin-bottom: var(--form-space);">Backup Runs
            </legend>
            <div class="table-responsive">
                <table class="table backup-list backup-runs table-striped">
                    <thead>
                        <tr>
                            <th scope="col">Run</th>
                            <th scope="col">Started</th>
                            <th scope="col">Finished</th>
                            <th scope="col">Duration</th>
                            <th scope="col">Status</th>
                            <th scope="col">Success</th>
                            <th scope="col">No change</th>
                            <th scope="col">Failed</th>
                            <th scope="col" class="text-center">Report Email</th>
                            <th scope="col" class="text-center">Change Alert</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($runs as $entry)
                            <tr>
                                @php
                                    $runLabel = $entry->requested_device_id
                                        ? "Manual run #{$entry->id} · Device #{$entry->requested_device_id}"
                                        : "View attempts for run #{$entry->id}";
                                @endphp
                                <td data-label="Run" class="text-nowrap">
                                    <a title="{{ $runLabel }}" aria-label="{{ $runLabel }}"
                                        href="{{ route('device-backups.backups.status', array_replace($attemptQuery, ['run' => $entry->id])) }}#backup-attempts">#{{ $entry->id }}</a>
                                </td>
                                <td data-label="Started">{{ $entry->status === 'queued' ? '—' : \DRP\DeviceBackups\Helper::localTime($entry->started_at) }}</td>
                                <td data-label="Finished">{{ \DRP\DeviceBackups\Helper::localTime($entry->finished_at) }}</td>
                                <td data-label="Duration" class="text-nowrap">{{ \DRP\DeviceBackups\Helper::runDuration($entry->started_at, $entry->finished_at) }}</td>
                                <td data-label="Status">@include($plugin->name . '::partials.backup-status-badge', [
                                    'state' => $entry->status,
                                ])</td>
                                @foreach ([
                                    'success' => [$entry->succeeded, 'successful', '#24833c'],
                                    'unchanged' => [$entry->unchanged, 'unchanged', '#337ab7'],
                                    'failed' => [$entry->failed, 'failed', '#c9302c'],
                                ] as $outcome => [$count, $description, $countColor])
                                    <td class="run-count" data-label="{{ $outcome === 'unchanged' ? 'No change' : ucfirst($outcome) }}">
                                        @if ($count > 0)
                                            <a href="{{ route('device-backups.backups.status', array_replace($attemptQuery, [
                                                'run' => $entry->id, 'status' => $outcome, 'search' => null,
                                            ])) }}#backup-attempts" style="color: {{ $countColor }}; font-weight: bold; text-decoration: underline"
                                                title="View {{ $description }} attempts for run #{{ $entry->id }}"
                                                aria-label="View {{ $count }} {{ $description }} {{ $count == 1 ? 'attempt' : 'attempts' }} for run #{{ $entry->id }}">{{ $count }}</a>
                                        @else
                                            0
                                        @endif
                                    </td>
                                @endforeach
                                @php
                                    $alertStatus = $entry->change_alert_status ?? (in_array($entry->status, ['queued', 'running'], true)
                                        ? 'pending' : 'not_configured');
                                @endphp
                                @foreach (['envelope' => $entry->email_status, 'bell' => $alertStatus] as $icon => $delivery)
                                    @php
                                        [$color, $description] = match ($delivery) {
                                            'sent' => ['#24833c', 'sent'],
                                            'not_sent' => ['#c9302c', 'not sent'],
                                            'failed' => ['#c9302c', 'delivery failed'],
                                            'not_configured' => ['#c79500', 'not configured'],
                                            'pending' => ['#707780', 'pending'],
                                            default => ['#707780', 'status unknown'],
                                        };
                                        $label = ($icon === 'bell' ? 'Change alert ' : 'Report email ') . $description;
                                    @endphp
                                    <td data-label="{{ $icon === 'bell' ? 'Change alert' : 'Report email' }}" class="text-center run-delivery">
                                        <span class="fa fa-{{ $icon }} fa-lg" role="img" tabindex="0"
                                            style="color: {{ $color }}" title="{{ $label }}" aria-label="{{ $label }}"></span>
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10">No backup runs yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $runs->links('pagination::simple-bootstrap-3') }}
        </fieldset>
        <fieldset id="backup-attempts">
            <legend style="border: 0px; font-size: 1.1em; font-weight: 600; margin-bottom: var(--form-space);">
                {{ $run ? "Backup Attempts for Run #$run" : 'Backup Attempts' }}
            </legend>


            @if (session()->has('success') || session()->has('error'))
                @include($plugin->name . '::layouts.flash-messages')
            @endif
            @if ($selectedRun?->finished_at && $retryCount)
                <form method="POST" action="{{ route('device-backups.backups.retry', ['run' => $run]) }}">
                    @csrf
                    <button class="btn btn-warning" type="submit">
                        <i class="fa fa-repeat" aria-hidden="true"></i> Retry all failed devices in run #{{ $run }} ({{ $retryCount }})
                    </button>
                    <p class="help-block">Includes devices outside the current filters. Each retry creates a new manual run.</p>
                </form>
            @endif
            @if ($selectedRun?->requested_at)
                <p>
                    @if ($selectedRun->requested_device_id)
                        <a href="{{ route('device-backups.backups.history', ['device' => $selectedRun->requested_device_id]) }}">Device #{{ $selectedRun->requested_device_id }}</a> ·
                    @endif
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
                <label for="backup-attempts-search">Search</label>
                <input type="search" id="backup-attempts-search" name="search" class="form-control" value="{{ $search }}"
                    placeholder="Device, profile, tag, notes, or details" maxlength="128">
                <label for="backup-status-filter">Status</label>
                <select id="backup-status-filter" name="status" class="form-control">
                    <option value="">All</option>
                    <option value="success" @selected($status === 'success')>Success</option>
                    <option value="unchanged" @selected($status === 'unchanged')>No change</option>
                    <option value="failed" @selected($status === 'failed')>Failed</option>
                </select>
                <label for="backup-profile-filter">Profile</label>
                <select id="backup-profile-filter" name="profile" class="form-control">
                    <option value="">All profiles</option>
                    @foreach ($profiles as $option)
                        <option value="{{ $option }}" @selected($profile === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <button class="btn btn-default" type="submit">Filter</button>
                @if ($run || $status || $profile || $search !== '')
                    <a class="btn btn-link"
                        href="{{ route('device-backups.backups.status', array_replace($attemptQuery, ['run' => null, 'status' => null, 'profile' => null, 'search' => null])) }}#backup-attempts">Clear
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
