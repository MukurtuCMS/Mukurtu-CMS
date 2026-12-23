<?php

declare(strict_types=1);

namespace Drupal\mukurtu_api\Serializer\Normalizer;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\mukurtu_api\Serializer\NormalizerContext;

/**
 * Turns the values of one field type into plain data for an item document.
 *
 * Normalizers work per field type, not per content type, so a new field of a
 * known type appears in documents without new code. Services tagged
 * mukurtu_api.field_normalizer are asked in order, and the first that applies
 * is used. A field no normalizer applies to is left out of the document.
 */
interface FieldNormalizerInterface {

  /**
   * Whether this normalizer handles the field.
   */
  public function applies(FieldDefinitionInterface $definition): bool;

  /**
   * Normalizes the field's values.
   *
   * Access to the field itself is already checked. A normalizer that shows
   * another entity checks access to it with the context's account, adds the
   * access result's cacheability, and leaves no trace of an entity the
   * person can't view: no ID, no count and no type.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $items
   *   The field's values, in the document's language.
   * @param array $component
   *   The field's component in the view display, for formatter settings.
   * @param \Drupal\mukurtu_api\Serializer\NormalizerContext $context
   *   The account, cacheability and serializer.
   *
   * @return array
   *   One entry per value the person can see. Empty when there are none.
   */
  public function normalize(FieldItemListInterface $items, array $component, NormalizerContext $context): array;

}
