<?php

declare(strict_types=1);

namespace Drupal\mukurtu_export;

use Drupal\views_bulk_operations\Service\ViewsBulkOperationsActionProcessorInterface;

/**
 * Turns a VBO selection into the list of rows the editor selected.
 *
 * When the editor checks "Select all results", VBO saves the rows they
 * unchecked instead of the rows they checked, and sets "exclude_mode". This
 * class runs the view again to find every other row, the same way VBO's own
 * batch does in ViewsBulkOperationsBatch::getList().
 */
class VboSelectionResolver {

  /**
   * How many view results to load at a time in "Select all" mode.
   */
  protected int $pageSize = 200;

  public function __construct(
    protected readonly ViewsBulkOperationsActionProcessorInterface $actionProcessor,
  ) {}

  /**
   * Sets how many view results to load at a time in "Select all" mode.
   */
  public function setPageSize(int $page_size): static {
    $this->pageSize = max(1, $page_size);
    return $this;
  }

  /**
   * Returns the selected rows.
   *
   * @param array $data
   *   The VBO tempstore data for the view display.
   *
   * @return array
   *   Rows as [base field value, langcode, entity type ID, entity ID].
   */
  public function resolve(array $data): array {
    if (empty($data['exclude_mode'])) {
      return array_values($data['list'] ?? []);
    }

    $data['exclude_list'] = $data['list'] ?? [];
    $data['list'] = [];
    $data['batch_size'] = $this->pageSize;

    $rows = [];
    $pages = (int) ceil(((int) ($data['total_results'] ?? 0)) / $this->pageSize);
    for ($page = 0; $page < $pages; $page++) {
      // VBO's view can be built only once, so start fresh for each page.
      $this->actionProcessor->initialize($data);
      foreach ($this->actionProcessor->getPageList($page) as $row) {
        $rows[] = $row;
      }
    }
    return $rows;
  }

}
