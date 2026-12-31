<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_migrate\Kernel;

use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which standard TK labels the Mukurtu 3 migration creates.
 *
 * Mukurtu 3 saves a mukurtu_custom_TK_* variable only when a site saves its
 * label settings. A site that kept the standard labels can have none, while
 * its items still use the labels.
 */
#[Group('mukurtu_migrate')]
class MukurtuCmsV3LegacyTkDefaultLabelsTest extends MukurtuCmsV3UsersMigrationTestBase {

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
   * Adds Mukurtu 3 variables.
   */
  protected function addVariables(string ...$names): void {
    foreach ($names as $name) {
      $this->sourceDatabase->insert('variable')->fields(['name' => $name, 'value' => serialize(1)])->execute();
    }
  }

  /**
   * Gives Mukurtu 3 items the given TK labels.
   *
   * @param string ...$initials
   *   Label initials, such as "v" for TK Verified, one per item.
   */
  protected function useLabels(string ...$initials): void {
    $this->sourceDatabase->schema()->createTable('field_data_field_licence_trad', [
      'fields' => [
        'entity_type' => ['type' => 'varchar', 'length' => 128, 'not null' => TRUE, 'default' => ''],
        'entity_id' => ['type' => 'int', 'not null' => TRUE],
        'delta' => ['type' => 'int', 'not null' => TRUE],
        'field_licence_trad_value' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
      ],
      'primary key' => ['entity_type', 'entity_id', 'delta'],
    ]);
    foreach ($initials as $i => $label) {
      $this->sourceDatabase->insert('field_data_field_licence_trad')->fields([
        'entity_type' => 'node',
        'entity_id' => $i + 1,
        'delta' => 0,
        'field_licence_trad_value' => "http://localcontexts.org/tk/$label/1.0",
      ])->execute();
    }
  }

  /**
   * Reads the labels the default labels migration would create.
   *
   * @return array
   *   Each label's name and standard text, keyed by label ID.
   */
  protected function labels(): array {
    $migration = \Drupal::service('plugin.manager.migration')->createInstance('mukurtu_cms_v3_legacy_tk_default_labels');
    $source = $migration->getSourcePlugin();
    $labels = [];
    foreach ($source as $row) {
      $this->assertSame('default_tk', $row->getSourceProperty('project_id'));
      $labels[$row->getSourceProperty('id')] = [
        $row->getSourceProperty('name'),
        $row->getSourceProperty('default_text'),
      ];
    }
    $this->assertSame(count($labels), $source->count());
    return $labels;
  }

  /**
   * A site with no label variables gets the labels its items use.
   */
  public function testUsedLabelsWithoutVariables(): void {
    $this->addVariables('site_name');
    $this->useLabels('v', 'cv', 'v');

    $labels = $this->labels();

    $this->assertEqualsCanonicalizing(['default_tk_v', 'default_tk_cv'], array_keys($labels));
    $this->assertSame('TK Verified Label (TK V)', $labels['default_tk_v'][0]);
    $this->assertStringStartsWith('This Label affirms that the representation', $labels['default_tk_v'][1]);
    $this->assertSame('TK Community Voice (TK CV)', $labels['default_tk_cv'][0]);
  }

  /**
   * Labels with a variable are still created, each label once.
   */
  public function testVariablesAndUsedLabels(): void {
    $this->addVariables('mukurtu_custom_TK_Seasonal_Label_(TK_S)', 'mukurtu_custom_TK_Verified_Label_(TK_V)');
    $this->useLabels('v', 'o');

    $this->assertEqualsCanonicalizing(['default_tk_s', 'default_tk_v', 'default_tk_o'], array_keys($this->labels()));
  }

  /**
   * A site whose items have no TK labels gets only the labels with variables.
   */
  public function testNoLabelField(): void {
    $this->addVariables('mukurtu_custom_TK_Seasonal_Label_(TK_S)');

    $this->assertSame(['default_tk_s'], array_keys($this->labels()));
  }

  /**
   * A site that never used TK labels gets none.
   */
  public function testNoLabels(): void {
    $this->assertSame([], $this->labels());
  }

}
