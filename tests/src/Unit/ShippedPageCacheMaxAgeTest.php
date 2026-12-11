<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that new sites don't let browsers or CDNs keep anonymous pages.
 *
 * Drupal clears its own page cache when an item or protocol changes, but it
 * can't reach copies held outside it. A browser max-age above 0 would let an
 * item made restricted stay visible to anonymous visitors for that long. See
 * the comment in config/install/system.performance.yml (#2911).
 *
 * A pure file check, so no Drupal bootstrap is needed.
 */
#[Group('mukurtu')]
class ShippedPageCacheMaxAgeTest extends UnitTestCase {

  /**
   * The shipped browser and shared cache lifetime is 0.
   */
  public function testShippedMaxAgeIsZero(): void {
    $config = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/config/install/system.performance.yml'));
    $this->assertSame(0, $config['cache']['page']['max_age']);
  }

}
