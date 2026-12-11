<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_export\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use Drupal\mukurtu_export\Entity\ExportList;
use Drupal\mukurtu_export\Form\ExportSettingsForm;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the export page exports the list picked in its dropdown.
 *
 * The form object is built before submit runs, so a source built only in the
 * constructor still points at the list saved on the previous visit.
 */
#[Group('mukurtu_export')]
class ExportSettingsListSelectionTest extends ProtocolAwareEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_export',
    'mukurtu_multipage_items',
  ];

  /**
   * An export list holding node 1.
   */
  protected ExportList $listA;

  /**
   * An export list holding node 2.
   */
  protected ExportList $listB;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once $this->root . '/core/includes/form.inc';

    $this->installEntitySchema('export_list');

    $this->listA = $this->createList('List A', 1);
    $this->listB = $this->createList('List B', 2);

    $store = $this->container->get('tempstore.private')->get('mukurtu_import');
    $store->set('exporter_id', 'csv');
  }

  /**
   * Creates an export list holding one node ID.
   */
  protected function createList(string $label, int $nid): ExportList {
    $list = ExportList::create([
      'label' => $label,
      'uid' => $this->currentUser->id(),
    ]);
    $list->setItems(['node' => [$nid => $nid]]);
    $list->save();
    return $list;
  }

  /**
   * Submits the export page with the given list picked in the dropdown.
   *
   * @return array
   *   The entities handed to the export batch.
   */
  protected function submitExport(string $selectedListId): array {
    $batch = &batch_get();
    $batch = [];

    $form_object = ExportSettingsForm::create($this->container);
    $form = [];
    $form_state = (new FormState())->setValues([
      'export_list_id' => $selectedListId,
      'export_settings' => 'default_local_metadata_only',
      'export_format' => 'csv',
    ]);
    $form_object->submitForm($form, $form_state);

    return batch_get()['sets'][0]['operations'][0][1][0];
  }

  /**
   * Picking a different list exports that list, not the saved one.
   */
  public function testSelectedListIsExported(): void {
    $store = $this->container->get('tempstore.private')->get('mukurtu_import');
    $store->set('export_list_id', (int) $this->listA->id());

    $entities = $this->submitExport((string) $this->listB->id());

    $this->assertSame(['node' => ['2' => '2']], $entities);
  }

  /**
   * Picking a list on the first visit exports it.
   */
  public function testSelectedListIsExportedWithNoSavedList(): void {
    $entities = $this->submitExport((string) $this->listB->id());

    $this->assertSame(['node' => ['2' => '2']], $entities);
  }

  /**
   * Keeping the saved list exports it.
   */
  public function testUnchangedListIsExported(): void {
    $store = $this->container->get('tempstore.private')->get('mukurtu_import');
    $store->set('export_list_id', (int) $this->listA->id());

    $entities = $this->submitExport((string) $this->listA->id());

    $this->assertSame(['node' => ['1' => '1']], $entities);
  }

  /**
   * An on-the-fly selection wins over a list saved on an earlier visit.
   */
  public function testAdHocSelectionWinsOverSavedList(): void {
    $store = $this->container->get('tempstore.private')->get('mukurtu_import');
    $store->set('export_list_id', (int) $this->listA->id());
    $store->set('ad_hoc_items', ['node' => [3 => 3]]);

    // The export page sends an empty list ID in on-the-fly mode.
    $entities = $this->submitExport('');

    $this->assertSame(['node' => [3 => 3]], $entities);
  }

}
