<?php

namespace Drupal\mukurtu_export\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\media\MediaInterface;
use Drupal\mukurtu_export\ExportItemIdentity;
use Drupal\mukurtu_export\VboSelectionResolver;
use Drupal\node\NodeInterface;
use Drupal\views_bulk_operations\Traits\ViewsBulkOperationsFormTrait;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Starts an ad-hoc export for a single node or a VBO bulk selection.
 */
class AdHocExportStartController extends ControllerBase {

  use ViewsBulkOperationsFormTrait;

  public function __construct(
    protected readonly PrivateTempStoreFactory $tempStoreFactory,
    protected readonly VboSelectionResolver $selectionResolver,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('tempstore.private'),
      new VboSelectionResolver($container->get('views_bulk_operations.processor')),
    );
  }

  public function startNode(NodeInterface $node) {
    $store = $this->tempStoreFactory->get('mukurtu_import');
    $store->delete('export_list_id');

    $store->set('ad_hoc_items', ['node' => [(int) $node->id() => (int) $node->id()]]);
    $store->set('exporter_id', 'csv');

    // Remove destination so Drupal's redirect subscriber doesn't send the user
    // back to the content list instead of the export settings page.
    \Drupal::request()->query->remove('destination');
    return $this->redirect('mukurtu_export.export_settings');
  }

  public function startMedia(MediaInterface $media) {
    $store = $this->tempStoreFactory->get('mukurtu_import');
    $store->delete('export_list_id');

    $store->set('ad_hoc_items', ['media' => [(int) $media->id() => (int) $media->id()]]);
    $store->set('exporter_id', 'csv');

    \Drupal::request()->query->remove('destination');
    return $this->redirect('mukurtu_export.export_settings');
  }

  public function startBulk(string $view_id, string $display_id) {
    $form_data = $this->getTempstoreData($view_id, $display_id);
    // With "Select all results", VBO's list holds the unchecked rows.
    $rows = $form_data ? $this->selectionResolver->resolve($form_data) : [];

    if (empty($rows)) {
      $this->messenger()->addWarning($this->t('No items selected for export.'));
      return $this->redirect('system.admin_content');
    }

    // Each VBO list item is [base_field_value, langcode, entity_type, entity_id, ...].
    $by_type = [];
    foreach ($rows as $item) {
      $langcode = $item[1] ?: NULL;
      $entity_type = $item[2];
      $entity_id = (int) $item[3];
      $key = ExportItemIdentity::encode($entity_id, $langcode);
      $by_type[$entity_type][$key] = $key;
    }

    $store = $this->tempStoreFactory->get('mukurtu_import');
    $store->delete('export_list_id');

    $store->set('ad_hoc_items', $by_type);
    $store->set('exporter_id', 'csv');

    $this->deleteTempstoreData($view_id, $display_id);

    \Drupal::request()->query->remove('destination');
    return $this->redirect('mukurtu_export.export_settings');
  }

}
