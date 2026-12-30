<h2 class="h4">Off-site SFTP Backups</h2>
<p>Send new password-protected ZIPs to one SFTP destination. Failed transfers retry in the background using the saved archive.</p>
<p class="help-block">Pending uploads keep their local ZIP through automatic retention. Turning off uploads pauses the queue. Deleting a local archive cancels its pending upload and leaves any existing off-site copy on the server.</p>
@if ($sftpQueue)
    <p role="status">
        {{ $sftpQueue->pending }} queued · {{ $sftpQueue->retrying }} retrying
        @if ($sftpQueue->last_uploaded)
            · Last upload {{ \DRP\DeviceBackups\Helper::localTime($sftpQueue->last_uploaded) }}
        @endif
    </p>
@endif
@if (!$databaseReady)
    <p class="help-block">Run the backup database migrations before using the off-site queue.</p>
@endif
<form id="device-backups-sftp-settings" method="POST" action="{{ route($plugin->name . '.save-settings') }}">
    @csrf
    <div class="checkbox">
        <input type="hidden" name="sftp_enabled" value="0">
        <label>
            <input type="checkbox" name="sftp_enabled" value="1" @checked(old('sftp_enabled', $sftp['enabled'] ?? false))>
            Enable off-site uploads
        </label>
    </div>
    @foreach ([
        'host' => ['SFTP host', 'text', ''],
        'port' => ['SFTP port', 'number', 22],
        'username' => ['SFTP username', 'text', ''],
        'fingerprint' => ['Server host key fingerprint', 'text', ''],
        'directory' => ['Remote directory', 'text', '/backups'],
    ] as $key => [$label, $type, $default])
        <div class="form-group">
            <label for="sftp-{{ $key }}">{{ $label }}</label>
            <input id="sftp-{{ $key }}" name="sftp_{{ $key }}" type="{{ $type }}" class="form-control"
                value="{{ old('sftp_' . $key, $sftp[$key] ?? $default) }}" required>
        </div>
    @endforeach
    <p class="help-block">Enter the trusted SHA256 fingerprint for the server and an existing absolute directory path.</p>
    <div class="form-group">
        <label for="sftp-password">SFTP password</label>
        <input id="sftp-password" name="sftp_password" type="password" class="form-control" autocomplete="new-password">
        <p class="help-block">Leave blank to reuse the saved password for the same host, port, username and fingerprint.</p>
    </div>
    <div class="backup-actions">
        <button type="submit" name="settings_action" value="sftp-test" class="btn btn-default"
            formaction="{{ route($plugin->name . '.save-settings') }}"
            data-test-progress="Testing SFTP connection…" data-test-timeout="40000"
            data-test-fields="_token settings_action sftp_enabled sftp_host sftp_port sftp_username sftp_fingerprint sftp_directory sftp_password">
            Test Connection
        </button>
        <button type="submit" name="settings_action" value="sftp-save" class="btn btn-primary">Save SFTP Settings</button>
    </div>
    <div data-test-messages></div>
</form>
