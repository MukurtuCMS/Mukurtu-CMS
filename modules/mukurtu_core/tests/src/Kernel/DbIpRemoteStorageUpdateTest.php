<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mukurtu_core\Service\DbIpDatabaseLocator;
use Drupal\mukurtu_core\Service\DbIpDownloadService;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests mukurtu_core_update_40242(), which moves the DB-IP database off S3.
 *
 * A real remote stream wrapper isn't available in a kernel test, so the
 * locator is replaced with one that reports a file in public:// as remote.
 * DbIpDatabaseLocatorTest covers how the real locator tells them apart.
 */
#[Group('mukurtu_core')]
class DbIpRemoteStorageUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'path_alias',
    'path',
    'taxonomy',
    'geofield',
    'leaflet',
    'node',
    'visitors',
    'visitors_geoip',
    'mukurtu_core',
  ];

  /**
   * The remote copy the stubbed locator reports.
   */
  protected const REMOTE_URI = 'public://mukurtu_core_geoip/dbip-city-lite.mmdb';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_handler')->loadInclude('mukurtu_core', 'install');
  }

  /**
   * Replaces the locator and download services.
   *
   * @param string[] $remote_uris
   *   What remoteUris() reports.
   * @param bool $download_result
   *   What download() returns.
   */
  protected function stubServices(array $remote_uris, bool $download_result): void {
    $locator = $this->createMock(DbIpDatabaseLocator::class);
    $locator->method('remoteUris')->willReturn($remote_uris);
    $locator->method('realpath')->willReturn(NULL);
    $this->container->set('mukurtu_core.dbip_locator', $locator);

    $download = $this->createMock(DbIpDownloadService::class);
    $download->expects($remote_uris ? $this->once() : $this->never())
      ->method('download')
      ->willReturn($download_result);
    $this->container->set('mukurtu_core.dbip_download', $download);
  }

  /**
   * Writes a stand-in for the database left on remote storage.
   */
  protected function writeRemoteCopy(): void {
    $file_system = $this->container->get('file_system');
    $directory = dirname(static::REMOTE_URI);
    $file_system->prepareDirectory($directory, $file_system::CREATE_DIRECTORY);
    file_put_contents(static::REMOTE_URI, 'stale database');
  }

  /**
   * The remote copy is deleted and a local one downloaded.
   */
  public function testRemoteCopyReplaced(): void {
    $this->writeRemoteCopy();
    $this->stubServices([static::REMOTE_URI], TRUE);

    $message = mukurtu_core_update_40242();

    $this->assertFileDoesNotExist(static::REMOTE_URI);
    $this->assertStringStartsWith('Downloaded the visitor location database to local storage.', (string) $message);
  }

  /**
   * A failed download says how to retry.
   */
  public function testFailedDownloadExplainsRetry(): void {
    $this->stubServices([static::REMOTE_URI], FALSE);

    $message = mukurtu_core_update_40242();

    $this->assertStringContainsString('drush mukurtu:geoip:download-dbip', (string) $message);
  }

  /**
   * Sites with local file storage are left alone.
   */
  public function testLocalStorageUnchanged(): void {
    $this->stubServices([], TRUE);

    $this->assertNull(mukurtu_core_update_40242());
  }

}
