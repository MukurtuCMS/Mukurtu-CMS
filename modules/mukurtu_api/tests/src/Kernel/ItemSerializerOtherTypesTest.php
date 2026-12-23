<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_api\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\mukurtu_api\Serializer\ItemSerializer;
use Drupal\mukurtu_api\Serializer\NormalizerContext;
use Drupal\mukurtu_local_contexts\LocalContextsProject;
use Drupal\node\Entity\Node;
use Drupal\Tests\mukurtu_local_contexts\Kernel\LocalContextsTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the Local Contexts, original date and map normalizers (#2899).
 *
 * These field types need no access checks of their own, so the test calls
 * the serializer's field list directly.
 */
#[Group('mukurtu_api')]
final class ItemSerializerOtherTypesTest extends LocalContextsTestBase {

  /**
   * A Local Contexts project ID.
   */
  const PROJECT = 'aaaaaaaa-0000-0000-0000-000000000001';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'jsonapi',
    'jsonapi_resources',
    'serialization',
    'original_date',
    'mukurtu_api',
    'mukurtu_content_warnings',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['field_test_date' => 'original_date', 'field_test_place' => 'geofield'] as $name => $type) {
      FieldStorageConfig::create([
        'entity_type' => 'node',
        'field_name' => $name,
        'type' => $type,
      ])->save();
      FieldConfig::create([
        'entity_type' => 'node',
        'bundle' => static::TEST_BUNDLE,
        'field_name' => $name,
        'label' => $name,
      ])->save();
    }
    $display = EntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => static::TEST_BUNDLE,
      'mode' => 'default',
      'status' => TRUE,
    ]);
    $components = [
      'field_local_contexts_projects',
      'field_local_contexts_labels_and_notices',
      'field_test_date',
      'field_test_place',
    ];
    foreach ($components as $weight => $name) {
      $display->setComponent($name, ['weight' => $weight]);
    }
    $display->save();

    $this->seedSiteProject(static::PROJECT, 'Basket project');
    $this->seedLabel('label-1', static::PROJECT, 'TK Attribution');
    $this->seedNotice('attribution', static::PROJECT, 'Attribution Incomplete');
  }

  /**
   * Builds the field list of an item.
   *
   * @return array{0: array, 1: \Drupal\Core\Cache\CacheableMetadata}
   *   The fields, keyed by name, and their cacheability.
   */
  protected function fields(array $values): array {
    $node = Node::create(['type' => static::TEST_BUNDLE, 'title' => 'Item'] + $values);
    $node->save();
    $cacheability = new CacheableMetadata();
    $serializer = $this->container->get(ItemSerializer::class);
    $account = User::getAnonymousUser();
    $fields = $serializer->fields($node, 'full', new NormalizerContext($account, $cacheability, $serializer));
    return [array_column($fields, 'value', 'name'), $cacheability];
  }

  /**
   * Labels and notices carry what the website shows, with their project.
   */
  public function testLabelsAndNotices(): void {
    [$fields, $cacheability] = $this->fields([
      'field_local_contexts_labels_and_notices' => [
        static::PROJECT . ':label-1:label',
        static::PROJECT . ':attribution:notice',
        // A label the Hub hasn't sent yet shows nothing, as on the site.
        static::PROJECT . ':label-missing:label',
      ],
    ]);
    $values = $fields['field_local_contexts_labels_and_notices'];
    $this->assertSame(['label', 'notice'], array_column($values, 'kind'));
    $this->assertSame(['TK Attribution', 'Attribution Incomplete'], array_column($values, 'name'));
    $this->assertSame('Basket project', $values[0]['project']['title']);
    $this->assertFalse($values[0]['project']['archived']);
    foreach (LocalContextsProject::getCacheTagsFor(static::PROJECT) as $tag) {
      $this->assertContains($tag, $cacheability->getCacheTags());
    }
  }

  /**
   * A project lists all of its labels and notices.
   */
  public function testProjects(): void {
    [$fields] = $this->fields([
      'field_local_contexts_projects' => [static::PROJECT],
    ]);
    $project = $fields['field_local_contexts_projects'][0];
    $this->assertSame('Basket project', $project['title']);
    $this->assertSame(['TK Attribution'], array_column($project['labels'], 'name'));
    $this->assertSame(['Attribution Incomplete'], array_column($project['notices'], 'name'));
  }

  /**
   * Original dates keep only the parts an editor gave.
   */
  public function testOriginalDate(): void {
    [$fields] = $this->fields(['field_test_date' => '1990-05']);
    $date = $fields['field_test_date'][0];
    $this->assertSame(1990, $date['year']);
    $this->assertSame(5, $date['month']);
    $this->assertNull($date['day']);
    $this->assertNotEmpty($date['date']);
  }

  /**
   * Map locations give their geometry and center point.
   */
  public function testPlace(): void {
    [$fields] = $this->fields(['field_test_place' => 'POINT (-123.1 49.2)']);
    $this->assertSame([[
      'wkt' => 'POINT (-123.1 49.2)',
      'geo_type' => 'Point',
      'lat' => 49.2,
      'lon' => -123.1,
    ]], $fields['field_test_place']);
  }

  /**
   * Empty fields are left out.
   */
  public function testEmptyFieldsAreLeftOut(): void {
    [$fields] = $this->fields([]);
    $this->assertSame([], $fields);
  }

}
