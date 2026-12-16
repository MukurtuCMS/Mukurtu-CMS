<?php

declare(strict_types=1);

namespace Drupal\mukurtu_import;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\migrate\MigrateException;

/**
 * Builds import row messages whose language is recorded (#2972).
 *
 * @see \Drupal\mukurtu_import\ImportMessageLanguage
 */
trait ImportMessageTrait {

  /**
   * Renders a translated row message as text and records its language.
   */
  protected function importMessage(TranslatableMarkup $message): string {
    // Import plugins are built by several plugin managers, so the service is
    // looked up rather than injected into each of them.
    // phpcs:ignore DrupalPractice.Objects.GlobalDrupal.GlobalDrupal
    return \Drupal::service('mukurtu_import.message_language')->render($message);
  }

  /**
   * Builds an exception that fails the row with a translated message.
   */
  protected function importError(TranslatableMarkup $message): MigrateException {
    return new MigrateException($this->importMessage($message));
  }

}
