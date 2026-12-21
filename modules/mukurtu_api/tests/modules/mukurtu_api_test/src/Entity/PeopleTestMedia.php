<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api_test\Entity;

use Drupal\mukurtu_core\Entity\PeopleInterface;
use Drupal\mukurtu_protocol\Entity\MukurtuMedia;

/**
 * Test media that content warnings apply to.
 */
class PeopleTestMedia extends MukurtuMedia implements PeopleInterface {

  /**
   * {@inheritdoc}
   */
  public function getPeopleTerms(): array {
    return [];
  }

}
