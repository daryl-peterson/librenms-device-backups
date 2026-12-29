<?php

namespace DRP\DeviceBackups\Tests\Database;

use DRP\DeviceBackups\Controllers\PluginController;
use DRP\DeviceBackups\PluginSettings;
use DRP\DeviceBackups\PluginUpdater;
use DRP\DeviceBackups\Tests\Support\PluginTestCase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

final class PluginUpdaterTest extends PluginTestCase {
    protected function setUp(): void {
        parent::setUp();
        $this->plugin([]);
        Http::swap(new Factory());
        Http::preventStrayRequests();
    }

    private function feed(string ...$tags): array {
        return ['packages' => [PluginUpdater::PACKAGE => array_map(fn($version) => ['version' => $version], $tags)]];
    }

    private function managed(): PluginUpdater {
        $updater = new class extends PluginUpdater {
            public array $calls = [];
            public function managed(): bool {
                return true;
            }
            protected function install(string $version): bool {
                $this->calls[] = $version;
                return true;
            }
        };
        app()->instance(PluginUpdater::class, $updater);
        return $updater;
    }

    public function testCheckSelectsHighestStableAndDoesNotOfferUpdatesForLocalCheckouts(): void {
        Http::fake([PluginUpdater::FEED => Http::response($this->feed('v99.1.1', 'v100.0.0-beta', 'dev-main', '99.10.1', 'v99.2.1'))]);
        $this->enableLayoutRendering();
        $updater = new PluginUpdater();
        $controller = new PluginController();
        $controller->checkUpdate($updater);
        self::assertSame('99.10.1', $updater->cached()['version']);
        self::assertFalse($updater->newer('0.0.1'));
        self::assertFalse($updater->managed());
        self::assertFalse($updater->queue('99.10.1', 1));
        $html = $controller->settings()->render();
        self::assertStringContainsString('v99.10.1 release notes', $html);
        self::assertStringNotContainsString('Update to v99.10.1', $html);
        Http::assertSentCount(1);
    }

    public function testConfirmedUpdateWaitsForBackupAndRunsOnlyOnce(): void {
        Http::fake([PluginUpdater::FEED => Http::response($this->feed('v99.1.1'))]);
        $this->enableLayoutRendering();
        $updater = $this->managed();
        $controller = new PluginController();
        $updater->check();
        self::assertStringContainsString('Update to v99.1.1', $controller->settings()->render());
        self::assertFalse($updater->queue('99.1.2', 1));
        $request = $this->request('/', 'POST', ['confirm' => '1', 'version' => '99.1.1']);
        $controller->installUpdate($request, $updater);
        self::assertFalse($updater->queue('99.1.1', 1));
        $dir = storage_path('app/private/device-backups');
        mkdir($dir, 0700, true);
        $lock = fopen($dir . '/run.lock', 'c');
        flock($lock, LOCK_EX);
        self::assertTrue($updater->process());
        self::assertSame([], $updater->calls);
        fclose($lock);
        self::assertTrue($updater->process());
        self::assertTrue($updater->process());
        self::assertSame(['99.1.1'], $updater->calls);
        self::assertSame('installed', (new PluginSettings())->get('plugin_update')['status']);
    }

    public function testChangedReleaseAndFeedFailuresCannotTriggerAnInstall(): void {
        Http::fake([PluginUpdater::FEED => Http::sequence()
            ->push($this->feed('v99.1.1'))->push($this->feed('v99.1.2'))->pushStatus(503)]);
        $updater = $this->managed();
        self::assertSame('99.1.1', $updater->check());
        self::assertTrue($updater->queue('99.1.1', 1));
        self::assertFalse($updater->process());
        self::assertSame('failed', (new PluginSettings())->get('plugin_update')['status']);
        self::assertNull($updater->check());
        self::assertFalse($updater->queue('99.1.2', 1));
        self::assertSame([], $updater->calls);
    }
}
