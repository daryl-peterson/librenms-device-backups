<?php

namespace DRP\DeviceBackups\Tests\Database;

use DRP\DeviceBackups\Backup\Target;
use DRP\DeviceBackups\Hooks\DeviceOverview;
use DRP\DeviceBackups\Tests\Support\PluginTestCase;
use DRP\DeviceBackups\Tests\Support\UserFixture;

final class DeviceOverviewTest extends PluginTestCase {
    public function testOnlyShowsThePanelForDetectedOrEnrolledProfiles(): void {
        $overview = new DeviceOverview();
        $switch = $this->device(['os' => 'netonix']);
        $server = $this->device(['os' => 'linux']);
        $unsupported = $this->device(['os' => 'unsupported']);
        self::assertTrue($overview->authorize($this->user, $this->device(['os' => 'swos'])));

        self::assertTrue($overview->authorize($this->user, $switch));
        self::assertFalse($overview->data($switch)['canStartBackup']);
        self::assertFalse($overview->authorize($this->user, $server));
        self::assertFalse($overview->authorize($this->user, $unsupported));

        self::assertTrue(Target::save($server, $this->enrollment(['profile' => 'server'])));
        self::assertTrue($overview->authorize($this->user, $server));

        self::assertTrue(Target::save($unsupported, $this->enrollment(['profile' => 'unsupported'])));
        self::assertFalse($overview->authorize($this->user, $unsupported));
        $unsupported->setAttrib(Target::ATTRIBUTE, 'unreadable enrollment');
        self::assertFalse($overview->authorize($this->user, $unsupported));
    }

    public function testStillRequiresDeviceAccessAndAReadyBackupDatabase(): void {
        $overview = new DeviceOverview();
        $device = $this->device(['os' => 'routeros']);
        $hiddenFrom = new UserFixture(['id' => 2, 'role' => 'admin', 'hiddenDevice' => $device->getKey()]);
        $nonAdmin = new UserFixture(['id' => 3, 'role' => 'user', 'hiddenDevice' => null]);

        self::assertFalse($overview->authorize($hiddenFrom, $device));
        self::assertFalse($overview->authorize($nonAdmin, $device));
        self::assertFalse($overview->authorize(null, $device));

        $this->plugin([]);
        self::assertFalse($overview->authorize($this->user, $device));
    }

    public function testOverviewRendersIconActionsAndBackupStatusTogether(): void {
        $this->enableLayoutRendering();
        $device = $this->device(['os' => 'routeros']);
        self::assertTrue(Target::save($device, $this->enrollment(['profile' => 'routeros'])));
        $this->request();
        $data = (new DeviceOverview())->data($device);
        $data['latest'] = (object) ['run_id' => 54, 'run_started_at' => '2026-12-28 07:28:00'];
        $data['manualRequest'] = (object) ['id' => 54, 'status' => 'success', 'request_error' => null];

        $html = view('device-backups::device-overview', $data)->render();
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $actions = '//div[@class="device-backup-actions"]';
        foreach (['Download Latest Backup', 'View Backup History', 'SSH Settings'] as $title) {
            self::assertSame(1.0, $xpath->evaluate(
                "count($actions/a[@title='$title' and @aria-label='$title' and i[@aria-hidden='true']])"
            ));
        }
        self::assertSame(1.0, $xpath->evaluate(
            "count($actions/form/button[@title='Run Backup' and i[@aria-hidden='true']])"
        ));
        self::assertSame('Success', $xpath->evaluate("normalize-space($actions/p[@role='status']/a)"));
    }
}
