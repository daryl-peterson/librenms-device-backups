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
        $unsupported = $this->device(['os' => 'swos']);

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
}
