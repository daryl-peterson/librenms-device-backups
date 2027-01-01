<?php

namespace DRP\DeviceBackups\Backup;

use phpseclib4\Net\SSH2;

final class NetworkExport {
    public static function capture(SSH2 $ssh, string $profile, string $path): void {
        if ($profile === 'unifi') {
            // Only completed, recent controller autobackups from the standard Linux data directory.
            $command = <<<'SH'
cd /var/lib/unifi/backup/autobackup || exit 1
newest=
for f in ./*.unf; do
    [ -f "$f" ] && [ ! -L "$f" ] || continue
    if [ -z "$newest" ] || [ "$f" -nt "$newest" ]; then newest="$f"; fi
done
[ -n "$newest" ] && [ -n "$(find "$newest" -type f -mmin +1 -mtime -8 -size +0c -print)" ] && cat "$newest"
SH;
            SshCapture::export($ssh, $command, $path, 128 * 1024 ** 2);
            if (filesize($path) < 128 || preg_match('/^\s*(?:<|error|permission denied)/i', file_get_contents($path, false, null, 0, 128))) {
                throw new BackupFailure('No valid UniFi Network autobackup was returned.');
            }
            return;
        }

        if ($profile === 'epmp') {
            $prompt = '~^[^\r\n{}"]{1,160}[>#\$]\h*\z~m';
            $ssh->setTimeout(15);
            $ssh->setWindowColumns(512);
            $ssh->openShell();
            SshCapture::readPrompt($ssh, $prompt);
            $text = SshCapture::shellOutput($ssh, 'config show json', $prompt);
            $key = 'device_props';
        } elseif ($profile === 'cnwave') {
            SshCapture::export($ssh, 'cat /data/cfg/node_config.json', $path, SshCapture::CONFIG_LIMIT);
            $text = file_get_contents($path);
            $key = 'envParams';
        } else {
            throw new BackupFailure('Unsupported network export.');
        }
        $config = json_decode((string) $text);
        if (!is_object($config) || !is_object($config->$key ?? null) || !(array) $config->$key) {
            throw new BackupFailure('The radio did not return the expected configuration JSON.');
        }
        if ($profile === 'epmp' && file_put_contents($path, $text, LOCK_EX) !== strlen($text)) {
            throw new BackupFailure('Could not stage the ePMP configuration.');
        }
    }
}
