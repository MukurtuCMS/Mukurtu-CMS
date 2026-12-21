<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_core\Unit;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\mukurtu_core\Service\DbIpDatabaseLocator;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests where the DB-IP database may be stored.
 *
 * @see \Drupal\mukurtu_core\Service\DbIpDatabaseLocator
 */
#[Group('mukurtu_core')]
class DbIpDatabaseLocatorTest extends UnitTestCase {

  /**
   * Builds a locator whose schemes are local or remote as given.
   *
   * @param array<string, bool> $schemes
   *   Registered schemes, keyed by name: TRUE if local, FALSE if remote.
   */
  private function locator(array $schemes): DbIpDatabaseLocator {
    $manager = $this->createMock(StreamWrapperManagerInterface::class);
    $manager->method('isValidScheme')->willReturnCallback(fn (string $scheme): bool => isset($schemes[$scheme]));
    $manager->method('getViaScheme')->willReturnCallback(function (string $scheme) use ($schemes) {
      if (!isset($schemes[$scheme])) {
        return FALSE;
      }
      return $schemes[$scheme]
        ? $this->createMock(LocalStream::class)
        : $this->createMock(StreamWrapperInterface::class);
    });

    return new DbIpDatabaseLocator($manager, $this->createMock(FileSystemInterface::class));
  }

  /**
   * With every scheme local, private:// comes first and temporary:// last.
   */
  public function testAllLocalSchemesInOrder(): void {
    $locator = $this->locator(['private' => TRUE, 'public' => TRUE, 'temporary' => TRUE]);

    $this->assertSame([
      'private://mukurtu_core_geoip/dbip-city-lite.mmdb',
      'public://mukurtu_core_geoip/dbip-city-lite.mmdb',
      'temporary://mukurtu_core_geoip/dbip-city-lite.mmdb',
    ], $locator->candidateUris());
    $this->assertSame([], $locator->remoteUris());
  }

  /**
   * A site without a private file path skips private://.
   */
  public function testNoPrivateScheme(): void {
    $locator = $this->locator(['public' => TRUE, 'temporary' => TRUE]);

    $this->assertSame([
      'public://mukurtu_core_geoip/dbip-city-lite.mmdb',
      'temporary://mukurtu_core_geoip/dbip-city-lite.mmdb',
    ], $locator->candidateUris());
  }

  /**
   * With public:// and private:// on S3, only temporary:// is used.
   */
  public function testRemoteSchemesAreSkipped(): void {
    $locator = $this->locator(['private' => FALSE, 'public' => FALSE, 'temporary' => TRUE]);

    $this->assertSame([
      'temporary://mukurtu_core_geoip/dbip-city-lite.mmdb',
    ], $locator->candidateUris());
    $this->assertSame([
      'private://mukurtu_core_geoip/dbip-city-lite.mmdb',
      'public://mukurtu_core_geoip/dbip-city-lite.mmdb',
    ], $locator->remoteUris());
  }

}
