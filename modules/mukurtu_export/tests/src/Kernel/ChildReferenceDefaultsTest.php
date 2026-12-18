<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_export\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that export declares the child fields of Mukurtu's own bundles.
 *
 * The collection and word list node types ship in other modules that can
 * install before or after mukurtu_export, so export adds the setting itself.
 */
#[Group('mukurtu_export')]
class ChildReferenceDefaultsTest extends ProtocolAwareEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_export',
    'mukurtu_multipage_items',
    'field',
  ];

  /**
   * Installing a module fills in the setting on bundles that lack it.
   */
  public function testAddsDefaults(): void {
    $this->createNodeTypes(['collection', 'word_list', 'gallery']);
    $this->installed(FALSE);

    $this->assertSame([
      'field_items_in_collection' => [],
      'field_child_collections' => ['recurse' => TRUE],
    ], $this->setting('collection'));
    $this->assertSame(['field_words' => []], $this->setting('word_list'));
    $this->assertNull($this->setting('gallery'));
  }

  /**
   * A setting a site already has is kept.
   */
  public function testKeepsExistingSetting(): void {
    $this->createNodeTypes(['word_list']);
    NodeType::load('word_list')
      ->setThirdPartySetting('mukurtu_export', 'child_reference_fields', [])
      ->save();
    $this->installed(FALSE);

    $this->assertSame([], $this->setting('word_list'));
  }

  /**
   * A config sync brings its own settings, so nothing is added.
   */
  public function testSkipsConfigSync(): void {
    $this->createNodeTypes(['collection']);
    $this->installed(TRUE);

    $this->assertNull($this->setting('collection'));
  }

  /**
   * The bundles' own config leaves the setting to export.
   *
   * If it were shipped there, it would be saved before export's schema exists
   * whenever those modules install ahead of export.
   */
  public function testShippedConfigLeavesSettingToExport(): void {
    $resolver = $this->container->get('extension.path.resolver');
    $files = [
      'mukurtu_collection' => 'node.type.collection.yml',
      'mukurtu_dictionary' => 'node.type.word_list.yml',
    ];
    foreach ($files as $module => $file) {
      $path = $resolver->getPath('module', $module) . '/config/install/' . $file;
      $config = Yaml::decode(file_get_contents($path));
      $this->assertArrayNotHasKey('mukurtu_export', $config['third_party_settings'] ?? [], $path);
    }
  }

  /**
   * Creates node types with no export setting.
   */
  private function createNodeTypes(array $ids): void {
    foreach ($ids as $id) {
      NodeType::create(['type' => $id, 'name' => $id])->save();
    }
  }

  /**
   * Reports a module install to every hook_modules_installed().
   */
  private function installed(bool $is_syncing): void {
    $this->container->get('module_handler')->invokeAll('modules_installed', [['mukurtu_collection'], $is_syncing]);
  }

  /**
   * Gets a node type's export setting, freshly loaded.
   */
  private function setting(string $id): ?array {
    $this->container->get('entity_type.manager')->getStorage('node_type')->resetCache();
    return NodeType::load($id)->getThirdPartySetting('mukurtu_export', 'child_reference_fields');
  }

}
