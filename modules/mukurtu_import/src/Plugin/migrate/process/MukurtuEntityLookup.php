<?php

declare(strict_types = 1);

namespace Drupal\mukurtu_import\Plugin\migrate\process;

use Drupal\Component\Utility\Html;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\migrate\Attribute\MigrateProcess;
use Drupal\migrate\MigrateException;
use Drupal\migrate_plus\Plugin\migrate\process\EntityLookup;

/**
 * This plugin looks for existing entities.
 *
 * A value that matches no entity fails the row. Set "skip_unmatched" to TRUE
 * to resolve it to nothing instead, for a caller that reports missing values
 * itself, such as the bulk edit grid.
 */
#[MigrateProcess('mukurtu_entity_lookup')]
class MukurtuEntityLookup extends EntityLookup {

  use StringTranslationTrait;

  /**
   * Determine if a value is a valid entity ID for the user to reference.
   *
   * @param mixed $value
   *   The value of the potential ID.
   *
   * @return boolean
   *   True if a valid ID, False otherwise.
   */
  protected function isValidIdentifier($value) {
    $id = is_array($value) ? reset($value) : $value;
    if (is_numeric($id)) {
      $entity = $this->entityTypeManager->getStorage($this->lookupEntityType)->load($id);
      if ($entity) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  protected function query($value) {
    if ($this->isValidIdentifier($value)) {
      return $value;
    }

    // Below is basically a copy of migrate_plus EntityLookup::query but with
    // a tweak to throw an exception when multiple query results are found,
    // or when none are.
    // Access checking is deferred to entity validation, specifically
    // ValidReferenceConstraintValidator, which grandfathers pre-existing
    // references the user cannot view while blocking new ones.

    // Entity queries typically are case-insensitive. Therefore, we need to
    // handle case-sensitive filtering as a post-query step. By default, it
    // filters case-insensitive. Change to true if that is not the desired
    // outcome.
    $ignore_case = !empty($this->configuration['ignore_case']) ?: FALSE;
    $operator = !empty($this->configuration['operator']) ? $this->configuration['operator'] : '=';
    $multiple = is_array($value);

    // Apply correct operator for multiple values.
    if ($multiple && $operator === '=') {
      $operator = 'IN';
    }

    // Skip access checks here so that lookups resolve all referenced entities,
    // even those the importing user cannot view. Without this, re-importing
    // existing references the user lacks view access to (e.g. items protected
    // by a different protocol) would silently resolve to NULL and wipe the
    // field value. Access is enforced later during entity validation by
    // ValidReferenceConstraintValidator, which grandfathers pre-existing
    // references while blocking new ones to inaccessible entities.
    $query = $this->entityTypeManager->getStorage($this->lookupEntityType)
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition($this->lookupValueKey, $value, $operator);
    // Sqlite and possibly others returns data in a non-deterministic order.
    // Make it deterministic.
    if ($multiple) {
      $query->sort($this->lookupValueKey, 'DESC');
    }

    if ($this->lookupBundleKey) {
      $query->condition($this->lookupBundleKey, (array) $this->lookupBundle, 'IN');
    }
    $results = $query->execute();

    // Don't allow ambiguous queries. Query must resolve to one or zero items.
    if (count($results) > 1) {
      throw new MigrateException(sprintf('"%s" is ambiguous, multiple items share the same label. Try referencing the item\'s ID.', $value));
    }

    if (empty($results)) {
      return $this->noMatch($value);
    }

    // Do a case-sensitive comparison only for strict operators.
    if (!$ignore_case && in_array($operator, ['=', 'IN'], TRUE)) {
      // Returns the entity's identifier.
      foreach ($results as $k => $identifier) {
        $entity = $this->entityTypeManager->getStorage($this->lookupEntityType)->load($identifier);
        $result_value = $entity instanceof ConfigEntityInterface ? $entity->get($this->lookupValueKey) : $entity->get($this->lookupValueKey)->value;
        if (($multiple && !in_array($result_value, $value, TRUE)) || (!$multiple && $result_value !== $value)) {
          unset($results[$k]);
        }
      }
    }

    if (empty($results)) {
      return $this->noMatch($value);
    }

    if ($multiple && !empty($this->destinationProperty)) {
      array_walk($results, function (&$value): void {
        $value = [$this->destinationProperty => $value];
      });
    }

    return $multiple ? array_values($results) : reset($results);
  }

  /**
   * Handles a lookup value that matched no entity.
   *
   * A blank value is not a reference, so it resolves to nothing, as does any
   * value when "skip_unmatched" is set. Otherwise the value fails the row:
   * returning NULL would drop the reference without telling the user, while
   * the row still reported success.
   *
   * @param mixed $value
   *   The value that was looked up.
   *
   * @return null
   *   NULL, for a blank value or when "skip_unmatched" is set.
   *
   * @throws \Drupal\migrate\MigrateException
   *   When the value is not blank.
   */
  protected function noMatch($value) {
    $values = array_filter((array) $value, fn ($item) => trim((string) $item) !== '');
    if (!$values || !empty($this->configuration['skip_unmatched'])) {
      return NULL;
    }
    // Row messages are escaped when shown, so decode what t() escaped.
    throw new MigrateException(Html::decodeEntities((string) $this->t('No @type matches "@value". Check that the ID, UUID, or name is correct.', [
      '@type' => $this->entityTypeManager->getDefinition($this->lookupEntityType)->getSingularLabel(),
      '@value' => reset($values),
    ])));
  }

}
