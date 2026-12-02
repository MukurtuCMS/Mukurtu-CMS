<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_search\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Keeps shipped database facets off transliterated names.
 *
 * Search API's transliteration processor turns letters with no ASCII
 * mapping, such as Osage, into "?" in string fields, and facets show string
 * values as they were indexed. So a facet on a name field showed "??????"
 * for an Osage community name. Facets that show names use ID fields with
 * the translate_entity processor instead, which shows each label as it is.
 * Only string fields whose values are machine names or IDs may be facets.
 */
#[Group('mukurtu_search')]
class ShippedFacetsKeepNamesTest extends UnitTestCase {

  /**
   * String index fields whose values are always ASCII machine names or IDs.
   */
  const ASCII_FIELDS = [
    'type',
    'media_type',
    'mukurtu_cultural_protocol_ids',
    'field_local_contexts_projects',
    'field_local_contexts_labels_and_notices',
  ];

  /**
   * No shipped facet shows a transliterated string.
   */
  public function testFacetsAreNotOnTransliteratedNames(): void {
    $profile = dirname(__DIR__, 5);
    $indexes = [];
    foreach (glob("$profile/modules/*/config/install/search_api.index.*.yml") as $file) {
      $index = Yaml::parseFile($file);
      $indexes[$index['id']] = $index;
    }

    $checked = 0;
    foreach (glob("$profile/modules/*/config/install/views.view.*.yml") as $file) {
      $view = Yaml::parseFile($file);
      foreach ($view['display'] ?? [] as $display) {
        foreach ($display['display_options']['filters'] ?? [] as $filter_id => $filter) {
          if (($filter['plugin_id'] ?? NULL) !== 'facets_filter') {
            continue;
          }
          $index = $indexes[substr((string) $filter['table'], strlen('search_api_index_'))] ?? NULL;
          $field_id = substr((string) $filter['field'], strlen('facets_'));
          $field = $index['field_settings'][$field_id] ?? NULL;
          $this->assertNotNull($field, "{$view['id']}: $filter_id is on $field_id, which the index doesn't have.");
          $checked++;

          $transliteration = $index['processor_settings']['transliteration'] ?? NULL;
          $transliterated = $transliteration && (!empty($transliteration['all_fields']) || in_array($field_id, $transliteration['fields'] ?? [], TRUE));
          if ($field['type'] === 'string' && $transliterated) {
            $this->assertContains($field_id, self::ASCII_FIELDS, "{$view['id']}: $filter_id shows $field_id, a transliterated name. Use an ID field with translate_entity.");
          }
          if ($field['type'] === 'integer' && !str_ends_with($field_id, '_tid')) {
            $this->assertArrayHasKey('translate_entity', $filter['facet']['processor_configs'] ?? [], "{$view['id']}: $filter_id shows IDs without labels.");
            $this->assertFalse($filter['hierarchy'] ?? FALSE, "{$view['id']}: $filter_id would nest by term parents.");
          }
          if ($field['property_path'] === 'field_communities') {
            // Non-members can't view community-only communities, but the
            // facet lists the communities of content they can see, like the
            // teasers do.
            $this->assertTrue($filter['facet']['processor_configs']['translate_entity']['settings']['skip_access_check'] ?? FALSE, "{$view['id']}: $filter_id hides community-only communities.");
          }
        }
      }
    }
    $this->assertGreaterThan(20, $checked, 'The shipped facets were found.');
  }

}
