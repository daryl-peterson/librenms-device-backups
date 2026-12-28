@extends('layouts.librenmsv1')

@push('styles')
    <style>
        .backup-history-actions {
            display: flex;
            align-items: center;
            gap: 4px;
            margin-bottom: 10px;
            overflow-x: auto;
        }

        .backup-history-actions > .help-block {
            margin: 0;
        }
    </style>
@endpush

@section('content')
    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin])
        <h3>{{ $hostname }} <small>Device #{{ $deviceId }}</small></h3>
        @include($plugin->name . '::layouts.flash-messages')
        <div class="backup-history-actions">
            @if ($latest)
                @php
                    $downloadLabel = $isWeb600 ? 'Download Latest Text Backup' : 'Download Latest Backup';
                @endphp
                <a class="btn btn-primary" title="{{ $downloadLabel }}" aria-label="{{ $downloadLabel }}"
                    href="{{ route($plugin->name . '.backups.latest', ['device' => $deviceId]) }}">
                    <i class="fa fa-download fa-lg" aria-hidden="true"></i>
                </a>
            @endif
            @if ($latestProgramming)
                <a class="btn btn-default" title="Download Latest Programming Backup" aria-label="Download Latest Programming Backup"
                    href="{{ route($plugin->name . '.backups.download', ['device' => $deviceId, 'backup' => $latestProgramming->id]) }}">
                    <i class="fa fa-file-code-o fa-lg" aria-hidden="true"></i>
                </a>
            @endif
            @if ($canCompare)
                <a class="btn btn-default" title="Compare Latest with Previous" aria-label="Compare Latest with Previous"
                    href="{{ route($plugin->name . '.backups.compare', ['device' => $deviceId]) }}">
                    <i class="fa fa-columns fa-lg" aria-hidden="true"></i>
                </a>
            @endif
            @if ($device)
                <a class="btn btn-default" title="Device Overview" aria-label="Device Overview"
                    href="{{ route('device.overview', ['device' => $deviceId]) }}">
                    <i class="fa fa-desktop fa-lg" aria-hidden="true"></i>
                </a>
                <a class="btn btn-default" title="Backup Settings" aria-label="Backup Settings"
                    href="{{ route($plugin->name . '.backups.ssh.edit', ['device' => $deviceId]) }}">
                    <i class="fa fa-cog fa-lg" aria-hidden="true"></i>
                </a>
            @endif
            @include($plugin->name . '::partials.run-backup')
        </div>
        @if ($device && \Illuminate\Support\Facades\Route::has($plugin->name . '.backups.upload'))
            <form class="form-inline tw:mb-4" method="POST" enctype="multipart/form-data"
                action="{{ route($plugin->name . '.backups.upload', ['device' => $deviceId]) }}">
                @csrf
                <label for="backup-configuration">{{ $isWeb600 ? 'Secondary programming.bin' : 'Configuration file' }}</label>
                <input id="backup-configuration" name="configuration" type="file" class="form-control" required>
                @php
                    $uploadLabel = $isWeb600 ? 'Upload Programming Backup' : 'Upload Backup';
                @endphp
                <button type="submit" class="btn btn-default" title="{{ $uploadLabel }}" aria-label="{{ $uploadLabel }}">
                    <i class="fa fa-upload" aria-hidden="true"></i>
                </button>
            </form>
        @endif
        @if ($baseline)
            <p><strong>Known-good baseline</strong> #{{ $baseline->id }} · {{ $baseline->profile }} ·
                {{ \DRP\DeviceBackups\Helper::localTime($baseline->run_started_at) }}
                <a href="{{ route($plugin->name . '.backups.download', ['device' => $deviceId, 'backup' => $baseline->id]) }}">Download</a>
            </p>
        @endif
        @foreach ($comparisonGroups as $profile => $choices)
            @php
                $reference = $choices->firstWhere('baseline_device_id', $deviceId) ?? $choices->get(1);
                $target = $choices->firstWhere('id', '!=', $reference->id);
            @endphp
            <form class="form-inline tw:mb-4" method="get" action="{{ route($plugin->name . '.backups.compare', ['device' => $deviceId]) }}">
                <strong>{{ $profile }}</strong>
                @foreach (['from' => $reference, 'to' => $target] as $field => $selected)
                    <label>{{ ucfirst($field) }}
                        <select class="form-control" name="{{ $field }}" style="max-width: 28em">
                            @foreach ($choices as $choice)
                                <option value="{{ $choice->id }}" @selected($choice->id === $selected->id)>
                                    #{{ $choice->id }} · {{ \DRP\DeviceBackups\Helper::localTime($choice->run_started_at) }}
                                    {{ $choice->baseline_device_id ? '· Known-good baseline' : '' }}
                                    {{ $choice->archive_tags }}
                                </option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
                <button type="submit" class="btn btn-primary" title="Compare the selected backups">Compare selected</button>
            </form>
        @endforeach
        <p><a href="#backup-audit">View audit log</a></p>
        <div id="backup-attempts">
            @include($plugin->name . '::partials.backup-results', [
                'showDevice' => false,
                'sortRoute' => $plugin->name . '.backups.history',
                'sortQuery' => ['device' => $deviceId],
                'sortArchive' => true,
            ])
        </div>
        @include('device-backups::partials.archive-audit')
    @endcomponent
@endsection
