<?php

namespace Drupal\mukurtu_migrate\Plugin\migrate\process;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Given a v3 TK label, transform it into a v4 TK label.
 *
 * Each Mukurtu 3 label becomes a label in one of the legacy TK projects:
 * - sitewide_tk, when the site uses sitewide label text and customized this
 *   label;
 * - comm_{nid}_tk, when the site uses community label text and the item's
 *   first community customized this label;
 * - default_tk otherwise, including when Mukurtu 3 has no variable for the
 *   label or the item has no community.
 */
#[MigrateProcess(
  id: 'transform_tk_label',
  handle_multiples: TRUE,
)]
class TransformTkLabel extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    if (empty($value) || !is_array($value)) {
      return [];
    }
    $db = $this->sourceDatabase($row);
    if (!$db) {
      return [];
    }

    $is_sitewide = (bool) $this->variable($db, 'mukurtu_use_sitewide_custom_tk_label_text', '=');
    // Only the item's first community counts, as in Mukurtu 3.
    $community_id = $is_sitewide ? NULL : ($row->getSourceProperty('field_community_ref')[0]['nid'] ?? NULL);

    $labels = [];
    foreach ($value as $item) {
      foreach ((array) $item as $uri) {
        $initials = explode('/', str_replace('http://localcontexts.org/tk/', '', (string) $uri))[0];
        if ($initials === '') {
          continue;
        }
        $project_id = $this->projectId($db, $initials, $is_sitewide, $community_id);
        $labels[] = ['value' => $project_id . ':' . $project_id . '_' . $initials . ':label'];
      }
    }
    return $labels;
  }

  /**
   * Picks the legacy TK project a label belongs to.
   *
   * @param \Drupal\Core\Database\Connection $db
   *   The Mukurtu 3 database.
   * @param string $initials
   *   The label's initials, such as "v" for TK Verified.
   * @param bool $is_sitewide
   *   Whether the site uses sitewide label text.
   * @param int|string|null $community_id
   *   The item's first community, if any.
   *
   * @return string
   *   The project ID.
   */
  protected function projectId(Connection $db, string $initials, bool $is_sitewide, $community_id): string {
    $initials = strtoupper($initials);
    if ($is_sitewide) {
      return $this->variable($db, 'mukurtu_customized_TK_%_(TK_' . $initials . ')') ? 'sitewide_tk' : 'default_tk';
    }
    if ($community_id !== NULL) {
      $communities = $this->variable($db, 'mukurtu_comm_custom_TK_%_(TK_' . $initials . ')');
      if (is_array($communities) && !empty($communities[(int) $community_id]['custom'])) {
        return 'comm_' . $community_id . '_tk';
      }
    }
    return 'default_tk';
  }

  /**
   * Reads a Mukurtu 3 variable.
   *
   * @param \Drupal\Core\Database\Connection $db
   *   The Mukurtu 3 database.
   * @param string $name
   *   The variable name, or a LIKE pattern.
   * @param string $operator
   *   "=" for a name, or "LIKE" for a pattern.
   *
   * @return mixed
   *   The unserialized value, or NULL when there's no such variable.
   */
  protected function variable(Connection $db, string $name, string $operator = 'LIKE') {
    $values = $db->select('variable', 'v')
      ->fields('v', ['value'])
      ->condition('name', $name, $operator)
      ->execute()
      ->fetchCol();
    if (!$values) {
      return NULL;
    }
    // As before, the last match wins when a pattern matches more than one.
    $value = @unserialize(end($values), ['allowed_classes' => FALSE]);
    return $value === FALSE ? NULL : $value;
  }

  /**
   * Gets the Mukurtu 3 database.
   *
   * @param \Drupal\migrate\Row $row
   *   The row being migrated.
   *
   * @return \Drupal\Core\Database\Connection|null
   *   The database, or NULL.
   */
  protected function sourceDatabase(Row $row): ?Connection {
    // The default labels migration reads the same database, so use its
    // connection.
    $mid = 'mukurtu_cms_v3_legacy_tk_default_labels';
    $migrations = \Drupal::service('plugin.manager.migration')->createInstances([$mid]);
    if (!empty($migrations[$mid])) {
      return $migrations[$mid]->getSourcePlugin()->getDatabase();
    }
    return Database::getConnection('default', $row->getSource()['key'] ?? 'migrate');
  }

}
