<?php

namespace Drupal\mukurtu_dictionary\Controller;

use Drupal\Component\Plugin\PluginBase;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\mukurtu_core\LazyViewDisplay;
use Drupal\views\Views;

class MukurtuDictionaryController extends ControllerBase {

  protected $backend;

  public function __construct() {
    $this->backend = $this->config('mukurtu_search.settings')->get('backend') ?? 'db';
  }

  /**
   * Return the machine name of the view to use based on the search backend config.
   *
   * @return string
   *   The machine name of the view.
   */
  protected function getViewName() {
    $views = [
      'db' => 'mukurtu_dictionary',
      'solr' => 'mukurtu_dictionary_solr',
    ];

    return $views[$this->backend];
  }

  /**
   * Return the facet source ID to use based on the search backend config.
   *
   * @return string
   *   The facet source ID.
   */
  protected function getFacetSourceId() {
    $views = [
      'db' => 'search_api:views_block__mukurtu_dictionary__mukurtu_dictionary_block',
      'solr' => 'search_api:views_block__mukurtu_dictionary_solr__mukurtu_dictionary_block',
    ];

    return $views[$this->backend];
  }

  public function content() {
    $list_view_block = [
      '#type' => 'view',
      '#name' => $this->getViewName(),
      '#display_id' => 'mukurtu_dictionary_block',
      '#embed' => TRUE,
    ];

    // The map is the most expensive mode to build and brings Leaflet with
    // it, so it loads only when someone switches to it.
    $map_view_block = LazyViewDisplay::placeholder($this->getViewName(), 'mukurtu_dictionary_block_map', [], ['map']);

    // Load all facets configured to use our browse block as a datasource.
    $facet_entities = \Drupal::entityTypeManager()
      ->getStorage('facets_facet')
      ->loadByProperties(['facet_source_id' => $this->getFacetSourceId()]);

    // Render the glossary facet block for each of them.
    $glossary = NULL;
    if ($facet_entities) {
      $block_manager = \Drupal::service('plugin.manager.block');
      foreach ($facet_entities as $facet_id => $facet_entity) {
        if (!str_contains($facet_id, 'glossary_entry')) {
          continue;
        }
        $config = [];
        $block_plugin = $block_manager->createInstance('facet_block' . PluginBase::DERIVATIVE_SEPARATOR . $facet_id, $config);
        if (!$block_plugin) {
          continue;
        }
        $access_result = $block_plugin->access(\Drupal::currentUser());
        if (!$access_result) {
          continue;
        }
        $glossary = $block_plugin->build();
      }
    }

    return [
      '#theme' => 'mukurtu_dictionary_page',
      '#list_results' => $list_view_block,
      '#map_results' => $map_view_block,
      '#glossary' => $glossary,
      '#attached' => ['library' => ['mukurtu_dictionary/mukurtu-dictionary-view-switch']],
    ];
  }

  /**
   * Check access for the Dictionary route.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Run access checks for this account.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function access(AccountInterface $account) {
    // Check if the dictionary view is empty.
    $view = Views::getView($this->getViewName());
    if (!$view) {
      return AccessResult::forbidden();
    }
    $view->setDisplay('default');
    // The main menu runs this check on every page, and a view reads its exposed
    // input from the current URL by default. That page's filters and sort
    // aren't this view's, so another view's ?sort_by=newest showed "not allowed",
    // and the menu cached an answer based on them. Any non-empty input stops
    // the view reading the URL.
    $view->setExposedInput(['access_check' => TRUE]);
    $view->execute();
    if (!empty($view->result)) {
      return AccessResult::allowed();
    }

    // Check if the user has permission to create dictionary words or word lists.
    $hasDictWordCreateAccess = $this->entityTypeManager()->getAccessControlHandler('node')->createAccess('dictionary_word', $account);
    $hasWordListCreateAccess = $this->entityTypeManager()->getAccessControlHandler('node')->createAccess('word_list', $account);

    if ($hasDictWordCreateAccess || $hasWordListCreateAccess) {
      return AccessResult::allowed();
    }
    // User cannot access the route if the dictionary view result is empty and
    // if they lack permission to create dictionary words and word lists.
    return AccessResult::forbidden();
  }

}
