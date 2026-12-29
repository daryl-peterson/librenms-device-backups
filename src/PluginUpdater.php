<?php

namespace DRP\DeviceBackups;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Throwable;

class PluginUpdater {
    public const PACKAGE = 'daryl-peterson/librenms-device-backups';
    public const FEED = 'https://repo.packagist.org/p2/' . self::PACKAGE . '.json';
    private const CACHE_KEY = 'device-backups:stable-release';

    public function check(): ?string {
        try {
            $response = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()->get(self::FEED);
            $packages = $response->successful() ? $response->json('packages.' . self::PACKAGE) : null;
            $latest = null;
            foreach (is_array($packages) ? $packages : [] as $package) {
                $tag = $package['version'] ?? null;
                if (is_string($tag) && preg_match('/^v?[0-9]+\\.[0-9]+\\.[0-9]+$/D', $tag)) {
                    $version = ltrim($tag, 'v');
                    if ($latest === null || version_compare($version, $latest, '>')) {
                        $latest = $version;
                    }
                }
            }
        } catch (Throwable) {
            $latest = null;
        }

        Cache::put(self::CACHE_KEY, ['version' => $latest, 'checked' => now('UTC')->toDateTimeString()], 26 * 3600);
        return $latest;
    }

    public function cached(): ?array {
        return Cache::get(self::CACHE_KEY);
    }

    public function newer(?string $version): bool {
        return $version !== null && preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version)
            && version_compare($version, ltrim(PLUGIN_VER, 'v'), '>');
    }

    public function managed(): bool {
        $path = rtrim(base_path(PLUGIN_PATH), '/');
        return is_file(base_path('lnms')) && !is_link($path) && !file_exists($path . '/.git')
            && realpath($path) === dirname(__DIR__);
    }

    public function queue(string $target, int $user): bool {
        $settings = new PluginSettings();
        $previous = $settings->get('plugin_update');
        if (!$this->managed() || !$this->newer($target) || $target !== ($this->cached()['version'] ?? null)
            || self::busy($previous)) {
            return false;
        }
        return $settings->transitionUpdate($previous, [
            'status' => 'queued', 'version' => $target, 'from' => PLUGIN_VER,
            'user' => $user, 'time' => time(),
        ]);
    }

    public static function busy(?array $job): bool {
        return in_array($job['status'] ?? null, ['queued', 'running'], true)
            && $job['time'] > time() - 1800;
    }

    public function process(): bool {
        $settings = new PluginSettings();
        $job = $settings->get('plugin_update');
        if (($job['status'] ?? null) !== 'queued') {
            return true;
        }

        $directory = storage_path('app/private/device-backups');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            return false;
        }
        $lock = fopen($directory . '/run.lock', 'c');
        if (!$lock) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return true; // A backup is running. Retry on the next scheduler pass.
            }
            $running = array_replace($job, ['status' => 'running', 'time' => time()]);
            if (!$settings->transitionUpdate($job, $running)) {
                return true;
            }
            $target = $job['version'];
            $success = false;
            try {
                // Revalidate against the fixed feed. Never install a different release than the one approved.
                if (self::busy($job) && $job['from'] === PLUGIN_VER && $this->managed()
                    && $this->newer($target) && $target === $this->check()) {
                    $success = $this->install($target);
                }
            } catch (Throwable) {
                $success = false;
            }
            $finished = array_replace($running, ['status' => $success ? 'installed' : 'failed', 'time' => time()]);
            return $settings->transitionUpdate($running, $finished) && $success;
        } finally {
            fclose($lock);
        }
    }

    protected function install(string $version): bool {
        $process = new Process([PHP_BINARY, base_path('lnms'), 'plugin:add', self::PACKAGE, $version, '--no-interaction'], base_path());
        $process->setTimeout(600);
        $process->disableOutput();
        $process->run();
        if (!$process->isSuccessful()) {
            return false;
        }
        $metadata = json_decode(file_get_contents(base_path('vendor/composer/installed.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($metadata['packages'] as $package) {
            if ($package['name'] === self::PACKAGE) {
                return ltrim($package['version'], 'v') === $version;
            }
        }
        return false;
    }
}
