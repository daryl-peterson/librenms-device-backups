@extends('layouts.librenmsv1')

@section('content')
    @component($plugin->name . '::layouts.panel', ['plugin' => $plugin])
        <h3>Backup Settings <small>{{ $device->hostname }}</small></h3>
        @includeIf($plugin->name . '::layouts.flash-messages')
        @if ($errors->any())
            <ul class="text-danger" role="alert">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @endif
        @if ($unreadable)
            <p class="alert alert-warning">The saved backup settings could not be read. Re-enter the settings to update them.</p>
        @endif

        @unless ($web600 || $webProfile)
            <p>
                @include('device-backups::partials.ssh-state')
                @if ($check)
                    <span class="text-muted">{{ \DRP\DeviceBackups\Helper::localTime($check['checked_at']) }}</span>
                @endif
            </p>
        @endunless

        <form id="backup-device-ssh" method="POST" action="{{ route('device-backups.backups.ssh.update', ['device' => $device->getKey()]) }}">
            @csrf

            <div class="form-group">
                <label for="ssh-profile">Backup Profile</label>
                <select id="ssh-profile" name="profile" class="form-control" required>
                    <option value="">Select a profile</option>
                    <option value="sensaphone-web600" @selected(old('profile', $profile) === 'sensaphone-web600')>Sensaphone WEB600 (Modbus TCP)</option>
                    <optgroup label="Web exports">
                        <option value="pmp450" @selected(old('profile', $profile) === 'pmp450')>Cambium PMP 450</option>
                        <option value="swos" @selected(old('profile', $profile) === 'swos')>MikroTik SwOS</option>
                    </optgroup>
                    @foreach (['Switches and firewalls' => $switches, 'Routers and radios' => $fileProfiles, 'SSH exports' => $exportProfiles, 'Servers' => $servers] as $group => $profiles)
                        <optgroup label="{{ $group }}">
                            @foreach ($profiles as $option)
                                <option value="{{ $option }}" data-path-groups="{{ implode(' ', $profileGroups[$option] ?? []) }}"
                                    @selected(old('profile', $profile) === $option)>{{ match ($option) {
                                        'server' => 'Linux server (choose paths)',
                                        'routeros' => 'MikroTik RouterOS',
                                        'netonix' => 'Netonix WISP Switch',
                                        'pfsense' => 'pfSense',
                                        'opnsense' => 'OPNsense',
                                        'ltu' => 'Ubiquiti LTU',
                                        'airfiber60' => 'Ubiquiti airFiber 60',
                                        'epmp' => 'Cambium ePMP',
                                        'cnwave' => 'Cambium cnWave (node only)',
                                        'unifi' => 'UniFi Network (Linux autobackup)',
                                        default => $option,
                                    } }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
            </div>

            <p id="profile-compatibility" class="help-block" hidden></p>
            <fieldset id="server-backup-paths" class="form-group" aria-describedby="server-backup-path-help">
                <legend>Server Backup Paths</legend>
                <p id="server-backup-path-help" class="help-block">
                    Enter one absolute path per line. Paths can be files or folders on this server. For Linux server,
                    fill in each backup you want to include. For a DNS or DHCP profile, leave its list blank to use
                    the profile defaults. Custom lists replace those defaults.
                </p>
                @foreach ($pathGroups as $group)
                    <div class="form-group" data-backup-group="{{ $group }}">
                        <label for="ssh-{{ $group }}-paths">{{ $group === 'server' ? 'Server' : strtoupper($group) }} backup paths</label>
                        <textarea id="ssh-{{ $group }}-paths" name="{{ $group }}_paths" class="form-control" rows="3" maxlength="{{ $maxPathListLength }}">{{ old($group . '_paths', implode("\n", $serverPaths[$group] ?? [])) }}</textarea>
                    </div>
                @endforeach
            </fieldset>

            <fieldset id="web600-backup-settings" @if (old('profile', $profile) !== 'sensaphone-web600') hidden disabled @endif>
                <div class="form-group">
                    <label for="web600-port">Modbus TCP Port</label>
                    <input type="number" id="web600-port" name="modbus_port" class="form-control" min="1" max="65535"
                        value="{{ old('modbus_port', $modbusPort) }}" required>
                </div>
                <div class="form-group">
                    <label for="web600-byte-order">Modbus Byte Order</label>
                    <select id="web600-byte-order" name="byte_order" class="form-control">
                        <option value="modbus" @selected(old('byte_order', $byteOrder) === 'modbus')>Modbus default</option>
                        <option value="network" @selected(old('byte_order', $byteOrder) === 'network')>Network byte order</option>
                        <option value="little" @selected(old('byte_order', $byteOrder) === 'little')>Little-endian</option>
                    </select>
                    <p class="help-block">Match the Bit Representation setting on the WEB600. The backup reads configuration over Modbus TCP.</p>
                </div>
            </fieldset>

            @php($selectedProfile = old('profile', $profile))
            <fieldset id="web-export-fields" @unless (in_array($selectedProfile, ['swos', 'pmp450'], true)) hidden disabled @endunless>
                <legend>Direct web export</legend>
                <div class="form-group" id="pmp-path">
                    <label for="export-path">Configuration download path</label>
                    <input class="form-control" id="export-path" name="export_path" value="{{ old('export_path', $exportPath) }}" placeholder="/example.cfg">
                    <p class="help-block">Copy the path ending in .cfg from Configuration → Unit Settings on this radio. Omit the host. Browser session logins are unsupported.</p>
                </div>
                <div class="form-group">
                    <label for="web-user">Web username</label>
                    <input class="form-control" id="web-user" name="web_user" value="{{ old('web_user', $webUser) }}" required>
                </div>
                <div class="form-group">
                    <label for="web-password">Web password</label>
                    <input class="form-control" type="password" id="web-password" name="web_password" autocomplete="new-password">
                    <p class="help-block">Enter the password when enrolling or changing any web export setting.</p>
                </div>
                <div class="form-group">
                    <label for="web-port">Web port</label>
                    <input class="form-control" type="number" id="web-port" name="web_port" min="1" max="65535" value="{{ old('web_port', $webPort) }}" required>
                    <div class="checkbox"><label><input type="checkbox" id="http-digest" name="http_digest" value="1" @checked(old('http_digest', $httpDigest))> Use unencrypted HTTP with Digest authentication</label></div>
                    <p class="help-block">HTTPS requires a trusted certificate. HTTP exposes the configuration in transit. Use it only on an isolated management network.</p>
                </div>
            </fieldset>
            <fieldset id="backup-ssh-fields" @if (in_array($selectedProfile, ['sensaphone-web600', 'swos', 'pmp450'], true)) hidden disabled @endif>
                <div class="form-group">
                    <label for="ssh-user">SSH Username</label>
                    <input id="ssh-user" name="ssh_user" class="form-control" value="{{ old('ssh_user', $user) }}" required>
                </div>

                <div class="form-group">
                    <label for="ssh-password">SSH Password</label>
                    <input type="password" id="ssh-password" name="ssh_password" class="form-control" autocomplete="new-password"
                        @if ($hasPassword) placeholder="Leave blank to keep the current password" @else required @endif>
                </div>

                <div class="form-group">
                    <label for="ssh-port">SSH Port</label>
                    <input type="number" id="ssh-port" name="ssh_port" class="form-control" min="1" max="65535"
                        value="{{ old('ssh_port', $port) }}" required>
                </div>

                <div class="form-group">
                    <label for="ssh-fingerprint">Verified Host Key Fingerprint</label>
                    <div class="input-group">
                        <input id="ssh-fingerprint" name="fingerprint" class="form-control" placeholder="SHA256:…"
                            value="{{ old('fingerprint', $fingerprint) }}" required>
                        <span class="input-group-btn">
                            <button type="button" class="btn btn-default" id="read-device-host-key"
                                data-url="{{ route('device-backups.backups.ssh.fingerprint', ['device' => $device->getKey()]) }}">Read Host
                                Key</button>
                        </span>
                    </div>
                    <p id="device-host-key-result" class="help-block" role="status" hidden></p>
                    <button type="button" class="btn btn-default" id="retry-device-host-key" hidden>Retry SSH Connection</button>
                </div>

                <fieldset class="form-group">
                    <legend>Switch CLI Settings</legend>
                    <label for="ssh-prompt">CLI Hostname</label>
                    <input class="form-control" id="ssh-prompt" name="prompt_name" value="{{ old('prompt_name', $promptName) }}">
                    <span class="help-block">EdgeSwitch detects the CLI hostname automatically.</span>

                    <label for="ssh-enable">Enable Password</label>
                    <input type="password" class="form-control" id="ssh-enable" name="enable_password" autocomplete="new-password"
                        @if ($hasEnablePassword) placeholder="Leave blank to keep the current password" @endif>
                    @if ($hasEnablePassword)
                        <div class="checkbox">
                            <label><input type="checkbox" name="clear_enable" value="1" @checked(old('clear_enable'))> Clear the saved
                                enable password</label>
                        </div>
                    @endif
                </fieldset>
            </fieldset>

            <div class="backup-actions">
                <button class="btn btn-primary" type="submit">Save Backup Settings</button>
                <a class="btn btn-default" href="{{ route('device-backups.backups.ssh.index') }}">Back to SSH Status</a>
            </div>
        </form>

        @if ($enrolled)
            <hr>
            <div class="backup-actions">
                <form method="POST"
                    action="{{ route('device-backups.backups.ssh.check', ['device' => $device->getKey()]) }}">
                    @csrf
                    <button type="submit" class="btn btn-default">{{ $web600 ? 'Test Modbus Connection' : ($webProfile ? 'Test Saved Web Export' : 'Test Saved SSH Settings') }}</button>
                </form>
                <form method="POST"
                    action="{{ route('device-backups.backups.ssh.remove', ['device' => $device->getKey()]) }}"
                    onsubmit="return confirm('Remove the saved settings and stop backing up this device?')">
                    @csrf
                    @method('DELETE')
                    <button type="submit" class="btn btn-default">Remove Enrollment</button>
                </form>
            </div>
        @endif
    @endcomponent
@endsection

@push('scripts')
    <script>
        const backupProfile = document.getElementById('ssh-profile');
        const serverBackupPaths = document.getElementById('server-backup-paths');
        const web600Settings = document.getElementById('web600-backup-settings');
        const sshFields = document.getElementById('backup-ssh-fields');
        const updateBackupPaths = () => {
            const help = document.getElementById('profile-compatibility');
            help.textContent = ({
                epmp: 'Requires an SSH shell with config show json and a device_props object.',
                cnwave: 'Captures the node configuration only. Controller topology and network overrides are separate.',
                unifi: 'Select the Linux controller host with automatic .unf backups in /var/lib/unifi/backup/autobackup.',
                airfiber60: 'Requires SSH command access to /tmp/system.cfg.',
                ltu: 'Requires SSH command access to /tmp/system.cfg.',
                opnsense: 'Requires an SSH account that can read /conf/config.xml.',
                swos: 'Downloads /backup.swb from this switch.',
            })[backupProfile.value] || '';
            help.hidden = !help.textContent;
            const modbus = backupProfile.value === 'sensaphone-web600';
            web600Settings.hidden = web600Settings.disabled = !modbus;
            const web = ['swos', 'pmp450'].includes(backupProfile.value);
            const webFields = document.getElementById('web-export-fields');
            webFields.hidden = webFields.disabled = !web;
            document.getElementById('pmp-path').hidden = backupProfile.value !== 'pmp450';
            document.getElementById('export-path').required = backupProfile.value === 'pmp450';
            sshFields.hidden = sshFields.disabled = modbus || web;
            const groups = backupProfile.selectedOptions[0]?.dataset.pathGroups?.split(' ').filter(Boolean) ?? [];
            serverBackupPaths.hidden = groups.length === 0;
            serverBackupPaths.querySelectorAll('[data-backup-group]').forEach((row) => {
                const visible = groups.includes(row.dataset.backupGroup);
                row.hidden = !visible;
                row.querySelector('textarea').disabled = !visible;
            });
        };
        backupProfile.addEventListener('change', updateBackupPaths);
        updateBackupPaths();

        document.getElementById('http-digest').addEventListener('change', event => {
            const port = document.getElementById('web-port');
            if (['80', '443'].includes(port.value)) port.value = event.target.checked ? '80' : '443';
        });

        const readHostKey = document.getElementById('read-device-host-key');
        const retryHostKey = document.getElementById('retry-device-host-key');
        const requestHostKey = async (diagnose) => {
            const form = readHostKey.form;
            const port = form.elements.ssh_port;
            if (!port.reportValidity()) {
                return;
            }

            const result = document.getElementById('device-host-key-result');
            result.hidden = false;
            result.textContent = diagnose ? 'Retrying the SSH connection…' : 'Reading the device host key…';
            const timeout = new AbortController();
            const timer = setTimeout(() => timeout.abort(), diagnose ? 22000 : 12000);
            readHostKey.disabled = retryHostKey.disabled = true;
            try {
                const response = await fetch(readHostKey.dataset.url, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json'
                    },
                    signal: timeout.signal,
                    body: new URLSearchParams({
                        _token: form.elements._token.value,
                        port: port.value,
                        diagnose: diagnose ? '1' : '0'
                    }),
                });
                const data = await response.json();
                result.textContent = response.ok ?
                    `The device presented ${data.fingerprint}. Verify it with the device console or administrator before entering it above.` :
                    (data.message ?? 'Could not read the device host key.');
                retryHostKey.hidden = response.ok;
            } catch {
                result.textContent = timeout.signal.aborted
                    ? 'The host key request timed out.'
                    : 'Could not complete the host key request.';
                retryHostKey.hidden = false;
            } finally {
                clearTimeout(timer);
                readHostKey.disabled = retryHostKey.disabled = false;
            }
        };
        readHostKey?.addEventListener('click', () => requestHostKey(false));
        retryHostKey?.addEventListener('click', () => requestHostKey(true));
    </script>
@endpush
