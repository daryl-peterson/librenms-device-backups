<?php

namespace DRP\DeviceBackups\Tests\Unit;

use DRP\DeviceBackups\Backup\Archives;
use DRP\DeviceBackups\Backup\BackupFailure;
use DRP\DeviceBackups\Tests\Support\TemporaryFilesTestCase;
use PharData;
use ZipArchive;

/**
 * LibreNMS Device Backups Archives Test.
 *
 * @package     device-backups
 * @author      Daryl Peterson <@gmail.com>
 * @license     https://opensource.org MIT License
 * @link        https://github.com/daryl-peterson/
 * @since       0.0.1
 */
final class ArchivesTest extends TemporaryFilesTestCase {
    public function testCreatesAnAes256ZipWithVerifiableContents(): void {
        Archives::verifyAvailable();
        $source = $this->path('source.txt');
        $archive = $this->path('backup.zip');
        $configuration = "hostname fixture\ninterface Ethernet1\nend\n";
        file_put_contents($source, $configuration);

        $checksum = Archives::zip($archive, $source, 'running-config.txt', 'fixture-password');
        self::assertSame(hash_file('sha256', $archive), $checksum);
        self::assertFileDoesNotExist($archive . '.partial');

        $zip = new ZipArchive();
        self::assertTrue($zip->open($archive, ZipArchive::RDONLY));
        try {
            self::assertSame(ZipArchive::EM_AES_256, $zip->statName('running-config.txt')['encryption_method']);
            self::assertFalse($zip->getFromName('running-config.txt'));
            $zip->setPassword('fixture-password');
            self::assertSame($configuration, $zip->getFromName('running-config.txt'));
        } finally {
            $zip->close();
        }
    }

    public function testEnforcesTheFreeSpaceReserve(): void {
        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('free-space reserve');

        Archives::checkSpace(dirname($this->path('unused')), PHP_INT_MAX);
    }

    public function testNetonixFingerprintIgnoresTarOrderingAndGzipEncodingButIncludesEveryFile(): void {
        $first = new PharData($this->path('first.NCFG'));
        $first->addFromString('www/config.json', '{"name":"fixture"}');
        $first->addFromString('etc/example', 'native metadata');

        $reordered = new PharData($this->path('reordered.tar'));
        $reordered->addFromString('etc/example', 'native metadata');
        $reordered->addFromString('www/config.json', '{"name":"fixture"}');
        file_put_contents($this->path('compressed.NCFG'), gzencode(file_get_contents($this->path('reordered.tar'))));

        $changed = new PharData($this->path('changed.NCFG'));
        $changed->addFromString('www/config.json', '{"name":"fixture"}');
        $changed->addFromString('etc/example', 'changed metadata');

        $fingerprint = Archives::captureFingerprint(['netonix.NCFG' => $this->path('first.NCFG')]);
        self::assertSame($fingerprint, Archives::captureFingerprint(['netonix.NCFG' => $this->path('compressed.NCFG')]));
        self::assertNotSame($fingerprint, Archives::captureFingerprint(['netonix.NCFG' => $this->path('changed.NCFG')]));
    }

    public function testRejectsANetonixTarWithoutTheConfiguration(): void {
        $path = $this->path('missing.NCFG');
        $archive = new PharData($path);
        $archive->addFromString('etc/example', 'fixture');

        $this->expectException(BackupFailure::class);
        $this->expectExceptionMessage('missing config.json');
        Archives::captureFingerprint(['netonix.NCFG' => $path]);
    }

    public function testFingerprintsDependOnMemberNamesAndContentRatherThanMemberOrderOrGzipEncoding(): void {
        $config = $this->path('config.txt');
        $first = $this->path('first.tar.gz');
        $second = $this->path('second.tar.gz');
        file_put_contents($config, 'hostname fixture');
        file_put_contents($first, gzencode(str_repeat('tar data', 1000), 1));
        file_put_contents($second, gzencode(str_repeat('tar data', 1000), 9));
        $members = ['a.txt' => $config, 'bundle.tar.gz' => $first];
        $fingerprint = Archives::captureFingerprint($members);

        self::assertNotSame(file_get_contents($first), file_get_contents($second));
        self::assertSame($fingerprint, Archives::captureFingerprint(['bundle.tar.gz' => $second, 'a.txt' => $config]));
        self::assertNotSame($fingerprint, Archives::captureFingerprint(['b.txt' => $config, 'bundle.tar.gz' => $second]));
        file_put_contents($config, 'hostname changed');
        self::assertNotSame($fingerprint, Archives::captureFingerprint($members));
    }
}
