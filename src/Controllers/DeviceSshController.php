<?php

namespace DRP\DeviceBackups\Controllers;

use Throwable;
use App\Models\Device;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

use phpseclib4\Exception\BaseException as SshException;
use phpseclib4\Net\SSH2;

use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\BackupDebugLog;
use DRP\DeviceBackups\Backup\DeviceSshStatus;
use DRP\DeviceBackups\Backup\ServerPaths;
use DRP\DeviceBackups\Backup\SshConnection;
use DRP\DeviceBackups\Backup\SshFailure;
use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Backup\Web600Collector;
use DRP\DeviceBackups\Backup\WebExport;
use DRP\DeviceBackups\Middleware\RequireBackupDatabase;
use DRP\DeviceBackups\PluginData;
use DRP\DeviceBackups\TraitValidateAdmin;

/**
 * LibreNMS Device Backups SSH Controller.
 *
 * @package     librenms-device-backups
 * @author      Daryl Peterson <daryl.peterson@gmail.com>
 * @copyright   Copyright (c) 2026, Daryl Peterson
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class DeviceSshController extends Controller {
    use TraitValidateAdmin;

    /**
     * The plugin data instance.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    private PluginData $plugin;

    /**
     * DeviceSshController constructor.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function __construct() {
        $this->middleware(RequireBackupDatabase::class);
        $this->plugin = PluginData::getInstance();
    }

    /**
     * Show the SSH status for devices.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function index(Request $request): View {
        $this->authorizePlugin();
        $search = $this->search($request->query('search'));
        $devices = Target::inventory($search)->with([
            'attribs' => fn($query) => $query->whereIn('attrib_type', [Target::ATTRIBUTE, DeviceSshStatus::ATTRIBUTE]),
        ])->simplePaginate(25)->withQueryString();

        return view(
            'device-backups::ssh-status',
            [
                'plugin' => $this->plugin,
                'devices' => $devices,
                'search' => $search
            ]
        );
    }

    /**
     * Show the form for editing the SSH settings for a device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function edit(Device $device): View {
        $this->authorizePlugin($device);
        $enrolled = Target::revision($device) !== null;
        $settings = $this->saved($device);
        $web600 = ($settings['profile'] ?? Target::profile($device)) === Web600Collector::PROFILE;

        return view('device-backups::ssh-settings', [
            'plugin' => $this->plugin,
            'device' => $device,
            'enrolled' => $enrolled,
            'unreadable' => $enrolled && $settings === [],
            'profile' => $settings['profile'] ?? Target::profile($device),
            'webProfile' => isset(WebExport::MEMBERS[$settings['profile'] ?? Target::profile($device) ?? '']),
            'webUser' => $settings['web_user'] ?? '',
            'webPort' => isset($settings['web_user']) ? $settings['port'] : 443,
            'exportPath' => $settings['export_path'] ?? '',
            'httpDigest' => $settings['http_digest'] ?? false,
            'user' => $settings['user'] ?? '',
            'port' => ($web600 || isset($settings['web_user'])) ? 22 : ($settings['port'] ?? 22),
            'web600' => $web600,
            'modbusPort' => $web600 ? ($settings['port'] ?? Web600Collector::DEFAULT_PORT) : Web600Collector::DEFAULT_PORT,
            'byteOrder' => $settings['byte_order'] ?? 'modbus',
            'fingerprint' => $settings['fingerprint'] ?? '',
            'promptName' => Target::promptName($device, $settings),
            'hasPassword' => isset($settings['password']) && $settings['password'] !== '',
            'hasEnablePassword' => !empty($settings['enable']),
            'switches' => Target::SWITCHES,
            'fileProfiles' => array_keys(Target::CONFIG_FILES),
            'exportProfiles' => array_keys(Target::CONFIG_EXPORTS),
            'servers' => Target::SERVERS,
            'pathGroups' => ServerPaths::GROUPS,
            'maxPathListLength' => ServerPaths::MAX_LIST_BYTES,
            'profileGroups' => array_combine(Target::SERVERS, array_map(
                static fn(string $profile): array => array_keys(ServerPaths::groups($profile)),
                Target::SERVERS,
            )),
            'serverPaths' => $settings['server_paths'] ?? [],
            'check' => DeviceSshStatus::get($device),
        ]);
    }

    /**
     * Update the SSH settings for a device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function update(Request $request, Device $device): RedirectResponse {
        $this->authorizePlugin($device);
        $saved = $this->saved($device);
        $redirect = $this->editRedirect($device);
        $fields = ['profile', 'ssh_user', 'ssh_port', 'fingerprint', 'prompt_name', 'clear_enable'];

        $profile = $request->input('profile');
        if (is_string($profile) && isset(WebExport::MEMBERS[$profile])) {
            $input = $request->only('web_user', 'web_port', 'export_path', 'http_digest');
            $settings = [
                'profile' => $profile, 'port' => $request->input('web_port'),
                'web_user' => $request->input('web_user'), 'http_digest' => $request->boolean('http_digest'),
                'export_path' => $profile === 'pmp450' ? $request->input('export_path') : '/backup.swb',
            ];
            // Require new credentials if the endpoint or transport changes.
            $reuse = isset($saved['web_password']) && $settings === array_intersect_key($saved, $settings);
            $settings['web_password'] = $request->filled('web_password') ? $request->input('web_password')
                : ($reuse ? $saved['web_password'] : null);
            try {
                WebExport::validate($settings);
                $updated = Target::save($device, $settings);
            } catch (BackupFailure $e) {
                return $redirect->withErrors(['web_user' => $e->getMessage()])
                    ->withInput(['profile' => $profile] + array_filter($input, 'is_scalar'));
            } catch (QueryException) {
                $updated = false;
            }
            return $updated ? $redirect->with('success', 'Web export settings saved. Test the saved export before scheduling backups.')
                : $redirect->with('error', 'Could not save web export settings.');
        }
        if ($profile === Web600Collector::PROFILE) {
            $input = $request->only('modbus_port', 'byte_order');
            $validator = Validator::make($input, [
                'modbus_port' => ['required', 'integer', 'between:1,65535'],
                'byte_order' => ['required', Rule::in(Web600Collector::BYTE_ORDERS)],
            ]);
            if ($validator->fails()) {
                return $redirect->withErrors($validator)->withInput(['profile' => $profile] + array_filter($input, 'is_scalar'));
            }
            try {
                $updated = Target::save($device, [
                    'profile' => $profile,
                    'port' => (int) $input['modbus_port'],
                    'byte_order' => $input['byte_order'],
                ]);
            } catch (QueryException) {
                $updated = false;
            }

            return $updated
                ? $redirect->with('success', 'WEB600 backup settings saved.')
                : $redirect->with('error', 'Could not save the WEB600 backup settings.');
        }
        $switch = in_array($profile, Target::SWITCHES, true);
        $needsCliHostname = is_string($profile) && Target::needsCliHostname($profile);
        $groups = is_string($profile) ? ServerPaths::groups($profile) : [];
        $rules = [
            'profile' => ['required', Rule::in(Target::profiles())],
            'ssh_user' => ['required', 'string', 'max:255'],
            'ssh_port' => ['required', 'integer', 'between:1,65535'],
            'fingerprint' => ['required', 'string', 'regex:/\\ASHA256:[a-zA-Z0-9+\\/]{43}\\z/'],
            'ssh_password' => [isset($saved['password']) && $saved['password'] !== '' ? 'nullable' : 'required', 'string'],
            'prompt_name' => [Rule::excludeIf(!$needsCliHostname), 'required', 'string', 'max:128', 'regex:/\\A[a-zA-Z0-9_.-]+\\z/'],
            'enable_password' => ['nullable', 'string', 'not_regex:/[\\r\\n]/'],
            'clear_enable' => ['nullable', 'boolean'],
        ];
        foreach (array_keys($groups) as $group) {
            $field = $group . '_paths';
            $fields[] = $field;
            $rules[$field] = ['nullable', 'string', 'max:' . ServerPaths::MAX_LIST_BYTES];
        }
        $safeInput = array_filter($request->only($fields), static fn($value): bool => is_scalar($value) || $value === null);
        $validator = Validator::make($request->all(), $rules, [], ['fingerprint' => 'host key fingerprint']);

        if ($validator->fails()) {
            return $redirect->withErrors($validator)->withInput($safeInput);
        }

        $data = $validator->validated();
        $serverPaths = [];
        foreach (array_keys($groups) as $group) {
            $field = $group . '_paths';
            try {
                $paths = array_key_exists($field, $data)
                    ? ServerPaths::parse($data[$field] ?? '')
                    : ($profile === ($saved['profile'] ?? null) ? ($saved['server_paths'][$group] ?? []) : []);
            } catch (BackupFailure $e) {
                return $redirect->withErrors([$field => $e->getMessage()])->withInput($safeInput);
            }
            if ($paths !== []) {
                $serverPaths[$group] = $paths;
            }
        }
        if ($profile === 'server' && $serverPaths === []) {
            return $redirect->withErrors(['server_paths' => 'Enter at least one server, DNS, or DHCP backup path.'])->withInput($safeInput);
        }
        try {
            $updated = Target::save($device, [
                'profile' => $data['profile'],
                'user' => $data['ssh_user'],
                'port' => (int) $data['ssh_port'],
                'fingerprint' => $data['fingerprint'],
                'password' => $data['ssh_password'] ?? $saved['password'],
                'prompt_name' => $data['prompt_name'] ?? '',
                'enable' => $switch && !$request->boolean('clear_enable')
                    ? ($data['enable_password'] ?? $saved['enable'] ?? null)
                    : null,
                'server_paths' => $serverPaths,
            ]);
        } catch (QueryException) {
            $updated = false;
        }

        return $updated
            ? $redirect->with('success', 'Device SSH settings saved.')
            : $redirect->withInput($safeInput)->with('error', 'Could not save the device SSH settings.');
    }

    /**
     * Check the SSH connection for a device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function check(Request $request, Device $device): RedirectResponse {
        $this->authorizePlugin($device);
        $redirect = $request->input('from') === 'status'
            ? redirect()->route('device-backups.backups.ssh.index', array_filter([
                'search' => $this->search($request->input('search')),
                'page' => max(1, (int) filter_var($request->input('page'), FILTER_VALIDATE_INT)),
            ], static fn($value) => $value !== '' && $value !== 1))
            : $this->editRedirect($device);

        $settings = $this->saved($device);
        if ($settings === []) {
            return $redirect->with('error', 'Save valid backup settings before testing.');
        }

        if (isset(WebExport::MEMBERS[$settings['profile'] ?? ''])) {
            try {
                WebExport::capture($device->hostname, $settings);
                return $redirect->with('success', 'Web export downloaded and validated.');
            } catch (BackupFailure $e) {
                return $redirect->with('error', $e->getMessage());
            }
        }
        if (($settings['profile'] ?? null) === Web600Collector::PROFILE) {
            try {
                Web600Collector::run($device, $settings);
                return $redirect->with('success', 'WEB600 Modbus configuration read succeeded.');
            } catch (BackupFailure $e) {
                return $redirect->with('error', $e->getMessage());
            }
        }

        try {
            DeviceSshStatus::connect($device, $settings, 5);

            return $redirect->with('success', "SSH login succeeded for {$device->hostname}.");
        } catch (SshFailure $e) {
            return $redirect->with('error', "{$device->hostname}: {$e->getMessage()}");
        }
    }

    /**
     * Get the SSH host key fingerprint for a device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function fingerprint(Request $request, Device $device): JsonResponse {
        $this->authorizePlugin($device);
        $validator = Validator::make($request->only('port', 'diagnose'), [
            'port' => ['required', 'integer', 'between:1,65535'],
            'diagnose' => ['sometimes', 'boolean'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }
        $port = (int) $validator->validated()['port'];
        $diagnose = $request->boolean('diagnose');
        $debug = ($this->plugin->settings[BackupDebugLog::SETTINGS_KEY] ?? false)
            ? new BackupDebugLog(null, (int) $device->getKey(), $diagnose ? 'ssh_host_key_retry' : 'ssh_host_key_read', $port)
            : null;

        try {
            $debug?->step('connect and negotiate SSH host key');
            $ssh = new SSH2(SshConnection::host($device->hostname), $port, $diagnose ? 15 : 5);
            $fingerprint = SshConnection::fingerprint($ssh);
            $debug?->step('host key received');
            $debug?->write(null, 'success');

            return response()->json(['fingerprint' => $fingerprint]);
        } catch (BackupFailure | SshException $error) {
            $reason = SshConnection::hostKeyFailureMessage($error);
            $debug?->step('host key unavailable', $reason);
            $debug?->write(null, 'failed');

            return response()->json(['message' => $diagnose
                ? $reason
                : 'Could not read the host key. Check the device address and SSH port.',
            ], 422);
        }
    }

    /**
     * Remove the SSH settings for a device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    public function remove(Device $device): RedirectResponse {
        $this->authorizePlugin($device);
        try {
            $removed = Target::remove($device);
        } catch (QueryException) {
            $removed = false;
        }

        return $this->editRedirect($device)->with(
            $removed ? 'success' : 'error',
            $removed ? 'Device removed from scheduled backups.' : 'Could not remove the device SSH settings.',
        );
    }

    /**
     * Authorize the plugin and optionally the device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    private function authorizePlugin(?Device $device = null): void {
        $this->validateAdmin();
        abort_unless(PluginData::getPluginModel()?->plugin_active, 404);
        if ($device !== null) {
            Gate::authorize('view', $device);
        }
    }

    /**
     * Get the redirect response for editing a device's SSH settings.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    private function editRedirect(Device $device): RedirectResponse {
        return redirect()->route('device-backups.backups.ssh.edit', ['device' => $device->getKey()]);
    }

    /**
     * Get the saved SSH settings for a device.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    private function saved(Device $device): array {
        if (Target::revision($device) === null) {
            return [];
        }

        try {
            return Target::get($device);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Sanitize a search value for SSH settings.
     *
     * @version 0.0.1
     * @since 0.0.1
     */
    private function search(mixed $value): string {
        return is_string($value) ? mb_substr(trim($value), 0, 128) : '';
    }
}
