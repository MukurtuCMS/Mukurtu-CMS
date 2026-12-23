<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\Row;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which legacy TK project each Mukurtu 3 TK label goes to.
 *
 * @see \Drupal\mukurtu_migrate\Plugin\migrate\process\TransformTkLabel
 */
#[Group('mukurtu_migrate')]
class TransformTkLabelTest extends MukurtuCmsV3UsersMigrationTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'migrate',
    'migrate_drupal',
    'migrate_plus',
    'search_api',
    'mukurtu_migrate',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->sourceDatabase->schema()->createTable('variable', [
      'fields' => [
        'name' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE, 'default' => ''],
        'value' => ['type' => 'blob', 'not null' => TRUE, 'size' => 'big'],
      ],
      'primary key' => ['name'],
    ]);
    $this->installMigrationConfig('mukurtu_cms_v3_legacy_tk_default_labels');
  }

  /**
   * Sets Mukurtu 3 variables.
   *
   * @param array $variables
   *   Values, keyed by variable name.
   */
  protected function setVariables(array $variables): void {
    foreach ($variables as $name => $value) {
      $this->sourceDatabase->insert('variable')->fields(['name' => $name, 'value' => serialize($value)])->execute();
    }
  }

  /**
   * Transforms an item's Mukurtu 3 labels.
   *
   * @param string[] $initials
   *   The item's label initials, such as "v" for TK Verified.
   * @param array $source
   *   The item's other source properties.
   *
   * @return string[]
   *   The Mukurtu 4 label values.
   */
  protected function transform(array $initials, array $source = []): array {
    $value = array_map(fn($label) => ['value' => "http://localcontexts.org/tk/$label/1.0"], $initials);
    $plugin = \Drupal::service('plugin.manager.migrate.process')->createInstance('transform_tk_label');
    $result = $plugin->transform($value, $this->createMock(MigrateExecutableInterface::class), new Row($source), 'field_local_contexts_labels_and_notices');
    return array_column($result, 'value');
  }

  /**
   * Sitewide text: customized labels go to the sitewide project.
   */
  public function testSitewide(): void {
    $this->setVariables([
      'mukurtu_use_sitewide_custom_tk_label_text' => 1,
      'mukurtu_customized_TK_Verified_Label_(TK_V)' => 'Our own text.',
      'mukurtu_customized_TK_Community_Voice_(TK_CV)' => '',
    ]);

    // TK Outreach has no variable at all.
    $this->assertSame([
      'default_tk:default_tk_o:label',
      'sitewide_tk:sitewide_tk_v:label',
      'default_tk:default_tk_cv:label',
    ], $this->transform(['o', 'v', 'cv']));
  }

  /**
   * Community text: labels the item's community customized go to its project.
   */
  public function testCommunity(): void {
    $this->setVariables([
      'mukurtu_comm_custom_TK_Verified_Label_(TK_V)' => [5 => ['custom' => 1]],
      'mukurtu_comm_custom_TK_Community_Voice_(TK_CV)' => [5 => ['custom' => 0], 6 => ['custom' => 1]],
    ]);
    $community_5 = ['field_community_ref' => [['nid' => 5]], 'nid' => 100];

    // TK Outreach has no variable, and comes first, so nothing earlier can
    // stand in for it.
    $this->assertSame([
      'default_tk:default_tk_o:label',
      'comm_5_tk:comm_5_tk_v:label',
      'default_tk:default_tk_cv:label',
    ], $this->transform(['o', 'v', 'cv'], $community_5));
  }

  /**
   * An item with no community gets the default labels.
   */
  public function testNoCommunity(): void {
    $this->setVariables([
      'mukurtu_comm_custom_TK_Verified_Label_(TK_V)' => [5 => ['custom' => 1]],
    ]);

    $this->assertSame(['default_tk:default_tk_v:label'], $this->transform(['v']));
    $this->assertSame(['default_tk:default_tk_v:label'], $this->transform(['v'], ['field_community_ref' => []]));
  }

  /**
   * An item with no labels gets none, without looking at its community.
   */
  public function testNoLabels(): void {
    $this->assertSame([], $this->transform([]));
    $this->assertSame([], $this->transform([], ['field_community_ref' => []]));
  }

}
