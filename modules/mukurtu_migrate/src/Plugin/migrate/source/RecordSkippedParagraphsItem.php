<?php

declare(strict_types=1);

namespace Drupal\mukurtu_migrate\Plugin\migrate\source;

use Drupal\migrate\Attribute\MigrateSource;
use Drupal\migrate\Plugin\MigrateIdMapInterface;
use Drupal\migrate\Plugin\MigrationInterface;
use Drupal\migrate\Row;
use Drupal\paragraphs\Plugin\migrate\source\d7\ParagraphsItem;

/**
 * Mukurtu 3 paragraphs, recording the ones that can't be migrated.
 *
 * The Paragraphs module's d7_paragraphs_item source drops a paragraph that
 * isn't attached to any host entity, such as an archived one, by returning
 * FALSE from prepareRow() before core can record the row. The row then stays
 * unprocessed, so every migration that requires this one never runs. This
 * source records the paragraph as ignored instead, with a message, so the
 * migration completes.
 *
 * @see https://github.com/MukurtuCMS/Mukurtu-CMS/issues/3024
 */
#[MigrateSource(id: 'mukurtu_d7_paragraphs_item')]
class RecordSkippedParagraphsItem extends ParagraphsItem {

  /**
   * {@inheritdoc}
   */
  public function prepareRow(Row $row) {
    $result = parent::prepareRow($row);
    // The parent sets parent_id once it finds the host entity, before core's
    // prepareRow() runs. Without it, the row was dropped for having no host,
    // which core never records. Rows skipped later, by core or by hooks, are
    // already recorded.
    if ($result === FALSE && $row->getSourceProperty('parent_id') === NULL) {
      $this->idMap->saveIdMapping($row, [], MigrateIdMapInterface::STATUS_IGNORED);
      $this->idMap->saveMessage($row->getSourceIdValues(), 'Skipped: this paragraph is not attached to any content in Mukurtu 3.', MigrationInterface::MESSAGE_INFORMATIONAL);
    }
    return $result;
  }

}
