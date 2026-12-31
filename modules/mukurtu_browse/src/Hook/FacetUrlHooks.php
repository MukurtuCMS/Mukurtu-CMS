<?php

declare(strict_types=1);

namespace Drupal\mukurtu_browse\Hook;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\mukurtu_browse\EventSubscriber\TermFacetNameRedirectSubscriber;
use Drupal\views\ViewExecutable;

/**
 * Gives the browse and dictionary views their facets from a readable URL.
 *
 * Views reads exposed input from the request's query, which holds readable
 * values such as category=plants-68. The facet filters need the form their
 * checkboxes submit, category[68]=68. The query itself stays readable, and
 * pager links are rewritten readably.
 *
 * @see \Drupal\mukurtu_browse\EventSubscriber\TermFacetNameRedirectSubscriber
 */
class FacetUrlHooks {

  /**
   * Implements hook_views_pre_view().
   */
  #[Hook('views_pre_view')]
  public function viewsPreView(ViewExecutable $view, string $display_id, array &$args): void {
    $facets = static::requestFacets();
    if ($facets && $facets['view'] === $view->id()) {
      $view->setExposedInput($facets['input']);
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for pager.
   *
   * Views gives the pager its exposed input, which the facet filters keep in
   * the checkbox form, so the links would carry both forms.
   */
  #[Hook('preprocess_pager')]
  public function preprocessPager(array &$variables): void {
    $this->readablePagerLinks($variables);
  }

  /**
   * Implements hook_preprocess_HOOK() for views_mini_pager.
   */
  #[Hook('preprocess_views_mini_pager')]
  public function preprocessViewsMiniPager(array &$variables): void {
    $this->readablePagerLinks($variables);
  }

  /**
   * Rewrites a pager's links in the readable form on a facet page.
   */
  protected function readablePagerLinks(array &$variables): void {
    $facets = static::requestFacets();
    if (!$facets || empty($variables['items'])) {
      return;
    }
    $codec = \Drupal::service('mukurtu_browse.facet_url_codec');
    array_walk_recursive($variables['items'], static function (&$value, $key) use ($codec, $facets) {
      if ($key !== 'href' || !is_string($value) || !str_contains($value, '?')) {
        return;
      }
      [$path, $query_string] = explode('?', $value, 2);
      parse_str($query_string, $query);
      $readable = $codec->toReadableQuery($facets['view'], $query);
      $value = $path . '?' . str_replace('%2C', ',', UrlHelper::buildQuery($readable));
    });
  }

  /**
   * Gets the facets a readable request carries for its view.
   *
   * @return array|null
   *   An array with 'view', the view ID, and 'input', its exposed input; or
   *   NULL if the request isn't a readable facet request.
   */
  protected static function requestFacets(): ?array {
    $facets = \Drupal::request()->attributes->get(TermFacetNameRedirectSubscriber::INPUT_ATTRIBUTE);
    return is_array($facets) && isset($facets['view'], $facets['input']) ? $facets : NULL;
  }

}
