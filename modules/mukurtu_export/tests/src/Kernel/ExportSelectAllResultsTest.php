<?php

declare(strict_types=1);

namespace Drupal\Tests\mukurtu_export\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Url;
use Drupal\mukurtu_export\Controller\AdHocExportStartController;
use Drupal\mukurtu_export\Entity\ExportList;
use Drupal\mukurtu_export\ExportItemIdentity;
use Drupal\mukurtu_export\Form\ExportListAddItemsForm;
use Drupal\mukurtu_export\Form\ExportListRemoveItemsForm;
use Drupal\mukurtu_export\VboSelectionResolver;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\mukurtu_protocol\Kernel\ProtocolAwareEntityTestBase;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the export bulk actions with VBO's "Select all results" turned on.
 *
 * Regression test for issue #2888: with every result selected, VBO saves the
 * rows the editor unchecked, not the rows they checked. The export actions
 * read that list as the selection, so they added or exported nothing, or
 * only the unchecked rows.
 */
#[Group('mukurtu_export')]
class ExportSelectAllResultsTest extends ProtocolAwareEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mukurtu_export',
    'mukurtu_multipage_items',
    'views_bulk_operations',
    'field',
  ];

  /**
   * The test view's ID.
   */
  protected const VIEW_ID = 'mukurtu_export_select_all_test';

  /**
   * The nodes the view lists.
   *
   * @var \Drupal\node\NodeInterface[]
   */
  protected array $nodes = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('export_list');
    $this->installEntitySchema('multipage_item');

    if (!NodeType::load('collection')) {
      NodeType::create(['type' => 'collection', 'name' => 'Collection'])->save();
    }

    // A minimal real view with a VBO field, so "Select all" runs the same
    // view query VBO does.
    View::create([
      'id' => self::VIEW_ID,
      'label' => 'Export select all test',
      'base_table' => 'node_field_data',
      'base_field' => 'nid',
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => [
            'fields' => [
              'views_bulk_operations_bulk_form' => [
                'id' => 'views_bulk_operations_bulk_form',
                'table' => 'views',
                'field' => 'views_bulk_operations_bulk_form',
                'relationship' => 'none',
                'plugin_id' => 'views_bulk_operations_bulk_form',
                'selected_actions' => [
                  ['action_id' => 'mukurtu_export_add_to_list_action'],
                  ['action_id' => 'mukurtu_export_remove_from_list_action'],
                  ['action_id' => 'mukurtu_export_adhoc_export_action'],
                ],
              ],
            ],
            'pager' => [
              'type' => 'some',
              'options' => ['items_per_page' => 2, 'offset' => 0],
            ],
          ],
        ],
      ],
    ])->save();

    for ($i = 0; $i < 3; $i++) {
      $node = Node::create([
        'type' => 'protocol_aware_content',
        'title' => "Item $i",
        'uid' => $this->currentUser->id(),
      ]);
      $node->save();
      $this->nodes[] = $node;
    }
  }

  /**
   * Returns VBO tempstore data for the test view.
   *
   * @param string $action_id
   *   The bulk action ID.
   * @param \Drupal\node\NodeInterface[] $listed
   *   The nodes VBO lists: selected ones, or unchecked ones in exclude mode.
   * @param bool $exclude_mode
   *   Whether "Select all results" is on.
   */
  protected function vboData(string $action_id, array $listed, bool $exclude_mode): array {
    $list = [];
    foreach ($listed as $node) {
      $list[] = [(string) $node->id(), 'en', 'node', (string) $node->id()];
    }
    return [
      'view_id' => self::VIEW_ID,
      'display_id' => 'default',
      'action_id' => $action_id,
      'action_label' => $action_id,
      'list' => $list,
      'exclude_mode' => $exclude_mode,
      'total_results' => count($this->nodes),
      'batch_size' => 10,
      'relationship_id' => 'none',
      'arguments' => [],
      'exposed_input' => [],
      'redirect_url' => Url::fromRoute('<front>'),
    ];
  }

  /**
   * Returns node IDs from VBO rows, sorted.
   */
  protected function rowIds(array $rows): array {
    $ids = array_map(fn (array $row) => (int) $row[3], $rows);
    sort($ids);
    return $ids;
  }

  /**
   * Returns the IDs of the given nodes, sorted.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   The nodes.
   */
  protected function ids(array $nodes): array {
    $ids = array_map(fn (Node $node) => (int) $node->id(), $nodes);
    sort($ids);
    return $ids;
  }

  /**
   * Returns the node IDs in an export list's items, sorted.
   */
  protected function listIds(array $items): array {
    $ids = array_map('intval', array_keys($items['node'] ?? []));
    sort($ids);
    return $ids;
  }

  /**
   * Creates an export list.
   */
  protected function createList(array $items = []): ExportList {
    $list = ExportList::create([
      'label' => $this->randomMachineName(),
      'uid' => $this->currentUser->id(),
      'site_wide' => FALSE,
    ]);
    $list->setItems($items);
    $list->save();
    return $list;
  }

  /**
   * The resolver returns the selected rows in both VBO modes.
   */
  public function testResolver(): void {
    $resolver = new VboSelectionResolver($this->container->get('views_bulk_operations.processor'));
    [$first, $second, $third] = $this->nodes;

    // Without "Select all", the list is the selection.
    $data = $this->vboData('mukurtu_export_add_to_list_action', [$second], FALSE);
    $this->assertSame($this->ids([$second]), $this->rowIds($resolver->resolve($data)));

    // "Select all" with nothing unchecked selects every row.
    $data = $this->vboData('mukurtu_export_add_to_list_action', [], TRUE);
    $this->assertSame($this->ids($this->nodes), $this->rowIds($resolver->resolve($data)));

    // "Select all" with one row unchecked selects the others.
    $data = $this->vboData('mukurtu_export_add_to_list_action', [$second], TRUE);
    $this->assertSame($this->ids([$first, $third]), $this->rowIds($resolver->resolve($data)));

    // Results past the first page, and past the view's own pager, count too.
    $resolver->setPageSize(1);
    $data = $this->vboData('mukurtu_export_add_to_list_action', [$first], TRUE);
    $this->assertSame($this->ids([$second, $third]), $this->rowIds($resolver->resolve($data)));
  }

  /**
   * Add to export list adds every selected row.
   */
  public function testAddToListWithSelectAll(): void {
    [$first, $second, $third] = $this->nodes;
    $list = $this->createList();

    $form_state = new FormState();
    $form_state->set('views_bulk_operations', $this->vboData('mukurtu_export_add_to_list_action', [$second], TRUE));
    $form_state->setValues(['export_list_id' => $list->id(), 'new_list_name' => '']);
    $form = [];
    ExportListAddItemsForm::create($this->container)->submitForm($form, $form_state);

    $items = ExportList::load($list->id())->getItems();
    $this->assertSame($this->ids([$first, $third]), $this->listIds($items));
  }

  /**
   * Remove from export list removes every selected row.
   */
  public function testRemoveFromListWithSelectAll(): void {
    $second = $this->nodes[1];
    $ids = $this->ids($this->nodes);
    $list = $this->createList(['node' => array_combine($ids, $ids)]);

    $form_state = new FormState();
    $form_state->set('views_bulk_operations', $this->vboData('mukurtu_export_remove_from_list_action', [$second], TRUE));
    $form_state->setValues(['export_list_id' => $list->id()]);
    $form = [];
    ExportListRemoveItemsForm::create($this->container)->submitForm($form, $form_state);

    $items = ExportList::load($list->id())->getItems();
    $this->assertSame($this->ids([$second]), $this->listIds($items));
  }

  /**
   * Export stages every selected row for export.
   */
  public function testExportWithSelectAll(): void {
    \Drupal::service('router.builder')->rebuild();
    [$first, $second, $third] = $this->nodes;

    $data = $this->vboData('mukurtu_export_adhoc_export_action', [$second], TRUE);
    $this->container->get('tempstore.private')
      ->get('views_bulk_operations_' . self::VIEW_ID . '_default')
      ->set((string) $this->currentUser->id(), $data);

    AdHocExportStartController::create($this->container)->startBulk(self::VIEW_ID, 'default');

    $staged = $this->container->get('tempstore.private')->get('mukurtu_import')->get('ad_hoc_items');
    $expected = [];
    foreach ([$first, $third] as $node) {
      $key = ExportItemIdentity::encode((int) $node->id(), 'en');
      $expected[$key] = $key;
    }
    ksort($expected);
    $actual = $staged['node'] ?? [];
    ksort($actual);
    $this->assertSame($expected, $actual);
  }

}
