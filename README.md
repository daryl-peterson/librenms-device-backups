# Device Backups

Device Backups is a LibreNMS plugin for backing up network device configurations and selected server files. It uses the LibreNMS inventory and stores verified AES-256 ZIP archives in a separate backup database. LibreNMS admins can enroll devices, test connections, queue backups, set a schedule, and download archives from the web interface.

[Project site](https://daryl-peterson.github.io/librenms-device-backups/) · [Setup and usage guide](https://daryl-peterson.github.io/librenms-device-backups/guide.html)

**New in v0.2.29** · [Check coverage and retry failed backups](#backup-coverage-and-retries), filter devices by status, and review changes on mobile. [Eight new backup profiles](#supported-profiles) cover Cambium, Ubiquiti, MikroTik SwOS and OPNsense.

## License & Support

This project is open-source under the [MIT License](LICENSE). If this plugin helps simplify your LibreNMS device backups, consider supporting future development via [GitHub Sponsors](https://github.com/sponsors/daryl-peterson).

[![Buy Me A Coffee](https://shields.io)](https://buymeacoffee.com/daryl.peterson)

## Installing
Use PHP 8.4 or later with ZIP and AES-256 support, Phar, and zlib. Run these commands from the LibreNMS installation directory as the LibreNMS service user. Both examples track the development branch.

### Install from Packagist

```bash
./lnms plugin:add daryl-peterson/librenms-device-backups dev-main
./lnms plugin:enable device-backups
```

### Install from a local checkout

For a local checkout, register it as a Composer path repository and install the plugin. Replace the checkout path with your own.

```bash
cd /opt/librenms
./scripts/composer_wrapper.php config --global repositories.librenms-device-backups \
  '{"type":"path","url":"/absolute/path/to/librenms-device-backups","options":{"symlink":true}}'
./lnms plugin:add daryl-peterson/librenms-device-backups dev-main
./lnms plugin:enable device-backups
```

During installation, Laravel's package discovery clears a route cache that is missing the **Device Backups** required routes. If you pull route changes into a symlinked checkout, run `./lnms route:clear` and reload LibreNMS.

## Plugin updates

The LibreNMS scheduler checks Packagist daily at 04:17 for stable releases. Administrators can also open **Device Backups → Settings → Plugin updates** and click **Check for updates**. Checks never install software automatically.

1. Review the release notes and choose a maintenance window. On a standard Composer installation, confirm the version and click **Update to v…**. This pins the package to that exact release, replacing any existing version constraint or `dev-main`.
2. The scheduler waits for the backup lock, verifies that the approved version is still the latest stable release, then runs `lnms plugin:add` as the scheduler account. Requests expire after 30 minutes.
3. Reload **Settings** to check the result and run any pending migrations before resuming backups. If the update fails, verify the installed version, scheduler operation, Packagist connectivity and Composer write permissions before retrying.

Linked checkouts and Git working trees support checks only. Update them from their source. For older versions without these controls, install a release containing the updater using the installation instructions above first.

## Configure the backup database and archive password

**Upgrading to v0.2.29?** No new database migration is required if you completed the v0.2.28 migrations. For older installations, open **Device Backups → Settings** and click **Run Migrations** before resuming backups. The new [PMP 450 and SwOS web exports](#direct-web-exports) require PHP cURL.

1. Open **Device Backups → Settings** and enter the credentials for the separate MySQL or MariaDB database. Click **Test and Save Settings**. The plugin saves the credentials after it verifies the connection.
2. Click **Run Migrations** to apply the pending Device Backups migrations to the saved database. The database user needs permission to create and alter the plugin tables and indexes. This completes database setup and enables backup functions.
3. Set the **ZIP Archive Password** in **Device Backups → Settings**, or set `DEVICE_BACKUPS_ARCHIVE_PASSWORD` in LibreNMS's environment. Click **Save ZIP Password** to save the password. Save the field blank to use the environment value. Keep passwords with your recovery credentials. Existing ZIPs still need the password used to create them.
4. Optionally enter a recipient under **Device Backups → Settings → Backup Report Email** and click **Test and Save Settings**. LibreNMS sends one email after each scheduled backup run. It identifies the run, shows the completed and failed counts, and lists each failed device with its error. Manual backup results are available in **Status**.

Click **Send Test Email** to check delivery to the address currently in the field before saving it.

After changing the database connection, click **Test and Save Settings**, then **Run Migrations**. If an update adds a migration, run it from Settings before resuming backups.

## Off-site SFTP backups

1. Open **Device Backups → Settings → Off-site SFTP Backups**. Enter the host, port, username, password, and an existing absolute remote directory path.
2. Enter the server's trusted **SHA256 host key fingerprint** from your SFTP administrator. Click **Test Connection** to verify the identity, login, and directory permissions.
3. Select **Enable off-site uploads** and click **Save SFTP Settings**. The SFTP password is stored encrypted. Leave the password field blank on later edits to reuse it for the same host, port, username, and fingerprint.

The queue sends newly saved ZIPs, including manual uploads, to the configured destination. Each ZIP is the same AES-256 encrypted archive stored locally and still requires the ZIP password used when it was created. The SFTP password is only for connecting to the server. Existing archives are outside the queue, and **No change** attempts produce no new ZIP to send.

Failed transfers retry automatically from the saved ZIP, starting after one minute and backing off up to 64 minutes. **Settings** shows queued transfers, retries, and the last successful upload. Pending uploads keep their local archive through automatic retention. Turning off uploads pauses pending transfers and stops new archives from entering the queue. When re-enabled, pending transfers use the currently saved destination.

Deleting a local archive cancels its pending upload. Remote copies are retained independently of the plugin's local retention settings.

## Enroll a device and check SSH

Open **Device Backups → SSH Status**, find the device, and click **Configure Backup** or **Edit Backup Settings**. The device overview also links to **SSH Settings**.

For PMP 450 and SwOS, follow [Direct web exports](#direct-web-exports). For SSH profiles, use these steps.

1. Choose a backup profile and enter the username, password, and port for the device's existing SSH account.
2. Enter the verified SHA256 host key fingerprint. **Read Host Key** shows the fingerprint the device presents. Compare it with the device console or another trusted source before saving it.
3. For switch profiles that require a CLI hostname, enter the name shown in the device prompt. Supply an enable password if the SSH account needs it to read the configuration. EdgeSwitch detects its CLI prompt automatically.
4. Click **Save Backup Settings**, then **Test Saved SSH Settings**. The SSH Status page shows the last result and check time for each device. Manual tests and backup runs both update it.

The plugin encrypts the saved SSH credentials. When editing an enrolled device, leave the password field blank to keep the saved password. **Remove Enrollment** stops future backups and keeps the device's stored archives.

## Choose what to back up on a Linux server

In the device's **SSH Settings**, select **Linux server (choose paths)**. Under **Server Backup Paths**, fill in the **Server**, **DNS**, and **DHCP** lists you want backed up. Enter one absolute file or directory path per line. For example, one host might use `/etc/bind` and `/var/cache/bind` for DNS, while another uses `/etc/named.conf` and `/var/named`. For DHCP, include any configuration and lease files you need to restore. Include the target path when a selected file or folder is a symbolic link and you need its contents.

Each filled list creates its own tarball inside the device's encrypted ZIP. With a direct DNS, DHCP, or Kea profile, a blank list uses the profile defaults and a filled list replaces them. The existing combined profiles use both lists and now produce separate DNS and DHCP tarballs. Save the settings and use **Run Backup** to verify the selected paths are readable by the SSH account.

## Run and monitor backups

- **Run one device.** Click **Run Backup** on the device overview, in its backup history, or on **By Device**. The LibreNMS scheduler checks queued requests each minute, including when recurring backups are paused.
- **Run on a schedule.** Open **Device Backups → Schedule**, select the days, time, and time zone, enable scheduled backups, and click **Save Schedule**. The page shows the next run. The schedule applies to all enrolled, enabled devices.
- **Check results.** **Status** shows backup runs, success and failure counts, and report email status. Filter backup attempts by run, status, or profile, or search their details. **By Device** shows each device's latest collection and links to its history.
- **Keep distinct backups.** Set **Backups to Keep per Device** to 30 to retain up to 30 unprotected archives per device, or 0 for no limit. An identical capture shows **No change** in **Status** and keeps the latest downloadable archive. If a device returns to an older configuration, the new copy replaces the older matching archive unless that copy is protected. Protected archives and the known-good baseline are outside the limit. Attempt history is retained. After upgrading, run migrations in **Settings** to enable change detection for new captures. Archives created before fingerprinting was introduced age out under the same retention rules.

An existing `DEVICE_BACKUPS_SCHEDULED=true` setting supplies the Friday 6 p.m. America/Chicago schedule until you save a schedule in the web interface.

To troubleshoot a backup, open **Device Backups → Settings** and click **Enable Debug Logging**. Run a backup for the affected device, then use **Download Debug Log** on the same page. The log includes a device ID, run ID, outcome, and stage timings for each attempt. It excludes credentials, SSH transcripts, and configuration output. The log starts fresh when it reaches 256 KiB. **Disable Debug Logging** stops logging new runs and keeps the current log available for download.

For switch profiles that require a **CLI Hostname**, enter the hostname from the device prompt without the trailing `#` or `>`. Hostname matching ignores letter case.

### Status dashboard

Open **Device Backups → Status**. The first three cards summarize attempts in runs that finished in the past seven days, regardless of table filters or pagination. **Success rate** includes successful and unchanged attempts. A dash means there were no completed attempts. **Failed backups** and **Unchanged configs** show separate counts. **Last successful run** links to the most recent successful run, even if it was over a week ago.

- **Run** opens the attempts for that run. Hover over a manual run number to see the device ID. The selected run details link to its device history.
- **Backup details** opens when you click an expandable status badge in Backup Attempts or Backup History. For newly saved archives, **Archive reason** explains why a copy was kept, such as a confirmed configuration change, no previous retained archive, a manual upload or a failed integrity check on the previous copy.
- **Duration** shows elapsed time between Started and Finished. Unfinished runs show a dash.
- **Success**, **No change** and **Failed** counts link to the matching attempts. Choosing a nonzero count clears the search so you see every match for that run. Use **Clear Filters** to return to all attempts.
- **Report Email** uses an envelope and **Change Alert** uses a bell. Hover over either for the delivery status. Green means sent, yellow means unconfigured and gray means pending. Red means no message was sent or delivery failed. Check the tooltip to tell which. A manual run can skip the scheduled report, and a run with no changes can skip an alert.
- **Archive** in Backup Attempts has the same [integrity and download controls](#backup-history) as Backup History. Click the integrity icon to request a check without leaving Status. Hover over a completed check to see its result and local timestamp.

![Backup status summary and recent runs with delivery indicators](screenshots/backup-status.png)

*Select a run or a result count to see matching backup attempts.*

![Backup attempts with search and status controls](screenshots/backup-attempts.png)

*The Profile dropdown in v0.2.27 narrows this list to one recorded backup profile.*

![Backup schedule with days, time, time zone and next run](screenshots/backup-schedule.png)

*Choose when backups run for enrolled, enabled devices.*

### Backup coverage and retries

**Status** and **By Device** show coverage across all enabled LibreNMS devices. A device counts as covered when it is enrolled and its latest collection succeeded or returned **No change**. Disabled devices are excluded from the percentage. Uploads and Web600 programming snapshots do not affect coverage. A covered device can still be overdue if its last collection is too old.

- **Needs attention** links to devices whose latest collection failed, overdue devices and details of possible queue stalls. A device can appear in both lists.
- On **By Device**, combine a hostname or device ID with a status filter and click **Search**. **Never collected** shows enabled, enrolled devices without a collection attempt.
- Click **Retry** beside a failed attempt in Status or Backup History. To retry a whole run, open its failed count and click **Retry all failed devices**. This includes failures outside the current search and all pages, even if a later run succeeded.
- Each eligible device gets a new manual run using its current settings. The original run stays unchanged. Pending, disabled, inaccessible and unenrolled devices are skipped. Refresh Status to follow the new runs.

### Overdue backups and queue warnings

Open **Schedule → Dashboard warnings** to adjust the backup grace period (60 minutes by default) and queue warning threshold (15 minutes by default).

- **Status** links to the **By Device → Overdue** list. An enabled, enrolled device is overdue if it has no successful or unchanged collection since the most recent scheduled start whose grace period has passed. This uses the schedule’s days and time zone. A successful on-demand collection counts. A file upload does not. Newly enrolled devices without a capture appear until their first successful collection. Pausing scheduled backups hides overdue warnings.
- **Status** shows the count and oldest due time for delayed backup requests, integrity checks and enabled off-site SFTP transfers. **Storage** also shows delayed integrity checks. Queue warnings remain active when scheduled backups are paused. SFTP retry delays only count after the next retry is due.
- A warning means work has waited past the threshold. Large batches can still be progressing. If the counts stop falling, check the LibreNMS scheduler. These warnings appear in the dashboard and do not send email.

### Auto-refresh

Use **Auto-refresh** in the panel header to choose **5, 10, 15, 30 or 60 seconds**, or **Off**. The default is **15 seconds**. Your browser remembers the selection across Status, By Device, Backup History, Storage and the device overview widget.

The countdown shows when the next refresh is due. **Last refreshed** shows the browser’s local time after a successful panel refresh, even if the counts stay the same. The controls appear only when this view shows pending work, even if auto-refresh is set to **Off**. A failed refresh retries automatically. On Storage, **Last integrity check** changes only when an archive check finishes.

The backup panel refreshes while it shows queued or running backups or pending integrity checks. It stops when the work finishes. Filters and pagination stay in place. Refresh pauses in hidden tabs and while you edit fields, select archives, prepare an upload or open an archive editor. Finish or undo edits, clear selections and close the editor to resume.

Changing this interval only affects the display. The LibreNMS scheduler still processes requests on its own schedule. If a request stays queued, check the scheduler with `./lnms schedule:list`.

## CLI commands

```bash
./lnms device-backups:update --check
./lnms device-backups:configure DEVICE_ID
./lnms device-backups:run DEVICE_ID --check
./lnms device-backups:run DEVICE_ID
./lnms device-backups:process-requests --check
./lnms device-backups:upload-offsite
./lnms device-backups:verify --device=DEVICE_ID
./lnms schedule:list
```

Use `--profile=PROFILE` with the configure command to select a server profile or override the detected device OS. For Linux servers, use `--profile=server` and repeat `--server-path`, `--dns-path`, or `--dhcp-path` for each path in the corresponding list. The service-specific profiles accept the path options for their services. Use `--disable` to remove enrollment. Omit the device ID from the run command to back up all enrolled, enabled devices.

If the scheduler reports that `device-backups:process-requests` exited with code 1, check **Device Backups → Status** for a failed backup attempt. Run `./lnms device-backups:process-requests --check` to verify the queue schema and database read access without starting a backup.

## Supported profiles

| Platform                                        | Profiles                                                    | Backup contents                                                                      |
| ----------------------------------------------- | ----------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| Dell, Cisco IOS/IOS XE, NX-OS, ASA, Nokia TiMOS | `dell`, `ios`, `nxos`, `asa`, `timos`                       | Running configuration as `running-config.txt`                                        |
| Ubiquiti EdgeSwitch                             | `edgeswitch`                                                | Running configuration as `running-config.txt`                                        |
| Ubiquiti EdgeRouter                             | `edgeos`                                                    | Saved startup configuration from `/config/config.boot`                               |
| Cambium ePMP | `epmp` | SSH running configuration in `epmp.json` |
| Cambium PMP 450 | `pmp450` | Direct web download of a Canopy JSON export as `pmp450.cfg` |
| Cambium cnWave 60 GHz | `cnwave` | SSH node snapshot in `node_config.json` on compatible Terragraph nodes |
| Ubiquiti LTU and airFiber 60 | `ltu`, `airfiber60` | SSH read of `/tmp/system.cfg` on compatible firmware |
| UniFi Network on Linux | `unifi` | Most recent existing controller autobackup as `network.unf` |
| MikroTik SwOS | `swos` | Direct web download of `backup.swb` |
| OPNsense | `opnsense` | SSH read of `/conf/config.xml` with XML validation |
| pfSense | `pfsense` | Native XML configuration from `/conf/config.xml` as `config.xml` |
| MikroTik routers and switches running RouterOS 6 or 7 | `routeros` | Text configuration export as `routeros.rsc` |
| Netonix WISP Switch | `netonix` | Native switch backup as `netonix.NCFG` |
| Sensaphone WEB600 | `sensaphone-web600` | Readable Modbus TCP configuration as `configuration.txt` |
| Ubiquiti airOS and classic airFiber             | `airos`, `airfiber`                                         | Configuration from `/tmp/system.cfg`                                                 |
| Linux server | `server` | Selected paths in `server.tar.gz`, `dns.tar.gz`, and/or `dhcp.tar.gz` |
| ISC DHCP, BIND DNS, and Kea                     | `dhcp`, `dns`, `dhcp-dns`, `dhcp-dns-old`, `dns-old`, `kea` | DNS configuration in `dns.tar.gz` and DHCP configuration and state in `dhcp.tar.gz`, as applicable |
| Restricted DHCP and Kea helpers                 | `dhcp-helper`, `kea-helper`                                 | Validated archive produced by the server helper                                      |

Direct server profiles require an SSH account that can read the selected files. The helper profiles call the existing `/usr/local/sbin/netmonitor-dhcp-backup` or `/usr/local/sbin/netmonitor-kea-backup` with noninteractive sudo.

For pfSense, select **pfSense** in the device's **Backup Settings** and use an SSH account that can read `/conf/config.xml`. The plugin uses its existing password-based SSH enrollment and verifies the XML before encrypting the archive. Extract `config.xml` from the ZIP to restore through **Diagnostics → Backup & Restore** on pfSense. If the firewall uses key-only SSH, download its XML from that page and store it using **Upload Backup** instead. [pfSense XML configuration](https://docs.netgate.com/pfsense/en/latest/config/xml-configuration-file.html) · [pfSense backup and restore](https://docs.netgate.com/pfsense/en/latest/backup/restore.html)

Netonix backups require an SSH account that can enter the switch's `cmdline` shell and run `config_backup`. Extract `netonix.NCFG` from the encrypted ZIP and select it in the switch's **Utilities → Restore** page. The native file can contain credentials. Older plugin captures that contain only `config.json` remain available in backup history. [Netonix native backup format](https://forum.netonix.com/viewtopic.php?f=17&t=1319)

For MikroTik RouterOS devices, enable SSH and use an account with SSH and configuration read access. The RouterOS profile uses a text export with RouterOS sensitive fields hidden. Keep separate copies of credentials, certificates, and other data the text export omits. SwOS has its own web backup workflow. [RouterOS export and import](https://manual.mikrotik.com/docs/getting-started/configuration-management/) · [SwOS backup](https://help.mikrotik.com/docs/spaces/SWOS/pages/139526193/GPEN21%20series%20Manual)

Classic airFiber support covers the `AF…#` SSH prompt. The LTU and airFiber 60 profiles require SSH command execution and a readable airOS-style configuration. Telnet and SMx exports remain unsupported. [EdgeRouter configuration files](https://help.uisp.com/hc/en-us/articles/22591188157079-EdgeRouter-Archiving-and-Managing-the-Configuration-Files) · [EdgeSwitch CLI reference](https://dl.ui.com/guides/edgemax/EdgeSwitch_CLI_Command_Reference_UG.pdf) · [airOS and airFiber collectors](https://github.com/ytti/oxidized/tree/master/lib/oxidized/model) · [UniFi backups](https://help.ui.com/hc/en-us/articles/360008976393-Backups-and-Migration-in-UniFi)

### Direct web exports

Choose **PMP 450** or **SwOS** in **Backup Settings**. These profiles require PHP cURL. Enter the radio or switch web credentials and port. HTTPS uses the LibreNMS server’s trusted certificates and Basic or Digest authentication. For HTTP-only devices, explicitly select HTTP Digest and use an isolated management network. The configuration crosses that network unencrypted. Redirects, browser login forms and session cookies are unsupported.

- **PMP 450** · Open **Configuration → Unit Settings** on the radio and copy the download link’s path, beginning with `/` and ending in `.cfg`. The plugin uses the inventory hostname. It expects JSON with `userParameters` and `configFileParameters`. If your firmware needs an interactive login or a dynamic URL, use **Upload Backup** in the device’s history for the exported file. [Cambium configuration guide](https://www.cambiumnetworks.com/wp-content/uploads/PMP-450-Series-Configuration-Guide-System-Release-22.0.pdf#page=312)
- **SwOS** · The plugin requests [the switch backup endpoint](https://forum.mikrotik.com/t/swos-auto-backup/124302) at `/backup.swb`. It expects a text export with SwOS `.b` sections.

Save and click **Test Saved Web Export**. This checks a download without saving an archive. Use **Run Backup** to save a copy. Re-enter the password when changing the endpoint or transport. The SSH Status columns only describe SSH checks.

### Radio and controller compatibility

- **ePMP** · The [ePMP CLI](https://www.cambiumnetworks.com/wp-content/uploads/2019/01/ePMP-CLI-User-Guide_pmp-0887_001v009.pdf#page=5) must support `config show json` in an interactive SSH shell. The plugin expects a nonempty `device_props` object.
- **cnWave** · Requires SSH command access to [the Terragraph node configuration](https://terragraph.com/docs/developer/Configuration_Management) at `/data/cfg/node_config.json` with `envParams`. This snapshot excludes controller topology and network-wide overrides.
- **UniFi Network** · Select the profile manually on the Linux controller host. Enable [Network autobackups](https://help.ui.com/hc/en-us/articles/360008976393-Backups-and-Migration-in-UniFi) first. The SSH account must be able to read `/var/lib/unifi/backup/autobackup/*.unf`. The newest file must be at least two minutes old, less than eight days old and at most 128 MiB. This copies an existing backup. It cannot trigger a new controller backup or back up individual adopted access points.

These new profiles have been tested with fixtures. Run a manual backup and verify a restore on a test device before relying on a specific firmware version. The JSON, SwOS and UniFi exports use content fingerprints without browser text comparisons.

## Weekly configuration reports

1. Open **Device Backups → Weekly Report**, choose **Week ending**, and click **Show Week**.
2. Check the summary counts. The table lists devices with changes or results that need review. Unchanged devices appear only in the totals.
3. Click a device name to see capture dates and IDs. When a text comparison is available, use the [comparison controls](#reading-a-comparison) to review changes. Select **Print Comparison** to print the device report.

The report compares the last successful capture in the seven-day window with the last one before it. If there is no earlier capture, it uses the first capture in that week. A single capture with no prior history shows **No earlier backup**. To compare against a known-good baseline instead, use [Backup History](#compare-backups).

Scheduled report emails include a seven-day summary and a link to the authenticated report. Configuration lines stay on the report page. Keep enough archives to review older weeks.

## Backup history

On **By Device**, hover over the clock beside **Latest collection** or click or tap it to reveal the last confirmed configuration change in your local time. The clock appears only after a text comparison detects a change. **Backup History** shows the same time above the actions, or a dash when no change has been confirmed.

This is when the plugin detected a change during collection. The device may have been edited earlier. Tracking starts after migration and works with email alerts disabled. First captures, manual uploads, integrity replacements, failed comparisons and **No change** attempts leave the time alone. Removing an archive does not erase the detection time from attempt history.

Open **Device Backups → By Device → Backup History**. In the **Archive** column, hover over a button for its action and archive ID.

| Button | Action |
| --- | --- |
| Gray magnifying glass | Queue the first integrity check. |
| Green check or red X | The last check passed or failed. Hover for the date, time and time zone. Click to check again. |
| Clock | A check is queued. The color reflects the previous result, if any. Auto-refresh updates the result after the scheduler runs. |
| Light blue download | Download the encrypted ZIP. |
| Blue gear | Open the full-width editor beneath that backup. Click again to close it. |

![Device history with upload, bulk actions and archive buttons](screenshots/backup-history.png)

*Select an archive for a bulk action or use the buttons on its row.*

### Compare backups

In **Backup History**, select **From** and **To** to compare any two retained text backups of the same profile, including older pages. The selector defaults to the known-good baseline when available and the newest other copy. Click **Compare selected** to see the changes from the first selection to the second. Binary programming files cannot be compared.

### Reading a comparison

On phones, each replacement stacks the removed line above the added line. Tap **Changes only** to hide unchanged context. Long commands wrap even in **Full unified diff**. A wrapped command keeps one line number.

Backup History and Weekly Report use the same side-by-side view. **From** appears on the left and **To** on the right. The counters show how many lines were added and removed. For example, replacing one command counts as one removal and one addition.

| From #272 · red − | To #351 · green + |
| --- | --- |
| `42  − logging buffered errors` | `42  + logging buffered warnings` |

- **Changes only** hides unchanged lines. Clear it to see nearby commands again.
- **Stack lines** puts the two versions one above the other for long commands. Narrow screens use this layout automatically.
- **Full unified diff** expands the complete text comparison. If the preview is truncated, the displayed counts cover only the first 3,001 diff lines.

Line numbers refer to the filtered configurations. Comparisons omit `ntp clock-period` commands and lines beginning with `# Built on` or `# Generated `. Nokia 7750 (TiMOS) comparisons and change detection also ignore `# Finished` timestamps. The original timestamp remains inside the ZIP. Switch backups use the same filters and normalize CRLF line endings before deciding whether to show **No change**. The plugin checks older fingerprints against the previous retained configuration when possible. If it cannot safely compare that archive, it keeps the fresh copy. Historical attempts retain their original status. Recognized secrets appear as `[redacted]`. Review the output before sharing or printing it.

![Backup Comparison showing the side-by-side controls](screenshots/backup-comparison.png)

*This screenshot predates the Nokia timestamp fix. The `# Finished` diff shown here is filtered out in v0.2.27.*

## Configuration change alerts

Set **Settings → Configuration Change Alert Email** and save to enable alerts independently of scheduled reports. Clear the address to disable them. Scheduled, command-line and on-demand collections send at most one alert per run. First captures, unchanged configurations and manual file uploads do not trigger alerts. Comparisons use the previous retained capture, even with a retention limit of one. Supported text profiles use the weekly report's noise filters. Other profiles report changes to fingerprinted archive contents. Failed text comparisons are flagged for review. Emails include device names, archive IDs and history links without configuration text. Check **Status → Change Alert** for delivery results.

## Storage

Open **Storage** to see retained encrypted ZIP sizes, protected copies and unprotected copies. Baselines count toward protected storage once, even when explicitly protected. Search by hostname or device ID and select a device to manage its backups. Totals cover all devices regardless of search and exclude database overhead.

![Storage totals, protected bytes and integrity counts by device](screenshots/storage.png)

*See how much storage each device uses and which checks are still pending.*

Click **Check All Archives** to queue all retained archives across all devices, even when a search is active. Already queued archives keep their place. The scheduler processes up to 10 checks per minute. **Last integrity check** shows the most recent completed check on any retained archive, including failures. It shows **Never** until the first result is available.

## Integrity checks

Run **Settings → Run Migrations** after upgrading. In **Backup History**, select one or more stored archives and apply **Check integrity**. The LibreNMS scheduler processes up to ten archives per minute, prioritizing requests. Hover over the integrity icon to see the most recent check time and result. Enable **Check backup integrity weekly** in Settings to also check unverified archives and recheck copies after seven days. Large collections may take longer. This option is off by default.

**Storage** shows passed, failed, unchecked and queued counts. Queued checks can overlap the other counts. A check streams stored chunks in order and compares their total size and SHA-256 digest with the values recorded at capture. It does not test decryption, restore a configuration or modify the archive. If a check fails, verify another copy, investigate database storage and collect a fresh backup. If the latest archive failed verification, the next successful capture stores a fresh copy even when the configuration is unchanged. Protected archives and baselines remain in place. The audit log records requests, manual results, failures and recovery.

To run checks immediately from the LibreNMS directory, use `./lnms device-backups:verify` for all retained archives or `./lnms device-backups:verify --device=12` for one device. The command exits unsuccessfully if any check fails.

## Bulk management

Use the checkboxes in **Backup History** for one device. Select all applies only to the current page (up to 25 archives). Add or remove comma-separated tags, enable or remove protection, queue checks or permanently delete the selection. Tag changes preserve unrelated labels. Type `DELETE` to confirm bulk deletion. A protected copy, known-good baseline or unavailable archive cancels the entire deletion. Changes and audit entries commit together. Removing separate protection never clears baseline status.

## Archive management

![Expanded archive editor with tags, notes, protection and baseline controls](screenshots/manage-archive.png)

*Use the blue gear to add notes, protect a copy or set a known-good baseline.*

### Audit log

Open **Backup History → View audit log** to review changes for a device, newest first. Each entry shows the time, archive ID, action, and the LibreNMS username and user ID at the time of the change. Tag edits include the old and new tags. Baseline replacements identify both archives. Note events record additions, edits and removals without copying the text. Automatic retention and duplicate removal appear as **System**. Entries survive archive deletion. Logging starts when you apply the migration and covers successful changes only.

### Notes and known-good baselines

Under **Manage archive**, save up to 2,000 characters of searchable notes or clear the field to remove them. Notes remain in history and are stored outside the encrypted ZIP. Keep secrets out of notes. **Set known-good baseline** designates one archive per device and blocks deletion and cleanup. Replacing or clearing it restores the old archive's regular retention settings. Use **Protect archive** to keep it independently.

### Tags, protection and deletion

In **Backup History**, open **Manage archive** beside a download. Save comma-separated tags such as `baseline, ticket-123` or clear the field to remove them. Search for tags on the status page. **Protect archive** prevents manual deletion and automatic cleanup, including duplicate replacement. Protected copies are extra to the retention limit. Tags alone do not protect a copy. Removing protection makes it eligible for cleanup again. **Delete archive** permanently removes the stored ZIP after confirmation and preserves the attempt and its tags.

## Upload a backup

To save a configuration you exported yourself, open **Device Backups → By Device**, click **Backup History** for that device, and use **Upload Backup**. The device can be in LibreNMS without SSH enrollment. Device Backups stores the original file inside a verified encrypted ZIP and applies the configured retention limit separately to uploads and collected backups. For example, a limit of 10 can retain 10 uploads and 10 collected backups per device, plus protected copies. Uploads remain downloadable in history. Change detection, **Compare Latest with Previous**, change alerts and weekly reports skip uploaded files.

### Sensaphone WEB600

In the WEB600 web UI, enable **Setup → Modbus → Read-Only**. In Device Backups, open the device's **Backup Settings**, select **Sensaphone WEB600 (Modbus TCP)**, and save the port and byte order shown on the device. The default is port 502 with Modbus byte order. Python 3 must be available to the LibreNMS service user. You can also enroll the device from the LibreNMS directory with `./lnms device-backups:configure DEVICE_ID --profile=sensaphone-web600`. Use `--modbus-port` or `--byte-order` to set different values.

Scheduled and on-demand backups collect `configuration.txt`. Passwords and SNMP community strings are excluded. Use **Upload Programming Backup** in the device's backup history to store the native `programming.bin` export from **Setup → Admin → Programming Save**. Programming uploads have their own download and retention, so they do not replace the latest text backup.

## Download and restore

Use **Download Latest Backup** on the device overview or in its backup history to get the newest successful archive. Choose an older backup ID in the history to download that archive.

Web downloads use `<short-system-name>.YYYYMMDDHHSS.zip`, for example `carlton-1g-sw01.202611210142.zip`. The timestamp is the backup run's start time in your LibreNMS time zone. When the system name is unavailable, the plugin uses the short form of the recorded hostname.

You can also export by backup ID from the CLI:

```bash
./lnms device-backups:export BACKUP_ID /path/to/new-backup.zip
```

The plugin verifies the stored checksum before delivering the ZIP. Open it with the archive password and follow the device or service's restore procedure.

## Testing

Run `composer install` from the plugin directory to install the test dependencies, then run `composer test` to execute the unit and database suites.

With Xdebug enabled for PHP CLI, run `composer test:coverage` to measure coverage across the unit and database suites. Open `.coverage/html/index.html` for the HTML report or use `.coverage/clover.xml` with tools that read Clover reports.

## Updating the guide

After editing the instructions above, run `python3 scripts/build-guide.py` with Pandoc installed. Commit the regenerated `guide.html` alongside the README. Check the feature links in `index.html` when changing headings.
