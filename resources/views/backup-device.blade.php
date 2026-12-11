@extends('layouts.librenmsv1')

@section('content')
    @component($plugin->name . '::layouts.panel', ['wide' => true, 'plugin' => $plugin])
        <h3>{{ $hostname }} <small>Device #{{ $deviceId }}</small></h3>
        @include($plugin->name . '::layouts.flash-messages')
        <p>
            @if ($latest)
                <a class="btn btn-primary" href="{{ route($plugin->name . '.backups.latest', ['device' => $deviceId]) }}">Download
                    {{ $isWeb600 ? 'Latest Text Backup' : 'Latest Backup' }}</a>
            @endif
            @if ($latestProgramming)
                <a class="btn btn-default" href="{{ route($plugin->name . '.backups.download', ['device' => $deviceId, 'backup' => $latestProgramming->id]) }}">
                    Download Latest Programming Backup
                </a>
            @endif
            @if ($canCompare)
                <a class="btn btn-default" href="{{ route($plugin->name . '.backups.compare', ['device' => $deviceId]) }}">
                    Compare Latest with Previous
                </a>
            @endif
            @if ($device)
                <a class="btn btn-default" href="{{ route('device.overview', ['device' => $deviceId]) }}">Device Overview</a>
                <a class="btn btn-default" href="{{ route($plugin->name . '.backups.ssh.edit', ['device' => $deviceId]) }}">Backup Settings</a>
            @endif
        </p>
        @include($plugin->name . '::partials.run-backup')
        @if ($device && \Illuminate\Support\Facades\Route::has($plugin->name . '.backups.upload'))
            <form class="form-inline tw:mb-4" method="POST" enctype="multipart/form-data"
                action="{{ route($plugin->name . '.backups.upload', ['device' => $deviceId]) }}">
                @csrf
                <label for="backup-configuration">{{ $isWeb600 ? 'Secondary programming.bin' : 'Configuration file' }}</label>
                <input id="backup-configuration" name="configuration" type="file" class="form-control" required>
                <button type="submit" class="btn btn-default">{{ $isWeb600 ? 'Upload Programming Backup' : 'Upload Backup' }}</button>
            </form>
        @endif
        <div id="backup-attempts">
            @include($plugin->name . '::partials.backup-results', [
                'showDevice' => false,
                'sortRoute' => $plugin->name . '.backups.history',
                'sortQuery' => ['device' => $deviceId],
                'sortArchive' => true,
            ])
        </div>
    @endcomponent
@endsection
