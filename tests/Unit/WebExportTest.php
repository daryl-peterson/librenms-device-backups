<?php

namespace DRP\DeviceBackups\Tests\Unit;

use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Backup\WebExport;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class WebExportTest extends TestCase {
    public function testNativeExportFormats(): void {
        WebExport::validateContents('pmp450', '{"userParameters":{"networkConfig":{"enable8023linkBox":1}},"configFileParameters":{"rebootIfRequired":false}}');
        WebExport::validateContents('swos', '{sys.b:{id:12345678},link.b:{ports:0x00000001,status:0x00000001}}');
        self::assertSame('backup.swb', WebExport::MEMBERS['swos']);
    }

    #[TestWith(['swos', '<html>Login</html>'])]
    #[TestWith(['pmp450', '{"error":"login required"}'])]
    #[TestWith(['pmp450', '{"userParameters":{}}'])]
    #[TestWith(['pmp450', '{"userParameters":'])]
    public function testRejectsBadExports(string $profile, string $text): void {
        $this->expectException(BackupFailure::class);
        WebExport::validateContents($profile, $text);
    }
}
