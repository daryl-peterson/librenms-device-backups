@extends('layouts.librenmsv1')


@section('content')
    <div id="device-backups-flash-messages" style="margin-top:-12px; padding-bottom: 1em;">
        @includeIf($plugin->name . '::layouts.flash-messages')
    </div>
    @component($plugin->name . '::layouts.panel', ['plugin' => $plugin])
        @includeIf($plugin->name . '::partials.author', ['plugin' => $plugin])

        @include('device-backups::partials.plugin-update')

        @unless ($databaseReady)
            <p class="alert alert-info" role="status">
                {{ $databaseSaved
                    ? 'Database settings are saved. Run migrations to enable backups.'
                    : 'Test and save the backup database settings before running migrations.' }}
            </p>
        @endunless

        <form id="device-backups-settings" method="POST" action="{{ route($plugin->name . '.save-settings') }}">
            @csrf

            <fieldset>
                <legend style="border: 0px; font-size: 1.2em; font-weight: bold; margin-bottom: var(--form-space);">Database Settings
                </legend>
                <div class="form-group">
                    <label for="database">Database</label>
                    <input type="text" class="form-control" id="database" name="database"
                        value="{{ old('database', $database['database']) }}" placeholder="database_name">
                </div>

                <div class="form-group">
                    <label for="host">Database Host</label>
                    <input type="text" class="form-control" id="host" name="host" value="{{ old('host', $database['host']) }}"
                        placeholder="database_host">
                </div>

                <div class="form-group">
                    <label for="port">Database Port</label>
                    <input type="text" class="form-control" id="port" name="port" value="{{ old('port', $database['port']) }}"
                        placeholder="database_port">
                </div>

                <div class="form-group">
                    <label for="username">Database Username</label>
                    <input type="text" class="form-control" id="username" name="username"
                        value="{{ old('username', $database['username']) }}" placeholder="database_username">
                </div>
                <div class="form-group">
                    <label for="password">Database Password</label>
                    <input type="password" class="form-control" id="password" name="password" autocomplete="new-password"
                        placeholder="Leave blank to keep the current password">
                </div>
            </fieldset>

            <div class="form-group">
                <label for="backup_report_email">Backup Report Email</label>
                <input type="email" class="form-control" id="backup_report_email" name="backup_report_email"
                    value="{{ old('backup_report_email', $plugin->settings['backup_report_email'] ?? '') }}"
                    aria-describedby="backup-report-email-help">
                <p class="help-block" id="backup-report-email-help">Receives one summary after each scheduled backup run. Leave blank to
                    disable reports.</p>
            </div>

            <div class="form-group">
                <label for="change_alert_email">Configuration Change Alert Email</label>
                <input type="email" class="form-control" id="change_alert_email" name="change_alert_email"
                    value="{{ old('change_alert_email', $plugin->settings['change_alert_email'] ?? '') }}"
                    aria-describedby="change-alert-help" maxlength="254">
                <p class="help-block" id="change-alert-help">One email per run when a collected configuration changes.
                    Includes device names and links only. Leave blank to disable change alerts.</p>
            </div>

            <div class="form-group">
                <input type="hidden" name="weekly_integrity" value="0">
                <label><input type="checkbox" name="weekly_integrity" value="1"
                    @checked(old('weekly_integrity', $plugin->settings['weekly_integrity'] ?? false))>
                    Check backup integrity weekly</label>
                <p class="help-block">Read retained archives in batches and verify their size and SHA-256 checksum.
                    Review failures under Storage. This adds database read traffic.</p>
            </div>

            <div class="form-group">
                <label for="backups_per_device">Backups to Keep per Device</label>
                <input type="number" class="form-control" id="backups_per_device" name="backups_per_device"
                    min="0" step="1" required value="{{ old('backups_per_device', $plugin->settings['backups_per_device'] ?? 0) }}"
                    aria-describedby="backups-per-device-help">
                <p class="help-block" id="backups-per-device-help">Enter 0 for unlimited distinct backups. Unchanged captures
                    are logged without saving another archive. Older archives above the limit are permanently deleted for
                    that device. Attempt history is retained.</p>
            </div>

            <div class="backup-actions">
                <button type="submit" class="btn btn-primary">Test and Save Settings</button>
                <button id="device-backups-dbtest" type="submit" class="btn btn-primary"
                    data-test-progress="Testing database connection…" data-test-fields="_token database host port username password"
                    formnovalidate formaction="{{ route($plugin->name . '.test-connection') }}">Test DB</button>
                <button type="submit" class="btn btn-default" data-test-progress="Sending test email…"
                    data-test-fields="_token backup_report_email" formnovalidate formaction="{{ route($plugin->name . '.test-email') }}">Send
                    Test
                    Email</button>
            </div>
        </form>

        <form method="POST" action="{{ route($plugin->name . '.save-settings') }}">
            @csrf
            <button type="submit" name="database_action" value="migrate" class="btn btn-default" @disabled(!$databaseSaved)>Run
                Migrations</button>
        </form>
        <hr>
        <h2 class="h4">ZIP Archive Password</h2>
        <form method="POST" action="{{ route($plugin->name . '.save-settings') }}">
            @csrf
            <input type="hidden" name="settings_action" value="archive-password">
            <div class="form-group">
                <label for="archive-password">Password</label>
                <input type="password" class="form-control" id="archive-password" name="archive_password"
                    autocomplete="new-password" aria-describedby="archive-password-help">
                <p class="help-block" id="archive-password-help">
                    {{ $archivePasswordSaved ? 'Using a password saved in Settings.' : 'Using the LibreNMS environment setting.' }}
                    Save this field blank to use <code>DEVICE_BACKUPS_ARCHIVE_PASSWORD</code> from <code>.env</code>.
                </p>
            </div>
            <button type="submit" class="btn btn-primary">Save ZIP Password</button>
        </form>
        <hr>
        @include($plugin->name . '::partials.offsite-settings')
        <hr>
        <h2 class="h4">Backup Debug Logging</h2>
        @if (\Illuminate\Support\Facades\Route::has([$plugin->name . '.debug-settings', $plugin->name . '.debug-download']))
            <p>Debug logging is <strong>{{ $debugEnabled ? 'on' : 'off' }}</strong>. Enable it before running a backup or reading an SSH host key, then download the log.</p>
            <p>The log records backup stages, timing, and host key failure reasons. It excludes passwords, host keys, SSH transcripts, and device configurations.</p>
            <form class="backup-actions" method="POST" action="{{ route($plugin->name . '.debug-settings') }}">
                @csrf
                <button type="submit" name="enabled" value="{{ $debugEnabled ? '0' : '1' }}" class="btn btn-default">
                    {{ $debugEnabled ? 'Disable' : 'Enable' }} Debug Logging
                </button>
                <a href="{{ route($plugin->name . '.debug-download') }}" class="btn btn-default">Download Debug Log</a>
            </form>
        @else
            <p class="alert alert-warning">The debug routes are unavailable. Run <code>./lnms route:clear</code> from the LibreNMS directory as the LibreNMS service user, then reload this page.</p>
        @endif
    @endcomponent
@endsection
@push('scripts')
    <script>
        document.querySelectorAll('#device-backups-settings, #device-backups-sftp-settings').forEach(form => {
            form.addEventListener('submit', testSettings);
        });

        async function testSettings(event) {
            const messages = event.currentTarget.querySelector('[data-test-messages]')
                ?? document.getElementById('device-backups-flash-messages');
            const button = event.submitter;
            const progress = button?.dataset.testProgress;
            if (!progress || !messages) {
                return;
            }

            event.preventDefault();
            if (button.disabled) {
                return;
            }

            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), Number(button.dataset.testTimeout ?? 12000));
            const result = document.createElement('div');
            result.setAttribute('role', 'status');
            button.disabled = true;

            try {
                result.className = 'alert alert-info';
                messages.replaceChildren(result);
                result.textContent = progress;

                const form = new FormData(event.currentTarget);
                if (button.name) {
                    form.set(button.name, button.value);
                }
                const body = new FormData();
                for (const field of button.dataset.testFields.split(' ')) {
                    body.set(field, form.get(field) ?? '');
                }

                const response = await fetch(button.formAction, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json'
                    },
                    body,
                    signal: controller.signal,
                });
                const data = await response.json();
                result.className = response.ok ? 'alert alert-success' : 'alert alert-danger';
                result.textContent = data.message ?? 'Could not complete the test.';
            } catch {
                result.className = 'alert alert-danger';
                result.textContent = controller.signal.aborted ?
                    'The test request timed out.' :
                    'Could not complete the test.';
            } finally {
                clearTimeout(timeout);
                button.disabled = false;
                setTimeout(() => result.remove(), 5000);
            }
        }

        $(document).ready(function() {
            $("#device-backups-flash-messages .alert-dismissible").delay(5000).fadeOut(500, function() {
                $(this).alert('close');
            });
        });
    </script>
@endpush
