<?php

declare(strict_types=1);

namespace Drupal\mukurtu_core;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;

/**
 * Renders a view display only when the browser asks for it.
 *
 * Browse pages offer list, grid and map modes, but only one is shown at a
 * time and the choice is kept in the browser. The map is by far the most
 * expensive to build, and it brings Leaflet with it, so pages put this
 * placeholder where the map goes. The browse mode switch loads the real
 * display into it the first time someone picks Map.
 *
 * The placeholder carries a signed URL, so the route renders only the view
 * displays the server put on a page, with the arguments it chose.
 *
 * @see \Drupal\mukurtu_core\Controller\LazyViewDisplayController
 */
final class LazyViewDisplay {

  /**
   * Builds the placeholder for a view display.
   *
   * @param string $view_id
   *   The view.
   * @param string $display_id
   *   The display.
   * @param array $args
   *   The view's contextual filter values.
   * @param string[] $classes
   *   Classes for the placeholder, matching the display's own wrapper, so
   *   the browse mode switch finds it in the same place.
   *
   * @return array
   *   A render array.
   */
  public static function placeholder(string $view_id, string $display_id, array $args = [], array $classes = []): array {
    $args = implode('/', array_map('strval', $args));
    $token = self::token($view_id, $display_id, $args);
    $query = ['token' => $token];
    if ($args !== '') {
      $query['args'] = $args;
    }
    $url = Url::fromRoute('mukurtu_core.lazy_view_display', [
      'view_id' => $view_id,
      'display_id' => $display_id,
    ], ['query' => $query])->toString(TRUE);

    $build = [
      '#type' => 'html_tag',
      '#tag' => 'div',
      '#attributes' => [
        'class' => $classes,
        'data-mukurtu-lazy-view' => $token,
        'data-mukurtu-lazy-view-url' => $url->getGeneratedUrl(),
      ],
      '#attached' => [
        'library' => ['mukurtu_core/lazy-view-display'],
      ],
    ];
    // applyTo() replaces #attached, so merge the URL's metadata in instead.
    BubbleableMetadata::createFromRenderArray($build)->merge($url)->applyTo($build);
    return $build;
  }

  /**
   * Signs a view, display and arguments.
   */
  public static function token(string $view_id, string $display_id, string $args): string {
    return Crypt::hmacBase64("$view_id:$display_id:$args", Settings::getHashSalt() . 'mukurtu_lazy_view_display');
  }

}
