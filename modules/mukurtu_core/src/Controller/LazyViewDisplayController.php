<?php

declare(strict_types=1);

namespace Drupal\mukurtu_core\Controller;

use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Cache\CacheableAjaxResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\Core\Render\RendererInterface;
use Drupal\mukurtu_core\LazyViewDisplay;
use Drupal\views\Views;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sends a view display to the placeholder that asked for it.
 *
 * The request carries the page's own query string, so the display uses the
 * same search, facets and sort as the rest of the page.
 *
 * @see \Drupal\mukurtu_core\LazyViewDisplay
 */
final class LazyViewDisplayController extends ControllerBase {

  public function __construct(
    protected RendererInterface $renderer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('renderer'));
  }

  /**
   * Builds the display and replaces the placeholder with it.
   */
  public function build(Request $request, string $view_id, string $display_id): CacheableAjaxResponse {
    $token = (string) $request->query->get('token', '');
    $args = (string) $request->query->get('args', '');
    if (!hash_equals(LazyViewDisplay::token($view_id, $display_id, $args), $token)) {
      throw new NotFoundHttpException();
    }

    $view = Views::getView($view_id);
    if (!$view || !$view->setDisplay($display_id)) {
      throw new NotFoundHttpException();
    }
    if (!$view->access($display_id)) {
      throw new AccessDeniedHttpException();
    }

    $build = $view->buildRenderable($display_id, $args === '' ? [] : explode('/', $args));
    // Render here rather than in the command, so the display's cache tags
    // and contexts are known. The page cache can then keep the response
    // for anonymous visitors, as it kept the whole page when the map was
    // part of it.
    $html = $this->renderer->renderRoot($build);
    $metadata = BubbleableMetadata::createFromRenderArray($build)
      ->addCacheContexts(['url.query_args']);

    $response = new CacheableAjaxResponse();
    $response->addCommand(new ReplaceCommand('[data-mukurtu-lazy-view="' . $token . '"]', $html));
    $response->setAttachments($metadata->getAttachments());
    $response->addCacheableDependency($metadata);
    return $response;
  }

}
